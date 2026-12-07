<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom;

use App\Modules\Providers\Drivers\Custom\Recipe\Absent;
use App\Modules\Providers\Drivers\Custom\Recipe\Values;
use App\Modules\Providers\Drivers\Custom\Templates;
use App\Modules\Providers\Drivers\Custom\Vars;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * A recipe's templates written with a request's values: a JSON body's placeholder alone typed, inside a longer string
 * text; "no limit" as zero, null or left out; a path's values URL-encoded, none empty or only dots, and kept to the
 * panel's address; a header without a line break; a term waiting for the first connection by the on-hold request, or a
 * deadline that far ahead.
 */
final class TemplatesTest extends TestCase
{
    private const NOW = '2026-12-07 10:00:00';
    private const GIB = 1024 ** 3;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testAPlaceholderAloneInAJsonStringIsItsTypedValue(): void
    {
        $vars = Vars::client(new ClientSpec('ali_1', 3 * self::GIB / 2, Expiry::at(new \DateTimeImmutable('2026-12-17 10:00:00 UTC')), 2, 42, 'note', true), new Values());
        $json = '{"username": "{{username}}", "bytes": "{{traffic_bytes}}", "gb": "{{traffic_gb}}", "expire": "{{expire_unix}}", "ms": "{{expire_unix_ms}}", "iso": "{{expire_iso}}", "date": "{{expire_date}}", "days": "{{expire_days}}", "ip": "{{ip_limit}}", "tg": "{{telegram_id}}", "on": "{{enabled}}", "status": "{{status}}", "note": "for {{username}}: {{traffic_gb}} GB", "proxies": {"vless": {}}, "list": []}';

        self::assertSame(
            ['username' => 'ali_1', 'bytes' => 1610612736, 'gb' => 1.5, 'expire' => 1797501600, 'ms' => 1797501600000, 'iso' => '2026-12-17T10:00:00Z', 'date' => '2026-12-17', 'days' => 10, 'ip' => 2, 'tg' => 42, 'on' => true, 'status' => 'active', 'note' => 'for ali_1: 1.5 GB', 'proxies' => ['vless' => []], 'list' => []],
            json_decode(Templates::json($json, $vars), true),
        );
        self::assertStringContainsString('"proxies":{"vless":{}}', Templates::json($json, $vars), 'an empty object stays an object');
    }

    public function testNoLimitIsSentAsZeroNullOrLeftOut(): void
    {
        $spec = new ClientSpec('ali_1', 0, Expiry::never(), telegramId: null);
        $json = '{"limit": "{{traffic_bytes}}", "expire": "{{expire_unix}}", "days": "{{expire_days}}", "both": ["{{traffic_gb}}", "x"], "text": "until {{expire_iso}}", "tg": "{{telegram_id}}"}';

        self::assertSame(['limit' => 0, 'expire' => 0, 'days' => 0, 'both' => [0, 'x'], 'text' => 'until 0', 'tg' => null], json_decode(Templates::json($json, Vars::client($spec, new Values())), true));
        self::assertSame(['limit' => null, 'expire' => null, 'days' => null, 'both' => [null, 'x'], 'text' => 'until ', 'tg' => null], json_decode(Templates::json($json, Vars::client($spec, new Values(Absent::Null, Absent::Null))), true));
        self::assertSame(['both' => ['x'], 'tg' => null], json_decode(Templates::json($json, Vars::client($spec, new Values(Absent::Omit, Absent::Omit))), true), 'every key holding one left out — a list item too');

        $omit = Vars::client($spec, new Values(Absent::Omit, Absent::Omit));
        self::assertNull(Templates::text('{{traffic_bytes}}', $omit), 'a parameter that is one alone is left out');
        self::assertSame('limit=', Templates::text('limit={{traffic_bytes}}', $omit));
    }

    public function testTheSwitchsWordIsTypedWhenItIsTrueFalseOrDigits(): void
    {
        $on = new ClientSpec('a', enabled: true);
        $off = new ClientSpec('a', enabled: false);

        self::assertSame(['s' => true, 't' => 'truex'], json_decode(Templates::json('{"s": "{{status}}", "t": "{{status}}x"}', Vars::client($on, new Values(on: 'true', off: 'false'))), true));
        self::assertSame(['s' => 0], json_decode(Templates::json('{"s": "{{status}}"}', Vars::client($off, new Values(on: '1', off: '0'))), true));
        self::assertSame(['s' => 'disabled', 'e' => false], json_decode(Templates::json('{"s": "{{status}}", "e": "{{enabled}}"}', Vars::client($off, new Values())), true));
        self::assertSame('status=false', Templates::text('status={{enabled}}', Vars::client($off, new Values())));
    }

