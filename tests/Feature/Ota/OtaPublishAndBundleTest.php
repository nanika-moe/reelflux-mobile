<?php

use App\Services\Ota\OtaBundleBuilder;
use App\Services\Ota\OtaCryptoSigner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Temporarily set environment variables for ota:publish and restore them afterwards.
 *
 * @param  array<string, string|null>  $overrides
 * @param  callable(): void  $callback
 */
function withOtaEnvironment(array $overrides, callable $callback): void
{
    $previous = [];

    foreach ($overrides as $key => $value) {
        $envValue = getenv($key);
        $previous[$key] = [
            'getenv' => $envValue === false ? null : $envValue,
            'has_env' => array_key_exists($key, $_ENV),
            'env' => $_ENV[$key] ?? null,
            'has_server' => array_key_exists($key, $_SERVER),
            'server' => $_SERVER[$key] ?? null,
        ];

        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    try {
        $callback();
    } finally {
        foreach ($previous as $key => $state) {
            if ($state['getenv'] === null) {
                putenv($key);
            } else {
                putenv("{$key}={$state['getenv']}");
            }

            if ($state['has_env']) {
                $_ENV[$key] = $state['env'];
            } else {
                unset($_ENV[$key]);
            }

            if ($state['has_server']) {
                $_SERVER[$key] = $state['server'];
            } else {
                unset($_SERVER[$key]);
            }
        }
    }
}

it('builds, verifies, signs, and uploads the bundle before the manifest without leaking secrets', function (): void {
    $tempDir = sys_get_temp_dir().'/reelflux-ota-publish-test-'.Str::random(12);
    $outputDir = $tempDir.'/out';
    $privateKeyPath = $tempDir.'/test-signer.pem';
    $s3SecretValue = 'test-ota-s3-secret-value-must-never-leak-123456';
    $appKeyValue = 'base64:dGVzdC1hcHAta2V5LXZhbHVlLW11c3QtbmV2ZXItbGVhaw==';
    $fingerprint = str_repeat('a', 64);
    $releaseUuid = '01950000-0000-7000-8000-000000000099';

    File::ensureDirectoryExists($outputDir);

    $signer = new OtaCryptoSigner;
    $keyPair = $signer->generateKeyPair();
    File::put($privateKeyPath, $keyPair['private_key_pem']);

    Http::fake([
        'https://acct.r2.cloudflarestorage.com/*' => fn (Request $request) => Http::response('', $request->method() === 'HEAD' ? 404 : 200),
    ]);

    try {
        withOtaEnvironment([
            'APP_KEY' => $appKeyValue,
            'OTA_S3_ENDPOINT' => 'https://acct.r2.cloudflarestorage.com/reelflux-ota',
            'OTA_S3_BUCKET' => 'reelflux-ota',
            'OTA_S3_ACCESS_KEY_ID' => 'test-access-key-id',
            'OTA_S3_SECRET_ACCESS_KEY' => $s3SecretValue,
            'OTA_S3_REGION' => 'auto',
            'OTA_S3_PREFIX' => 'ota',
            'OTA_PUBLIC_URL' => 'https://ota.reelflux.test',
        ], function () use ($privateKeyPath, $outputDir, $fingerprint, $releaseUuid, $signer, $keyPair, $s3SecretValue, $appKeyValue): void {
            $this->artisan('ota:publish', [
                '--release-version' => '1.2.3',
                '--release-uuid' => $releaseUuid,
                '--arc' => 'production',
                '--project' => 'reelflux-mobile',
                '--fingerprint' => $fingerprint,
                '--key-id' => 'test-key-1',
                '--private-key' => $privateKeyPath,
                '--output-dir' => $outputDir,
            ])->assertSuccessful();

            $bundlePath = "{$outputDir}/releases/{$releaseUuid}.zip";
            $manifestPath = "{$outputDir}/reelflux-mobile/production/{$fingerprint}/manifest.json";

            expect(is_file($bundlePath))->toBeTrue()
                ->and(is_file($manifestPath))->toBeTrue();

            $manifest = json_decode(File::get($manifestPath), true, 512, JSON_THROW_ON_ERROR);
            $actualSha256 = (string) hash_file('sha256', $bundlePath);
            $actualSize = (int) filesize($bundlePath);

            expect($manifest['schema'])->toBe('nativephp-s3-ota-v1')
                ->and($manifest['project'])->toBe('reelflux-mobile')
                ->and($manifest['arc'])->toBe('production')
                ->and($manifest['shell_fingerprint'])->toBe($fingerprint)
                ->and($manifest['fingerprint_algorithm'])->toBe('1')
                ->and($manifest['download_url'])->toBe("https://ota.reelflux.test/ota/releases/{$releaseUuid}.zip")
                ->and($manifest['release']['uuid'])->toBe($releaseUuid)
                ->and($manifest['release']['version'])->toBe('1.2.3')
                ->and($manifest['release']['sha256'])->toBe($actualSha256)
                ->and($manifest['release']['size'])->toBe($actualSize)
                ->and($manifest['release']['key_id'])->toBe('test-key-1');

            $canonicalMessage = $signer->canonicalMessage(
                project: $manifest['project'],
                arc: $manifest['arc'],
                fingerprint: $manifest['shell_fingerprint'],
                algorithm: $manifest['fingerprint_algorithm'],
                release: $manifest['release']['uuid'],
                sha256: $manifest['release']['sha256'],
                size: $manifest['release']['size'],
                publishedAt: $manifest['release']['published_at'],
            );

            expect($signer->verify($manifest['release']['signature'], $keyPair['public_key_der_base64'], $canonicalMessage))
                ->toBeTrue();

            $zip = new ZipArchive;
            expect($zip->open($bundlePath, ZipArchive::RDONLY))->toBeTrue();

            try {
                foreach ([
                    '.env',
                    'artisan.php',
                    'ota.json',
                    'vendor/autoload.php',
                    'vendor/nativephp/mobile/bootstrap/ios/native.php',
                    'vendor/nativephp/mobile/bootstrap/android/native.php',
                ] as $requiredEntry) {
                    expect($zip->locateName($requiredEntry))->not->toBeFalse("Missing {$requiredEntry} in OTA zip.");
                }

                $hasMobileOta = false;
                $hasStreamServer = false;

                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $name = (string) $zip->getNameIndex($index);

                    expect($name)->not->toEndWith('.pem')
                        ->and($name)->not->toStartWith('.ota/')
                        ->and($name)->not->toContain('/.ota/');

                    if (str_starts_with($name, 'vendor/nativephp/mobile-ota/') && ! str_ends_with($name, '/')) {
                        $hasMobileOta = true;
                        $opsys = 0;
                        $attr = 0;
                        expect($zip->getExternalAttributesIndex($index, $opsys, $attr))->toBeTrue()
                            ->and(($attr >> 16) & 0170000)->toBe(0100000);
                    }

                    if (str_starts_with($name, 'vendor/reelflux/stream-server/') && ! str_ends_with($name, '/')) {
                        $hasStreamServer = true;
                        $opsys = 0;
                        $attr = 0;
                        expect($zip->getExternalAttributesIndex($index, $opsys, $attr))->toBeTrue()
                            ->and(($attr >> 16) & 0170000)->toBe(0100000);
                    }

                    if (! str_ends_with($name, '/')) {
                        $contents = (string) $zip->getFromIndex($index);
                        expect($contents)->not->toContain($s3SecretValue)
                            ->and($contents)->not->toContain($appKeyValue);
                    }
                }

                expect($hasMobileOta)->toBeTrue()
                    ->and($hasStreamServer)->toBeTrue();

                $bundledEnv = (string) $zip->getFromName('.env');
                expect($bundledEnv)->not->toMatch('/^APP_KEY=/m')
                    ->and($bundledEnv)->not->toMatch('/^OTA_S3_SECRET_ACCESS_KEY=/m');
            } finally {
                $zip->close();
            }

            $recorded = Http::recorded();
            expect($recorded)->toHaveCount(3);

            /** @var Request $existenceCheck */
            $existenceCheck = $recorded[0][0];
            /** @var Request $firstRequest */
            $firstRequest = $recorded[1][0];
            /** @var Request $secondRequest */
            $secondRequest = $recorded[2][0];

            expect($existenceCheck->method())->toBe('HEAD')
                ->and($existenceCheck->url())->toBe($firstRequest->url())
                ->and($firstRequest->method())->toBe('PUT')
                ->and($firstRequest->url())->toBe("https://acct.r2.cloudflarestorage.com/reelflux-ota/ota/releases/{$releaseUuid}.zip")
                ->and($firstRequest->hasHeader('Cache-Control', 'public, max-age=31536000, immutable'))->toBeTrue()
                ->and($secondRequest->method())->toBe('PUT')
                ->and($secondRequest->url())->toBe("https://acct.r2.cloudflarestorage.com/reelflux-ota/ota/reelflux-mobile/production/{$fingerprint}/manifest.json")
                ->and($secondRequest->hasHeader('Cache-Control', 'no-cache, max-age=60'))->toBeTrue();
        });
    } finally {
        File::deleteDirectory($tempDir);
    }
});

