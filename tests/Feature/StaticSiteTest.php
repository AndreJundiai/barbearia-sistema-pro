<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Hairdresser;
use App\Models\Service;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class StaticSiteTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    private Hairdresser $barber;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-17 08:00', 'America/Sao_Paulo'));
        config(['services.mercadopago.access_token' => null]);

        $this->service = Service::create(['name' => 'Corte', 'duration_minutes' => 45, 'price' => 50]);
        $this->barber = Hairdresser::create(['name' => 'João Silva', 'phone' => '11999990000', 'commission_percent' => 40]);
        Service::create(['name' => 'Inativo', 'duration_minutes' => 30, 'price' => 10, 'active' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_public_api_exposes_catalog_without_private_data(): void
    {
        $response = $this->getJson('/api/agenda', ['Origin' => 'https://andrejundiai.github.io'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('services.0.name', 'Corte')
            ->assertJsonCount(1, 'services')
            ->assertJsonPath('hairdressers.0.name', 'João Silva')
            ->assertJsonPath('settings.shop_name', 'Barbearia Elite')
            ->assertJsonPath('payments_enabled', false)
            ->assertJsonPath('days.0.date', '2026-11-17');

        $this->assertArrayNotHasKey('phone', $response->json('hairdressers.0'));
        $this->assertArrayNotHasKey('commission_percent', $response->json('hairdressers.0'));
    }

    public function test_cross_origin_booking_works_without_csrf_session(): void
    {
        $this->getJson('/api/disponibilidade?'.http_build_query([
            'date' => '2026-11-17', 'hairdresser_id' => $this->barber->id, 'service_id' => $this->service->id,
        ]))->assertOk()->assertJsonPath('0.time', '09:00');

        $this->withMiddleware()->postJson('/api/agendar', [
            'client_name' => 'Cliente Pages',
            'client_phone' => '11988887777',
            'service_id' => $this->service->id,
            'hairdresser_id' => $this->barber->id,
            'scheduled_at' => '2026-11-17 10:00:00',
            'payment_method' => 'pay_later',
        ], ['Origin' => 'https://andrejundiai.github.io'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('success', true);

        $this->assertStringStartsWith(config('app.url').'/meu-horario/', $this->postJsonRedirect());
    }

    private function postJsonRedirect(): string
    {
        return route('booking.show', Appointment::firstOrFail()->token);
    }

    public function test_export_builds_static_site_pointing_to_api(): void
    {
        $out = storage_path('framework/testing/pages');
        File::deleteDirectory($out);

        Http::fake(['https://api.exemplo.com/api/agenda' => Http::response([
            'settings' => ['shop_name' => 'Navalha Real', 'whatsapp' => '11912345678'],
            'services' => [['id' => 7, 'name' => 'Degradê', 'description' => null, 'duration_minutes' => 40, 'price' => 55, 'featured' => true, 'sort_order' => 0]],
            'hairdressers' => [['id' => 9, 'name' => 'Rafa Lima', 'specialty' => 'Fade', 'bio' => null, 'instagram' => null]],
            'gallery' => [],
        ])]);

        $this->artisan('site:export', [
            '--api' => 'https://api.exemplo.com',
            '--base' => 'https://andrejundiai.github.io/barbearia-sistema-pro',
            '--out' => $out,
        ])->assertSuccessful();

        foreach (['index.html', 'agendar/index.html', 'galeria/index.html', 'privacidade/index.html', 'manifest.webmanifest', 'sw.js', '.nojekyll', 'icons/icon-192.png'] as $file) {
            $this->assertFileExists("$out/$file");
        }

        $home = File::get("$out/index.html");
        $this->assertStringContainsString('Navalha Real', $home);
        $this->assertStringContainsString('Degradê', $home);
        $this->assertStringContainsString('https://andrejundiai.github.io/barbearia-sistema-pro/agendar/?servico=7', $home);
        $this->assertStringContainsString("register('https:\\/\\/andrejundiai.github.io\\/barbearia-sistema-pro\\/sw.js')", $home);
        $this->assertDoesNotMatchRegularExpression('#(src|href)="/(?!/)#', $home, 'nenhum caminho absoluto quebra a subpasta do Pages');

        $booking = str_replace('\/', '/', File::get("$out/agendar/index.html")); // URLs dentro de JSON vêm com \/
        $this->assertStringContainsString('https://api.exemplo.com/api/agendar', $booking);
        $this->assertStringContainsString('https://api.exemplo.com/api/disponibilidade', $booking);
        $this->assertStringContainsString('https://api.exemplo.com/api/agenda', $booking);

        $manifest = json_decode(File::get("$out/manifest.webmanifest"), true);
        $this->assertSame('./', $manifest['start_url']);
        $this->assertSame('icons/icon-192.png', $manifest['icons'][0]['src']);

        // O banco local não é alterado pela exportação
        $this->assertSame(['Corte', 'Inativo'], Service::orderBy('id')->pluck('name')->all());
    }

    public function test_export_fails_clearly_when_api_is_down(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        Sleep::fake();

        $this->artisan('site:export', ['--api' => 'https://api.exemplo.com', '--base' => 'https://x.github.io/r', '--out' => storage_path('framework/testing/pages')])
            ->expectsOutputToContain('Não foi possível ler os dados')
            ->assertFailed();
    }

    public function test_export_can_fall_back_to_local_data_when_api_is_down(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        Sleep::fake();
        $out = storage_path('framework/testing/pages-fallback');
        File::deleteDirectory($out);

        $this->artisan('site:export', [
            '--api' => 'https://api.exemplo.com',
            '--base' => 'https://x.github.io/r',
            '--out' => $out,
            '--fallback-local' => true,
        ])->expectsOutputToContain('dados locais')->assertSuccessful();

        $home = File::get("$out/index.html");
        $this->assertStringContainsString('Corte', $home, 'usa o catálogo do banco local');
        $booking = str_replace('\/', '/', File::get("$out/agendar/index.html"));
        $this->assertStringContainsString('https://api.exemplo.com/api/agendar', $booking, 'agendamento continua indo para a API');
    }
}