    public function testATermFromTheFirstConnectionGoesByTheOnHoldRequestOrAsADeadlineThatFarAhead(): void
    {
        $spec = new ClientSpec('a', expiry: Expiry::afterFirstUse(30 * 86400 + 60));
        $json = '{"expire": "{{expire_unix}}", "hold": "{{on_hold_seconds}}", "days": "{{on_hold_days}}"}';

        self::assertSame(['expire' => 0, 'hold' => 2592060, 'days' => 31], json_decode(Templates::json($json, Vars::client($spec, new Values(), onHold: true)), true), 'its deadline none, its length rounded up to days');
        self::assertSame(['expire' => Carbon::now()->getTimestamp() + 2592060, 'hold' => 0, 'days' => 0], json_decode(Templates::json($json, Vars::client($spec, new Values())), true));
    }

    public function testDaysLeftAreRoundedUpAndNeverZero(): void
    {
        $soon = Vars::client(new ClientSpec('a', expiry: Expiry::at(new \DateTimeImmutable('2026-12-08 10:00:01 UTC'))), new Values());
        $past = Vars::client(new ClientSpec('a', expiry: Expiry::at(new \DateTimeImmutable('2026-12-01 10:00:00 UTC'))), new Values());

        self::assertSame('2', $soon->text('expire_days'));
        self::assertSame('1', $past->text('expire_days'), 'a deadline gone by is no "never ends"');
    }

    public function testAPathsValuesAreEncodedAndItStaysThePanelsAddress(): void
    {
        self::assertSame('/api/user/a%2Fb%20c', Templates::path('/api/user/{{username}}', Vars::named('a/b c')));
        self::assertSame('/api/user/a.b', Templates::path('/api/user/{{username}}', Vars::named('a.b')));
        self::assertSame('/api/user/7', Templates::path('/api/user/{{id}}', Vars::named('a', 7)));
        self::assertSame('/api/user/0', Templates::path('/api/user/{{id}}', Vars::named('a', 0)));

        // A value that came out empty or only dots would reach another path of the panel: the users' collection, its parent.
        foreach ([['/api/user/{{id}}', Vars::named('a', null)], ['/api/user/{{id}}/x', Vars::named('a', '')], ['/api/user/{{username}}/x', Vars::named('..')], ['/api/user/{{username}}', Vars::named('.')], ['/api/user/x{{id}}', Vars::named('a', null)]] as [$template, $vars]) {
            try {
                Templates::path($template, $vars);
                self::fail("{$template} was written");
            } catch (\UnexpectedValueException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAPlaceholderAloneIsTheWholeOfItsString(): void
    {
        self::assertSame(['u' => "ali\n", 'n' => 'ali'], json_decode(Templates::json('{"u": "{{username}}\n", "n": "{{username}}"}', Vars::named('ali')), true), 'a line break after it is kept');

        $omit = Vars::client(new ClientSpec('ali_1', 0), new Values(Absent::Omit));
        self::assertSame("0\n", Templates::text("{{traffic_bytes}}\n", Vars::client(new ClientSpec('ali_1', 0), new Values())));
        self::assertSame("\n", Templates::text("{{traffic_bytes}}\n", $omit), 'not one placeholder alone: written, not left out');
    }

    public function testAHeaderNeverHoldsALineBreak(): void
    {
        self::assertSame('Bearer abc', Templates::line('Bearer {{token}}', Vars::token('abc')));

        $this->expectException(\UnexpectedValueException::class);
        Templates::line('{{comment}}', Vars::client(new ClientSpec('a', comment: "one\r\nX-Evil: 1"), new Values()));
    }

    public function testEveryRequestGetsItsOwnUuidAndRandom(): void
    {
        $one = Vars::panel();
        $two = Vars::panel();

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Vars::named('a')->text('uuid'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $one->text('random'));
        self::assertNotSame($one->text('random'), $two->text('random'));
        self::assertSame((string) Carbon::now()->getTimestamp(), $one->text('now_unix'));
        self::assertSame('••••', Vars::login('admin', 'secret')->masked()->text('password'));
        self::assertSame('admin', Vars::login('admin', 'secret')->masked()->text('username'));
    }

    public function testTheAllowedPlaceholdersFollowTheRequest(): void
    {
        self::assertNotContains('id', Templates::allowed('create'));
        self::assertContains('id', Templates::allowed('update'));
        self::assertSame(['username', 'uuid', 'random', 'now_unix'], Templates::allowed('get'));
        self::assertSame(['random', 'now_unix'], Templates::allowed('list'));
        self::assertContains('password', Templates::allowed('login'));
        self::assertNotContains('password', Templates::allowed('update'));
    }
}
