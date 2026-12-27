<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Scheduling\CronScript;
use PHPUnit\Framework\TestCase;

/**
 * The cron job of a host that takes PHP scripts alone: the command line of the PHP that answers the shop — never the
 * program a web server runs, which is no command line —, then the app's bin/cron.php, each by its whole path.
 */
final class CronScriptTest extends TestCase
{
    /** A PHP build's folder of programs, with its command line in it or not. */
    private string $bin;

    protected function setUp(): void
    {
        $this->bin = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'amobot-cron-' . bin2hex(random_bytes(6));
        mkdir($this->bin);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->bin) ?: [] as $name) {
            is_file($this->bin . DIRECTORY_SEPARATOR . $name) ? unlink($this->bin . DIRECTORY_SEPARATOR . $name) : null;
        }
        @rmdir($this->bin);
    }

    public function testTheCommandLineAndItsOwnServerAreTheProgramRunning(): void
    {
        foreach (['cli', 'cli-server'] as $sapi) {
            self::assertSame('/usr/bin/php8.3 ' . self::script('/home/shop/amobot'), (new CronScript('/home/shop/amobot', $sapi, '/usr/bin/php8.3', $this->bin))->command());
        }
    }

    public function testAWebServersPhpIsNamedByTheCommandLineOfItsBuild(): void
    {
        touch($this->bin . DIRECTORY_SEPARATOR . 'php');

        foreach (['fpm-fcgi' => '/opt/cpanel/ea-php83/root/usr/sbin/php-fpm', 'litespeed' => '/usr/local/bin/lsphp', 'cgi-fcgi' => '/usr/bin/php-cgi', 'apache2handler' => ''] as $sapi => $binary) {
            self::assertSame(
                $this->bin . DIRECTORY_SEPARATOR . 'php ' . self::script('/home/shop/amobot'),
                (new CronScript('/home/shop/amobot', $sapi, $binary, $this->bin))->command(),
                "{$sapi}: the program it runs is no command line",
            );
        }
        self::assertSame($this->bin . DIRECTORY_SEPARATOR . 'php ' . self::script('/home/shop/amobot'), (new CronScript('/home/shop/amobot', 'cli', '', $this->bin . '/'))->command(), 'a command line that does not say where it is');
    }

    /** Debian keeps every version's programs in one folder: its `php` there is whichever was chosen, perhaps another. */
    public function testWhereAFolderHoldsEveryVersionItIsTheOneNamedForThisVersion(): void
    {
        touch($this->bin . DIRECTORY_SEPARATOR . 'php');
        touch($this->bin . DIRECTORY_SEPARATOR . 'php8.1');
        self::assertSame($this->bin . DIRECTORY_SEPARATOR . 'php ' . self::script('/var/www/shop'), (new CronScript('/var/www/shop', 'fpm-fcgi', '/usr/sbin/php-fpm8.3', $this->bin, '8.3'))->command(), 'none named for it: the folder\'s own');

        touch($this->bin . DIRECTORY_SEPARATOR . 'php8.3');
        self::assertSame($this->bin . DIRECTORY_SEPARATOR . 'php8.3 ' . self::script('/var/www/shop'), (new CronScript('/var/www/shop', 'fpm-fcgi', '/usr/sbin/php-fpm8.3', $this->bin, '8.3'))->command());
        self::assertSame('/usr/bin/php8.4 ' . self::script('/var/www/shop'), (new CronScript('/var/www/shop', 'cli', '/usr/bin/php8.4', $this->bin, '8.3'))->command(), 'the command line is the program running, whatever stands beside it');
    }

    public function testWhereNoCommandLineIsSeenItIsTheHostsOwnPhp(): void
    {
        self::assertSame('php ' . self::script('/home/shop/amobot'), (new CronScript('/home/shop/amobot', 'fpm-fcgi', '/usr/sbin/php-fpm', $this->bin))->command(), 'none in the build\'s folder');
        self::assertSame('php ' . self::script('/home/shop/amobot'), (new CronScript('/home/shop/amobot', 'fpm-fcgi', '/usr/sbin/php-fpm', ''))->command(), 'a build that names no folder');

        mkdir($this->bin . DIRECTORY_SEPARATOR . 'php');
        try {
            self::assertSame('php ' . self::script('/home/shop/amobot'), (new CronScript('/home/shop/amobot', 'fpm-fcgi', '/usr/sbin/php-fpm', $this->bin))->command(), 'a folder of that name is no program');
        } finally {
            rmdir($this->bin . DIRECTORY_SEPARATOR . 'php');
        }
    }

    /** A cron job is the account's, and its files are: under a web server whose PHP is another user they would be closed to it. */
    public function testThereIsNoLineWhereThisPhpIsNotTheAppsOwner(): void
    {
        self::assertNull((new CronScript('/home/shop/amobot', 'apache2handler', '', $this->bin, '8.3', owned: false))->command());
        self::assertSame('php ' . self::script('/home/shop/amobot'), (new CronScript('/home/shop/amobot', 'apache2handler', '', $this->bin, '8.3', owned: true))->command());
        self::assertNotNull((new CronScript($this->bin))->command(), 'a folder this process made is its own (Files::processOwns())');
    }

    public function testThePathsAreWholeAndEachOneWord(): void
    {
        self::assertSame('/usr/bin/php ' . self::script('/home/shop/amobot'), (new CronScript('/home/shop/amobot/', 'cli', '/usr/bin/php', ''))->command(), 'no slash twice');
        self::assertSame(
            '"/opt/my php/bin/php" "' . self::script('/home/shop/my shop') . '"',
            (new CronScript('/home/shop/my shop', 'cli', '/opt/my php/bin/php', ''))->command(),
            'a space would cut a path in two',
        );
        self::assertStringEndsWith(strtr(CronScript::FILE, '/', DIRECTORY_SEPARATOR), (string) (new CronScript('/home/shop/amobot'))->command(), 'as this PHP itself runs');
    }

    /** The script's whole path under `$root`, as this system writes paths. */
    private static function script(string $root): string
    {
        return $root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'cron.php';
    }
}
