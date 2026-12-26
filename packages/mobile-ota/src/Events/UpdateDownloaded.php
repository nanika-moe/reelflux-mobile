<?php

declare(strict_types=1);

namespace Nativephp\MobileOta\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Nativephp\MobileOta\Events\Concerns\BroadcastsGlobally;

/**
 * Dispatched after an OTA payload is downloaded, verified, and atomically staged as pending.zip.
 */
class UpdateDownloaded implements BroadcastsGlobally
{
    use Dispatchable;

    public function __construct(
        public string $releaseUuid = '',
        public string $releaseVersion = '',
        public string $sha256 = '',
        public int $size = 0,
        public string $path = '',
    ) {}
}
