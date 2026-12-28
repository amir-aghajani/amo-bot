<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\XPanel;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Providers\Drivers\XPanel\XPanelClient;
use App\Modules\Providers\Drivers\XPanel\XPanelDriver;
use App\Modules\Providers\Drivers\XPanel\XPanelNames;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\Support\PlainPersian;
use Tests\TestCase;

/**
 * The X-Panel connector's card and form: what an owner must know before selling on it — it gets no more fixes, among the
 * rest —, the panel's address without its pages, a token, the host customers connect to, the shared options but for the
 * links' prefix; every refusal at once; and a stored token kept only while the address stays on its host.
 */
final class XPanelDriverTest extends TestCase
{
    use PlainPersian;

    private const TOKEN = '1767000000ABCDEFGH1234567';

    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false];

    private const FORM = ['base_url' => 'https://xp.example:8082', 'auth_mode' => 'token', 'api_token' => self::TOKEN] + self::OPTIONS;

    public function testItsCardSaysWhatAnOwnerMustKnow(): void
    {
        $card = (new XPanelDriver())->describe()->toArray();

        self::assertSame(['x-panel', 'X-Panel'], [$card['key'], $card['label']]);
        self::assertStringContainsString('X-Panel', $card['description']);
        self::assertStringContainsString('حتی اصلاح امنیتی', $card['description'], 'its makers ended its updates');
        foreach ([
            'the versions it needs' => [XPanelClient::FLOOR],
            'SSH alone' => ['SSH', 'sing-box'],
            'the way there and who may use the token' => ['https', 'IP'],
            'no subscription link, and what to deliver instead' => ['تحویل سرویس', 'ssh://'],
            'a service ends at midnight' => ['نیمه‌شب', 'سه ساعت و نیم'],
            'a wait it cannot change' => ['اولین اتصال', 'از همان لحظه'],
            'a limit the owner can switch off' => ['multiuser', 'خاموش'],
            'usage is an estimate, which a metered plan is billed on' => ['تخمینی', 'پرداخت به ازای مصرف'],
            'the prefix of every account, and that it is the shop\'s' => ['لینوکس', XPanelNames::PREFIX, 'خودتان', '32', '29', 'root'],
            'sessions no cut ends' => ['Dropbear', 'وصل می‌ماند', 'حذف'],
            'a term that never starts' => ['اولین اتصال', 'هیچ‌وقت شروع نمی‌شود', 'Dropbear'],
        ] as $what => $words) {
            self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => array_filter($words, static fn(string $word): bool => !str_contains($note, $word)) === []), $what);
        }
        self::assertEquals((object) ['mark' => 'XP', 'vendor' => 'xpanel-cp', 'docs_url' => 'https://github.com/xpanel-cp/XPanel-SSH-User-Management', 'inbounds' => false, 'link_rotation' => true, 'configs' => true, 'credentials' => true, 'no_links' => (new XPanelDriver())->capabilities()->noLinks], $card['traits']);
        self::assertSame(['base_url', 'auth_mode', 'api_token', 'customer_host', 'verify_tls', 'timeout', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'), 'no login, and no prefix for links the panel does not have');
    }

    /** Each Latin word of the description and the notes set apart too; a field's description holds its own keys. */
    public function testItsWordsArePlainPersian(): void
    {
        $card = (new XPanelDriver())->describe()->toArray();
        foreach ([$card['description'], ...$card['notes']] as $words) {
            self::assertPlainPersian($words, $words);
            self::assertLatinSetApart($words, $words);
            self::assertSame(0, preg_match('/[،؛:][.،؛]/u', $words), $words);
        }
        foreach ($card['fields'] as $field) {
            self::assertPlainPersian(json_encode($field, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $field['name']);
        }
    }

    public function testWhatItClaims(): void
    {
        $abilities = (new XPanelDriver())->capabilities();

        self::assertSame([true, true, true, true, true, true], [$abilities->linkRotation, $abilities->ipLimit, $abilities->wholeDays, $abilities->configs, $abilities->credentials, $abilities->switches]);
        self::assertSame([false, false, false, false], [$abilities->inbounds, $abilities->oneInbound, $abilities->packages, $abilities->addDays]);
        self::assertNotNull($abilities->noLinks);
        self::assertSame(Delivery::Credentials, $abilities->delivery, 'a new server can sell: the panel has no link to hand over');
    }

    public function testANameIsALinuxAccountsAndNoneOfTheServersOwn(): void
    {
        $rule = XPanelNames::rule();
        self::assertSame(['xp_amir_1', 'xp_alireza-1', 'xp_' . str_repeat('a', 29), 'xp_4242_1', 'xp_ubuntu', 'xp_ali'], array_map($rule->fit(...), ['Amir_1', 'ali.reza-1', str_repeat('a', 40), '4242_1', 'ubuntu', 'xp_ali']), 'the shop\'s own names made to fit');
        foreach (['xp_a', 'xp_amir_1', 'xp_7up', 'xp_' . str_repeat('a', 29)] as $name) {
            self::assertSame([true, true, true], [$rule->allows($name), XPanelNames::isTheShops($name), XPanelNames::allows($name)], $name);
        }
        self::assertSame(['xp_g_1', 'xp_1', 'xp_'], array_map($rule->fit(...), ['groot_1', 'ROOT1', 'rorootot']), 'without the word the panel cannot count');
        self::assertSame([false, false], [$rule->allows('xp_groot'), XPanelNames::isTheShops('xp_groot')]);
        self::assertSame(29, $rule->room(), 'what a customer types, as the card says');
        // Users the panel has already: a call may name them, and none is made so.
        foreach (['a', 'amir_1', 'test_ali-reza_3', str_repeat('a', 32), 'groot_1', 'mysql_1', 'deploy'] as $name) {
            self::assertSame([false, false, true], [$rule->allows($name), XPanelNames::isTheShops($name), XPanelNames::allows($name)], $name);
        }
        foreach (['7up', '-a', '_a', 'Amir', 'xp_ a', 'xp_;id'] as $name) {
            self::assertSame([false, false], [$rule->allows($name), XPanelNames::allows($name)], $name);
        }
        foreach (['root', 'daemon', 'bin', 'sys', 'www-data', 'nobody', 'sshd', 'mysql', 'nginx', 'admin', 'sudo', 'videocall', 'systemd-resolve', 'ec2-user', 'git'] as $name) {
            self::assertFalse(XPanelNames::allows($name), $name);
        }
        self::assertSame([false, true], [XPanelNames::isSeen('groot_1'), XPanelNames::isSeen('amir_1')]);
    }

    public function testAServerKeepsItsTokenAndItsOptions(): void
    {
        self::assertSame([
            'base_url' => 'http://203.0.113.10:8081',
            'auth_mode' => 'token',
            'api_token' => self::TOKEN,
            'meta.customer_host' => 'ssh.example.com',
            'meta.verify_tls' => false,
            'meta.timeout' => 45,
            'proxy_enabled' => false,
        ], self::check(['base_url' => ' http://203.0.113.10:8081/ ', 'auth_mode' => 'token', 'api_token' => self::TOKEN, 'customer_host' => ' SSH.example.com ', 'verify_tls' => false, 'timeout' => '۴۵', 'proxy_enabled' => false]));
    }

    public function testTheCustomersHostIsAHostAndMayBeLeftOut(): void
    {
        foreach (['' => '', '۲۰۳.0.113.10' => '203.0.113.10', '[2001:db8::1]' => '2001:db8::1', 'ssh.example.com' => 'ssh.example.com'] as $typed => $kept) {
            self::assertSame($kept, self::check(['customer_host' => $typed] + self::FORM)['meta.customer_host']);
        }
        self::assertSame('', self::check(self::FORM)['meta.customer_host']);
        foreach (['https://ssh.example.com', 'ssh.example.com:22', 'ssh.example.com/x', 'a b', 'user@host', '203.0.113.300', 'ssh_host.example.com', str_repeat('a', 254)] as $host) {
            self::assertSame(['customer_host'], array_keys(self::errors(['customer_host' => $host] + self::FORM)), $host);
        }
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        self::assertEqualsCanonicalizing(['base_url', 'api_token', 'customer_host', 'timeout'], array_keys(self::errors(['base_url' => 'xp.example', 'auth_mode' => 'token', 'customer_host' => 'http://x', 'verify_tls' => true, 'timeout' => 1, 'proxy_enabled' => false])));
        self::assertSame(['auth_mode'], array_keys(self::errors(['auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw'] + self::FORM)), 'its web login is no way into its API');
        foreach (['short', self::TOKEN . '/user', 'with space ABCDEFGH12345'] as $token) {
            self::assertSame(['api_token'], array_keys(self::errors(['api_token' => $token] + self::FORM)), $token);
        }
    }

    public function testTheAddressIsThePanelsWithoutItsPages(): void
    {
        foreach (['https://xp.example:8082/cp', 'https://xp.example:8082/cp/login', 'https://xp.example:8082/api', 'https://xp.example:8082/login', 'https://admin:pw@xp.example:8082'] as $url) {
            self::assertSame(['base_url'], array_keys(self::errors(['base_url' => $url] + self::FORM)), $url);
        }
        self::assertSame('https://example.com/xp', self::check(['base_url' => 'https://example.com/xp'] + self::FORM)['base_url'], 'a reverse proxy\'s path');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function otherWays(): iterable
    {
        yield 'another host' => [['base_url' => 'https://evil.example:8082']];
        yield 'another port' => [['base_url' => 'https://xp.example:9000']];
        yield 'no TLS' => [['base_url' => 'http://xp.example:8082']];
        yield 'a proxy' => [['proxy_enabled' => true, 'proxy_host' => 'proxy.example.com', 'proxy_port' => 1080]];
        yield 'its certificate unchecked' => [['verify_tls' => false]];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('otherWays')]
    public function testAStoredTokenIsNeverSentAnotherWay(array $change): void
    {
        $kept = static fn(Field $field): mixed => ['base_url' => 'https://xp.example:8082', 'api_token' => self::TOKEN][$field->key] ?? null;
        $blank = ['api_token' => ''] + self::FORM;
        self::assertSame(self::TOKEN, self::check($blank, $kept)['api_token']);

        $errors = self::errors($change + $blank, $kept);
        self::assertSame(['api_token'], array_keys($errors));
        self::assertStringStartsWith(PanelConnection::MOVED, $errors['api_token'][0]);
    }

    /** The links carry the server's own field, else the host of the panel's address. */
    public function testItsClientsLinksGoToTheHostTheServerSays(): void
    {
        $this->app(); // registers the encrypter the Server casts need
        foreach ([
            '@xp.example:22' => ['https://xp.example:8082/p', []],
            '@ssh.example.com:22' => ['https://xp.example:8082', ['customer_host' => 'ssh.example.com']],
            '@[2001:db8::1]:22' => ['http://[2001:db8::1]:8081', ['customer_host' => '']],
        ] as $host => [$url, $meta]) {
            $panel = new FakePanel();
            $panel->raw(FakeXPanel::json([['username' => 'amir_1', 'password' => 'PASS2345', 'status' => 'active'], ['port_direct' => '22', 'port_tls' => '444', 'port_dropbear' => '', 'message' => 'success']]));
            $server = new Server(['driver' => 'x-panel', 'base_url' => $url, 'api_token' => self::TOKEN, 'meta' => $meta]);

            $configs = (new XPanelDriver())->connect($server, new PanelHttp($panel->client(), new NullLogger()))->configsOf('amir_1');
            self::assertCount(2, $configs);
            self::assertStringContainsString($host, $configs[0]);
        }
    }

    /**
     * The connector's form, checked: the values to keep by key.
     *
     * @param array<string, mixed> $input
     * @param (\Closure(Field<mixed>): mixed)|null $kept
     * @return array<string, mixed>
     */
    private static function check(array $input, ?\Closure $kept = null): array
    {
        return (new XPanelDriver())->describe()->form->check($input, $kept ?? static fn(): mixed => null);
    }

    /**
     * @param array<string, mixed> $input
     * @param (\Closure(Field<mixed>): mixed)|null $kept
     * @return array<string, list<string>>
     */
    private static function errors(array $input, ?\Closure $kept = null): array
    {
        try {
            self::check($input, $kept);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        self::fail('expected a ValidationException');
    }
}
