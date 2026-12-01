<?php

namespace FlagsPortal\Client\Facades;

use FlagsPortal\Client\FlagsClient;
use Illuminate\Support\Facades\Facade;

/**
 * @method static bool enabled(string $key, bool|null $default = null)
 * @method static bool disabled(string $key, bool|null $default = null)
 * @method static array all()
 * @method static array status()
 * @method static void refresh()
 * @method static array sync()
 * @method static void resolveRoleUsing(\Closure $resolver)
 *
 * @see FlagsClient
 */
class Flags extends Facade
{
    protected static function getFacadeAccessor()
    {
        return FlagsClient::class;
    }
}
