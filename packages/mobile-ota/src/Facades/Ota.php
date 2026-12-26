<?php

declare(strict_types=1);

namespace Nativephp\MobileOta\Facades;

use Illuminate\Support\Facades\Facade;
use Nativephp\MobileOta\Ota as OtaService;

/**
 * @method static bool isAvailable()
 * @method static array<string, mixed> check(array<string, mixed> $options = [])
 * @method static array<string, mixed> download(array<string, mixed> $options = [])
 * @method static array<string, mixed> apply(array<string, mixed> $options = [])
 * @method static array<string, mixed> rollback(array<string, mixed> $options = [])
 * @method static array<string, mixed> status()
 * @method static array<string, mixed> getStatus(array<string, mixed> $options = [])
 * @method static array<string, mixed> markBootHealthy()
 * @method static array<string, mixed> prompt(array<string, mixed> $options = [])
 * @method static array<string, mixed> silent(array<string, mixed> $options = [])
 * @method static array<string, mixed>|null onLaunch(array<string, mixed> $options = [])
 *
 * @see OtaService
 */
class Ota extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return OtaService::class;
    }
}
