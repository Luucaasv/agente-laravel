<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests must never reach the real Ollama on this PC: any HTTP call
        // that a test didn't fake fails instead.
        Http::preventStrayRequests();

        // No server-side rendering in tests. While a Vite dev server runs
        // (Herd starts one by itself), Inertia would otherwise try to render
        // through it, so results would depend on whether it's running.
        config(['inertia.ssr.enabled' => false]);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
