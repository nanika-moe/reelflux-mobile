<?php

use App\Services\Ota\CfCliR2Uploader;
use App\Services\Ota\OtaBundleBuilder;
use App\Services\Ota\OtaCryptoSigner;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

const CF_ACCOUNT_ID = '0123456789abcdef0123456789abcdef';

beforeEach(function (): void {
    $this->originalServer = $_SERVER;
    $this->directory = sys_get_temp_dir().'/cf-uploader-test-'.Str::random(12);
    File::ensureDirectoryExists($this->directory);
});

afterEach(function (): void {
    $_SERVER = $this->originalServer;
    File::deleteDirectory($this->directory);
});

function cfUploader(): CfCliR2Uploader
{
    return new CfCliR2Uploader('media', CF_ACCOUNT_ID);
}

/**
 * Fake `cf r2 objects` and `git`, and record each cf call. A put call also
 * records the uploaded file, because the file is gone after the upload.
 *
 * @param  callable(string $verb, string $key): ProcessResult  $respond
 * @return ArrayObject<int, array{command: list<string>, environment: array<string, string>, timeout: int, contents: ?string, mode: ?int}>
 */
function fakeCf(callable $respond): ArrayObject
{
    $calls = new ArrayObject;

    Process::fake(function (PendingProcess $process) use ($calls, $respond): ProcessResult {
        $command = $process->command;

        if ($command[0] === 'git') {
            return Process::result('0123456789012345678901234567890123456789');
        }

        $path = cfOption($command, '--file');
        $calls->append([
            'command' => $command,
            'environment' => $process->environment,
            'timeout' => $process->timeout,
            'contents' => $path === null ? null : File::get($path),
            'mode' => $path === null ? null : fileperms($path) & 0777,
        ]);

        return $respond($command[3], $command[3] === 'put' ? $command[4] : cfOption($command, '--prefix'));
    });

    return $calls;
}

/**
 * @param  list<string>  $command
 */
function cfOption(array $command, string $name): ?string
{
    $index = array_search($name, $command, true);

    return $index === false ? null : $command[$index + 1];
}

function cfError(string $kind, string $message, ?int $status = null): ProcessResult
{
    $error = array_filter(['kind' => $kind, 'message' => $message, 'status' => $status]);

    return Process::result(errorOutput: "\n".json_encode(['error' => $error])."\n", exitCode: 1);
}

/**
 * Run ota:publish with a small fake bundle.
 *
 * @param  array<string, string>  $settings
 * @param  array<string, string>  $options
 * @return array{int, string} The exit code and the console output.
 */
function publishWithCf(string $directory, array $settings = [], array $options = ['--driver' => 'cf']): array
{
    $settings = [
        'OTA_S3_ENDPOINT' => '',
        'OTA_S3_ACCESS_KEY_ID' => '',
        'OTA_S3_SECRET_ACCESS_KEY' => '',
        'OTA_S3_BUCKET' => 'media',
        'OTA_R2_BUCKET' => '',
        'OTA_S3_PREFIX' => 'reelflux-ota',
        'OTA_PUBLIC_URL' => 'https://pub-test.r2.dev',
        'OTA_CF_ACCOUNT_ID' => CF_ACCOUNT_ID,
        'CLOUDFLARE_ACCOUNT_ID' => '',
        'OTA_CF_BINARY' => '',
        ...$settings,
    ];

    // env() reads $_SERVER first, and afterEach() restores it.
    foreach ($settings as $name => $value) {
        $_SERVER[$name] = $value;
    }

    File::put($directory.'/signer.pem', (new OtaCryptoSigner)->generateKeyPair()['private_key_pem']);

    $builder = Mockery::mock(OtaBundleBuilder::class);
    $builder->shouldReceive('build')->andReturnUsing(function (string $destination): array {
        File::ensureDirectoryExists(dirname($destination));
        File::put($destination, 'zip-bytes');

        return ['path' => $destination, 'sha256' => hash('sha256', 'zip-bytes'), 'size' => 9, 'files' => 1];
    });
    app()->instance(OtaBundleBuilder::class, $builder);

    $exitCode = Artisan::call('ota:publish', [
        '--release-version' => '1.0.1',
        '--release-uuid' => 'release-1',
        '--fingerprint' => str_repeat('a', 64),
        '--key-id' => 'test-key-1',
        '--private-key' => $directory.'/signer.pem',
        ...$options,
    ]);

    return [$exitCode, (string) preg_replace('/\s+/', ' ', Artisan::output())];
}