it('never uploads manifest.json when uploading the zip archive fails', function (int $statusCode): void {
    Sleep::fake();

    $tempDir = sys_get_temp_dir().'/reelflux-ota-fail-test-'.Str::random(12);
    $privateKeyPath = $tempDir.'/test-signer.pem';
    $fingerprint = str_repeat('b', 64);
    $releaseUuid = '01950000-0000-7000-8000-000000000100';

    File::ensureDirectoryExists($tempDir);
    $signer = new OtaCryptoSigner;
    $keyPair = $signer->generateKeyPair();
    File::put($privateKeyPath, $keyPair['private_key_pem']);

    $builder = Mockery::mock(OtaBundleBuilder::class);
    $builder->shouldReceive('build')
        ->once()
        ->andReturnUsing(function (string $destination): array {
            File::ensureDirectoryExists(dirname($destination));
            File::put($destination, 'fake-zip-contents');

            return [
                'path' => $destination,
                'sha256' => (string) hash_file('sha256', $destination),
                'size' => (int) filesize($destination),
                'files' => 1,
            ];
        });
    $this->app->instance(OtaBundleBuilder::class, $builder);

    Http::fake([
        'https://acct.r2.cloudflarestorage.com/*' => fn (Request $request) => $request->method() === 'HEAD'
            ? Http::response('', 404)
            : Http::response(
                '<Error><Code>UploadFailed</Code><Message>Storage rejected bundle</Message></Error>',
                $statusCode,
            ),
    ]);

    try {
        withOtaEnvironment([
            'OTA_S3_ENDPOINT' => 'https://acct.r2.cloudflarestorage.com/reelflux-ota',
            'OTA_S3_BUCKET' => 'reelflux-ota',
            'OTA_S3_ACCESS_KEY_ID' => 'test-access-key-id',
            'OTA_S3_SECRET_ACCESS_KEY' => 'test-secret-access-key-123456',
            'OTA_S3_PREFIX' => null,
            'OTA_PUBLIC_URL' => 'https://ota.reelflux.test',
        ], function () use ($privateKeyPath, $fingerprint, $releaseUuid, $statusCode): void {
            $this->artisan('ota:publish', [
                '--release-version' => '1.2.4',
                '--release-uuid' => $releaseUuid,
                '--arc' => 'production',
                '--project' => 'reelflux-mobile',
                '--fingerprint' => $fingerprint,
                '--key-id' => 'test-key-1',
                '--private-key' => $privateKeyPath,
            ])->assertFailed();

            foreach (Http::recorded() as [$request]) {
                expect($request->url())->not->toContain('manifest.json')
                    ->and($request->url())->toContain("releases/{$releaseUuid}.zip");
            }

            $expectedUploads = $statusCode >= 500 ? 3 : 1;
            Http::assertSentCount(1 + $expectedUploads);
        });
    } finally {
        File::deleteDirectory($tempDir);
    }
})->with([
    'HTTP 403 Forbidden' => [403],
    'HTTP 500 Server Error' => [500],
]);

