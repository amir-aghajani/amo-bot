<?php

declare(strict_types=1);

namespace Tests\Unit\Logging;

use App\Core\Logging\Redact;
use App\Core\Logging\RedactingLineFormatter;
use App\Core\Logging\StatementProcessor;
use Illuminate\Database\QueryException;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\PsrLogMessageProcessor;
use PHPUnit\Framework\TestCase;

/**
 * No secret reaches a log line or an error message: a bot token in Telegram's URLs (a transport error carries the
 * whole URL), a bare token, the webhook secret, the cron token and a payment callback's secret in a request's path.
 */
final class RedactTest extends TestCase
{
    private const TOKEN = '7123456789:AAH4b2-Vk9_xT0qLmNcZr8sYwE3fJdP1uGo';

    public function testTokensInTelegramsUrlsAndBareAreTakenOut(): void
    {
        self::assertSame(
            'Telegram request sendMessage failed: cURL error 6 for https://api.telegram.org/bot***/sendMessage',
            Redact::text('Telegram request sendMessage failed: cURL error 6 for https://api.telegram.org/bot4242:bot-token_A-b/sendMessage'),
        );
        self::assertSame('GET https://api.telegram.org/file/bot***/photos/1.jpg', Redact::text('GET https://api.telegram.org/file/bot' . self::TOKEN . '/photos/1.jpg'));
        self::assertSame('token ***', Redact::text('token ' . self::TOKEN));
    }

    public function testPathSecretsAreTakenOut(): void
    {
        self::assertSame('POST /webhooks/telegram/*** -> 500', Redact::text('POST /webhooks/telegram/9f8e7d6c5b4a -> 500'));
        self::assertSame('POST /webhooks/telegram/bot/7/*** -> 500', Redact::text('POST /webhooks/telegram/bot/7/a1b2c3d4 -> 500'));
        self::assertSame('GET /shop/cron/*** -> 500', Redact::text('GET /shop/cron/0123456789abcdef -> 500'));
        // An online payment's callback: its id stays, its secret goes — before a query, or in a whole address.
        self::assertSame('GET /payments/callback/12/***?Authority=A1&Status=OK', Redact::text('GET /payments/callback/12/0123456789abcdef0123456789abcdef01234567?Authority=A1&Status=OK'));
        self::assertSame('POST https://shop.example/payments/callback/12/*** -> 503', Redact::text('POST https://shop.example/payments/callback/12/0123456789abcdef0123456789abcdef01234567 -> 503'));
    }

    public function testAKeyAnAddressCarriesInItsQueryIsTakenOut(): void
    {
        self::assertSame(
            'The gateway is out of reach: cURL error 28 for https://api.gateway.example/v1/operations/5ee0?api_key=*** (timeout)',
            Redact::text('The gateway is out of reach: cURL error 28 for https://api.gateway.example/v1/operations/5ee0?api_key=Sk_9f8e-7d6c5b4a (timeout)'),
        );
        self::assertSame('GET /x?a=1&token=***&b=2', Redact::text('GET /x?a=1&token=abc123&b=2'));
        self::assertSame('GET /x?access_token=***&client-secret=***&x.api_key=***&password=***', Redact::text('GET /x?access_token=a1&client-secret=b2&x.api_key=c3&password=d4'), 'a longer name that ends in one');
        self::assertSame('GET /x?keys=1&monkey=2', Redact::text('GET /x?keys=1&monkey=2'), 'only a key of that name');
    }

    public function testAnAddresssLoginIsTakenOut(): void
    {
        self::assertSame('proxy socks5h://***@proxy.example.com:1080 refused', Redact::text('proxy socks5h://shop:s3cret%40pw@proxy.example.com:1080 refused'));
        self::assertSame('https://***@panel.example.com/base', Redact::text('https://admin:pw@panel.example.com/base'));
        self::assertSame('GET https://panel.example.com/a@b and mail@example.com', Redact::text('GET https://panel.example.com/a@b and mail@example.com'), 'an @ after the host, or in an address of mail, is no login');
    }

    public function testTheValuesOfAStatementTheDatabaseRefusedAreTakenOut(): void
    {
        $refused = self::refused('update `amo_subscriptions` set `subscription_url` = ?, `label` = ? where `id` = ?', ['https://panel.example/sub/s3cret', "it's) from `x` (", 7]);

        $said = 'SQLSTATE[22001]: Data too long for column \'label\' (Connection: mysql, Host: 127.0.0.1, Port: 3306, Database: shop; ';
        self::assertSame($said . 'update amo_subscriptions, values left out)', Redact::text($refused->getMessage()));
        self::assertSame($said . 'insert amo_users, values left out)', Redact::text(self::refused('insert into `amo_users` (`email`) values (?)', ['ali@example.com'])->getMessage()));
        self::assertSame($said . 'select amo_users, values left out)', Redact::text(self::refused('select * from "amo_users" where "email" = ?', ['ali@example.com'])->getMessage()));
        $table = self::refused('alter table `amo_users` add `x` int', [])->getMessage();
        self::assertSame($table, Redact::text($table), 'what an upgrade stopped at has no value in it');
    }

    /** The exception by its message, its class, its file and its trace; what is said after the message is not lost. */
    public function testARefusedStatementsValuesReachNoLogLine(): void
    {
        $refused = self::refused('update `amo_subscriptions` set `subscription_url` = ? where `id` = ?', ['https://panel.example/sub/s3cret', 7]);
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Subscription {id} was not moved: {message}; it is finished later', ['id' => 7, 'message' => $refused->getMessage(), 'exception' => new \RuntimeException('wrapped', 0, $refused)]);

        $line = (new RedactingLineFormatter(null, null, true, true, true))->format((new PsrLogMessageProcessor())((new StatementProcessor())($record)));

        self::assertStringNotContainsString('s3cret', $line);
        self::assertStringContainsString('; update amo_subscriptions, values left out); it is finished later', $line);
        self::assertStringContainsString('RedactTest.php:', $line, 'where it was thrown stays');
        self::assertStringContainsString('#0 ', $line);
    }

    /** @param list<int|string> $values */
    private static function refused(string $sql, array $values): QueryException
    {
        return new QueryException('mysql', $sql, $values, new \PDOException('SQLSTATE[22001]: Data too long for column \'label\''), ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'shop']);
    }

    public function testOrdinaryTextStays(): void
    {
        $text = 'Sync of server 3 at 2026-10-05 20:44:25 took 12:30 minutes; order #42 paid.';

        self::assertSame($text, Redact::text($text));
    }

    public function testControlCodesAViewerActsOnNeverReachALine(): void
    {
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Info, "a\e[31mb\u{009B}31mc\u{0085}d\u{202E}e «سلام» é");

        self::assertStringContainsString('a?[31mb?31mc?d?e «سلام» é', (new RedactingLineFormatter(null, null, true, true, true))->format($record));
    }

    public function testTheLogLineIsRedactedWholeExceptionsIncluded(): void
    {
        $previous = new \RuntimeException('cURL error 28 for https://api.telegram.org/bot' . self::TOKEN . '/getUpdates');
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Polling failed', ['exception' => new \RuntimeException('wrapped', 0, $previous)]);

        $line = (new RedactingLineFormatter(null, null, true, true, true))->format($record);

        self::assertStringNotContainsString(self::TOKEN, $line);
        self::assertStringContainsString('bot***/getUpdates', $line);
    }
}
