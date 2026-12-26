<?php

use Illuminate\Support\Facades\Route;
use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\Elements\Text;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\NativeRouter;
use Native\Mobile\Edge\TreeObservers;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;
use Nativephp\MobileOta\BootHealthReporter;
use Nativephp\MobileOta\OtaServiceProvider;
use Tests\TestCase;

uses(TestCase::class);

class HealthyBootScreen extends NativeComponent
{
    public function render(): Element
    {
        return Text::make('Home');
    }
}

class CrashingRenderBootScreen extends NativeComponent
{
    public function render(): Element
    {
        throw new RuntimeException('broken release');
    }
}

class CrashingMountBootScreen extends HealthyBootScreen
{
    public function mount(): void
    {
        throw new RuntimeException('broken release');
    }
}

function startBoot(): FakeBridge
{
    config([
        'nativephp-ota.mode' => 'silent',
        'nativephp-ota.endpoint' => 'https://ota.reelflux.test',
    ]);

    $bridge = Native::fakeBridge()->fakeOtaStatus()->respondTo('Ota.Silent', ['started' => true]);
    (new OtaServiceProvider(app()))->reportBootHealth();

    return $bridge;
}

/** Runs the same blocking session that a device runs, and ends it after the first frames. */
function runNativeSession(FakeBridge $bridge, string $screen): void
{
    $bridge->queueEvent(['type' => NativeComponent::EVENT_FULL_FRAME])
        ->queueEvent(['type' => NativeComponent::EVENT_SHUTDOWN]);

    (new NativeRouter)->start($screen, [], '/');
}

beforeEach(function (): void {
    BootHealthReporter::reset();
    OtaServiceProvider::reset();
    TreeObservers::reset();
});

afterEach(function (): void {
    BootHealthReporter::reset();
    OtaServiceProvider::reset();
    TreeObservers::reset();
});

it('does not mark the boot healthy before a screen renders', function (): void {
    $bridge = startBoot();

    $bridge->assertNotCalled('Ota.GetStatus');
    $bridge->assertNotCalled('Ota.Silent');
});

it('marks the boot healthy once, before the launch check, when a native screen renders', function (): void {
    $bridge = startBoot();

    runNativeSession($bridge, HealthyBootScreen::class);

    expect($bridge->publishes)->toHaveCount(2)
        ->and($bridge->callsTo('Ota.GetStatus'))->toBe([
            ['method' => 'Ota.GetStatus', 'params' => ['mark_healthy' => true]],
        ]);
    $bridge->assertCalledTimes('Ota.Silent', 1);
    $bridge->assertCallOrder(['Ota.GetStatus', 'Ota.Silent']);
});

it('does not mark the boot healthy when the native screen crashes', function (string $screen): void {
    $bridge = startBoot();

    runNativeSession($bridge, $screen);

    expect($bridge->publishes)->not->toBeEmpty();
    $bridge->assertNotCalled('Ota.GetStatus');
    $bridge->assertNotCalled('Ota.Silent');
})->with([
    'in render' => [CrashingRenderBootScreen::class],
    'in mount' => [CrashingMountBootScreen::class],
]);

it('does not trust the 200 response that ends a native screen session', function (): void {
    $bridge = startBoot();

    $this->get('/account')->assertOk();

    $bridge->assertNotCalled('Ota.GetStatus');
});

it('ignores failed web responses and internal bridge requests', function (): void {
    Route::get('/broken-page', fn () => abort(500));
    Route::get('/_native/api/ping', fn () => 'pong');
    $bridge = startBoot();

    $this->get('/broken-page')->assertInternalServerError();
    $this->get('/_native/api/ping')->assertOk();

    $bridge->assertNotCalled('Ota.GetStatus');
    $bridge->assertNotCalled('Ota.Silent');
});

it('marks the boot healthy once after the first web page below status 500', function (): void {
    Route::get('/web-page', fn () => 'page');
    $bridge = startBoot();

    $this->get('/web-page')->assertOk();
    $this->get('/web-page')->assertOk();

    expect($bridge->callsTo('Ota.GetStatus'))->toBe([
        ['method' => 'Ota.GetStatus', 'params' => ['mark_healthy' => true]],
    ]);
    $bridge->assertCalledTimes('Ota.Silent', 1);
});

it('keeps the screen on when the OTA bridge fails', function (): void {
    $bridge = startBoot();
    $bridge->respondTo('Ota.GetStatus', fn () => throw new RuntimeException('bridge failed'));

    runNativeSession($bridge, HealthyBootScreen::class);

    expect(json_encode($bridge->publishes))->toContain('Home')->not->toContain('Something went wrong');
    $bridge->assertCalledTimes('Ota.Silent', 1);
});

it('registers boot health reporting on boot #1 even when runningInConsole is true from pre-boot migrations', function (): void {
    $bridge = Native::fakeBridge()->fakeOtaStatus()->respondTo('Ota.Silent', ['started' => true]);
    config([
        'nativephp-ota.mode' => 'silent',
        'nativephp-ota.endpoint' => 'https://ota.reelflux.test',
    ]);

    $originalEnv = app()['env'];
    app()['env'] = 'production';

    try {
        expect(app()->runningInConsole())->toBeTrue()
            ->and(app()->runningUnitTests())->toBeFalse();

        (new OtaServiceProvider(app()))->boot();
    } finally {
        app()['env'] = $originalEnv;
    }

    runNativeSession($bridge, HealthyBootScreen::class);

    expect($bridge->callsTo('Ota.GetStatus'))->toBe([
        ['method' => 'Ota.GetStatus', 'params' => ['mark_healthy' => true]],
    ]);
    $bridge->assertCalledTimes('Ota.Silent', 1);
});
