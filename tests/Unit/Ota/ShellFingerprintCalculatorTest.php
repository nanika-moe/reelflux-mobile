<?php

use App\Services\Ota\ShellFingerprintCalculator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Create an isolated minimal project fixture with symlinked plugin source.
 *
 * @return array{root: string, pluginSource: string}
 */
function createFingerprintFixture(): array
{
    $root = sys_get_temp_dir().'/reelflux-fingerprint-'.Str::random(12);
    $pluginSource = $root.'/packages/demo-plugin';

    File::ensureDirectoryExists($pluginSource.'/resources/ios');
    File::ensureDirectoryExists($pluginSource.'/resources/android');
    File::ensureDirectoryExists($pluginSource.'/src');
    File::ensureDirectoryExists($root.'/vendor/composer');
    File::ensureDirectoryExists($root.'/vendor/acme');
    File::ensureDirectoryExists($root.'/app');
    File::ensureDirectoryExists($root.'/config');
    File::ensureDirectoryExists($root.'/resources/views');

    File::put($pluginSource.'/nativephp.json', json_encode([
        'name' => 'acme/demo-plugin',
        'namespace' => 'DemoPlugin',
    ], JSON_THROW_ON_ERROR));
    File::put($pluginSource.'/resources/ios/DemoFunctions.swift', "import Foundation\nstruct Demo {}\n");
    File::put($pluginSource.'/resources/android/DemoFunctions.kt', "package demo\nclass Demo\n");
    File::put($pluginSource.'/src/DemoService.php', "<?php\nreturn 1;\n");

    symlink($pluginSource, $root.'/vendor/acme/demo-plugin');

    File::put($root.'/vendor/composer/installed.json', json_encode([
        'packages' => [
            [
                'name' => 'nativephp/mobile',
                'version' => '4.10.0',
                'type' => 'library',
                'dist' => ['reference' => 'deadbeef0001'],
            ],
            [
                'name' => 'acme/demo-plugin',
                'version' => '1.0.0',
                'type' => 'nativephp-plugin',
                'extra' => [
                    'laravel' => [
                        'providers' => ['Acme\\Demo\\DemoServiceProvider'],
                    ],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR));

    File::put($root.'/nativephp.lock', json_encode([
        'php' => [
            'version' => '8.6.1',
            'icu' => false,
        ],
    ], JSON_THROW_ON_ERROR));

    File::put($root.'/app/Home.php', "<?php\nreturn 'v1';\n");
    File::put($root.'/resources/views/home.blade.php', "<div>v1</div>\n");
    File::put($root.'/config/app.php', "<?php\nreturn ['name' => 'v1'];\n");

    return [
        'root' => $root,
        'pluginSource' => $pluginSource,
    ];
}

it('keeps the exact same 64-char SHA-256 fingerprint across pure-PHP, Blade, config, and PHP patch edits', function (): void {
    $fixture = createFingerprintFixture();

    try {
        $calculator = new ShellFingerprintCalculator($fixture['root']);
        $baseline = $calculator->calculate();

        expect($baseline)->toMatch('/^[a-f0-9]{64}$/');

        File::put($fixture['root'].'/app/Home.php', "<?php\nreturn 'v2';\n");
        File::put($fixture['root'].'/resources/views/home.blade.php', "<div>v2</div>\n");
        File::put($fixture['root'].'/config/app.php', "<?php\nreturn ['name' => 'v2'];\n");
        File::put($fixture['pluginSource'].'/src/DemoService.php', "<?php\nreturn 2;\n");

        expect($calculator->calculate())->toBe($baseline);

        File::put($fixture['root'].'/nativephp.lock', json_encode([
            'php' => [
                'version' => '8.6.9',
                'icu' => false,
            ],
        ], JSON_THROW_ON_ERROR));

        expect($calculator->calculate())->toBe($baseline);
    } finally {
        File::deleteDirectory($fixture['root']);
    }
});

it('changes the fingerprint when Swift, Kotlin, plugin manifest, or bundled PHP minor version changes', function (): void {
    $fixture = createFingerprintFixture();

    try {
        $calculator = new ShellFingerprintCalculator($fixture['root']);
        $baseline = $calculator->calculate();

        File::put($fixture['pluginSource'].'/resources/ios/DemoFunctions.swift', "import Foundation\nstruct Demo { let v = 2 }\n");
        $afterSwift = $calculator->calculate();
        expect($afterSwift)->not->toBe($baseline)->toMatch('/^[a-f0-9]{64}$/');

        File::put($fixture['pluginSource'].'/resources/android/DemoFunctions.kt', "package demo\nclass Demo { val v = 2 }\n");
        $afterKotlin = $calculator->calculate();
        expect($afterKotlin)->not->toBe($afterSwift)->toMatch('/^[a-f0-9]{64}$/');

        File::put($fixture['pluginSource'].'/nativephp.json', json_encode([
            'name' => 'acme/demo-plugin',
            'namespace' => 'DemoPluginV2',
        ], JSON_THROW_ON_ERROR));
        $afterManifest = $calculator->calculate();
        expect($afterManifest)->not->toBe($afterKotlin)->toMatch('/^[a-f0-9]{64}$/');

        File::put($fixture['root'].'/nativephp.lock', json_encode([
            'php' => [
                'version' => '8.5.0',
                'icu' => false,
            ],
        ], JSON_THROW_ON_ERROR));
        $afterPhpMinor = $calculator->calculate();
        expect($afterPhpMinor)->not->toBe($afterManifest)->toMatch('/^[a-f0-9]{64}$/');

        File::put($fixture['root'].'/nativephp.lock', json_encode([
            'php' => [
                'version' => '8.5.0',
                'icu' => true,
            ],
        ], JSON_THROW_ON_ERROR));
        $afterIcu = $calculator->calculate();
        expect($afterIcu)->not->toBe($afterPhpMinor)->toMatch('/^[a-f0-9]{64}$/');
    } finally {
        File::deleteDirectory($fixture['root']);
    }
});

it('changes the fingerprint when a plugin build hook changes, but not when app PHP changes', function (): void {
    $fixture = createFingerprintFixture();

    try {
        $calculator = new ShellFingerprintCalculator($fixture['root']);
        $hookPath = $fixture['pluginSource'].'/src/Commands/PostCompileCommand.php';

        File::ensureDirectoryExists(dirname($hookPath));
        File::put($hookPath, "<?php\nreturn 'hook v1';\n");
        $withoutHooks = $calculator->calculate();

        File::put($hookPath, "<?php\nreturn 'hook v2';\n");
        expect($calculator->calculate())->toBe($withoutHooks);

        File::put($fixture['pluginSource'].'/nativephp.json', json_encode([
            'name' => 'acme/demo-plugin',
            'namespace' => 'DemoPlugin',
            'hooks' => ['post_compile' => 'acme:demo:post-compile'],
        ], JSON_THROW_ON_ERROR));
        $baseline = $calculator->calculate();

        File::put($fixture['root'].'/app/Home.php', "<?php\nreturn 'v2';\n");
        File::put($fixture['pluginSource'].'/src/DemoService.php', "<?php\nreturn 2;\n");
        expect($calculator->calculate())->toBe($baseline);

        File::put($hookPath, "<?php\nreturn 'hook v3';\n");
        expect($calculator->calculate())->not->toBe($baseline);
    } finally {
        File::deleteDirectory($fixture['root']);
    }
});

it('changes the fingerprint for settings that the native build compiles in, but not for the app version', function (): void {
    $fixture = createFingerprintFixture();

    try {
        $calculator = new ShellFingerprintCalculator($fixture['root']);
        $fingerprintWith = function (array $overrides) use ($fixture, $calculator): string {
            $config = array_replace_recursive([
                'version' => '1.0.0',
                'version_code' => 1,
                'app_id' => 'moe.nanika.demo',
                'runtime' => ['mode' => 'persistent', 'reset_instances' => true],
                'android' => ['min_sdk' => 33],
            ], $overrides);
            File::put($fixture['root'].'/config/nativephp.php', '<?php return '.var_export($config, true).';');

            return $calculator->calculate();
        };

        $baseline = $fingerprintWith([]);

        expect($fingerprintWith(['version' => '1.0.1', 'version_code' => 2]))->toBe($baseline)
            ->and($fingerprintWith(['runtime' => ['reset_instances' => false]]))->toBe($baseline)
            ->and($fingerprintWith(['android' => ['min_sdk' => '33']]))->toBe($baseline)
            ->and($fingerprintWith(['app_id' => 'moe.nanika.other']))->not->toBe($baseline)
            ->and($fingerprintWith(['runtime' => ['mode' => 'classic']]))->not->toBe($baseline)
            ->and($fingerprintWith(['android' => ['min_sdk' => 34]]))->not->toBe($baseline);
    } finally {
        File::deleteDirectory($fixture['root']);
    }
});

it('reads the loaded config for the app itself', function (): void {
    $calculator = new ShellFingerprintCalculator;
    $baseline = $calculator->calculate();

    config(['nativephp.version' => '9.9.9', 'nativephp.version_code' => 999]);
    expect($calculator->calculate())->toBe($baseline);

    config(['nativephp.app_id' => 'moe.nanika.other']);
    expect($calculator->calculate())->not->toBe($baseline);
});

it('terminates cleanly when resources/ios contains a cyclic symlink', function (): void {
    $fixture = createFingerprintFixture();

    try {
        $iosDir = $fixture['pluginSource'].'/resources/ios';
        symlink($iosDir, $iosDir.'/loop');

        $calculator = new ShellFingerprintCalculator($fixture['root']);
        $described = $calculator->describe();

        expect($described['fingerprint'])->toMatch('/^[a-f0-9]{64}$/')
            ->and($described['plugins'])->toHaveCount(1)
            ->and($described['plugins'][0]['name'])->toBe('acme/demo-plugin')
            ->and($described['plugins'][0]['files'])->toBe(3);
    } finally {
        File::deleteDirectory($fixture['root']);
    }
});

it('throws when nativephp/mobile or a plugin nativephp.json manifest is missing', function (): void {
    $fixture = createFingerprintFixture();

    try {
        File::delete($fixture['pluginSource'].'/nativephp.json');
        expect(fn (): string => (new ShellFingerprintCalculator($fixture['root']))->calculate())
            ->toThrow(RuntimeException::class, 'nativephp.json');

        File::put($fixture['root'].'/vendor/composer/installed.json', json_encode([
            'packages' => [],
        ], JSON_THROW_ON_ERROR));
        expect(fn (): string => (new ShellFingerprintCalculator($fixture['root']))->calculate())
            ->toThrow(RuntimeException::class, 'nativephp/mobile');
    } finally {
        File::deleteDirectory($fixture['root']);
    }
});
