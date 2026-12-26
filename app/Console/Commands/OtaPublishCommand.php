<?php

namespace App\Console\Commands;

use App\Services\Ota\CfCliR2Uploader;
use App\Services\Ota\Contracts\OtaStorageUploader;
use App\Services\Ota\OtaBundleBuilder;
use App\Services\Ota\OtaCryptoSigner;
use App\Services\Ota\S3SigV4Uploader;
use App\Services\Ota\ShellFingerprintCalculator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class OtaPublishCommand extends Command
{
    private const string MANIFEST_SCHEMA = 'nativephp-s3-ota-v1';

    private const string BUNDLE_CACHE_CONTROL = 'public, max-age=31536000, immutable';

    private const string MANIFEST_CACHE_CONTROL = 'no-cache, max-age=60';

    /**
     * Reserved domain (RFC 2606), so a test manifest can never reach a real host.
     */
    private const string PLACEHOLDER_PUBLIC_URL = 'https://ota.invalid';

    protected $signature = 'ota:publish
                            {--release-version= : Version shown to users, such as 1.0.1}
                            {--release-uuid= : Unique release ID (default: a new UUIDv7)}
                            {--arc=production : Release channel}
                            {--project=reelflux-mobile : Project name}
                            {--fingerprint= : Shell fingerprint (default: the current one)}
                            {--key-id=reelflux-1 : Name of the signing key}
                            {--private-key= : Path of the private key (default: OTA_SIGNING_PRIVATE_KEY, then .ota/{key-id}.pem)}
                            {--driver=auto : Upload transport: auto, cf, or s3}
                            {--output-dir= : Also write the release files to this local directory}
                            {--dry-run : Build, sign and verify, but do not upload}';

    protected $description = 'Build, sign and upload an OTA release to S3 or Cloudflare R2';

    public function handle(
        OtaBundleBuilder $builder,
        OtaCryptoSigner $signer,
        ShellFingerprintCalculator $calculator,
    ): int {
        $workingDirectory = sys_get_temp_dir().'/reelflux-ota-release-'.Str::random(16);

        try {
            $this->publish($builder, $signer, $calculator, $workingDirectory);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            File::deleteDirectory($workingDirectory);
        }

        return self::SUCCESS;
    }

    private function publish(
        OtaBundleBuilder $builder,
        OtaCryptoSigner $signer,
        ShellFingerprintCalculator $calculator,
        string $workingDirectory,
    ): void {
        $isDryRun = (bool) $this->option('dry-run');
        $project = $this->pathSegment('project', (string) $this->option('project'));
        $arc = $this->pathSegment('arc', (string) $this->option('arc'));
        $keyId = $this->pathSegment('key-id', (string) $this->option('key-id'));
        $releaseUuid = $this->pathSegment('release-uuid', $this->option('release-uuid') ?: (string) Str::uuid7());
        $releaseVersion = $this->releaseVersion();
        $fingerprint = $this->fingerprint($calculator);
        $privateKey = $this->privateKey($keyId);
        $publicKey = $this->trustedPublicKey($signer, $keyId, $privateKey);

        // Read the upload settings before the slow build, so a missing one fails early.
        $driver = $this->driver();
        $uploader = $isDryRun ? null : $this->uploader($driver);
        $publicUrl = $this->publicUrl($isDryRun);
        $prefix = $this->objectPrefix();

        $bundleKey = "releases/{$releaseUuid}.zip";
        $manifestKey = "{$project}/{$arc}/{$fingerprint}/manifest.json";
        $outputDirectory = $this->option('output-dir') ? rtrim((string) $this->option('output-dir'), '/') : null;

        $this->ensureReleaseIsNew($releaseUuid, $bundleKey, $prefix, $outputDirectory, $uploader);

        $publishedAt = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $commit = $this->commit();

        $this->components->info("Building OTA release {$releaseVersion} ({$releaseUuid})");

        $bundle = $builder->build($workingDirectory.'/release.zip', [
            'release_uuid' => $releaseUuid,
            'release_version' => $releaseVersion,
            'project_uuid' => $project,
            'arc' => $arc,
            'shell_fingerprint' => $fingerprint,
            'fingerprint_algorithm' => ShellFingerprintCalculator::ALGORITHM,
            'commit' => $commit,
            'published_at' => $publishedAt,
        ]);

        $message = $signer->canonicalMessage(
            $project,
            $arc,
            $fingerprint,
            ShellFingerprintCalculator::ALGORITHM,
            $releaseUuid,
            $bundle['sha256'],
            $bundle['size'],
            $publishedAt,
        );
        $signature = $signer->sign($message, $privateKey);

        if (! $signer->verify($signature, $publicKey, $message)) {
            throw new RuntimeException("The release signature does not match the public key of {$keyId}. Nothing was uploaded.");
        }

        $manifest = json_encode([
            'schema' => self::MANIFEST_SCHEMA,
            'project' => $project,
            'arc' => $arc,
            'shell_fingerprint' => $fingerprint,
            'fingerprint_algorithm' => ShellFingerprintCalculator::ALGORITHM,
            'download_url' => "{$publicUrl}/{$prefix}{$bundleKey}",
            'release' => [
                'uuid' => $releaseUuid,
                'version' => $releaseVersion,
                'sha256' => $bundle['sha256'],
                'size' => $bundle['size'],
                'commit' => $commit,
                'published_at' => $publishedAt,
                'key_id' => $keyId,
                'signature' => $signature,
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

        $this->components->twoColumnDetail('Shell fingerprint', $fingerprint);
        $this->components->twoColumnDetail('Bundle', Number::fileSize($bundle['size'], 1)." ({$bundle['files']} files)");
        $this->components->twoColumnDetail('SHA-256', $bundle['sha256']);
        $this->components->twoColumnDetail('Signature', "verified with {$keyId}");

        if ($outputDirectory !== null) {
            $this->writeLocally($outputDirectory, $bundleKey, $bundle['path'], $manifestKey, $manifest);
        }

        if ($uploader === null) {
            $this->components->info('Dry run: nothing was uploaded.');

            return;
        }

        $this->components->twoColumnDetail('Upload transport', $driver === 'cf' ? 'Cloudflare cf CLI' : 'S3 API');

        // The manifest goes last, so that it never points to a missing bundle.
        $this->components->task(
            "Uploading {$prefix}{$bundleKey}",
            fn () => $uploader->putFile($prefix.$bundleKey, $bundle['path'], 'application/zip', self::BUNDLE_CACHE_CONTROL),
        );
        $this->components->task(
            "Uploading {$prefix}{$manifestKey}",
            fn () => $uploader->putString($prefix.$manifestKey, $manifest, 'application/json', self::MANIFEST_CACHE_CONTROL),
        );

        $this->components->info("Published. Manifest: {$publicUrl}/{$prefix}{$manifestKey}");
    }

    /**
     * Archives are served as immutable, so a cache could keep the old bytes of
     * an overwritten one. The check runs before the slow build and any write.
     */
    private function ensureReleaseIsNew(
        string $releaseUuid,
        string $bundleKey,
        string $prefix,
        ?string $outputDirectory,
        ?OtaStorageUploader $uploader,
    ): void {
        if ($outputDirectory !== null && file_exists("{$outputDirectory}/{$bundleKey}")) {
            throw new RuntimeException("Release {$releaseUuid} already exists at {$outputDirectory}/{$bundleKey}. Use a new release UUID so a release archive is never overwritten.");
        }

        if ($uploader?->exists($prefix.$bundleKey)) {
            throw new RuntimeException("Release {$releaseUuid} already exists in the bucket. Use a new release UUID so cached archives are never overwritten.");
        }
    }

    /**
     * Check a value that becomes part of an object key and of the signed message.
     */
    private function pathSegment(string $option, string $value): string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $value) !== 1) {
            throw new InvalidArgumentException("--{$option} can contain only letters, digits, dots, hyphens and underscores.");
        }

        return $value;
    }

    private function releaseVersion(): string
    {
        $version = trim((string) ($this->option('release-version') ?: config('nativephp.version')));

        if ($version === '' || $version === 'DEBUG') {
            throw new InvalidArgumentException('Give the release a version, for example --release-version=1.0.1.');
        }

        return $version;
    }

    private function fingerprint(ShellFingerprintCalculator $calculator): string
    {
        $fingerprint = $this->option('fingerprint') ?: $calculator->calculate();

        if (preg_match('/^[a-f0-9]{64}$/', $fingerprint) !== 1) {
            throw new InvalidArgumentException('--fingerprint must be a 64-character lowercase hex SHA-256 hash.');
        }

        return $fingerprint;
    }

    private function privateKey(string $keyId): string
    {
        $path = $this->option('private-key');
        $value = $this->setting('OTA_SIGNING_PRIVATE_KEY');

        if ($path === null && $value !== null && str_contains($value, 'PRIVATE KEY')) {
            // CI secret stores often keep a PEM key on one line with escaped line breaks.
            return str_replace('\n', "\n", $value);
        }

        $path = $path ?? $value ?? base_path(".ota/{$keyId}.pem");

        if (! is_file($path)) {
            throw new RuntimeException("There is no private key at {$path}. Run php artisan ota:keygen, or use --private-key.");
        }

        return File::get($path);
    }

    /**
     * Get the public key that installed apps trust for this key ID.
     */
    private function trustedPublicKey(OtaCryptoSigner $signer, string $keyId, string $privateKey): string
    {
        $derivedKey = $signer->publicKeyDerBase64($privateKey);
        $registryPath = base_path('.ota/public-keys.json');
        $registeredKey = is_file($registryPath)
            ? (File::json($registryPath, JSON_THROW_ON_ERROR)[$keyId] ?? null)
            : null;

        if ($registeredKey === null) {
            $this->components->warn("{$keyId} is not in .ota/public-keys.json. The check uses the public key of the given private key.");

            return $derivedKey;
        }

        if ($registeredKey !== $derivedKey) {
            throw new RuntimeException("The private key does not belong to {$keyId} in .ota/public-keys.json. Devices would refuse this release.");
        }

        return $registeredKey;
    }

    /**
     * Without a full set of S3 credentials, auto uses the login of the cf CLI.
     *
     * @return 'cf'|'s3'
     */
    private function driver(): string
    {
        $driver = (string) $this->option('driver');

        if (! in_array($driver, ['auto', 'cf', 's3'], true)) {
            throw new InvalidArgumentException('--driver must be auto, cf or s3.');
        }

        if ($driver !== 'auto') {
            return $driver;
        }

        $hasS3Credentials = $this->setting('OTA_S3_ENDPOINT') !== null
            && $this->setting('OTA_S3_ACCESS_KEY_ID') !== null
            && $this->setting('OTA_S3_SECRET_ACCESS_KEY') !== null;

        return $hasS3Credentials ? 's3' : 'cf';
    }

    /**
     * @param  'cf'|'s3'  $driver
     */
    private function uploader(string $driver): OtaStorageUploader
    {
        return $driver === 's3' ? $this->s3Uploader() : $this->cfUploader();
    }

    private function cfUploader(): CfCliR2Uploader
    {
        $settings = $this->requiredSettings([
            'OTA_S3_BUCKET (or OTA_R2_BUCKET)' => $this->setting('OTA_S3_BUCKET') ?? $this->setting('OTA_R2_BUCKET'),
            'OTA_PUBLIC_URL' => $this->setting('OTA_PUBLIC_URL'),
        ]);

        return new CfCliR2Uploader(
            bucket: $settings['OTA_S3_BUCKET (or OTA_R2_BUCKET)'],
            accountId: $this->setting('OTA_CF_ACCOUNT_ID') ?? $this->setting('CLOUDFLARE_ACCOUNT_ID'),
            binary: $this->setting('OTA_CF_BINARY') ?? 'cf',
        );
    }

    /**
     * @param  array<string, string|null>  $settings
     * @return array<string, string>
     */
    private function requiredSettings(array $settings): array
    {
        $missing = array_keys($settings, null, true);

        if ($missing !== []) {
            throw new RuntimeException('Set '.implode(', ', $missing).' in .env, or use --dry-run.');
        }

        return $settings;
    }

    private function s3Uploader(): S3SigV4Uploader
    {
        $names = ['OTA_S3_ENDPOINT', 'OTA_S3_BUCKET', 'OTA_S3_ACCESS_KEY_ID', 'OTA_S3_SECRET_ACCESS_KEY', 'OTA_PUBLIC_URL'];
        $settings = $this->requiredSettings(array_combine($names, array_map($this->setting(...), $names)));

        return new S3SigV4Uploader(
            endpoint: $settings['OTA_S3_ENDPOINT'],
            bucket: $settings['OTA_S3_BUCKET'],
            accessKeyId: $settings['OTA_S3_ACCESS_KEY_ID'],
            secretAccessKey: $settings['OTA_S3_SECRET_ACCESS_KEY'],
            region: $this->setting('OTA_S3_REGION'),
        );
    }

    private function publicUrl(bool $isDryRun): string
    {
        $url = $this->setting('OTA_PUBLIC_URL');

        if ($url === null && $isDryRun) {
            $this->components->warn('OTA_PUBLIC_URL is not set. The manifest gets a placeholder download URL that devices cannot use.');

            return self::PLACEHOLDER_PUBLIC_URL;
        }

        $isHttps = $url !== null && preg_match('/^https:\/\/[^\s?#\/][^\s?#]*$/', $url) === 1;
        $isLoopback = $url !== null && preg_match('/^http:\/\/(?:localhost|127\.0\.0\.1|\[::1\])(?::\d+)?(?:\/[^\s?#]*)?$/', $url) === 1;

        if (! $isHttps && ! $isLoopback) {
            throw new InvalidArgumentException('OTA_PUBLIC_URL must be the full public https:// URL of the bucket. Only localhost, 127.0.0.1 and [::1] can use http://.');
        }

        return rtrim($url, '/');
    }

    private function objectPrefix(): string
    {
        $prefix = trim((string) $this->setting('OTA_S3_PREFIX'), '/');

        if ($prefix === '') {
            return '';
        }

        foreach (explode('/', $prefix) as $segment) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $segment) !== 1) {
                throw new InvalidArgumentException('OTA_S3_PREFIX can contain only letters, digits, dots, hyphens, underscores and slashes.');
            }
        }

        return $prefix.'/';
    }

    /**
     * The commands run only on the publisher's machine, and the values must
     * not reach a config file that ships to devices.
     */
    private function setting(string $name): ?string
    {
        $value = trim((string) env($name));

        return $value === '' ? null : $value;
    }

    private function commit(): string
    {
        $result = Process::path(base_path())->run(['git', 'rev-parse', '--verify', 'HEAD']);

        return $result->successful() ? trim($result->output()) : '';
    }

    private function writeLocally(string $directory, string $bundleKey, string $bundlePath, string $manifestKey, string $manifest): void
    {
        File::ensureDirectoryExists(dirname("{$directory}/{$bundleKey}"));

        if (! File::copy($bundlePath, "{$directory}/{$bundleKey}")) {
            throw new RuntimeException("Cannot write the bundle to {$directory}/{$bundleKey}.");
        }

        File::ensureDirectoryExists(dirname("{$directory}/{$manifestKey}"));
        File::replace("{$directory}/{$manifestKey}", $manifest, 0644);

        $this->components->twoColumnDetail('Bundle file', "{$directory}/{$bundleKey}");
        $this->components->twoColumnDetail('Manifest file', "{$directory}/{$manifestKey}");
    }
}
