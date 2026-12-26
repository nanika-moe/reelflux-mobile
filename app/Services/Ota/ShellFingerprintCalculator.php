<?php

namespace App\Services\Ota;

use App\Providers\NativeServiceProvider;
use Native\Mobile\Support\PhpVersions;
use RuntimeException;

/**
 * Identifies the native binary that an OTA payload can run on.
 *
 * Changes to PHP code, views and most configuration keep the fingerprint.
 * Changes to the NativePHP core, the bundled PHP runtime, a plugin's native
 * code or build hooks, or a setting that the native build compiles in give a
 * new one, because those need a new app build.
 */
class ShellFingerprintCalculator
{
    public const string ALGORITHM = '1';

    private const string CORE_PACKAGE = 'nativephp/mobile';

    /**
     * @var list<string>
     */
    private const array PLUGIN_TYPES = ['nativephp-plugin', 'nativephp-ui-plugin'];

    /**
     * @var list<string>
     */
    private const array NATIVE_DIRECTORIES = ['resources/ios', 'resources/android'];

    private const string HOOK_DIRECTORY = 'src/Commands';

    /**
     * Keys of config/nativephp.php that the native build compiles in. The app
     * version is not here, because a version bump keeps the shell compatible.
     *
     * @var list<string>
     */
    private const array NATIVE_SETTINGS = [
        'app_id',
        'deeplink_scheme',
        'deeplink_host',
        'deeplink_paths',
        'permissions',
        'supported_locales',
        'runtime.mode',
        'async.max_slots',
        'async.idle_timeout',
        'opcache.file_cache',
        'android.compile_sdk',
        'android.min_sdk',
        'android.target_sdk',
    ];

    private readonly string $basePath;

    public function __construct(?string $basePath = null)
    {
        $this->basePath = rtrim($basePath ?? base_path(), '/');
    }

    /**
     * Calculate the 64-character lowercase hex fingerprint.
     */
    public function calculate(): string
    {
        return $this->describe()['fingerprint'];
    }

    /**
     * Calculate the fingerprint together with the inputs that produced it.
     *
     * @return array{
     *     fingerprint: string,
     *     algorithm: string,
     *     core: array{name: string, version: string, reference: string},
     *     php: array{version: string, icu: bool},
     *     settings: array<string, mixed>,
     *     plugins: list<array{name: string, registered: bool, files: int, hash: string}>
     * }
     */
    public function describe(): array
    {
        $packages = $this->installedPackages();

        if (! isset($packages[self::CORE_PACKAGE])) {
            throw new RuntimeException('Cannot calculate the shell fingerprint: '.self::CORE_PACKAGE.' is not installed.');
        }

        $core = $packages[self::CORE_PACKAGE];
        $registeredProviders = $this->registeredProviders();
        $plugins = [];

        foreach ($packages as $name => $package) {
            if (! in_array($package['type'] ?? null, self::PLUGIN_TYPES, true)) {
                continue;
            }

            $provider = $package['extra']['laravel']['providers'][0] ?? null;

            $plugins[] = [
                'name' => $name,
                'registered' => in_array($provider, $registeredProviders, true),
                ...$this->hashPlugin($name, $package['extra']['nativephp']['manifest'] ?? 'nativephp.json'),
            ];
        }

        $inputs = [
            'core' => [
                'name' => self::CORE_PACKAGE,
                'version' => (string) ($core['version'] ?? ''),
                'reference' => (string) ($core['dist']['reference'] ?? $core['source']['reference'] ?? ''),
            ],
            'php' => $this->bundledPhp(),
            'settings' => $this->nativeSettings(),
            'plugins' => $plugins,
        ];

        return [
            'fingerprint' => hash('sha256', json_encode(
                ['algorithm' => self::ALGORITHM, ...$inputs],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            )),
            'algorithm' => self::ALGORITHM,
            ...$inputs,
        ];
    }

