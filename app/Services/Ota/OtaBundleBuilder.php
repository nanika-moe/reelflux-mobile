<?php

namespace App\Services\Ota;

use Dotenv\Dotenv;
use Dotenv\Parser\Lines;
use Generator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Native\Mobile\Support\BundleExclusions;
use RuntimeException;
use ZipArchive;

/**
 * Builds the zip that the native shell unpacks over the installed Laravel app.
 *
 * It follows the store build (PreparesBuild and BuildIosAppCommand): copy the
 * app to a staging directory, install production dependencies there, and
 * archive the result.
 */
class OtaBundleBuilder
{
    /**
     * Files that the shells need, or the update is refused or cannot boot.
     * Android starts artisan.php directly after it unpacks the update.
     *
     * @var list<string>
     */
    private const array REQUIRED_FILES = [
        '.env',
        'artisan.php',
        'bootstrap/app.php',
        'composer.json',
        'ota.json',
        'vendor/autoload.php',
        'vendor/nativephp/mobile/bootstrap/android/native.php',
        'vendor/nativephp/mobile/bootstrap/ios/native.php',
    ];

    /**
     * @var list<string>
     */
    private const array REQUIRED_DIRECTORIES = [
        ...BundleExclusions::REQUIRED_DIRECTORIES,
        'storage/app/public',
        'storage/framework/cache/data',
        'storage/logs',
    ];

    /**
     * Project-root paths that never ship. Path repositories in packages/ ship
     * as real files below vendor/.
     *
     * @var list<string>
     */
    private const array PROJECT_EXCLUSIONS = [
        ...BundleExclusions::PROJECT,
        ...BundleExclusions::COPY_ONLY,
        'auth.json',
        'credentials',
        'packages',
        'public/fonts-manifest.dev.json',
        'public/hot',
        'storage/*',
    ];

    /**
     * Files that Composer and the boot check need in the staging directory,
     * but the device does not.
     *
     * @var list<string>
     */
    private const array STAGING_ONLY = [
        ...BundleExclusions::CLEANUP_ONLY,
        'boost.json',
        'native',
        'opencode.json',
        'package.json',
        'package-lock.json',
        'vendor/bin',
    ];

    /**
     * Key material, matched by file name everywhere outside vendor/.
     *
     * @var list<string>
     */
    private const array KEY_FILE_PATTERNS = [
        '*.jks',
        '*.key',
        '*.keystore',
        '*.mobileprovision',
        '*.p12',
        '*.p8',
        '*.pem',
        '*.pfx',
    ];

    /**
     * Removed from the bundled .env in addition to nativephp.cleanup_env_keys.
     *
     * The app version belongs to the shell, which writes it back after the
     * update. Each device makes its own APP_KEY.
     *
     * @var list<string>
     */
    private const array FORBIDDEN_ENV_KEYS = [
        'ANDROID_KEY*',
        'APP_KEY',
        'APP_PREVIOUS_KEYS',
        'APP_STORE_*',
        'AWS_*',
        'CLOUDFLARE_*',
        'GOOGLE_SERVICE_ACCOUNT_KEY',
        'IOS_*',
        'NATIVEPHP_APP_VERSION',
        'NATIVEPHP_APP_VERSION_CODE',
        'NATIVEPHP_OTA_SHELL_*',
        'OTA_CF_*',
        'OTA_PUBLIC_URL',
        'OTA_R2_*',
        'OTA_S3_*',
        'OTA_SIGNING_*',
        'R2_*',
        '*_PASSWORD',
        '*_SECRET',
        '*_SECRET_*',
        '*PRIVATE_KEY*',
    ];

    /**
     * Keys whose values must not appear in any archived file.
     *
     * @var list<string>
     */
    private const array SECRET_VALUE_KEYS = ['APP_KEY', '*_PASSWORD', '*SECRET*', '*PRIVATE_KEY*'];

    private const int MIN_SECRET_LENGTH = 16;

    private const int COMPOSER_TIMEOUT_SECONDS = 600;

    private readonly string $basePath;

    public function __construct(?string $basePath = null)
    {
        $this->basePath = rtrim($basePath ?? base_path(), '/');
    }

