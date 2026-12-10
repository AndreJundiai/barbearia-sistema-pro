<?php

namespace Tests;

use App\Models\Setting;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Os testes não dependem do build do front-end (npm run build)
        $this->withoutVite();

        // Configurações ficam em memória estática: cada teste começa sem valores de outro
        Setting::flush();
    }
}
