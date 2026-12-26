<?php

use App\Services\Ota\OtaCryptoSigner;
use App\Services\Ota\ShellFingerprintCalculator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Native\Mobile\Testing\Native;
use Nativephp\MobileOta\Commands\SyncKeysCommand;
use Nativephp\MobileOta\Facades\Ota;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

uses(TestCase::class);

it('parses flat JSON, wrapped JSON, list entries, and PEM keys into sorted Base64 SPKI DER', function (): void {
    $signer = new OtaCryptoSigner;
    $alpha = $signer->generateKeyPair();
    $zeta = $signer->generateKeyPair();

    $flat = SyncKeysCommand::parseKeysJson(json_encode([
        'zeta-key' => $zeta['public_key_pem'],
        'alpha-key' => $alpha['public_key_der_base64'],
    ], JSON_THROW_ON_ERROR));

    expect($flat)->toBe([
        'alpha-key' => $alpha['public_key_der_base64'],
        'zeta-key' => $zeta['public_key_der_base64'],
    ]);

    $wrapped = SyncKeysCommand::parseKeysJson(json_encode([
        'keys' => [
            'zeta-key' => ['pem' => $zeta['public_key_pem']],
            'alpha-key' => ['public_key_der_base64' => $alpha['public_key_der_base64']],
        ],
    ], JSON_THROW_ON_ERROR));

    expect($wrapped)->toBe($flat);

    $list = SyncKeysCommand::parseKeysJson(json_encode([
        ['key_id' => 'zeta-key', 'public_key' => $zeta['public_key_pem']],
        ['id' => 'alpha-key', 'der_base64' => $alpha['public_key_der_base64']],
    ], JSON_THROW_ON_ERROR));

    expect($list)->toBe($flat);
});

it('rejects malformed JSON, unsafe key IDs, and invalid Base64 DER values', function (string $json, string $expectedError): void {
    expect(fn (): array => SyncKeysCommand::parseKeysJson($json))
        ->toThrow(InvalidArgumentException::class, $expectedError);
})->with([
    'malformed json' => ['{not-json', 'JSON decoding failed'],
    'injection in key id' => ['{"key\";let x=1;\"":"AAAA"}', 'Invalid key_id'],
    'empty key value' => ['{"valid-key":"   "}', 'empty'],
    'invalid base64' => ['{"valid-key":"!!!not-base64!!!"}', 'not valid Base64 DER'],
]);

it('patches Swift and Kotlin marker blocks deterministically with indentation and literal escaping', function (): void {
    $swiftSource = <<<'SWIFT'
enum OtaKeys {
    // BEGIN_TRUSTED_OTA_KEYS
    static let trustedKeys: [String: String] = [
        "old-key": "AAAA",
    ]
    // END_TRUSTED_OTA_KEYS
    static let untouched = true
}
SWIFT;

    $kotlinSource = <<<'KOTLIN'
object OtaKeys {
    // BEGIN_TRUSTED_OTA_KEYS
    internal val TRUSTED_KEYS: Map<String, String> = mapOf(
        "old-key" to "AAAA",
    )
    // END_TRUSTED_OTA_KEYS
    val untouched = true
}
KOTLIN;

    $keys = [
        'z-key' => 'ZZZ',
        'a"key\\$1' => "VAL\nLINE\r",
    ];

    $patchedSwift = SyncKeysCommand::patchSwiftSource($swiftSource, $keys);
    $patchedKotlin = SyncKeysCommand::patchKotlinSource($kotlinSource, $keys);

    expect($patchedSwift)->toContain(implode("\n", [
        '    // BEGIN_TRUSTED_OTA_KEYS',
        '    static let trustedKeys: [String: String] = [',
        '        "a\\"key\\\\\\$1": "VAL\\nLINE\\r",',
        '        "z-key": "ZZZ",',
        '    ]',
        '    // END_TRUSTED_OTA_KEYS',
    ]))
        ->and($patchedSwift)->toContain('static let untouched = true')
        ->and($patchedSwift)->not->toContain('old-key');

    expect($patchedKotlin)->toContain(implode("\n", [
        '    // BEGIN_TRUSTED_OTA_KEYS',
        '    internal val TRUSTED_KEYS: Map<String, String> = mapOf(',
        '        "a\\"key\\\\\\$1" to "VAL\\nLINE\\r",',
        '        "z-key" to "ZZZ",',
        '    )',
        '    // END_TRUSTED_OTA_KEYS',
    ]))
        ->and($patchedKotlin)->toContain('val untouched = true')
        ->and($patchedKotlin)->not->toContain('old-key');

    expect(SyncKeysCommand::patchSwiftSource($swiftSource, []))->toContain('static let trustedKeys: [String: String] = [:]')
        ->and(SyncKeysCommand::patchKotlinSource($kotlinSource, []))->toContain('internal val TRUSTED_KEYS: Map<String, String> = emptyMap()');

    expect(fn (): string => SyncKeysCommand::patchSwiftSource('struct Empty {}', $keys))
        ->toThrow(InvalidArgumentException::class, 'was not found');
    expect(fn (): string => SyncKeysCommand::patchKotlinSource('class Empty', $keys))
        ->toThrow(InvalidArgumentException::class, 'was not found');
});