    /**
     * Read the installed packages, keyed and sorted by name.
     *
     * Composer's own record comes first because the native build compiles
     * what is in vendor/, even when composer.lock is newer.
     *
     * @return array<string, array<string, mixed>>
     */
    private function installedPackages(): array
    {
        $installed = $this->readJson($this->basePath.'/vendor/composer/installed.json');
        $packages = $installed['packages'] ?? $installed;

        if ($packages === null) {
            $lock = $this->readJson($this->basePath.'/composer.lock');
            $packages = [...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])];
        }

        $byName = array_column($packages, null, 'name');
        ksort($byName, SORT_STRING);

        return $byName;
    }

    /**
     * Only registered plugins are compiled into the app, so a registration
     * change is a shell change.
     *
     * @return array<int, class-string>
     */
    private function registeredProviders(): array
    {
        return class_exists(NativeServiceProvider::class)
            ? (new NativeServiceProvider(app()))->plugins()
            : [];
    }

    /**
     * Composer resolves vendor/ for one PHP minor version, so a payload is
     * only safe on a shell that bundles the same one.
     *
     * @return array{version: string, icu: bool}
     */
    private function bundledPhp(): array
    {
        $lock = $this->readJson($this->basePath.'/nativephp.lock');

        return [
            'version' => PhpVersions::minor((string) ($lock['php']['version'] ?? '')),
            'icu' => (bool) ($lock['php']['icu'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nativeSettings(): array
    {
        $path = $this->basePath.'/config/nativephp.php';

        // The loaded config is right for this app even when the config is cached and env() returns null.
        $config = match (true) {
            $this->basePath === rtrim(base_path(), '/') => config('nativephp'),
            is_file($path) => require $path,
            default => null,
        };

        if (! is_array($config)) {
            return [];
        }

        $settings = [];

        foreach (self::NATIVE_SETTINGS as $key) {
            $value = data_get($config, $key);

            // .env gives "33" where the config default is 33. Both build the same shell.
            $settings[$key] = is_int($value) ? (string) $value : $value;
        }

        return $settings;
    }

    /**
     * @return array{files: int, hash: string}
     */
    private function hashPlugin(string $name, string $manifest): array
    {
        $packagePath = $this->basePath.'/vendor/'.$name;

        if (! is_file($packagePath.'/'.$manifest)) {
            throw new RuntimeException("Cannot calculate the shell fingerprint: {$name} has no {$manifest}. Run composer install first.");
        }

        $files = [$manifest => $this->hashFile($packagePath.'/'.$manifest)];

        $directories = self::NATIVE_DIRECTORIES;
        $hooks = $this->readJson($packagePath.'/'.$manifest)['hooks'] ?? null;

        // Build hooks can change the native project, so their code is a part of the shell.
        if (is_array($hooks) && $hooks !== []) {
            $directories[] = self::HOOK_DIRECTORY;
        }

        foreach ($directories as $directory) {
            if (is_dir($packagePath.'/'.$directory)) {
                $files += $this->hashDirectory($packagePath, $directory);
            }
        }

        ksort($files, SORT_STRING);

        return [
            'files' => count($files),
            'hash' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        ];
    }

    /**
     * Hash every file below a directory. Symlinks are followed, because
     * Composer links path repositories into vendor/.
     *
     * @param  array<string, true>  $ancestors  Real paths of the open directories, to stop symlink cycles.
     * @return array<string, string>
     */
    private function hashDirectory(string $packagePath, string $directory, array $ancestors = []): array
    {
        $realPath = realpath($packagePath.'/'.$directory);

        if ($realPath === false || isset($ancestors[$realPath])) {
            return [];
        }

        $names = scandir($realPath);

        if ($names === false) {
            throw new RuntimeException("Cannot read the native source directory {$realPath}.");
        }

        $ancestors[$realPath] = true;
        $files = [];

        foreach ($names as $name) {
            if (str_starts_with($name, '.')) {
                continue;
            }

            $relativePath = $directory.'/'.$name;

            $files += is_dir($packagePath.'/'.$relativePath)
                ? $this->hashDirectory($packagePath, $relativePath, $ancestors)
                : [$relativePath => $this->hashFile($packagePath.'/'.$relativePath)];
        }

        return $files;
    }

    private function hashFile(string $path): string
    {
        $hash = is_file($path) ? hash_file('sha256', $path) : false;

        if ($hash === false) {
            throw new RuntimeException("Cannot read the native source file {$path}.");
        }

        return $hash;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJson(string $path): ?array
    {
        return is_file($path)
            ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)
            : null;
    }
}