it('finds only an exact key in the object list', function (string $output, bool $exists): void {
    $calls = fakeCf(fn (): ProcessResult => Process::result($output));

    expect(cfUploader()->exists('reelflux-ota/releases/abc.zip'))->toBe($exists)
        ->and($calls)->toHaveCount(1)
        ->and($calls[0]['command'])->toBe([
            'cf', 'r2', 'objects', 'list',
            '--bucket-name', 'media',
            '--prefix', 'reelflux-ota/releases/abc.zip',
            '--per-page', '20',
        ])
        ->and($calls[0]['environment'])->toBe(['CLOUDFLARE_ACCOUNT_ID' => CF_ACCOUNT_ID])
        ->and($calls[0]['timeout'])->toBe(30);
})->with([
    'empty list' => ["[]\n", false],
    'exact key' => ['[{"key":"reelflux-ota/releases/abc.zip"}]', true],
    'exact key after result_info' => ['result_info: {"cursor":"x","is_truncated":true}'."\n".'[{"key":"reelflux-ota/releases/abc.zip"}]', true],
    'only a longer key' => ['result_info: {"per_page":20}'."\n".'[{"key":"reelflux-ota/releases/abc.zip.bak"}]', false],
    'exact key and a longer key' => ['[{"key":"reelflux-ota/releases/abc.zip"},{"key":"reelflux-ota/releases/abc.zip.bak"}]', true],
]);

it('throws when the object list is not readable, and never reports a free key', function (string $output): void {
    fakeCf(fn (): ProcessResult => Process::result($output));

    expect(fn (): bool => cfUploader()->exists('releases/abc.zip'))
        ->toThrow(RuntimeException::class, 'Existence check of releases/abc.zip failed');
})->with([
    'no output' => [''],
    'plain text' => ['Update available'],
    'object instead of a list' => ['{"key":"releases/abc.zip"}'],
]);

it('uploads a file with a literal key and the account ID', function (): void {
    $calls = fakeCf(fn (): ProcessResult => Process::result('{}'));
    $path = $this->directory.'/release.zip';
    File::put($path, 'zip-bytes');

    cfUploader()->putFile('reelflux-ota/releases/abc.zip', $path, 'application/zip', 'public');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['command'])->toBe([
            'cf', 'r2', 'objects', 'put', 'reelflux-ota/releases/abc.zip',
            '--bucket-name', 'media',
            '--file', $path,
            '--content-type', 'application/zip',
        ])
        ->and($calls[0]['environment'])->toBe(['CLOUDFLARE_ACCOUNT_ID' => CF_ACCOUNT_ID])
        ->and($calls[0]['timeout'])->toBe(900)
        ->and(is_file($path))->toBeTrue();
});

it('does not start cf for a file that does not exist', function (): void {
    $calls = fakeCf(fn (): ProcessResult => Process::result('{}'));

    expect(fn () => cfUploader()->putFile('releases/abc.zip', $this->directory.'/missing.zip', 'application/zip', 'public'))
        ->toThrow(RuntimeException::class, 'Cannot read the upload file')
        ->and($calls)->toHaveCount(0);
});

it('uploads a string from a private temporary file and deletes the file', function (bool $succeeds): void {
    $calls = fakeCf(fn (): ProcessResult => $succeeds ? Process::result('{}') : cfError('api', 'Access denied', 403));
    $upload = fn () => cfUploader()->putString('reelflux-ota/manifest.json', '{"ok":true}', 'application/json', 'no-cache');

    if ($succeeds) {
        $upload();
    } else {
        expect($upload)->toThrow(RuntimeException::class, 'Upload of reelflux-ota/manifest.json failed: HTTP 403 Access denied');
    }

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['command'][4])->toBe('reelflux-ota/manifest.json')
        ->and(cfOption($calls[0]['command'], '--content-type'))->toBe('application/json')
        ->and($calls[0]['environment'])->toBe(['CLOUDFLARE_ACCOUNT_ID' => CF_ACCOUNT_ID])
        ->and($calls[0]['contents'])->toBe('{"ok":true}')
        ->and($calls[0]['mode'])->toBe(0600)
        ->and(file_exists(cfOption($calls[0]['command'], '--file')))->toBeFalse();
})->with(['success' => [true], 'failure' => [false]]);

