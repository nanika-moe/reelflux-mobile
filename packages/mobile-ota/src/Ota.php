<?php

declare(strict_types=1);

namespace Nativephp\MobileOta;

/**
 * PHP bridge client for self-hosted S3/R2 signed over-the-air (OTA) updates.
 */
class Ota
{
    /**
     * Check whether the native OTA bridge functions are available on this runtime.
     */
    public function isAvailable(): bool
    {
        if (function_exists('nativephp_can')) {
            return nativephp_can('Ota.Check');
        }

        return function_exists('nativephp_call');
    }

    /**
     * Check for an available signed OTA release for the current shell fingerprint.
     *
     * @param  array{
     *     endpoint?: string,
     *     project?: string,
     *     arc?: string,
     *     fingerprint?: string,
     *     algorithm?: string,
     *     token?: string,
     *     current_release?: string,
     *     held_release?: string,
     *     shell_built_at?: string,
     * }  $options
     * @return array{
     *     available: bool,
     *     up_to_date: bool,
     *     verified?: bool,
     *     release_uuid?: string,
     *     release_version?: string,
     *     download_url?: string,
     *     sha256?: string,
     *     size?: int,
     *     commit?: string,
     *     published_at?: string,
     *     key_id?: string,
     *     signature?: string,
     *     project?: string,
     *     arc?: string,
     *     fingerprint?: string,
     *     algorithm?: string,
     *     reason?: string,
     *     status?: string,
     *     code?: string,
     *     message?: string,
     * }
     */
    public function check(array $options = []): array
    {
        return $this->call('Ota.Check', $this->withDefaults($options), [
            'available' => false,
            'up_to_date' => true,
            'reason' => 'native bridge unavailable',
        ]);
    }

    /**
     * Download, hash-verify, and signature-verify a release archive into updates/pending.zip.
     *
     * @param  array<string, mixed>  $options
     * @return array{
     *     downloaded: bool,
     *     verified?: bool,
     *     release_uuid?: string,
     *     release_version?: string,
     *     sha256?: string,
     *     size?: int,
     *     path?: string,
     *     reason?: string,
     *     status?: string,
     *     code?: string,
     *     message?: string,
     * }
     */
    public function download(array $options = []): array
    {
        $normalized = $this->normalizeReleaseOptions($options);

        return $this->call('Ota.Download', $this->withDefaults($normalized), [
            'downloaded' => false,
            'reason' => 'native bridge unavailable',
        ]);
    }

    /**
     * Finalize a staged OTA update and trigger a restart when supported by the platform.
     *
     * @param  array{restart?: bool}  $options
     * @return array{
     *     applied: bool,
     *     staged?: bool,
     *     requires_restart?: bool,
     *     release_uuid?: string,
     *     release_version?: string,
     *     reason?: string,
     *     status?: string,
     *     code?: string,
     *     message?: string,
     * }
     */
    public function apply(array $options = []): array
    {
        return $this->call('Ota.Apply', $options, [
            'applied' => false,
            'requires_restart' => false,
            'reason' => 'native bridge unavailable',
        ]);
    }

    /**
     * Discard staged or active OTA payloads so the device restores the bundled shell.
     *
     * @param  array{restart?: bool}  $options
     * @return array{
     *     rolled_back: bool,
     *     previous_release_uuid?: string,
     *     restored_release_uuid?: string,
     *     requires_restart?: bool,
     *     reason?: string,
     *     status?: string,
     *     code?: string,
     *     message?: string,
     * }
     */
    public function rollback(array $options = []): array
    {
        return $this->call('Ota.Rollback', $options, [
            'rolled_back' => false,
            'requires_restart' => false,
            'reason' => 'native bridge unavailable',
        ]);
    }

    /**
     * Retrieve the device's current OTA and shell identity status without network calls.
     *
     * @return array{
     *     platform?: string,
     *     shell_version?: string,
     *     shell_version_code?: string,
     *     shell_built_at?: string,
     *     shell_commit?: string,
     *     shell_fingerprint?: string,
     *     current_release_uuid?: string,
     *     current_release_version?: string,
     *     has_pending_update?: bool,
     *     pending_release_uuid?: string,
     *     pending_release_version?: string,
     *     pending_sha256?: string,
     *     pending_size?: int,
     *     can_rollback?: bool,
     *     trusted_key_ids?: list<string>,
     *     is_debug_bundle?: bool,
     *     available?: bool,
     *     reason?: string,
     * }
     */
    public function status(): array
    {
        return $this->getStatus();
    }

    /**
     * Retrieve the device's current OTA and shell identity status without network calls.
     *
     * @param  array{mark_healthy?: bool}  $options
     * @return array<string, mixed>
     */
    public function getStatus(array $options = []): array
    {
        return $this->call('Ota.GetStatus', $options, [
            'available' => false,
            'has_pending_update' => false,
            'can_rollback' => false,
            'reason' => 'native bridge unavailable',
        ]);
    }

    /**
     * Mark the current native OTA boot as healthy to reset crash-loop rollback tracking.
     *
     * @return array<string, mixed>
     */
    public function markBootHealthy(): array
    {
        return $this->getStatus(['mark_healthy' => true]);
    }

    /**
     * Present a native confirmation dialog for a verified OTA update.
     *
     * @param  array<string, mixed>  $options
     * @return array{
     *     prompted: bool,
     *     started?: bool,
     *     available?: bool,
     *     up_to_date?: bool,
     *     release_uuid?: string,
     *     release_version?: string,
     *     reason?: string,
     *     status?: string,
     *     code?: string,
     *     message?: string,
     * }
     */
    public function prompt(array $options = []): array
    {
        $normalized = $this->normalizeReleaseOptions($options);

        return $this->call('Ota.Prompt', $this->withDefaults($normalized), [
            'prompted' => false,
            'reason' => 'native bridge unavailable',
        ]);
    }

