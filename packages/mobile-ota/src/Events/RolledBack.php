<?php

declare(strict_types=1);

namespace Nativephp\MobileOta\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Nativephp\MobileOta\Events\Concerns\BroadcastsGlobally;

/**
 * Dispatched when staged or active OTA payloads are cleared to restore the bundled shell.
 */
class RolledBack implements BroadcastsGlobally
{
    use Dispatchable;

    public function __construct(
        public string $previousReleaseUuid = '',
        public string $restoredReleaseUuid = '',
        public bool $requiresRestart = true,
    ) {}
}