it('repeats a command after a temporary failure', function (string $kind, string $message, ?int $status): void {
    Sleep::fake();
    $attempts = 0;
    $calls = fakeCf(function () use (&$attempts, $kind, $message, $status): ProcessResult {
        return ++$attempts < 3 ? cfError($kind, $message, $status) : Process::result('[]');
    });

    expect(cfUploader()->exists('releases/abc.zip'))->toBeFalse()
        ->and($calls)->toHaveCount(3);
    Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds()]);
})->with([
    'server error' => ['api', 'Internal error', 503],
    'rate limit' => ['api', 'Slow down', 429],
    'network failure' => ['command', 'Request failed: fetch failed', null],
]);

it('stops after three temporary failures', function (): void {
    Sleep::fake();
    $calls = fakeCf(fn (): ProcessResult => cfError('api', 'Internal error', 500));

    expect(fn (): bool => cfUploader()->exists('releases/abc.zip'))
        ->toThrow(RuntimeException::class, 'HTTP 500 Internal error')
        ->and($calls)->toHaveCount(3);
});

it('does not repeat a permanent failure', function (Closure $result, string $message): void {
    Sleep::fake();
    $calls = fakeCf($result);

    expect(fn (): bool => cfUploader()->exists('releases/abc.zip'))
        ->toThrow(RuntimeException::class, $message)
        ->and($calls)->toHaveCount(1);
    Sleep::assertNeverSlept();
})->with([
    'authentication' => [fn (): ProcessResult => cfError('api', 'Authentication failed (status: 400)', 400), 'Authentication failed'],
    'missing bucket' => [fn (): ProcessResult => cfError('api', 'The specified bucket does not exist.', 404), 'The specified bucket does not exist.'],
    'usage' => [fn (): ProcessResult => cfError('usage', 'Unknown argument: timeout'), 'Unknown argument: timeout'],
    'plain text error' => [fn (): ProcessResult => Process::result(errorOutput: 'Not logged in.', exitCode: 1), 'Not logged in.'],
    'cf not installed' => [fn (): ProcessResult => Process::result(errorOutput: 'sh: cf: not found', exitCode: 127), 'OTA_CF_BINARY'],
    'wrong path of cf' => [fn (): ProcessResult => Process::result(errorOutput: 'sh: /opt/cf: cannot execute', exitCode: 126), 'OTA_CF_BINARY'],
]);

it('refuses invalid constructor values', function (string $bucket, ?string $accountId): void {
    expect(fn () => new CfCliR2Uploader($bucket, $accountId))->toThrow(InvalidArgumentException::class);
})->with([
    'empty bucket' => ['', null],
    'short account ID' => ['media', 'abc123'],
    'account ID that is not hex' => ['media', str_repeat('g', 32)],
    'account ID with a line break' => ['media', CF_ACCOUNT_ID."\n"],
]);

it('publishes with cf: existence check, then archive, then manifest', function (): void {
    Http::preventStrayRequests();
    $calls = fakeCf(fn (string $verb): ProcessResult => Process::result($verb === 'list' ? '[]' : '{}'));
    $manifestKey = 'reelflux-ota/reelflux-mobile/production/'.str_repeat('a', 64).'/manifest.json';

    [$exitCode] = publishWithCf($this->directory);

    expect($exitCode)->toBe(0)
        ->and($calls)->toHaveCount(3)
        ->and($calls[0]['command'][3])->toBe('list')
        ->and(cfOption($calls[0]['command'], '--prefix'))->toBe('reelflux-ota/releases/release-1.zip')
        ->and(array_slice($calls[1]['command'], 3, 2))->toBe(['put', 'reelflux-ota/releases/release-1.zip'])
        ->and($calls[1]['contents'])->toBe('zip-bytes')
        ->and(array_slice($calls[2]['command'], 3, 2))->toBe(['put', $manifestKey])
        ->and(json_decode($calls[2]['contents'], true)['download_url'])
        ->toBe('https://pub-test.r2.dev/reelflux-ota/releases/release-1.zip');
});

it('does not upload the manifest when the cf upload of the archive fails', function (): void {
    $calls = fakeCf(fn (string $verb): ProcessResult => $verb === 'list' ? Process::result('[]') : cfError('api', 'Access denied', 403));

    [$exitCode, $output] = publishWithCf($this->directory);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('HTTP 403 Access denied')
        ->and($calls)->toHaveCount(2)
        ->and($calls[1]['command'][4])->toBe('reelflux-ota/releases/release-1.zip');
});