/**
 * Run ota:publish with a builder that must not run, and return the console output.
 *
 * @param  array<string, string|bool>  $options
 */
function publishRefusedRelease(string $directory, string $publicUrl, array $options = []): string
{
    $privateKeyPath = $directory.'/test-signer.pem';
    File::ensureDirectoryExists($directory);
    File::put($privateKeyPath, (new OtaCryptoSigner)->generateKeyPair()['private_key_pem']);

    $builder = Mockery::mock(OtaBundleBuilder::class);
    $builder->shouldNotReceive('build');
    app()->instance(OtaBundleBuilder::class, $builder);

    $output = '';

    withOtaEnvironment([
        'OTA_S3_ENDPOINT' => 'https://acct.r2.cloudflarestorage.com/reelflux-ota',
        'OTA_S3_BUCKET' => 'reelflux-ota',
        'OTA_S3_ACCESS_KEY_ID' => 'test-access-key-id',
        'OTA_S3_SECRET_ACCESS_KEY' => 'test-secret-access-key-123456',
        'OTA_S3_PREFIX' => null,
        'OTA_PUBLIC_URL' => $publicUrl,
    ], function () use ($privateKeyPath, $options, &$output): void {
        $exitCode = Artisan::call('ota:publish', [
            '--release-version' => '1.2.5',
            '--fingerprint' => str_repeat('c', 64),
            '--key-id' => 'test-key-1',
            '--private-key' => $privateKeyPath,
            ...$options,
        ]);
        $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

        expect($exitCode)->toBe(1);
    });

    return $output;
}

