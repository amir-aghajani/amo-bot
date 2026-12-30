<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Settings\Models\Setting;
use cebe\openapi\spec\Schema;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeBscNodes;
use Tests\Support\FakePanel;

/**
 * An address the owner types is one the shop's server then calls — a panel's, the tgju server's, IPPanel's, the Bot
 * API's, a BNB Smart Chain node's. At each of those doors: only an http(s) address with a host is one, whatever dress another comes in, and
 * nothing is called for a refused one; what answers there sends the shop nowhere else, the credentials with it; and a
 * kept secret goes to the very origin it was given for, a look-alike of it being another server. (A private address is
 * taken on purpose: a panel often lives on one; a link-local one never. Paths and values of a «پنل سفارشی» recipe: CustomPanelDetectTest,
 * Unit\Providers\Custom.)
 */
final class TypedAddressesTest extends HttpTestCase
{
    private const TOKEN = '123456789:AAF' . 'yyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyy';

    private const QUERY = 'https://panel.example?to=x';

    private FakePanel $outside;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
        $this->configFile(['APP_KEY' => 'base64:x', 'APP_URL' => 'http://localhost', 'TELEGRAM_BOT_TOKEN' => '', 'TELEGRAM_API_URL' => 'https://api.telegram.org']);
        $this->telegram();
        $this->outside = $this->panelHttp();
    }

    /** @return iterable<string, array{string}> */
    public static function noAddresses(): iterable
    {
        yield 'a file of the server\'s' => ['file:///etc/passwd'];
        yield 'another protocol' => ['ftp://panel.example'];
        yield 'gopher, which speaks any protocol' => ['gopher://127.0.0.1:6379/_FLUSHALL'];
        yield 'dict' => ['dict://127.0.0.1:11211/stats'];
        yield 'PHP\'s own wrapper' => ['php://filter/resource=config.php'];
        yield 'a wrapper before http' => ['compress.zlib://http://panel.example'];
        yield 'data' => ['data:text/plain,x'];
        yield 'a script' => ['javascript:alert(1)'];
        yield 'no scheme' => ['panel.example'];
        yield 'the scheme of the page' => ['//panel.example'];
        yield 'no host' => ['https://'];
        yield 'a path in the host\'s place' => ['https:///etc/passwd'];
        yield 'no slashes' => ['https:panel.example'];
        yield 'one slash' => ['https:/panel.example'];
        yield 'a login' => ['https://user:pass@panel.example'];
        yield 'a host as a login' => ['https://panel.example@evil.example'];
        yield 'a host as a login behind a backslash' => ['https://panel.example\\@evil.example'];
        yield 'a blank login' => ['https://@panel.example'];
        yield 'a header after a line break' => ["https://panel.example\r\nX-Evil: 1"];
        yield 'a zero byte' => ["https://panel.example\0.evil.example"];
        yield 'a tab' => ["https://panel\t.example"];
        yield 'a space' => ['https://panel .example'];
        yield 'a query' => [self::QUERY];
        yield 'a fragment' => ['https://panel.example#x'];
        yield 'a port no host has' => ['https://panel.example:99999'];
        yield 'two ports' => ['https://panel.example:2053:443'];
        yield 'an IPv6 address without its brackets' => ['https://2001:db8::1:2053'];
        yield 'a bracket never closed' => ['https://[::1'];
        yield 'brackets around what is no address' => ['https://[panel.example]'];
        yield 'a backslash in the host' => ['https://panel.example\\.evil.example'];
        // Link-local: a cloud host's metadata, its keys among it (every form of one: Unit\Http\LinkLocalTest).
        yield 'a cloud host\'s own address' => ['http://169.254.169.254'];
        yield 'the same, in one number' => ['http://2852039166/latest'];
        yield 'an IPv6 address of the link' => ['http://[fe80::1]:8080'];
    }

    #[DataProvider('noAddresses')]
    public function testWhatIsNoWebAddressIsRefusedAtEveryDoorAndNothingIsCalled(string $typed): void
    {
        $server = $this->panelServer();
        $method = $this->decode($this->postJson('/api/admin/payment-methods', self::bscMethod()))['method']['id'];
        $doors = [
            'a new server' => ['base_url', $this->postJson('/api/admin/servers', ['base_url' => $typed] + self::server())],
            'a server tried' => ['base_url', $this->postJson('/api/admin/servers/test', ['base_url' => $typed] + self::server())],
            'a server edited' => ['base_url', $this->putJson("/api/admin/servers/{$server->id}", ['base_url' => $typed] + self::server())],
            'its links\' prefix' => ['subscription_url', $this->postJson('/api/admin/servers', ['subscription_url' => $typed] + self::server())],
            'tgju\'s server' => ['sources.tgju.base_url', $this->patchJson('/api/admin/rates/settings', ['sources' => ['tgju' => ['base_url' => $typed]]])],
            'tgju\'s server tried' => ['values.base_url', $this->postJson('/api/admin/rates/test', ['source' => 'tgju', 'values' => ['base_url' => $typed]])],
            'a panel of one\'s own, its description looked for' => ['base_url', $this->postJson('/api/admin/servers/custom/detect', ['source' => 'address'] + array_diff_key(self::custom($typed), ['recipe' => 0]))],
            'one of its requests tried' => ['base_url', $this->postJson('/api/admin/servers/custom/try', ['request' => 'get', 'user' => 'ali'] + self::custom($typed))],
            'its full test' => ['base_url', $this->postJson('/api/admin/servers/custom/trial', self::custom($typed))],
            'IPPanel\'s server' => ['api_url', $this->putJson('/api/admin/settings/config/sms', ['driver' => 'ippanel', 'api_key' => 'abcdefghijklmnop', 'from' => '3000505', 'pattern' => 'abc123', 'variable' => 'code', 'api_url' => $typed, 'agents' => false])],
            'the Bot API' => ['api_url', $this->putJson('/api/admin/settings/config/telegram', self::botApi($typed))],
            'the shop\'s website' => ['url', $this->patchJson('/api/admin/website', ['url' => $typed])],
            'the site itself' => ['url', $this->putJson('/api/admin/settings/config/app', ['name' => 'AmoBot', 'url' => $typed, 'debug' => false, 'timezone' => 'UTC'])],
        ];
        // A node of the owner's own on BNB Smart Chain: https alone, and a query is its provider's way to carry a key.
        if ($typed !== self::QUERY) {
            $doors += [
                'a node of one\'s own' => ['node_url', $this->postJson('/api/admin/payment-methods', ['node_url' => $typed] + self::bscMethod())],
                'a node of one\'s own, on a method kept' => ['node_url', $this->putJson("/api/admin/payment-methods/{$method}", ['node_url' => $typed] + array_diff_key(self::bscMethod(), ['driver' => 0]))],
            ];
        }
        foreach ($doors as $door => [$field, $response]) {
            self::assertSame(422, $response->getStatusCode(), "{$door}: " . $response->getBody());
            self::assertArrayHasKey($field, $this->decode($response)['errors'] ?? [], "{$door}: " . $response->getBody());
        }

        self::assertSame([[], []], [$this->outside->calls(), $this->telegram()->calls()], 'nothing called');
        self::assertSame('https://de-1.example:2053/base', $server->refresh()->base_url);
        self::assertSame(1, $server::query()->count(), 'no server made');
        self::assertSame(1, PaymentMethod::query()->where('driver', 'bscchain')->count(), 'no method made');
        self::assertSame('', PaymentMethod::query()->findOrFail($method)->config['node_url'] ?? '', 'no node kept');
        self::assertSame(0, Setting::query()->where('key', RateSettings::KEY)->count());
    }

    /** An address the panels take that is not tried above is one a browser opens, never the shop's server. */
    public function testEveryAddressThePanelsTakeIsTriedAboveOrNeverCalled(): void
    {
        $taken = [];
        foreach (self::apiDescription()->paths as $path => $item) {
            if (preg_match('~^/api/(?:admin|\{panel\})/~', (string) $path) !== 1) {
                continue;
            }
            foreach ($item->getOperations() as $operation) {
                foreach ($operation->requestBody->content ?? [] as $content) {
                    foreach (self::addressesIn($content->schema) as $field) {
                        $taken[] = preg_replace('~^/api/(?:admin|\{panel\})~', '', (string) $path) . " {$field}";
                    }
                }
            }
        }

        self::assertEqualsCanonicalizing([
            // Tried above: `sources.tgju.base_url` and the rates' test are maps of a source's own fields.
            '/servers base_url', '/servers subscription_url', '/servers/test base_url', '/servers/test subscription_url', '/servers/{id} base_url', '/servers/{id} subscription_url',
            '/servers/custom/detect base_url', '/servers/custom/detect subscription_url', '/servers/custom/try base_url', '/servers/custom/try subscription_url', '/servers/custom/trial base_url', '/servers/custom/trial subscription_url',
            '/settings/config/{group} url', '/settings/config/{group} api_url', '/website url', '/payment-methods node_url', '/payment-methods/{id} node_url',
            // Shown to a customer, who opens it themselves: held to its scheme by the tutorials' and the mini app's own tests.
            '/tutorials/guides links[].url', '/tutorials/guides import_url', '/tutorials/guides/{id} links[].url', '/tutorials/guides/{id} import_url', '/tutorials/guides/{id}/media url', '/tutorials/media/{id} url',
            '/mini-app announcement_url',
        ], array_values(array_unique($taken)), 'an address the shop\'s server may call: try it at its door above; one it only shows: name it here');
    }

    /** A name that leads to a link-local address passes a form; what answers there is read by nobody. */
    public function testWhatAnswersWhereANameLeadsToTheHostsOwnAddressIsNeverShown(): void
    {
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler(static function (RequestInterface $request, array $options): PromiseInterface {
            $response = new Response(200, [], '{"keys": "the-hosts-own-keys"}');
            $options['on_stats'](new TransferStats($request, $response, 0.1, null, ['primary_ip' => '169.254.169.254']));

            return new FulfilledPromise($response);
        });

        $tried = $this->postJson('/api/admin/servers/custom/try', ['request' => 'get', 'user' => 'ali'] + self::custom('http://metadata.example'));
        self::assertStringNotContainsString('the-hosts-own-keys', (string) $tried->getBody());
        self::assertStringContainsString('آدرس پنل این سرور درست نیست', (string) json_encode($this->decode($tried), JSON_UNESCAPED_UNICODE));

        $rates = $this->postJson('/api/admin/rates/test', ['source' => 'tgju', 'values' => ['base_url' => 'http://metadata.example']]);
        self::assertStringNotContainsString('the-hosts-own-keys', (string) $rates->getBody());
        self::assertNotNull($this->decode($rates)['test']['error'] ?? null, (string) $rates->getBody());
    }

    /** @return iterable<string, array{int, string}> */
    public static function redirects(): iterable
    {
        yield 'a cloud host\'s own address' => [302, 'http://169.254.169.254/latest/meta-data/'];
        yield 'this machine' => [301, 'http://127.0.0.1:6379/'];
        yield 'this machine, in one number' => [303, 'http://2130706433/'];
        yield 'another host, the method and the body kept' => [307, 'https://evil.example/collect'];
        yield 'the same host in the clear' => [308, 'http://panel.example/base/'];
        yield 'no scheme' => [302, '//evil.example/collect'];
    }

    #[DataProvider('redirects')]
    public function testARedirectIsFollowedNowhereAtAnyDoor(int $status, string $to): void
    {
        $away = array_fill(0, 12, new Response($status, ['Location' => $to]));

        $this->outside->raw(...$away);
        $probe = $this->postJson('/api/admin/servers/test', self::server());
        self::assertSame([200, false], [$probe->getStatusCode(), $this->decode($probe)['probe']['ok'] ?? null], (string) $probe->getBody());
        $login = $this->postJson('/api/admin/servers/test', ['auth_mode' => 'password', 'username' => 'admin', 'password' => 'the password'] + self::server());
        self::assertFalse($this->decode($login)['probe']['ok'] ?? null, (string) $login->getBody());
        $this->assertCalledOnly('panel.example');

        $this->outside->reset();
        $rates = $this->postJson('/api/admin/rates/test', ['source' => 'tgju', 'values' => ['base_url' => 'https://prices.example']]);
        self::assertNotNull($this->decode($rates)['test']['error'] ?? null, (string) $rates->getBody());
        $this->assertCalledOnly('prices.example');
    }

    /** @return iterable<string, array{string}> Addresses of another server than https://de-1.example:2053, the kept one's */
    public static function lookAlikes(): iterable
    {
        yield 'a dot at the end' => ['https://de-1.example.:2053/base'];
        yield 'in the clear' => ['http://de-1.example:2053/base'];
        yield 'its scheme\'s own port' => ['https://de-1.example/base'];
        yield 'a port that begins as its own' => ['https://de-1.example:20530/base'];
        yield 'its name as another\'s sub-domain' => ['https://de-1.example.evil.example:2053/base'];
        yield 'the same, its dot encoded' => ['https://de-1.example%2eevil.example:2053/base'];
        yield 'a name that ends as its own' => ['https://xde-1.example:2053/base'];
        yield 'a Cyrillic letter in it' => ["https://d\u{0435}-1.example:2053/base"];
        yield 'a character that shows nothing' => ["https://de-1.example\u{200B}:2053/base"];
        yield 'a backslash after it' => ['https://de-1.example\\.evil.example:2053/base'];
        yield 'two ports' => ['https://de-1.example:2053:443/base'];
        yield 'the address it may be on' => ['https://127.0.0.1:2053/base'];
    }

    #[DataProvider('lookAlikes')]
    public function testAKeptTokenOrPasswordIsNeverSentToALookAlikeOfItsPanel(string $address): void
    {
        $login = ['auth_mode' => 'password', 'username' => 'admin', 'password' => ''];
        foreach ([
            'api_token' => [$this->panelServer(), ['api_token' => '']],
            'password' => [$this->panelServer('DE-2', ['base_url' => 'https://de-1.example:2053/base', 'api_token' => null, 'username' => 'admin', 'password' => 'the password']), $login],
        ] as $secret => [$server, $blank]) {
            $form = $blank + ['name' => $server->name, 'base_url' => $address] + self::server();

            $tried = $this->postJson('/api/admin/servers/test', ['id' => $server->id] + $form);
            $saved = $this->putJson("/api/admin/servers/{$server->id}", $form);

            foreach (['tried' => $tried, 'saved' => $saved] as $how => $response) {
                self::assertSame(422, $response->getStatusCode(), "{$secret}, {$how}: " . $response->getBody());
                self::assertNotSame([], array_intersect([$secret, 'base_url'], array_keys($this->decode($response)['errors'])), "{$secret}, {$how}: typed again, or no address");
            }
            self::assertSame('https://de-1.example:2053/base', $server->refresh()->base_url);
        }

        self::assertSame([], $this->outside->calls(), 'nothing sent there');
    }

    /** The other half of the rule: the same server, however it is written, asks for nothing again. */
    public function testTheSamePanelWrittenAnotherWayKeepsItsToken(): void
    {
        $server = $this->panelServer();
        $this->outside->obliging = true;

        foreach (['HTTPS://DE-1.Example:2053/base', 'https://de-1.example:۲۰۵۳/base', ' https://de-1.example:2053/other/ '] as $address) {
            $saved = $this->putJson("/api/admin/servers/{$server->id}", ['base_url' => $address, 'api_token' => ''] + self::server());

            self::assertSame(200, $saved->getStatusCode(), $address . ': ' . $saved->getBody());
            self::assertSame('tok-1', $server->refresh()->api_token, $address);
        }
    }

    /** The token, or a login, of a server's form is asked again when the way to its panel changes: a proxy could read it. */
    public function testAKeptTokenGoesNoOtherWayThanTheOneItWasGivenFor(): void
    {
        $server = $this->panelServer(overrides: ['meta' => ['verify_tls' => true, 'timeout' => 30]]);
        foreach ([
            'its certificate no longer checked' => ['verify_tls' => false],
            'through a proxy' => ['proxy_enabled' => true, 'proxy_host' => 'proxy.example', 'proxy_port' => '1080'],
        ] as $way => $changed) {
            $form = $changed + ['base_url' => 'https://de-1.example:2053/base', 'api_token' => ''] + self::server();
            foreach ([$this->postJson('/api/admin/servers/test', ['id' => $server->id] + $form), $this->putJson("/api/admin/servers/{$server->id}", $form)] as $response) {
                self::assertSame([422, ['api_token']], [$response->getStatusCode(), array_keys($this->decode($response)['errors'] ?? [])], $way);
            }
        }

        self::assertSame([], $this->outside->calls());
    }

    /** Every call so far went to this host, over https, and there was one. */
    private function assertCalledOnly(string $host): void
    {
        self::assertNotSame([], $this->outside->history, 'the typed address was asked');
        foreach ($this->outside->history as $call) {
            self::assertSame("https://{$host}", "{$call['request']->getUri()->getScheme()}://{$call['request']->getUri()->getHost()}", 'only the address typed');
        }
    }

    /** @return array<string, mixed> A 3X-UI server's form with an API token, as the screen sends it */
    private static function server(): array
    {
        return ['driver' => '3x-ui', 'name' => 'DE-1', 'base_url' => 'https://panel.example/base', 'auth_mode' => 'token', 'api_token' => 'tok-1', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }

    /** @return array<string, mixed> A BNB Smart Chain method's form with no node of the owner's own */
    private static function bscMethod(): array
    {
        return ['driver' => 'bscchain', 'label' => 'تتر', 'enabled' => true, 'address' => FakeBscNodes::TYPED];
    }

    /** @return array<string, mixed> A «پنل سفارشی» server's form, its recipe Marzban's */
    private static function custom(string $address): array
    {
        return ['driver' => 'custom', 'name' => 'Custom', 'base_url' => $address, 'username' => 'admin', 'password' => 'the password', 'recipe' => json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/custom-panel-marzban.json'), true), 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true, 'delivery' => 'subscription'];
    }

    /** @return list<string> The fields of a request's schema that hold an address, each by its way there */
    private static function addressesIn(mixed $schema, string $at = ''): array
    {
        self::assertInstanceOf(Schema::class, $schema);
        $found = [];
        foreach ([...$schema->allOf ?? [], ...$schema->oneOf ?? [], ...$schema->anyOf ?? []] as $part) {
            $found = [...$found, ...self::addressesIn($part, $at)];
        }
        if ($schema->items !== null) {
            $found = [...$found, ...self::addressesIn($schema->items, "{$at}[]")];
        }
        foreach ($schema->properties as $name => $property) {
            $field = ltrim("{$at}.{$name}", '.');
            $found = [...$found, ...(preg_match('/(?:^|_)(?:url|uri|endpoint)\z/', (string) $name) === 1 && $property instanceof Schema && $property->type !== 'boolean' ? [$field] : []), ...($name === 'recipe' || $name === 'opened' ? [] : self::addressesIn($property, $field))];
        }

        return $found;
    }

    /** @return array<string, mixed> The Bot API's address moved, with everything the save asks */
    private static function botApi(string $address): array
    {
        return ['username' => 'amo_shop_bot', 'poll_timeout' => '30', 'api_url' => $address, 'token' => self::TOKEN, 'current_password' => self::ADMIN_PASSWORD];
    }
}
