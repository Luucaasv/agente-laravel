<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // `php artisan dev` (also started by Herd's dev tools) normally runs
        // `php artisan serve` on port 8000. Herd's nginx already serves this
        // app at http://agente-laravel.test, and port 8000 belongs to
        // Agente 2.0, so leave the extra server out.
        DevCommands::except('server');

        $this->useBuiltAssetsForOtherDevices();
    }

    /**
     * While `npm run dev` runs, pages load scripts from Vite on [::1]:5173,
     * meaning "this device". That only works on this PC. Visits through any
     * other address (the phone via Tailscale at http://home-pc:8080) get the
     * built files from `npm run build` instead.
     */
    protected function useBuiltAssetsForOtherDevices(): void
    {
        if ($this->app->runningInConsole()) {
            return;
        }

        $localHost = parse_url(config()->string('app.url'), PHP_URL_HOST);

        if (request()->getHost() !== $localHost) {
            // A hot file that never exists, so Laravel uses public/build.
            Vite::useHotFile(storage_path('framework/vite-hot-disabled'));
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
