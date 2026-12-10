<?php

namespace App\Console\Commands;

use App\Models\GalleryImage;
use App\Models\Hairdresser;
use App\Models\Service;
use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

/**
 * Gera a versão estática do site público para o GitHub Pages.
 *
 * Os dados (serviços, equipe, configurações) vêm da API do sistema publicado,
 * e o agendamento das páginas exportadas continua sendo feito nessa API.
 */
class ExportStaticSite extends Command
{
    protected $signature = 'site:export
        {--api= : Endereço do sistema Laravel publicado (ex.: https://barbearia.onrender.com)}
        {--base= : Endereço onde o site estático ficará (ex.: https://usuario.github.io/repositorio)}
        {--out=dist : Pasta de saída}
        {--fallback-local : Se a API não responder, usa os dados do banco local em vez de falhar}';

    protected $description = 'Exporta o site público como HTML estático (GitHub Pages)';

    /** Página => arquivo gerado. */
    private const PAGES = [
        '/' => 'index.html',
        '/agendar' => 'agendar/index.html',
        '/galeria' => 'galeria/index.html',
        '/privacidade' => 'privacidade/index.html',
    ];

    /** Arquivos de public/ copiados como estão. */
    private const STATIC_FILES = ['build', 'icons', 'images', 'favicon.ico', 'offline.html', 'sw.js', 'robots.txt'];

    public function handle(): int
    {
        $api = rtrim((string) $this->option('api'), '/');
        $base = rtrim((string) $this->option('base'), '/');
        $out = $this->option('out');

        if (! filter_var($api, FILTER_VALIDATE_URL) || ! filter_var($base, FILTER_VALIDATE_URL)) {
            $this->error('Informe --api e --base com endereços completos (https://...).');

            return self::FAILURE;
        }

        $catalog = $this->fetchCatalog($api);
        if (! $catalog && ! $this->option('fallback-local')) {
            $this->error("Não foi possível ler os dados em {$api}/api/agenda. O sistema está no ar?");

            return self::FAILURE;
        }
        if (! $catalog) {
            // A página de agendamento recarrega os dados reais da API quando ela voltar
            $this->warn("API indisponível em {$api}: gerando com os dados locais.");
        }

        File::deleteDirectory($out);
        File::ensureDirectoryExists($out);

        $this->configureFor($api, $base, $catalog ?? []);

        // Os dados da API entram só durante a renderização: a transação é desfeita no fim
        DB::beginTransaction();
        try {
            if ($catalog) {
                $this->importCatalog($catalog);
            }
            foreach (self::PAGES as $path => $file) {
                File::ensureDirectoryExists(dirname("$out/$file"));
                File::put("$out/$file", $this->render($path, $base));
                $this->line("  ✓ {$file}");
            }
        } finally {
            DB::rollBack();
            Setting::flush();
        }

        $this->copyAssets($out);
        File::put("$out/manifest.webmanifest", $this->manifest($catalog['settings']['shop_name'] ?? Setting::get('shop_name')));
        File::copy("$out/index.html", "$out/404.html");
        File::put("$out/.nojekyll", ''); // o Pages não deve processar a pasta como Jekyll

        $this->info("Site estático gerado em {$out} (agendamentos vão para {$api}).");

        return self::SUCCESS;
    }

    private function fetchCatalog(string $api): ?array
    {
        try {
            // O plano grátis do Render pode levar ~1 min para "acordar"
            $response = Http::timeout(90)->retry(3, 5000, throw: false)->acceptJson()->get("$api/api/agenda");
        } catch (\Throwable) {
            return null;
        }

        $data = $response->successful() ? $response->json() : null;

        return is_array($data) && isset($data['services'], $data['hairdressers']) ? $data : null;
    }

    private function configureFor(string $api, string $base, array $catalog): void
    {
        config([
            'app.url' => $base,
            'barbearia.api_url' => $api,
            'barbearia.static' => [
                'payments_enabled' => (bool) ($catalog['payments_enabled'] ?? false),
                'mp_public_key' => $catalog['mp_public_key'] ?? null,
            ],
            // Fotos da galeria continuam hospedadas no sistema
            'filesystems.disks.public.url' => "$api/storage",
        ]);

        URL::forceRootUrl($base);
        URL::forceScheme(parse_url($base, PHP_URL_SCHEME) ?: 'https');
    }

    private function importCatalog(array $catalog): void
    {
        // Mesmos IDs do sistema: os agendamentos enviados pelo site precisam bater
        Service::query()->delete();
        foreach ($catalog['services'] as $service) {
            (new Service)->forceFill([...$service, 'active' => true])->save();
        }

        Hairdresser::query()->delete();
        foreach ($catalog['hairdressers'] as $hairdresser) {
            (new Hairdresser)->forceFill([...$hairdresser, 'active' => true, 'commission_percent' => 0])->save();
        }

        GalleryImage::query()->delete();
        foreach ($catalog['gallery'] ?? [] as $image) {
            GalleryImage::create(['title' => $image['title'] ?? null, 'description' => $image['description'] ?? null, 'path' => $image['path']]);
        }

        Setting::put(array_map(fn ($v) => $v ?? '', $catalog['settings'] ?? []));
    }

    private function render(string $path, string $base): string
    {
        $response = app(Kernel::class)->handle(Request::create($path, 'GET'));
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException("A página {$path} retornou erro {$response->getStatusCode()}.");
        }

        // No Pages cada página é uma pasta: /agendar -> /agendar/ (evita redirecionamento)
        $html = $response->getContent();
        foreach (array_keys(self::PAGES) as $page) {
            if ($page !== '/') {
                $html = preg_replace('#'.preg_quote($base.$page, '#').'(?=["?\#])#', $base.$page.'/', $html);
            }
        }

        return $html;
    }

    private function copyAssets(string $out): void
    {
        foreach (self::STATIC_FILES as $item) {
            $source = public_path($item);
            if (is_dir($source)) {
                File::copyDirectory($source, "$out/$item");
            } elseif (is_file($source)) {
                File::copy($source, "$out/$item");
            }
        }
    }

    /** Manifest com caminhos relativos, para funcionar dentro da subpasta do Pages. */
    private function manifest(?string $shopName): string
    {
        $manifest = json_decode(File::get(resource_path('manifest.json')), true);
        $relative = fn (string $url) => ltrim($url, '/') ?: './';

        $manifest['id'] = './';
        $manifest['start_url'] = './';
        $manifest['scope'] = './';
        if ($shopName) {
            $manifest['name'] = $shopName.' - Agendamento';
            $manifest['short_name'] = mb_substr($shopName, 0, 12);
        }
        $manifest['icons'] = array_map(fn ($icon) => [...$icon, 'src' => $relative($icon['src'])], $manifest['icons']);
        // O painel não existe no site estático
        $manifest['shortcuts'] = array_values(array_map(
            fn ($s) => [...$s, 'url' => $relative($s['url']).'/', 'icons' => array_map(fn ($i) => [...$i, 'src' => $relative($i['src'])], $s['icons'])],
            array_filter($manifest['shortcuts'], fn ($s) => $s['url'] === '/agendar'),
        ));

        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
