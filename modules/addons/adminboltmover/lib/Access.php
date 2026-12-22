<?php

namespace AdminBolt\ServiceMover;

use WHMCS\Database\Capsule;

class Access
{
    public static function adminId(): int
    {
        return (int) ($_SESSION['adminid'] ?? 0);
    }

    /** A signed-in administrator whose role is ticked in the addon's Access Control. */
    public static function allowed(string $module): bool
    {
        $admin = self::adminId() > 0 ? Db::row('tbladmins', self::adminId()) : null;

        if(!$admin || !empty($admin['disabled']))
        {
            return false;
        }

        $access = Capsule::table('tbladdonmodules')->where('module', $module)->where('setting', 'access')->first();

        return $access !== null && in_array((string) $admin['roleid'], Db::ids($access->value), true);
    }
}
