<?php

declare(strict_types=1);

namespace Tests\Unit\Imports\Sources;

use App\Modules\Imports\Sources\MySqlDialect;
use PHPUnit\Framework\TestCase;

/**
 * The other bot's database as MySqlDialect connects to it: an address that takes the connection and never speaks MySQL
 * (a web server's port, say) is given up on within the dialect's read timeout, never held for mysqlnd's own day — and
 * the setting it opens the connection under is put back after it.
 */
final class MySqlDialectTest extends TestCase
{
    /** What the test sets mysqlnd's read timeout to: far above the dialect's, so a dialect that keeps it is told. */
    private const FALLBACK = '20';

    private string|false $before = false;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_mysql') || ini_get('mysqlnd.net_read_timeout') === false) {
            self::markTestSkipped('pdo_mysql with mysqlnd is not loaded.');
        }
        $this->before = ini_set('mysqlnd.net_read_timeout', self::FALLBACK);
    }

    protected function tearDown(): void
    {
        if ($this->before !== false) {
            ini_set('mysqlnd.net_read_timeout', $this->before);
        }
    }

    /** What the name leads to is asked before anything is connected to (an address leads to itself, so no name is looked up here). */
    public function testAServerWhoseNameLeadsToALinkLocalAddressIsNotConnectedTo(): void
    {
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('link-local');

        (new MySqlDialect(readSeconds: 1))->connect(['host' => '169.254.169.254', 'port' => 80, 'database' => 'bot', 'username' => 'bot', 'password' => 'secret']);
    }

    public function testAServerThatNeverAnswersIsGivenUpOnWithinTheReadTimeout(): void
    {
        // Listening, never accepting: the system takes the connection, and nothing ever greets it.
        $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        self::assertNotFalse($server, $message);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        // Real time, on a real socket: a second, against eight for the slowest of machines.
        $started = microtime(true);
        try {
            (new MySqlDialect(readSeconds: 1))->connect(['host' => '127.0.0.1', 'port' => $port, 'database' => 'bot', 'username' => 'bot', 'password' => 'secret']);
            self::fail('A server that never greets is no connection.');
        } catch (\PDOException) {
        } finally {
            fclose($server);
        }

        self::assertLessThan(8, microtime(true) - $started, 'given up on in the dialect\'s second, not the setting\'s twenty');
        self::assertSame(self::FALLBACK, ini_get('mysqlnd.net_read_timeout'), 'the setting put back');
    }
}
