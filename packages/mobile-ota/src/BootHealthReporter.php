<?php

declare(strict_types=1);

namespace Nativephp\MobileOta;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Native\Mobile\Edge\Contracts\TreeObserver;
use Native\Mobile\Edge\NativeRouter;
use Native\Mobile\Edge\TreeObservers;
use Throwable;

/**
 * Reports a healthy OTA boot, once per PHP process, after the first app screen renders.
 *
 * A `Route::native()` request stays open for the whole native session, and answers 200 even when its screen
 * crashed. RequestHandled is therefore too late, and wrong, for native screens: a published frame is their signal.
 * NativePHP does not broadcast its error screen as a frame. RequestHandled covers screens served as web responses.
 */
class BootHealthReporter implements TreeObserver
{
    private static bool $reported = false;

    public function __construct(private readonly Ota $ota) {}

    public static function reset(): void
    {
        self::$reported = false;
    }

    public function listen(Dispatcher $events): void
    {
        $events->listen(RequestHandled::class, $this->requestHandled(...));

        TreeObservers::register($this);
    }

    public function requestHandled(RequestHandled $event): void
    {
        if (self::$reported || $event->response->getStatusCode() >= 500) {
            return;
        }

        $path = '/'.ltrim($event->request->path(), '/');

        if (str_starts_with($path, '/_native/') || NativeRouter::isNativeRoute($path)) {
            return;
        }

        $this->report();
    }

    public function tree(array $tree, string $uri): void
    {
        $this->report();
    }

    public function event(array $event, ?string $label): void {}

    public function nav(array $payload): void {}

    /**
     * Run the launch check only after the healthy report, so a crashing first screen never starts an update check.
     */
    private function report(): void
    {
        if (self::$reported) {
            return;
        }

        self::$reported = true;

        foreach ([$this->ota->markBootHealthy(...), $this->ota->onLaunch(...)] as $step) {
            try {
                $step();
            } catch (Throwable) {
                // An OTA failure must never break the screen that is being rendered.
            }
        }
    }
}