it('refuses a release UUID that is already in the bucket and uploads nothing', function (): void {
    $tempDir = sys_get_temp_dir().'/reelflux-ota-exists-test-'.Str::random(12);
    $releaseUuid = '01950000-0000-7000-8000-000000000101';
    Http::fake(['https://acct.r2.cloudflarestorage.com/*' => Http::response('', 200)]);

    try {
        $output = publishRefusedRelease($tempDir, 'https://ota.reelflux.test', [
            '--release-uuid' => $releaseUuid,
            '--output-dir' => $tempDir.'/out',
        ]);

        expect($output)->toContain("Release {$releaseUuid} already exists in the bucket")
            ->and(is_dir($tempDir.'/out'))->toBeFalse();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'HEAD'
            && str_ends_with($request->url(), "/releases/{$releaseUuid}.zip"));
    } finally {
        File::deleteDirectory($tempDir);
    }
});

it('refuses to overwrite a release archive in the output directory', function (): void {
    $tempDir = sys_get_temp_dir().'/reelflux-ota-local-exists-test-'.Str::random(12);
    $releaseUuid = '01950000-0000-7000-8000-000000000102';
    $archivePath = "{$tempDir}/out/releases/{$releaseUuid}.zip";
    File::ensureDirectoryExists(dirname($archivePath));
    File::put($archivePath, 'first release');
    Http::fake();

    try {
        $output = publishRefusedRelease($tempDir, 'https://ota.reelflux.test', [
            '--release-uuid' => $releaseUuid,
            '--output-dir' => $tempDir.'/out',
            '--dry-run' => true,
        ]);

        expect($output)->toContain("Release {$releaseUuid} already exists")
            ->and(File::get($archivePath))->toBe('first release');
        Http::assertNothingSent();
    } finally {
        File::deleteDirectory($tempDir);
    }
});

it('refuses a public URL that is not https and not loopback', function (string $publicUrl): void {
    $tempDir = sys_get_temp_dir().'/reelflux-ota-url-test-'.Str::random(12);
    Http::fake();

    try {
        expect(publishRefusedRelease($tempDir, $publicUrl))->toContain('OTA_PUBLIC_URL must be');
        Http::assertNothingSent();
    } finally {
        File::deleteDirectory($tempDir);
    }
})->with([
    'public host' => ['http://ota.reelflux.test'],
    'LAN address' => ['http://192.168.1.10:9000'],
    'loopback prefix' => ['http://localhost.evil.test'],
    'loopback as user name' => ['http://localhost@evil.test'],
    'loopback as user name and password' => ['http://127.0.0.1:80@evil.test'],
    'other scheme' => ['ftp://localhost/ota'],
    'no host' => ['https:///ota'],
]);

it('accepts http for loopback hosts', function (string $publicUrl): void {
    $tempDir = sys_get_temp_dir().'/reelflux-ota-loopback-test-'.Str::random(12);
    $archivePath = $tempDir.'/out/releases/loopback.zip';
    File::ensureDirectoryExists(dirname($archivePath));
    File::put($archivePath, 'first release');

    try {
        // The next check refuses the release, so the URL check passed.
        expect(publishRefusedRelease($tempDir, $publicUrl, [
            '--release-uuid' => 'loopback',
            '--output-dir' => $tempDir.'/out',
        ]))->toContain('Release loopback already exists');
    } finally {
        File::deleteDirectory($tempDir);
    }
})->with([
    'localhost' => ['http://localhost'],
    'IPv4 with a port and path' => ['http://127.0.0.1:9000/reelflux-ota'],
    'IPv6 with a port' => ['http://[::1]:9000'],
]);
