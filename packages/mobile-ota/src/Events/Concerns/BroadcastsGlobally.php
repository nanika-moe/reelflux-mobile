<?php

declare(strict_types=1);

namespace Nativephp\MobileOta\Events\Concerns;

use Native\Mobile\Events\Concerns\BroadcastsGlobally as CoreBroadcastsGlobally;

/**
 * Marker interface for OTA events broadcast across native screens and Laravel listeners.
 */
interface BroadcastsGlobally extends CoreBroadcastsGlobally {}
