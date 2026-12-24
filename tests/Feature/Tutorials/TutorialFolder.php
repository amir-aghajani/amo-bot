<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Modules\Bots\CurrentBot;
use Illuminate\Database\Events\QueryExecuted;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * The tutorials' folder as the tests of a DatabaseTestCase look at it — what is in it, a stand-in for a file a row names —,
 * a file as a browser uploads one, and another request's write landing at the moment that matters (whileTheShopIsHeld()).
 */
trait TutorialFolder
{
    protected function tutorialsFolder(): string
    {
        return (string) $this->app()->container()->get('tutorials.path');
    }

    /** @return list<string> The name of every file in the tutorials' folder, any shop's and the temporary ones too, sorted */
    protected function keptFiles(): array
    {
        $folder = $this->tutorialsFolder();
        $files = [];
        foreach (is_dir($folder) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) : [] as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[] = $file->getFilename();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * A file of the current shop's in the folder, of a few bytes — its row says how large it is — under a name the shop
     * would make: its name as a row's `path` names it.
     */
    protected function standIn(string $extension): string
    {
        $shop = $this->tutorialsFolder() . '/' . CurrentBot::id();
        if (!is_dir($shop)) {
            mkdir($shop, 0o777, true);
        }
        $name = bin2hex(random_bytes(16)) . '.' . $extension;
        file_put_contents("{$shop}/{$name}", 'a stand-in');

        return CurrentBot::id() . '/' . $name;
    }

    /** A file as an upload hands it over, saying its size as it is. */
    protected function sent(string $name, string $bytes): UploadedFileInterface
    {
        return new UploadedFile((new StreamFactory())->createStream($bytes), $name, null, strlen($bytes));
    }

    /**
     * `$work` done while `$write` lands once, just as `$work` holds the shop's row (RowLocks::shop()'s select) — and, when
     * asked, only once `$when` says so —: the moment another request's write would have committed before it.
     *
     * @template T
     * @param \Closure(): T $work
     * @param (\Closure(): bool)|null $when
     * @return T
     */
    protected function whileTheShopIsHeld(\Closure $write, \Closure $work, ?\Closure $when = null): mixed
    {
        $done = false;

        try {
            return $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$done, $write, $when): void {
                if (!$done && preg_match('/^select "id" from "\w*bots" where "\w*bots"\."id" = \? limit 1\z/', $query->sql) === 1 && ($when === null || $when())) {
                    $done = true;
                    $write();
                }
            }, $work);
        } finally {
            self::assertTrue($done, 'the other write landed');
        }
    }
}