    /**
     * Build and check the OTA archive.
     *
     * @param  array{
     *     release_uuid: string,
     *     release_version: string,
     *     project_uuid: string,
     *     arc: string,
     *     shell_fingerprint: string,
     *     fingerprint_algorithm: string,
     *     commit: string,
     *     published_at: string
     * }  $release  Written to ota.json in the archive.
     * @return array{path: string, sha256: string, size: int, files: int}
     */
    public function build(string $destination, array $release): array
    {
        $staging = sys_get_temp_dir().'/reelflux-ota-'.Str::random(16);
        File::makeDirectory($staging, 0700, true);

        try {
            $this->stage($staging);
            $this->installProductionDependencies($staging);
            $this->assertBoots($staging);

            File::put($staging.'/ota.json', json_encode(
                $release,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));

            File::ensureDirectoryExists(dirname($destination));
            File::delete($destination);

            $this->archive($staging, $destination);
            $files = $this->validate($destination);
        } catch (\Throwable $exception) {
            File::delete($destination);

            throw $exception;
        } finally {
            File::deleteDirectory($staging);
        }

        return [
            'path' => $destination,
            'sha256' => (string) hash_file('sha256', $destination),
            'size' => (int) filesize($destination),
            'files' => $files,
        ];
    }

    /**
     * Remove publisher secrets and shell-owned values from .env contents.
     */
    public function cleanEnvironment(string $contents): string
    {
        $entries = array_filter(
            $this->environmentEntries($contents),
            fn (string $entry): bool => ! $this->isForbiddenEnvironmentKey($this->environmentKey($entry)),
        );

        return implode("\n", $entries)."\n";
    }

    private function stage(string $staging): void
    {
        foreach ($this->files($this->basePath, $this->isExcluded(...)) as $relativePath => $sourcePath) {
            $target = $staging.'/'.$relativePath;
            File::ensureDirectoryExists(dirname($target));

            if (! copy($sourcePath, $target)) {
                throw new RuntimeException("Cannot copy {$sourcePath} into the OTA staging directory.");
            }
        }

        $this->ensureRequiredDirectories($staging);

        $androidArtisan = $this->basePath.'/vendor/nativephp/mobile/bootstrap/android/artisan.php';

        if (! is_file($androidArtisan)) {
            throw new RuntimeException('vendor/nativephp/mobile is not installed. Run composer install first.');
        }

        File::copy($androidArtisan, $staging.'/artisan.php');
        File::put($staging.'/.env', $this->cleanEnvironment($this->sourceEnvironment()));
    }

    private function installProductionDependencies(string $staging): void
    {
        // Scripts and plugins only serve development here, and the device
        // rebuilds the package cache on its own.
        $result = Process::path($staging)
            ->timeout(self::COMPOSER_TIMEOUT_SECONDS)
            ->env(['COMPOSER' => false, 'COMPOSER_VENDOR_DIR' => false])
            ->run([
                'composer',
                'install',
                '--no-dev',
                '--no-interaction',
                '--no-plugins',
                '--no-progress',
                '--no-scripts',
                '--prefer-dist',
                '--classmap-authoritative',
            ]);

        if ($result->failed()) {
            throw new RuntimeException("Composer could not install the production dependencies:\n".$result->errorOutput());
        }
    }

    /**
     * Start the staged app once. A payload that cannot boot would leave every
     * device on a broken release.
     */
    private function assertBoots(string $staging): void
    {
        $result = Process::path($staging)->timeout(60)->run([PHP_BINARY, 'artisan', '--version']);

        if ($result->failed()) {
            throw new RuntimeException("The staged OTA app does not boot:\n".trim($result->output().$result->errorOutput()));
        }
    }

