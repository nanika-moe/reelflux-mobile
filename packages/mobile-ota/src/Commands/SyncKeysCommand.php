<?php

declare(strict_types=1);

namespace Nativephp\MobileOta\Commands;

use App\Services\Ota\ShellFingerprintCalculator;
use InvalidArgumentException;
use Native\Mobile\Plugins\Commands\NativePluginHookCommand;
use Throwable;

/**
 * Syncs trusted ECDSA P-256 public keys from `.ota/public-keys.json` into Swift and Kotlin OTA sources,
 * and stamps the compiled shell fingerprint and build timestamp into native build copies.
 *
 * Wired to the NativePHP `copy_assets` build hook so every native build embeds the current trusted key set
 * and shell identity without mutating plugin source files.
 */
class SyncKeysCommand extends NativePluginHookCommand
{
    public const BEGIN_MARKER = '// BEGIN_TRUSTED_OTA_KEYS';

    public const END_MARKER = '// END_TRUSTED_OTA_KEYS';

    public const IDENTITY_BEGIN_MARKER = '// BEGIN_COMPILED_SHELL_IDENTITY';

    public const IDENTITY_END_MARKER = '// END_COMPILED_SHELL_IDENTITY';

    protected $signature = 'nativephp:ota:sync-keys
        {--keys-file= : Path to public-keys.json (defaults to .ota/public-keys.json)}
        {--source : Also sync keys into the plugin source files when running with --build-path}';

    protected $description = 'Sync trusted OTA ECDSA P-256 public keys and build-time shell identity into Swift and Kotlin sources';

    public function handle(): int
    {
        $buildPath = rtrim($this->buildPath(), '/');
        $isBuildContext = $buildPath !== '';
        $keysFile = $this->resolveKeysFilePath();
        $keys = null;

        if (is_file($keysFile)) {
            $raw = file_get_contents($keysFile);

            if ($raw === false) {
                $this->error("Failed to read OTA public keys file: {$keysFile}");

                return self::FAILURE;
            }

            try {
                $keys = self::parseKeysJson($raw);
            } catch (InvalidArgumentException $exception) {
                $this->error("Invalid OTA public keys file ({$keysFile}): {$exception->getMessage()}");

                return self::FAILURE;
            }
        } else {
            $this->info("OTA public keys file not found at {$keysFile}; leaving default key map in place.");

            if (! $isBuildContext) {
                return self::SUCCESS;
            }
        }

        $targets = $this->resolveTargetFiles();

        if ($targets === []) {
            if ($isBuildContext) {
                $this->error("No Swift or Kotlin OtaFunctions files were found in build path [{$buildPath}] to sync.");

                return self::FAILURE;
            }

            $this->warn('No Swift or Kotlin OtaFunctions files were found to sync.');

            return self::SUCCESS;
        }

        if ($isBuildContext && array_filter($targets, static fn (array $target): bool => $target['stamp_identity']) === []) {
            $this->error("No build target Swift or Kotlin OtaFunctions files were found in [{$buildPath}] to stamp shell identity.");

            return self::FAILURE;
        }

        $fingerprint = '';
        $builtAt = '';

        if ($isBuildContext) {
            $fingerprint = strtolower(trim($this->resolveCompiledShellFingerprint()));

            if ($fingerprint === '' || ! preg_match('/^[a-f0-9]{64}$/', $fingerprint)) {
                $this->error('Failed to calculate a valid 64-character hex shell fingerprint for the native build.');

                return self::FAILURE;
            }

            $builtAt = gmdate('Y-m-d\TH:i:s\Z');
        }

        $updatedCount = 0;

        foreach ($targets as $target) {
            $content = file_get_contents($target['path']);

            if ($content === false) {
                $this->error("Failed to read target file: {$target['path']}");

                return self::FAILURE;
            }

            $patched = $content;

            try {
                if ($keys !== null) {
                    $patched = $target['language'] === 'swift'
                        ? self::patchSwiftSource($patched, $keys)
                        : self::patchKotlinSource($patched, $keys);
                }

                if ($isBuildContext && $target['stamp_identity']) {
                    $patched = $target['language'] === 'swift'
                        ? self::patchSwiftShellIdentity($patched, $fingerprint, $builtAt)
                        : self::patchKotlinShellIdentity($patched, $fingerprint, $builtAt);
                }
            } catch (InvalidArgumentException $exception) {
                $this->error("Failed to patch {$target['path']}: {$exception->getMessage()}");

                return self::FAILURE;
            }

            if ($patched !== $content) {
                if (file_put_contents($target['path'], $patched) === false) {
                    $this->error("Failed to write target file: {$target['path']}");

                    return self::FAILURE;
                }

                $updatedCount++;
            }

            if ($keys !== null) {
                $this->info(sprintf(
                    'Synced %d OTA public key(s) into %s',
                    count($keys),
                    $target['path']
                ));
            }

            if ($isBuildContext && $target['stamp_identity']) {
                $this->info(sprintf(
                    'Stamped compiled shell identity (fingerprint=%s, built_at=%s) into %s',
                    $fingerprint !== '' ? substr($fingerprint, 0, 12).'...' : '(empty)',
                    $builtAt,
                    $target['path']
                ));
            }
        }

        if ($updatedCount === 0) {
            $this->info('OTA public keys were already up to date.');
        }

        return self::SUCCESS;
    }

