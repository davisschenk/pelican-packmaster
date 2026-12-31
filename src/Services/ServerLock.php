<?php

namespace Cosmii02\ModpackManager\Services;

use App\Models\Server;

/**
 * Servers whose pack is managed outside the panel (e.g. by a declarative
 * config), which would undo or fight anything installed from here.
 */
class ServerLock
{
    public static function isLocked(Server $server): bool
    {
        return $server->external_id !== null
            && in_array($server->external_id, config('packmaster.locked_servers', []), true);
    }
}
