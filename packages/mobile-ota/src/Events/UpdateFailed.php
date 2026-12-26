<?php

declare(strict_types=1);

namespace Nativephp\MobileOta\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Nativephp\MobileOta\Events\Concerns\BroadcastsGlobally;

/**
 * Dispatched when an OTA check, verification, download, apply, or rollback fails.
 */
class UpdateFailed implements BroadcastsGlobally
{
    use Dispatchable;

    public function __construct(
        public string $stage = '',
        public string $message = '',
        public string $code = '',
        public string $releaseUuid = '',
    ) {}
}
