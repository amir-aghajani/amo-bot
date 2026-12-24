<?php

declare(strict_types=1);

namespace App\Modules\Updates;

use App\Core\Support\Files;
use App\Modules\Updates\Exceptions\UpdateRefusedException;

/**
 * An install that died while it swapped the app's folders, some the release's and some still the old ones: together they
 * may answer nothing, the update screen neither. public/index.php finishes the swap before it loads the app, once the dead
 * install's flag is over; the shop is then held as after any cut install, its owner's next press running the upgrades.
 */
final class CutInstall
{
    /** Put what is left of the release in place, in the app's folder `$root`; whether anything was left. */
    public static function finish(string $root): bool
    {
        $workspace = new Workspace($root . '/storage/updates');
        $run = $workspace->run();
        if ($run === null || !$run->installing || $run->step !== UpdateStep::Install) {
            return false;
        }
        $release = $workspace->release($run->version);
        if (array_filter($run->paths, static fn(string $path): bool => file_exists("{$release}/{$path}")) === []) {
            return false;
        }
        try {
            $lock = $workspace->lock();
        } catch (UpdateRefusedException) {
            // Another request is at it.
            return true;
        }
        try {
            (new AppFolders($root, $workspace->previous()))->install($release, $run->paths);
            foreach (Files::in($root . '/storage/cache/routes', '.php', 'routes-') as $table) {
                Files::delete($table);
            }
            if (function_exists('opcache_reset') && Files::mayUseOpcache()) {
                opcache_reset();
            }
        } finally {
            $lock->release();
        }

        return true;
    }
}
