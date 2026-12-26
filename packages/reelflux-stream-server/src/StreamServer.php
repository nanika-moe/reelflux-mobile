<?php

namespace Reelflux\StreamServer;

class StreamServer
{
    /**
     * Register a stream with the on-device 127.0.0.1 loopback server.
     *
     * @param  array<string, mixed>  $config
     */
    public function prepareStream(string $url, array $config = [], bool $failClosed = false): ?string
    {
        $fallback = $failClosed ? null : $url;

        if (! function_exists('nativephp_call')) {
            return $fallback;
        }

        $payload = json_encode(array_merge(['url' => $url], $config), JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return $fallback;
        }

        $raw = nativephp_call('ReelfluxStreamServer.PrepareStream', $payload);
        if (! is_string($raw) || $raw === '') {
            return $fallback;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $fallback;
        }

        if (($decoded['success'] ?? null) === false || ($decoded['status'] ?? null) === 'error') {
            return $fallback;
        }

        $preparedUrl = isset($decoded['url']) && is_string($decoded['url']) ? trim($decoded['url']) : '';
        if ($preparedUrl === '') {
            return $fallback;
        }

        if ($failClosed && $preparedUrl === trim($url)) {
            return null;
        }

        return $preparedUrl;
    }

    public function clearStreams(): void
    {
        if (! function_exists('nativephp_call')) {
            return;
        }

        nativephp_call('ReelfluxStreamServer.ClearStreams', '{}');
    }
}
