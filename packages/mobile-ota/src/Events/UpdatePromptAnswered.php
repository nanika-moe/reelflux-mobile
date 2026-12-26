<?php

declare(strict_types=1);

namespace Nativephp\MobileOta\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Nativephp\MobileOta\Events\Concerns\BroadcastsGlobally;

/**
 * Dispatched when the user responds to a native OTA update confirmation prompt.
 */
class UpdatePromptAnswered implements BroadcastsGlobally
{
    use Dispatchable;

    public function __construct(
        public bool $accepted = false,
        public string $action = 'later',
        public string $releaseUuid = '',
        public string $releaseVersion = '',
        public string $id = '',
    ) {}
}