    /**
     * Parse `.ota/public-keys.json` into a normalized map of `key_id => base64DerSpki`.
     *
     * Accepts a flat object `{ "key-1": "<base64-or-pem>" }`, a wrapped `{ "keys": { ... } }` object,
     * objects with `public_key` / `public_key_der_base64` / `der_base64` / `pem`, or a list of key objects.
     *
     * @return array<string, string>
     */
    public static function parseKeysJson(string $json): array
    {
        $decoded = json_decode($json, true);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            throw new InvalidArgumentException('JSON decoding failed: '.json_last_error_msg());
        }

        $source = array_key_exists('keys', $decoded) && is_array($decoded['keys'])
            ? $decoded['keys']
            : $decoded;

        $normalized = [];

        if (array_is_list($source)) {
            foreach ($source as $index => $entry) {
                if (! is_array($entry)) {
                    throw new InvalidArgumentException("Key entry at index {$index} must be an object.");
                }

                $keyId = $entry['id'] ?? $entry['key_id'] ?? null;
                $rawKey = self::extractKeyString($entry);

                if (! is_string($keyId) || ! is_string($rawKey)) {
                    throw new InvalidArgumentException("Key entry at index {$index} must contain an id/key_id and public key value.");
                }

                $normalized[self::validateKeyId($keyId)] = self::normalizeDerBase64($rawKey, $keyId);
            }
        } else {
            foreach ($source as $keyId => $entry) {
                if (! is_string($keyId)) {
                    throw new InvalidArgumentException('Key identifiers must be strings.');
                }

                $rawKey = is_string($entry)
                    ? $entry
                    : (is_array($entry) ? self::extractKeyString($entry) : null);

                if (! is_string($rawKey)) {
                    throw new InvalidArgumentException("Key [{$keyId}] must be a Base64 DER or PEM public key string.");
                }

                $normalized[self::validateKeyId($keyId)] = self::normalizeDerBase64($rawKey, $keyId);
            }
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * Replace the marker-delimited trusted key block inside `OtaFunctions.swift`.
     *
     * @param  array<string, string>  $keys
     */
    public static function patchSwiftSource(string $source, array $keys): string
    {
        return self::replaceMarkerBlock($source, function (string $indent) use ($keys): string {
            ksort($keys);

            $lines = [$indent.self::BEGIN_MARKER];

            if ($keys === []) {
                $lines[] = $indent.'static let trustedKeys: [String: String] = [:]';
            } else {
                $lines[] = $indent.'static let trustedKeys: [String: String] = [';

                foreach ($keys as $keyId => $derBase64) {
                    $escapedId = self::escapeStringLiteral($keyId);
                    $escapedKey = self::escapeStringLiteral($derBase64);
                    $lines[] = $indent."    \"{$escapedId}\": \"{$escapedKey}\",";
                }

                $lines[] = $indent.']';
            }

            $lines[] = $indent.self::END_MARKER;

            return implode("\n", $lines);
        });
    }

    /**
     * Replace the marker-delimited trusted key block inside `OtaFunctions.kt`.
     *
     * @param  array<string, string>  $keys
     */
    public static function patchKotlinSource(string $source, array $keys): string
    {
        return self::replaceMarkerBlock($source, function (string $indent) use ($keys): string {
            ksort($keys);

            $lines = [$indent.self::BEGIN_MARKER];

            if ($keys === []) {
                $lines[] = $indent.'internal val TRUSTED_KEYS: Map<String, String> = emptyMap()';
            } else {
                $lines[] = $indent.'internal val TRUSTED_KEYS: Map<String, String> = mapOf(';

                foreach ($keys as $keyId => $derBase64) {
                    $escapedId = self::escapeStringLiteral($keyId);
                    $escapedKey = self::escapeStringLiteral($derBase64);
                    $lines[] = $indent."    \"{$escapedId}\" to \"{$escapedKey}\",";
                }

                $lines[] = $indent.')';
            }

            $lines[] = $indent.self::END_MARKER;

            return implode("\n", $lines);
        });
    }

    /**
     * Replace the marker-delimited compiled shell identity block inside `OtaFunctions.swift`.
     */
    public static function patchSwiftShellIdentity(string $source, string $fingerprint, string $builtAt): string
    {
        return self::replaceMarkerBlock(
            $source,
            static function (string $indent) use ($fingerprint, $builtAt): string {
                $escapedFingerprint = self::escapeStringLiteral($fingerprint);
                $escapedBuiltAt = self::escapeStringLiteral($builtAt);

                return implode("\n", [
                    $indent.self::IDENTITY_BEGIN_MARKER,
                    $indent."private static let compiledShellFingerprint = \"{$escapedFingerprint}\"",
                    $indent."private static let compiledShellBuiltAt = \"{$escapedBuiltAt}\"",
                    $indent.self::IDENTITY_END_MARKER,
                ]);
            },
            self::IDENTITY_BEGIN_MARKER,
            self::IDENTITY_END_MARKER,
        );
    }

    /**
     * Replace the marker-delimited compiled shell identity block inside `OtaFunctions.kt`.
     */
    public static function patchKotlinShellIdentity(string $source, string $fingerprint, string $builtAt): string
    {
        return self::replaceMarkerBlock(
            $source,
            static function (string $indent) use ($fingerprint, $builtAt): string {
                $escapedFingerprint = self::escapeStringLiteral($fingerprint);
                $escapedBuiltAt = self::escapeStringLiteral($builtAt);

                return implode("\n", [
                    $indent.self::IDENTITY_BEGIN_MARKER,
                    $indent."private const val COMPILED_SHELL_FINGERPRINT = \"{$escapedFingerprint}\"",
                    $indent."private const val COMPILED_SHELL_BUILT_AT = \"{$escapedBuiltAt}\"",
                    $indent.self::IDENTITY_END_MARKER,
                ]);
            },
            self::IDENTITY_BEGIN_MARKER,
            self::IDENTITY_END_MARKER,
        );
    }

    /**
     * Calculate the shell fingerprint when the application's calculator is available.
     */
    protected function resolveCompiledShellFingerprint(): string
    {
        if (! class_exists(ShellFingerprintCalculator::class)) {
            $this->error('ShellFingerprintCalculator class is not available.');

            return '';
        }

        try {
            return app(ShellFingerprintCalculator::class)->calculate();
        } catch (Throwable $exception) {
            $this->error("Could not calculate shell fingerprint: {$exception->getMessage()}");

            return '';
        }
    }

    /**
     * Resolve the keys JSON file path from `--keys-file` or `<base_path>/.ota/public-keys.json`.
     */
    protected function resolveKeysFilePath(): string
    {
        $option = $this->option('keys-file');

        if (is_string($option) && trim($option) !== '') {
            return trim($option);
        }

        return base_path('.ota/public-keys.json');
    }

    /**
     * Determine which compiled and/or source Swift and Kotlin files should be patched.
     *
     * @return list<array{language: 'swift'|'kotlin', path: string, stamp_identity: bool}>
     */
    protected function resolveTargetFiles(): array
    {
        $targets = [];
        $buildPath = rtrim($this->buildPath(), '/');
        $pluginPath = $this->pluginPath() !== ''
            ? rtrim($this->pluginPath(), '/')
            : dirname(__DIR__, 2);

        if ($buildPath !== '') {
            if ($this->isIos()) {
                $iosCandidates = [
                    $buildPath.'/NativePHP/Bridge/Plugins/Ota/OtaFunctions.swift',
                    $buildPath.'/NativePHP/Bridge/Plugins/Ota/Sources/OtaFunctions.swift',
                ];

                foreach ($iosCandidates as $candidate) {
                    if (is_file($candidate)) {
                        $targets[] = ['language' => 'swift', 'path' => $candidate, 'stamp_identity' => true];
                    }
                }
            }

            if ($this->isAndroid()) {
                $androidCandidate = $buildPath.'/app/src/nativephp/kotlin/com/nativephp/plugins/mobile_ota/OtaFunctions.kt';

                if (is_file($androidCandidate)) {
                    $targets[] = ['language' => 'kotlin', 'path' => $androidCandidate, 'stamp_identity' => true];
                }
            }

            if ($this->option('source') === true) {
                $targets = array_merge($targets, $this->pluginSourceTargets($pluginPath));
            }

            return $this->deduplicateTargets($targets);
        }

        $targets = array_merge($targets, $this->pluginSourceTargets($pluginPath));

        $compiledIos = base_path('nativephp/ios/NativePHP/Bridge/Plugins/Ota/OtaFunctions.swift');
        if (is_file($compiledIos)) {
            $targets[] = ['language' => 'swift', 'path' => $compiledIos, 'stamp_identity' => false];
        }

        $compiledAndroid = base_path('nativephp/android/app/src/nativephp/kotlin/com/nativephp/plugins/mobile_ota/OtaFunctions.kt');
        if (is_file($compiledAndroid)) {
            $targets[] = ['language' => 'kotlin', 'path' => $compiledAndroid, 'stamp_identity' => false];
        }

        return $this->deduplicateTargets($targets);
    }

    /**
     * Locate the plugin's own Swift and Kotlin source files.
     *
     * @return list<array{language: 'swift'|'kotlin', path: string, stamp_identity: bool}>
     */
    protected function pluginSourceTargets(string $pluginPath): array
    {
        $targets = [];

        $swiftSource = $pluginPath.'/resources/ios/OtaFunctions.swift';
        if (is_file($swiftSource)) {
            $targets[] = ['language' => 'swift', 'path' => $swiftSource, 'stamp_identity' => false];
        }

        $kotlinSource = $pluginPath.'/resources/android/OtaFunctions.kt';
        if (is_file($kotlinSource)) {
            $targets[] = ['language' => 'kotlin', 'path' => $kotlinSource, 'stamp_identity' => false];
        }

        return $targets;
    }

    /**
     * Deduplicate target file entries by canonical path.
     *
     * @param  list<array{language: 'swift'|'kotlin', path: string, stamp_identity: bool}>  $targets
     * @return list<array{language: 'swift'|'kotlin', path: string, stamp_identity: bool}>
     */
    protected function deduplicateTargets(array $targets): array
    {
        $seen = [];
        $unique = [];

        foreach ($targets as $target) {
            $key = realpath($target['path']) ?: $target['path'];

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $target;
        }

        return $unique;
    }

    /**
     * Replace a marker-delimited block while preserving indentation.
     *
     * @param  callable(string): string  $builder
     */
    protected static function replaceMarkerBlock(
        string $source,
        callable $builder,
        string $beginMarker = self::BEGIN_MARKER,
        string $endMarker = self::END_MARKER,
    ): string {
        $pattern = '/^([ \t]*)'.preg_quote($beginMarker, '/').'.*?^[ \t]*'.preg_quote($endMarker, '/').'/ms';

        if (! preg_match($pattern, $source)) {
            throw new InvalidArgumentException("Marker block [{$beginMarker} ... {$endMarker}] was not found in target file.");
        }

        $replaced = preg_replace_callback(
            $pattern,
            static fn (array $matches): string => $builder($matches[1]),
            $source,
            1
        );

        if ($replaced === null) {
            throw new InvalidArgumentException("Failed to update marker block [{$beginMarker} ... {$endMarker}].");
        }

        return $replaced;
    }

    /**
     * Extract a public key string from a structured key object.
     *
     * @param  array<string, mixed>  $entry
     */
    protected static function extractKeyString(array $entry): ?string
    {
        foreach (['public_key_der_base64', 'der_base64', 'public_key', 'spki_base64', 'key', 'pem'] as $field) {
            if (isset($entry[$field]) && is_string($entry[$field]) && trim($entry[$field]) !== '') {
                return $entry[$field];
            }
        }

        return null;
    }

    /**
     * Validate a key identifier so it cannot inject code or control characters.
     */
    protected static function validateKeyId(string $keyId): string
    {
        $trimmed = trim($keyId);

        if ($trimmed === '' || ! preg_match('/^[A-Za-z0-9._:-]+$/', $trimmed)) {
            throw new InvalidArgumentException("Invalid key_id [{$keyId}].");
        }

        return $trimmed;
    }

    /**
     * Normalize PEM or raw Base64 SPKI DER into clean single-line Base64 DER.
     */
    protected static function normalizeDerBase64(string $rawKey, string $keyId): string
    {
        $cleaned = trim($rawKey);

        if (str_contains($cleaned, '-----BEGIN')) {
            $cleaned = preg_replace('/-----BEGIN [^-]+-----/', '', $cleaned) ?? $cleaned;
            $cleaned = preg_replace('/-----END [^-]+-----/', '', $cleaned) ?? $cleaned;
        }

        $cleaned = preg_replace('/\s+/', '', $cleaned) ?? '';

        if ($cleaned === '') {
            throw new InvalidArgumentException("Public key for [{$keyId}] is empty.");
        }

        $decoded = base64_decode($cleaned, true);

        if ($decoded === false || $decoded === '') {
            throw new InvalidArgumentException("Public key for [{$keyId}] is not valid Base64 DER.");
        }

        return base64_encode($decoded);
    }

    /**
     * Escape a string literal for Swift and Kotlin double-quoted strings.
     */
    protected static function escapeStringLiteral(string $value): string
    {
        return strtr($value, [
            '\\' => '\\\\',
            '"' => '\\"',
            '$' => '\\$',
            "\n" => '\\n',
            "\r" => '\\r',
        ]);
    }
}
