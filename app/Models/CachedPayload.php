<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CachedPayload extends Model
{
    protected $primaryKey = 'cache_key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'cache_key',
        'payload',
        'expires_at_ms',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at_ms' => 'integer',
        ];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $resolver
     * @return T
     */
    public static function rememberJson(string $key, int $ttlSeconds, callable $resolver): mixed
    {
        $nowMs = (int) round(microtime(true) * 1000);
        $hit = static::query()->find($key);

        if ($hit !== null && $hit->expires_at_ms > $nowMs) {
            $decoded = json_decode($hit->payload, true);
            if ($decoded !== null || trim($hit->payload) === 'null') {
                return $decoded;
            }
        }

        $fresh = $resolver();
        $encoded = json_encode($fresh, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($encoded !== false && $ttlSeconds > 0) {
            static::query()->updateOrCreate(
                ['cache_key' => $key],
                [
                    'payload' => $encoded,
                    'expires_at_ms' => $nowMs + ($ttlSeconds * 1000),
                ],
            );
        }

        return $fresh;
    }
}
