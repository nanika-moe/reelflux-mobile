<?php

declare(strict_types=1);

namespace Nativephp\MobileOta\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Nativephp\MobileOta\Events\Concerns\BroadcastsGlobally;

/**
 * Dispatched when a verified OTA release newer than the device's current release is available.
 */
class UpdateAvailable implements BroadcastsGlobally
{
    use Dispatchable;

    public function __construct(
        public string $releaseUuid = '',
        public string $releaseVersion = '',
        public string $downloadUrl = '',
        public string $sha256 = '',
        public int $size = 0,
        public string $commit = '',
        public string $publishedAt = '',
        public string $keyId = '',
        public string $signature = '',
        public string $arc = '',
        public string $project = '',
        public string $fingerprint = '',
        public string $algorithm = '1',
    ) {}
}