it('patches build-time compiled shell fingerprint and timestamp markers in Swift and Kotlin', function (): void {
    $swift = <<<'SWIFT'
enum OtaFunctions {
    // BEGIN_COMPILED_SHELL_IDENTITY
    private static let compiledShellFingerprint = ""
    private static let compiledShellBuiltAt = ""
    // END_COMPILED_SHELL_IDENTITY
}
SWIFT;

    $kotlin = <<<'KOTLIN'
object OtaFunctions {
    // BEGIN_COMPILED_SHELL_IDENTITY
    private const val COMPILED_SHELL_FINGERPRINT = ""
    private const val COMPILED_SHELL_BUILT_AT = ""
    // END_COMPILED_SHELL_IDENTITY
}
KOTLIN;

    $fp = str_repeat('e', 64);
    $builtAt = '2026-12-26T16:00:00Z';

    $patchedSwift = SyncKeysCommand::patchSwiftShellIdentity($swift, $fp, $builtAt);
    $patchedKotlin = SyncKeysCommand::patchKotlinShellIdentity($kotlin, $fp, $builtAt);

    expect($patchedSwift)->toContain('private static let compiledShellFingerprint = "'.$fp.'"')
        ->and($patchedSwift)->toContain('private static let compiledShellBuiltAt = "'.$builtAt.'"')
        ->and($patchedKotlin)->toContain('private const val COMPILED_SHELL_FINGERPRINT = "'.$fp.'"')
        ->and($patchedKotlin)->toContain('private const val COMPILED_SHELL_BUILT_AT = "'.$builtAt.'"');
});

it('wires FakeBridge OtaMacros with the Ota facade for check, download, apply, rollback, and status', function (): void {
    $bridge = Native::fakeBridge();
    $bridge->assertDidNotCheckForUpdate();

    $releaseUuid = '01950000-0000-7000-8000-000000000777';
    $fingerprint = str_repeat('f', 64);

    $bridge->fakeOtaUpdateAvailable([
        'release_uuid' => $releaseUuid,
        'release_version' => '2.0.0',
        'fingerprint' => $fingerprint,
    ])
        ->respondTo('Ota.Download', [
            'downloaded' => true,
            'verified' => true,
            'release_uuid' => $releaseUuid,
        ])
        ->respondTo('Ota.Apply', [
            'applied' => true,
            'requires_restart' => true,
        ])
        ->respondTo('Ota.Rollback', [
            'rolled_back' => true,
            'requires_restart' => true,
        ])
        ->fakeOtaStatus([
            'shell_version' => '1.9.0',
            'shell_fingerprint' => $fingerprint,
            'has_pending_update' => true,
            'pending_release_uuid' => $releaseUuid,
            'can_rollback' => true,
        ]);

    $check = Ota::check(['arc' => 'staging']);
    expect($check['available'])->toBeTrue()
        ->and($check['release_uuid'])->toBe($releaseUuid)
        ->and($check['release_version'])->toBe('2.0.0');

    $bridge->assertCheckedForUpdate(fn (array $params): bool => ($params['arc'] ?? null) === 'staging');

    $download = Ota::download([
        'url' => 'https://ota.example.test/releases/r.zip',
        'shell_fingerprint' => $fingerprint,
        'fingerprint_algorithm' => 1,
        'release' => [
            'uuid' => $releaseUuid,
            'version' => '2.0.0',
            'sha256' => str_repeat('a', 64),
            'size' => 2048,
        ],
    ]);
    expect($download['downloaded'])->toBeTrue();

    $bridge->assertDownloadedUpdate($releaseUuid);
    $bridge->assertCalled('Ota.Download', fn (array $params): bool => ($params['download_url'] ?? null) === 'https://ota.example.test/releases/r.zip'
        && ($params['fingerprint'] ?? null) === $fingerprint
        && ($params['algorithm'] ?? null) === '1'
        && ! array_key_exists('release', $params));

    expect(fn () => $bridge->assertDownloadedUpdate('00000000-0000-7000-8000-000000000000'))
        ->toThrow(AssertionFailedError::class);

    $apply = Ota::apply(['restart' => false]);
    expect($apply['applied'])->toBeTrue();
    $bridge->assertAppliedUpdate();

    $rollback = Ota::rollback(['restart' => true]);
    expect($rollback['rolled_back'])->toBeTrue();
    $bridge->assertRolledBackUpdate();

    $status = Ota::status();
    expect($status['shell_version'])->toBe('1.9.0')
        ->and($status['has_pending_update'])->toBeTrue()
        ->and($status['can_rollback'])->toBeTrue();
    $bridge->assertCheckedOtaStatus();

    $bridge->fakeOtaUpToDate();
    $upToDate = Ota::check();
    expect($upToDate['available'])->toBeFalse()
        ->and($upToDate['up_to_date'])->toBeTrue();
});

