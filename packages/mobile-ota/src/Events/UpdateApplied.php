<?php

declare(strict_types=1);

namespace Nativephp\MobileOta\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Nativephp\MobileOta\Events\Concerns\BroadcastsGlobally;

/**
 * Dispatched when a staged OTA update has been accepted for application.
 */
class UpdateApplied implements BroadcastsGlobally
{
    use Dispatchable;

    public function __construct(
        public string $releaseUuid = '',
        public string $releaseVersion = '',
        public bool $requiresRestart = true,
    ) {}
}