it('uploads nothing when cf finds the release in the bucket', function (): void {
    $calls = fakeCf(fn (string $verb, string $key): ProcessResult => Process::result(json_encode([['key' => $key]])));

    [$exitCode, $output] = publishWithCf($this->directory);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Release release-1 already exists in the bucket')
        ->and($calls)->toHaveCount(1);
});

it('selects cf automatically without a full set of S3 credentials', function (): void {
    $calls = fakeCf(fn (string $verb): ProcessResult => Process::result($verb === 'list' ? '[]' : '{}'));

    [$exitCode] = publishWithCf($this->directory, [
        'OTA_S3_ENDPOINT' => 'https://acct.r2.cloudflarestorage.com',
        'OTA_S3_BUCKET' => '',
        'OTA_R2_BUCKET' => 'fallback-bucket',
        'OTA_CF_ACCOUNT_ID' => '',
        'CLOUDFLARE_ACCOUNT_ID' => str_repeat('b', 32),
        'OTA_CF_BINARY' => '/opt/cf',
    ], []);

    expect($exitCode)->toBe(0)
        ->and($calls)->toHaveCount(3)
        ->and($calls[0]['command'][0])->toBe('/opt/cf')
        ->and(cfOption($calls[0]['command'], '--bucket-name'))->toBe('fallback-bucket')
        ->and($calls[0]['environment'])->toBe(['CLOUDFLARE_ACCOUNT_ID' => str_repeat('b', 32)]);
});

it('uses the requested driver even when the other one is configured', function (string $driver, int $cfCalls, int $httpCalls): void {
    $calls = fakeCf(fn (string $verb): ProcessResult => Process::result($verb === 'list' ? '[]' : '{}'));
    Http::fake(['https://acct.r2.cloudflarestorage.com/*' => Http::sequence()->push('', 404)->push()->push()]);

    [$exitCode] = publishWithCf($this->directory, [
        'OTA_S3_ENDPOINT' => 'https://acct.r2.cloudflarestorage.com',
        'OTA_S3_ACCESS_KEY_ID' => 'access-key',
        'OTA_S3_SECRET_ACCESS_KEY' => 'secret-key',
    ], ['--driver' => $driver]);

    expect($exitCode)->toBe(0)->and($calls)->toHaveCount($cfCalls);
    Http::assertSentCount($httpCalls);
})->with([
    'cf' => ['cf', 3, 0],
    's3' => ['s3', 0, 3],
    'auto with S3 credentials' => ['auto', 0, 3],
]);

it('stops before the build when the driver or its settings are not valid', function (array $settings, string $driver, string $message): void {
    $calls = fakeCf(fn (): ProcessResult => Process::result('[]'));

    [$exitCode, $output] = publishWithCf($this->directory, $settings, ['--driver' => $driver]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain($message)
        ->and($calls)->toHaveCount(0);
})->with([
    'unknown driver' => [[], 'ftp', '--driver must be auto, cf or s3.'],
    'cf without a bucket and public URL' => [['OTA_S3_BUCKET' => '', 'OTA_PUBLIC_URL' => ''], 'cf', 'Set OTA_S3_BUCKET (or OTA_R2_BUCKET), OTA_PUBLIC_URL in .env'],
    's3 without credentials' => [[], 's3', 'Set OTA_S3_ENDPOINT, OTA_S3_ACCESS_KEY_ID, OTA_S3_SECRET_ACCESS_KEY in .env'],
]);

it('keeps the Cloudflare settings of the publisher out of app bundles', function (): void {
    $environment = implode("\n", [
        'NATIVEPHP_OTA_ENDPOINT=https://pub-test.r2.dev/reelflux-ota',
        'OTA_CF_ACCOUNT_ID='.CF_ACCOUNT_ID,
        'OTA_R2_BUCKET=media',
        'CLOUDFLARE_API_TOKEN=token',
    ]);

    expect(Str::is(config('nativephp.cleanup_env_keys'), 'OTA_CF_ACCOUNT_ID'))->toBeTrue()
        ->and(Str::is(config('nativephp.cleanup_env_keys'), 'OTA_R2_BUCKET'))->toBeTrue()
        ->and(Str::is(config('nativephp.cleanup_env_keys'), 'CLOUDFLARE_API_TOKEN'))->toBeTrue();

    config(['nativephp.cleanup_env_keys' => []]);

    expect((new OtaBundleBuilder)->cleanEnvironment($environment))
        ->toBe("NATIVEPHP_OTA_ENDPOINT=https://pub-test.r2.dev/reelflux-ota\n");
});