    private function archive(string $staging, string $destination): void
    {
        $zip = new ZipArchive;

        if ($zip->open($destination, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot create the OTA archive at {$destination}.");
        }

        foreach (self::REQUIRED_DIRECTORIES as $directory) {
            $zip->addEmptyDir($directory);
        }

        $files = $this->files(
            $staging,
            fn (string $path): bool => $this->isExcluded($path) || $this->matchesPath($path, self::STAGING_ONLY),
        );

        foreach ($files as $relativePath => $sourcePath) {
            $this->addFile($zip, $sourcePath, $relativePath);
        }

        $this->addFile($zip, $staging.'/.env', '.env');

        if (! $zip->close()) {
            throw new RuntimeException("Cannot write the OTA archive at {$destination}.");
        }
    }

    private function addFile(ZipArchive $zip, string $sourcePath, string $relativePath): void
    {
        $isAdded = $zip->addFile($sourcePath, $relativePath)
            && $zip->setCompressionName($relativePath, ZipArchive::CM_DEFLATE, 9)
            && $zip->setExternalAttributesName($relativePath, ZipArchive::OPSYS_UNIX, 0100644 << 16);

        if (! $isAdded) {
            throw new RuntimeException("Cannot add {$relativePath} to the OTA archive.");
        }
    }

    /**
     * Check the finished archive, not the staging directory, because the
     * archive is what devices receive.
     */
    private function validate(string $archivePath): int
    {
        $zip = new ZipArchive;

        if ($zip->open($archivePath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException("Cannot open the finished OTA archive at {$archivePath}.");
        }

        try {
            foreach (self::REQUIRED_FILES as $requiredFile) {
                if ($zip->locateName($requiredFile) === false) {
                    throw new RuntimeException("The OTA archive does not contain {$requiredFile}.");
                }
            }

            foreach (self::REQUIRED_DIRECTORIES as $directory) {
                if ($zip->locateName($directory.'/') === false) {
                    throw new RuntimeException("The OTA archive does not contain the {$directory} directory.");
                }
            }

            $this->assertCleanEnvironment((string) $zip->getFromName('.env'));

            $secretValues = $this->secretValues();
            $files = 0;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if (str_ends_with($name, '/')) {
                    continue;
                }

                $files++;

                // Hidden files cover .ota/, .git/ and other .env files. A
                // .version file would also break the shell's identity check.
                if ($name !== '.env' && $this->isExcluded($name)) {
                    throw new RuntimeException("The OTA archive contains the forbidden file {$name}.");
                }

                $contents = $zip->getFromIndex($index);

                if ($contents === false) {
                    throw new RuntimeException("The OTA archive entry {$name} is damaged.");
                }

                $this->assertNoSecrets($name, $contents, $secretValues);
            }

            return $files;
        } finally {
            $zip->close();
        }
    }

    private function assertCleanEnvironment(string $contents): void
    {
        foreach ($this->environmentEntries($contents) as $entry) {
            $key = $this->environmentKey($entry);

            if ($this->isForbiddenEnvironmentKey($key)) {
                throw new RuntimeException("The bundled .env contains the forbidden key {$key}.");
            }
        }

        if (str_contains($contents, 'PRIVATE KEY')) {
            throw new RuntimeException('The bundled .env contains a private key.');
        }
    }

    /**
     * @param  array<string, string>  $secretValues
     */
    private function assertNoSecrets(string $name, string $contents, array $secretValues): void
    {
        foreach ($secretValues as $key => $value) {
            if (str_contains($contents, $value)) {
                throw new RuntimeException("The OTA archive entry {$name} contains the value of {$key}.");
            }
        }

        if ($this->matchesName($name, self::KEY_FILE_PATTERNS) && str_contains($contents, 'PRIVATE KEY')) {
            throw new RuntimeException("The OTA archive entry {$name} is a private key.");
        }
    }

    /**
     * @return array<string, string>
     */
    private function secretValues(): array
    {
        $values = [...getenv(), ...array_filter(Dotenv::parse($this->sourceEnvironment()))];

        return array_filter(
            $values,
            fn (string $value, string $key): bool => strlen($value) >= self::MIN_SECRET_LENGTH
                && Str::is(self::SECRET_VALUE_KEYS, $key),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * The device keeps its own .env, but the shells refuse an archive without one.
     */
    private function sourceEnvironment(): string
    {
        $path = $this->basePath.'/.env';

        return is_file($path) ? File::get($path) : '';
    }

    /**
     * Split .env contents into raw entries. Dotenv keeps a multi-line value,
     * such as a PEM key, together in one entry.
     *
     * @return array<int, string>
     */
    private function environmentEntries(string $contents): array
    {
        return Lines::process(preg_split('/\r\n|\n|\r/', $contents) ?: []);
    }

    private function environmentKey(string $entry): string
    {
        return trim((string) preg_replace('/^\s*export\s+/', '', Str::before($entry, '=')), " \t\"'");
    }

    private function isForbiddenEnvironmentKey(string $key): bool
    {
        return Str::is([...self::FORBIDDEN_ENV_KEYS, ...config('nativephp.cleanup_env_keys', [])], strtoupper($key));
    }

    private function ensureRequiredDirectories(string $staging): void
    {
        foreach (self::REQUIRED_DIRECTORIES as $directory) {
            File::ensureDirectoryExists($staging.'/'.$directory);
        }
    }

    /**
     * Walk a directory and yield its files as relative path => real path.
     *
     * Symlinked directories are followed, because Composer links path
     * repositories into vendor/.
     *
     * @param  callable(string): bool  $isExcluded  Receives the path relative to the root.
     * @param  array<string, true>  $ancestors  Real paths of the open directories, to stop symlink cycles.
     * @return Generator<string, string>
     */
    private function files(string $root, callable $isExcluded, string $directory = '', array $ancestors = []): Generator
    {
        $realPath = realpath($root.'/'.$directory);
        $names = $realPath === false ? false : scandir($realPath);

        if ($names === false) {
            throw new RuntimeException("Cannot read the directory {$root}/{$directory}.");
        }

        if (isset($ancestors[$realPath])) {
            return;
        }

        $ancestors[$realPath] = true;

        foreach ($names as $name) {
            $relativePath = ltrim($directory.'/'.$name, '/');

            if ($name === '.' || $name === '..' || $isExcluded($relativePath)) {
                continue;
            }

            $path = realpath($realPath.'/'.$name);

            if ($path === false) {
                throw new RuntimeException("{$relativePath} is a broken symlink. Run composer install, or remove the link.");
            }

            if (is_dir($path)) {
                yield from $this->files($root, $isExcluded, $relativePath, $ancestors);
            } else {
                yield $relativePath => $path;
            }
        }
    }

    private function isExcluded(string $relativePath): bool
    {
        $name = basename($relativePath);

        // The iOS store build also leaves out every hidden file.
        if (str_starts_with($name, '.') || in_array($name, BundleExclusions::ANY_DEPTH, true)) {
            return true;
        }

        if (preg_match('/(^|\/)\.[^\/]/', $relativePath) === 1) {
            return true;
        }

        if (preg_match('/^database\/.*\.sqlite[^\/]*$/', $relativePath) === 1) {
            return true;
        }

        if (str_starts_with($relativePath, 'vendor/')) {
            return $this->isExcludedVendorPath($relativePath);
        }

        return $this->matchesName($relativePath, self::KEY_FILE_PATTERNS)
            || $this->matchesPath($relativePath, self::PROJECT_EXCLUSIONS)
            || $this->matchesPath($relativePath, config('nativephp.cleanup_exclude_files', []));
    }

    private function isExcludedVendorPath(string $relativePath): bool
    {
        $isExcludedPath = $this->matchesPath($relativePath, [
            ...BundleExclusions::VENDOR_PATHS,
            ...config('nativephp.cleanup_exclude_files', []),
            'vendor/*/*/build',
        ]);

        if ($isExcludedPath) {
            return true;
        }

        return substr_count($relativePath, '/') > 1
            && ! $this->matchesName($relativePath, BundleExclusions::VENDOR_LICENSE_PATTERNS)
            && $this->matchesName($relativePath, BundleExclusions::vendorPatterns());
    }

    /**
     * Match a path, or one of its parent directories, against root-relative patterns.
     *
     * @param  array<int, string>  $patterns
     */
    private function matchesPath(string $relativePath, array $patterns): bool
    {
        $candidate = $relativePath;

        while ($candidate !== '.' && $candidate !== '') {
            foreach ($patterns as $pattern) {
                if (fnmatch(trim($pattern, '/'), $candidate, FNM_PATHNAME)) {
                    return true;
                }
            }

            $candidate = dirname($candidate);
        }

        return false;
    }

    /**
     * @param  array<int, string>  $patterns
     */
    private function matchesName(string $relativePath, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, basename($relativePath))) {
                return true;
            }
        }

        return false;
    }
}
