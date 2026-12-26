<?php

declare(strict_types=1);

namespace Nativephp\MobileOta;

use Illuminate\Support\ServiceProvider;
use Native\Mobile\Testing\FakeBridge;
use Nativephp\MobileOta\Commands\SyncKeysCommand;
use Nativephp\MobileOta\Testing\OtaMacros;

/**
 * Registers the NativePHP Mobile OTA service, config, key-sync hook command, and test macros.
 */
class OtaServiceProvider extends ServiceProvider
{
    private static bool $bootHealthReporting = false;

    public static function reset(): void
    {
        self::$bootHealthReporting = false;
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nativephp-ota.php', 'nativephp-ota');

        $this->app->singleton(Ota::class, static fn (): Ota => new Ota);

        if (
            $this->app->runningUnitTests()
            && class_exists(FakeBridge::class)
            && method_exists(FakeBridge::class, 'macro')
        ) {
            OtaMacros::register();
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncKeysCommand::class,
            ]);

            $this->publishes([
                __DIR__.'/../config/nativephp-ota.php' => config_path('nativephp-ota.php'),
            ], 'nativephp-ota-config');
        }

        // Deliberately not gated on runningInConsole(): on Boot #1 after bundle
        // or OTA extraction, NativePHP runs `artisan migrate` in-process with
        // APP_RUNNING_IN_CONSOLE=true before booting the persistent UI runtime.
        if (
            ! self::$bootHealthReporting
            && function_exists('nativephp_call')
            && ! $this->app->runningUnitTests()
        ) {
            self::$bootHealthReporting = true;
            $this->reportBootHealth();
        }
    }

    public function reportBootHealth(): void
    {
        $this->app->make(BootHealthReporter::class)->listen($this->app->make('events'));
    }
}
