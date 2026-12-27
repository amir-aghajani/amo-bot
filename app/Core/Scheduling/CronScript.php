<?php

declare(strict_types=1);

namespace App\Core\Scheduling;

use App\Core\Support\Files;

/**
 * The cron job that runs the scheduler as a PHP script alone — `<php> <the app>/bin/cron.php` —, for a host whose Cron
 * Jobs form refuses anything else ("Only PHP scripts are allowed in cron jobs"): no curl, nothing after the script, no
 * redirection. It carries no secret, and needs no cron token.
 *
 * A cron job is the account's own, and so are the files it makes. Where the PHP that answers the web is another user
 * (Apache's mod_php), there is no such line: what the job wrote the web could not read, nor the job what the web wrote —
 * such a host keeps to the cron address.
 */
final class CronScript
{
    /** The script, from the app's folder. */
    public const FILE = 'bin/cron.php';

    /** What stands for PHP where its command line could not be found: the host's own, whatever its version. */
    public const PHP = 'php';

    /**
     * @param string $root The app's folder
     * @param string $sapi How this PHP was started (PHP_SAPI)
     * @param string $binary The program that is running (PHP_BINARY)
     * @param string $bin The folder this PHP's programs were built for (PHP_BINDIR)
     * @param string $version This PHP's version as a program's name carries it: "8.3"
     * @param bool|null $owned Whether this PHP runs as the owner of the app's folder; asked of the folder when null
     */
    public function __construct(
        private readonly string $root,
        private readonly string $sapi = PHP_SAPI,
        private readonly string $binary = PHP_BINARY,
        private readonly string $bin = PHP_BINDIR,
        private readonly string $version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        private readonly ?bool $owned = null,
    ) {}

    /**
     * The line for the form's Command field: PHP's command line, then the script, each by its whole path; null where
     * this PHP is not the owner of the app's folder.
     */
    public function command(): ?string
    {
        if (!($this->owned ?? Files::processOwns($this->root))) {
            return null;
        }

        return self::word($this->php()) . ' ' . self::word(rtrim($this->root, '/\\') . DIRECTORY_SEPARATOR . strtr(self::FILE, '/', DIRECTORY_SEPARATOR));
    }

    /**
     * The command line of the PHP that answers this request, so the job runs the version the shop was set up on: a host
     * keeps several, and its plain `php` is often another. The command line itself, or its own server (`php -S`), is
     * the program running. FPM, LiteSpeed and CGI are other programs of the same build, whose command line stands in
     * that build's folder (cPanel's /opt/cpanel/ea-php83/root/usr/bin/php, CloudLinux's /opt/alt/php83/usr/bin/php) —
     * under its version's name first, where a system keeps every version in one folder and its `php` there is whichever
     * was chosen (Debian's /usr/bin/php8.3). Where none is seen (another layout, or open_basedir hides it), the host's
     * plain `php`.
     */
    private function php(): string
    {
        if (in_array($this->sapi, ['cli', 'cli-server'], true) && $this->binary !== '') {
            return $this->binary;
        }
        foreach ($this->bin === '' ? [] : [self::PHP . $this->version, self::PHP] as $name) {
            $php = rtrim($this->bin, '/\\') . DIRECTORY_SEPARATOR . $name;
            // Outside open_basedir the look itself is refused with a warning: that is "not seen".
            if (@is_file($php)) {
                return $php;
            }
        }

        return self::PHP;
    }

    /** A path as one word of a command: quoted where a space would cut it in two. */
    private static function word(string $path): string
    {
        return preg_match('/\s/', $path) === 1 ? '"' . $path . '"' : $path;
    }
}