it('stamps compiledShellFingerprint in build copies even when keys-file points to a missing path', function (): void {
    $tempDir = sys_get_temp_dir().'/reelflux-sync-keys-missing-'.Str::random(12);
    $iosBuildPath = $tempDir.'/ios';
    $androidBuildPath = $tempDir.'/android';
    $iosTarget = $iosBuildPath.'/NativePHP/Bridge/Plugins/Ota/OtaFunctions.swift';
    $androidTarget = $androidBuildPath.'/app/src/nativephp/kotlin/com/nativephp/plugins/mobile_ota/OtaFunctions.kt';
    $missingKeysFile = $tempDir.'/does-not-exist/public-keys.json';

    File::ensureDirectoryExists(dirname($iosTarget));
    File::ensureDirectoryExists(dirname($androidTarget));

    File::put($iosTarget, <<<'SWIFT'
enum OtaFunctions {
    // BEGIN_TRUSTED_OTA_KEYS
    static let trustedKeys: [String: String] = [
        "existing-key": "AAAA",
    ]
    // END_TRUSTED_OTA_KEYS

    // BEGIN_COMPILED_SHELL_IDENTITY
    private static let compiledShellFingerprint = ""
    private static let compiledShellBuiltAt = ""
    // END_COMPILED_SHELL_IDENTITY
}
SWIFT);

    File::put($androidTarget, <<<'KOTLIN'
object OtaFunctions {
    // BEGIN_TRUSTED_OTA_KEYS
    internal val TRUSTED_KEYS: Map<String, String> = mapOf(
        "existing-key" to "AAAA",
    )
    // END_TRUSTED_OTA_KEYS

    // BEGIN_COMPILED_SHELL_IDENTITY
    private const val COMPILED_SHELL_FINGERPRINT = ""
    private const val COMPILED_SHELL_BUILT_AT = ""
    // END_COMPILED_SHELL_IDENTITY
}
KOTLIN);

    $expectedFingerprint = app(ShellFingerprintCalculator::class)->calculate();

    try {
        $this->artisan('nativephp:ota:sync-keys', [
            '--platform' => 'ios',
            '--build-path' => $iosBuildPath,
            '--keys-file' => $missingKeysFile,
        ])->assertSuccessful();

        $patchedSwift = File::get($iosTarget);
        expect($patchedSwift)->toContain('private static let compiledShellFingerprint = "'.$expectedFingerprint.'"')
            ->and($patchedSwift)->toMatch('/private static let compiledShellBuiltAt = "\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z"/')
            ->and($patchedSwift)->toContain('"existing-key": "AAAA"');

        $this->artisan('nativephp:ota:sync-keys', [
            '--platform' => 'android',
            '--build-path' => $androidBuildPath,
            '--keys-file' => $missingKeysFile,
        ])->assertSuccessful();

        $patchedKotlin = File::get($androidTarget);
        expect($patchedKotlin)->toContain('private const val COMPILED_SHELL_FINGERPRINT = "'.$expectedFingerprint.'"')
            ->and($patchedKotlin)->toMatch('/private const val COMPILED_SHELL_BUILT_AT = "\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z"/')
            ->and($patchedKotlin)->toContain('"existing-key" to "AAAA"');
    } finally {
        File::deleteDirectory($tempDir);
    }
});