    /**
     * Check, verify, and download an OTA update silently in the background.
     *
     * @param  array{
     *     endpoint?: string,
     *     project?: string,
     *     arc?: string,
     *     fingerprint?: string,
     *     algorithm?: string,
     *     token?: string,
     *     current_release?: string,
     *     held_release?: string,
     *     shell_built_at?: string,
     *     auto_apply?: bool,
     *     async?: bool,
     * }  $options
     * @return array<string, mixed>
     */
    public function silent(array $options = []): array
    {
        return $this->call('Ota.Silent', $this->withDefaults($options), [
            'started' => false,
            'reason' => 'native bridge unavailable',
        ]);
    }

    /**
     * Trigger the configured automatic OTA launch workflow (`prompt` or `silent`).
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    public function onLaunch(array $options = []): ?array
    {
        $mode = strtolower(trim((string) ($this->resolveConfig('mode', 'NATIVEPHP_OTA_MODE', 'manual') ?? 'manual')));

        if (! in_array($mode, ['prompt', 'silent'], true)) {
            return null;
        }

        $endpoint = $this->resolveConfig('endpoint', 'NATIVEPHP_OTA_ENDPOINT');

        if ($endpoint === null || $endpoint === '') {
            return null;
        }

        if (! $this->isAvailable()) {
            return null;
        }

        $params = array_merge(['async' => true, 'once_per_process' => true], $options);

        return $mode === 'prompt'
            ? $this->prompt($params)
            : $this->silent($params);
    }

    /**
     * Normalize manifest-shaped and alias keys before sending to native bridge functions.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function normalizeReleaseOptions(array $options): array
    {
        if (isset($options['release']) && is_array($options['release'])) {
            $release = $options['release'];
            $options['release_uuid'] ??= $release['uuid'] ?? null;
            $options['release_version'] ??= $release['version'] ?? null;
            $options['sha256'] ??= $release['sha256'] ?? null;
            $options['size'] ??= $release['size'] ?? null;
            $options['commit'] ??= $release['commit'] ?? null;
            $options['published_at'] ??= $release['published_at'] ?? null;
            $options['key_id'] ??= $release['key_id'] ?? null;
            $options['signature'] ??= $release['signature'] ?? null;
            unset($options['release']);
        }

        if (! isset($options['download_url']) && isset($options['url']) && is_string($options['url'])) {
            $options['download_url'] = $options['url'];
        }

        if (! isset($options['fingerprint']) && isset($options['shell_fingerprint']) && is_string($options['shell_fingerprint'])) {
            $options['fingerprint'] = $options['shell_fingerprint'];
        }

        if (! isset($options['algorithm']) && isset($options['fingerprint_algorithm'])) {
            $options['algorithm'] = (string) $options['fingerprint_algorithm'];
        }

        return array_filter($options, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Merge configured OTA defaults without overwriting explicit per-call options.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function withDefaults(array $options): array
    {
        $defaults = [
            'endpoint' => $this->resolveConfig('endpoint', 'NATIVEPHP_OTA_ENDPOINT'),
            'project' => $this->resolveConfig('project', 'NATIVEPHP_OTA_PROJECT'),
            'arc' => $this->resolveConfig('arc', 'NATIVEPHP_OTA_ARC', 'production'),
            'fingerprint' => $this->resolveConfig('fingerprint', 'NATIVEPHP_OTA_FINGERPRINT'),
            'algorithm' => $this->resolveConfig('algorithm', 'NATIVEPHP_OTA_FINGERPRINT_ALGORITHM', '1'),
            'token' => $this->resolveConfig('token', 'NATIVEPHP_OTA_TOKEN'),
            'shell_built_at' => $this->resolveConfig('shell_built_at', 'NATIVEPHP_OTA_SHELL_BUILT_AT'),
        ];

        foreach ($defaults as $key => $value) {
            if (! array_key_exists($key, $options) && is_string($value) && trim($value) !== '') {
                $options[$key] = trim($value);
            }
        }

        return $options;
    }

    /**
     * Resolve an OTA configuration value from config/nativephp-ota.php, config/ota.php, config/nativephp.php, or env.
     */
    protected function resolveConfig(string $key, string $envKey, ?string $default = null): ?string
    {
        $candidates = [];

        if (function_exists('config')) {
            try {
                $candidates[] = config("nativephp-ota.{$key}");
                $candidates[] = config("ota.{$key}");
                $candidates[] = config("nativephp.ota.{$key}");
            } catch (\Throwable) {
                // Fall back to environment lookup when config repository is not booted.
            }
        }

        if (function_exists('env')) {
            $candidates[] = env($envKey);
        }

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }

            if (is_int($candidate) || is_float($candidate)) {
                return (string) $candidate;
            }
        }

        return $default;
    }

    /**
     * Invoke a native bridge function and decode its JSON response.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $fallback
     * @return array<string, mixed>
     */
    protected function call(string $method, array $params, array $fallback): array
    {
        if (! function_exists('nativephp_call')) {
            return $fallback;
        }

        $payload = json_encode($params, JSON_UNESCAPED_SLASHES);

        if ($payload === false) {
            return $fallback;
        }

        $raw = nativephp_call($method, $payload);

        if (! is_string($raw) || $raw === '') {
            return $fallback;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return $fallback;
        }

        if (($decoded['status'] ?? null) === 'error') {
            return $decoded;
        }

        if (array_key_exists('data', $decoded) && is_array($decoded['data'])) {
            return $decoded['data'];
        }

        return $decoded;
    }
}
