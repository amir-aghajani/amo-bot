<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Hiddify;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Security\Encrypter;
use App\Modules\Providers\Drivers\Hiddify\HiddifyDriver;
use App\Modules\Providers\Drivers\Hiddify\HiddifyKeys;
use App\Modules\Providers\Drivers\Hiddify\HiddifyPaths;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\TestCase;

/**
 * The Hiddify Manager connector's card and form: the admin link up to the admin's UUID as the address, that UUID as the
 * one way in, the zone of the panel server's clock, the shared options; every refusal at once; the stored key kept while
 * the address stays on its host; and the client it connects, on the server's zone, the user path its panel told kept
 * beyond the request (and an answer that did not come in time, a few minutes).
 */
final class HiddifyDriverTest extends TestCase
{
    private const KEY = '6F1C2A3B-4D5E-4F60-8A1B-2C3D4E5F6A7B';
    private const ADDRESS = 'https://panel.example.com/Ad7Pq2Lm9Xc';

    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false];

    public function testItsCardSaysWhatThePanelNeeds(): void
    {
        $card = $this->driver()->describe()->toArray();

        self::assertSame(['hiddify', 'Hiddify Manager'], [$card['key'], $card['label']]);
        $says = static fn(string ...$words): bool => array_filter($card['notes'], static fn(string $note): bool => array_filter($words, static fn(string $word): bool => !str_contains($note, $word)) === []) !== [];
        self::assertTrue($says('10.50'), 'the versions it needs');
        self::assertTrue($says('لینک پنل ادمین', 'UUID', '«کلید API»'), 'the admin link and its UUID');
        self::assertTrue($says('اینباند', 'کل سرور'), 'no inbounds: the whole server');
        self::assertTrue($says('محدودیت دستگاه'), 'no device limit');
        self::assertTrue($says('آخر روز', '«ساعت سرور پنل»'), 'a day-granular term, rounded up');
        self::assertTrue($says('اولین اتصال', 'بین 24 تا 48 ساعت'), 'a term from the first connection: the rest of that day and whole days after');
        self::assertTrue($says('«آدرس اشتراک»', 'فروخته نمی‌شود'), 'a panel that tells no user path cannot be sold until the prefix is set');
        self::assertTrue($says('یک روز', '«بررسی اتصال»'), 'the user path kept a day: a check reads a changed one');
        self::assertEquals((object) ['mark' => 'HD', 'vendor' => 'hiddify', 'docs_url' => 'https://github.com/hiddify/Hiddify-Manager', 'inbounds' => false, 'link_rotation' => HiddifyKeys::available(), 'configs' => true, 'no_links' => $this->driver()->capabilities()->noLinks], $card['traits']);
        self::assertStringContainsString('«آدرس اشتراک»', (string) $card['traits']->no_links, 'a panel telling no user path: the prefix filled in');
        self::assertSame(
            ['base_url', 'auth_mode', 'api_token', 'panel_timezone', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'],
            array_column($card['fields'], 'name'),
            'no username or password: its API takes an admin\'s UUID alone',
        );
        $fields = array_column($card['fields'], null, 'name');
        self::assertSame(['token' => 'کلید API'], array_column($fields['auth_mode']['options'], 'label', 'value'), 'one way in, named');
        self::assertSame(['Asia/Tehran', 'UTC', 'Europe/Moscow', 'Asia/Shanghai'], array_column($fields['panel_timezone']['options'], 'value'));
        foreach (array_merge([$card['description']], $card['notes'], array_filter(array_column($card['fields'], 'hint'))) as $text) {
            self::assertDoesNotMatchRegularExpression('/[\x{064B}-\x{0652}\x{0654}\x{0670}]/u', (string) $text, 'plain Persian, no diacritics');
        }
    }

    public function testItSellsTheWholeServerWithoutADeviceLimitAndRenewsLinksWherePhpCanMintKeys(): void
    {
        $capabilities = $this->driver()->capabilities();

        self::assertSame([false, false, false, HiddifyKeys::available()], [$capabilities->inbounds, $capabilities->ipLimit, $capabilities->oneInbound, $capabilities->linkRotation]);
    }

    /**
     * A server's configs come from the user API under where its links start: it gives them only while the shop knows
     * where — its «آدرس اشتراک», or the user path its panel told at the last check — and is never offered «کانفیگ» as a
     * way round links it cannot serve. A configs-only server without that start is not sold, said in Hiddify's words.
     */
    public function testAServerGivesConfigsOnlyWhereTheShopKnowsWhereItsLinksStart(): void
    {
        $server = static fn(array $columns): Server => new Server($columns + ['name' => 'HD', 'driver' => 'hiddify', 'base_url' => self::ADDRESS, 'api_token' => self::KEY]);
        $driver = $this->driver();
        self::assertTrue($driver->capabilities()->configs, 'what it can do at most, for the picker');

        $told = $server(['serves_subscriptions' => true, 'meta' => ['delivery' => 'configs']]);
        $prefixed = $server(['serves_subscriptions' => false, 'meta' => ['delivery' => 'configs', 'subscription_url' => 'https://sub.example.com/Us3rP4th']]);
        $untold = $server(['serves_subscriptions' => false, 'meta' => ['delivery' => 'configs']]);
        $unchecked = $server(['meta' => ['delivery' => 'configs']]);
        self::assertSame([true, true, false, false], [$driver->capabilitiesOf($told)->configs, $driver->capabilitiesOf($prefixed)->configs, $driver->capabilitiesOf($untold)->configs, $driver->capabilitiesOf($unchecked)->configs]);
        self::assertSame($driver->capabilities()->traits(), $driver->capabilitiesOf($told)->traits(), 'else the same connector');

        self::assertNull($driver->problemOf($told));
        self::assertNull($driver->problemOf($prefixed));
        self::assertStringContainsString('«آدرس اشتراک»', (string) $driver->problemOf($untold), 'what the owner does');
        self::assertStringContainsString('بررسی نشده', (string) $driver->problemOf($unchecked));
        foreach (['subscription', 'both'] as $delivery) {
            self::assertNull($driver->problemOf($server(['serves_subscriptions' => false, 'meta' => ['delivery' => $delivery]])), "{$delivery}: the link's own reasons");
        }
        foreach ([(string) $driver->problemOf($untold), (string) $driver->problemOf($unchecked)] as $text) {
            self::assertDoesNotMatchRegularExpression('/[\x{064B}-\x{0652}\x{0654}\x{0670}]/u', $text, 'plain Persian, no diacritics');
        }
    }

    public function testANameIsUpTo64LatinLettersDigitsAndSeparators(): void
    {
        $names = $this->driver()->capabilities()->names;

        self::assertSame([true, true, true], [$names->allows('a'), $names->allows('ali.reza@x-1_2'), $names->allows(str_repeat('a', 64))]);
        self::assertSame([false, false, false], [$names->allows(str_repeat('a', 65)), $names->allows('ali reza'), $names->allows('علی_1')]);
        self::assertSame(['alireza', 'ali__1'], [$names->fit('ali reza'), $names->fit('ali__1')]);
    }

    public function testTheAdminLinksAddressAndUuidAreKeptAsTypedWithTheZone(): void
    {
        $values = self::check(['base_url' => ' https://panel.example.com/Ad7Pq2Lm9Xc/ ', 'auth_mode' => 'token', 'api_token' => self::KEY, 'panel_timezone' => 'UTC', 'verify_tls' => false, 'timeout' => '۴۵', 'subscription_url' => 'https://sub.example.com/Us3rP4th/', 'proxy_enabled' => false]);

        self::assertSame([
            'base_url' => self::ADDRESS,
            'auth_mode' => 'token',
            'api_token' => self::KEY,
            'meta.panel_timezone' => 'UTC',
            'meta.verify_tls' => false,
            'meta.timeout' => 45,
            'meta.subscription_url' => 'https://sub.example.com/Us3rP4th',
            'proxy_enabled' => false,
        ], $values, 'the key in either case: sent in lower case');

        self::assertSame('Asia/Tehran', self::check(['base_url' => self::ADDRESS, 'auth_mode' => 'token', 'api_token' => self::KEY] + self::OPTIONS)['meta.panel_timezone'], 'a usual install\'s, left out');
        self::assertArrayHasKey('panel_timezone', self::errors(['base_url' => self::ADDRESS, 'auth_mode' => 'token', 'api_token' => self::KEY, 'panel_timezone' => 'Europe/Berlin'] + self::OPTIONS));
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        $errors = self::errors(['base_url' => 'panel.example.com', 'auth_mode' => 'token', 'api_token' => 'not-a-uuid', 'verify_tls' => true, 'timeout' => 1, 'subscription_url' => 'sub.example.com', 'proxy_enabled' => false]);

        self::assertEqualsCanonicalizing(['base_url', 'api_token', 'timeout', 'subscription_url'], array_keys($errors));
        self::assertStringContainsString('UUID', $errors['api_token'][0]);
        self::assertSame(['base_url', 'api_token'], array_keys(self::errors(['base_url' => '', 'auth_mode' => 'token'] + self::OPTIONS)));
    }

    public function testThereIsNoPasswordWayIn(): void
    {
        self::assertSame(['auth_mode'], array_keys(self::errors(['base_url' => self::ADDRESS, 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw'] + self::OPTIONS)));
    }

    public function testTheAddressIsTheAdminPathWithNeitherTheAdminsUuidNorThePanelsPages(): void
    {
        foreach ([
            'https://panel.example.com',
            'https://panel.example.com/',
            'https://panel.example.com/Ad7Pq2Lm9Xc/' . self::KEY,
            'https://panel.example.com/Ad7Pq2Lm9Xc/' . strtolower(self::KEY) . '/admin/',
            'https://panel.example.com/Ad7Pq2Lm9Xc/admin',
            'https://panel.example.com/Ad7Pq2Lm9Xc/api/v2/admin',
            'https://panel.example.com/Ad7Pq2Lm9Xc/static/x.js',
            'https://admin:secret@panel.example.com/Ad7Pq2Lm9Xc',
        ] as $url) {
            self::assertArrayHasKey('base_url', self::errors(['base_url' => $url, 'auth_mode' => 'token', 'api_token' => self::KEY] + self::OPTIONS), $url);
        }
        self::assertStringContainsString('«کلید API»', self::errors(['base_url' => 'https://panel.example.com/Ad7Pq2Lm9Xc/' . self::KEY, 'auth_mode' => 'token', 'api_token' => self::KEY] + self::OPTIONS)['base_url'][0], 'the UUID goes in the key');

        self::assertSame('https://panel.example.com:8443/Ad7Pq2Lm9Xc', self::check(['base_url' => 'https://panel.example.com:8443/Ad7Pq2Lm9Xc', 'auth_mode' => 'token', 'api_token' => self::KEY] + self::OPTIONS)['base_url']);
    }

    public function testTheStoredKeyIsKeptWhileTheAddressStaysOnItsHostAndNeverSentElsewhere(): void
    {
        $keyed = static fn(Field $field): mixed => ['base_url' => self::ADDRESS, 'auth_mode' => 'token', 'api_token' => self::KEY][$field->key] ?? null;

        self::assertSame(self::KEY, self::check(['base_url' => 'https://panel.example.com/0therPath', 'auth_mode' => 'token'] + self::OPTIONS, $keyed)['api_token'], 'another admin path on the same host');

        foreach (['https://evil.example/Ad7Pq2Lm9Xc', 'http://panel.example.com/Ad7Pq2Lm9Xc'] as $url) {
            $errors = self::errors(['base_url' => $url, 'auth_mode' => 'token'] + self::OPTIONS, $keyed);
            self::assertSame(['api_token'], array_keys($errors), $url);
            self::assertSame(PanelConnection::MOVED . 'کلید API را دوباره وارد کنید.', $errors['api_token'][0]);
        }
    }

    public function testItConnectsOnTheServersZoneAServerNotStoredToo(): void
    {
        $this->app();
        Carbon::setTestNow(new Carbon('2026-12-03 22:00:00', 'UTC')); // Dec 4, 01:30 in Tehran
        $deadline = Expiry::at(new \DateTimeImmutable('2027-01-02 10:00:00 UTC'));

        foreach (['Asia/Tehran' => '2026-12-04', 'UTC' => '2026-12-03', 'Mars/Olympus' => '2026-12-04'] as $zone => $today) {
            $panel = new FakePanel();
            $server = new Server(['name' => 'HD', 'driver' => 'hiddify', 'base_url' => self::ADDRESS, 'api_token' => self::KEY, 'meta' => ['panel_timezone' => $zone, 'subscription_url' => 'https://sub.example.com/Us3rP4th']]);
            $server->id = 12;
            $panel->raw(new Response(404, ['Content-Type' => 'application/json'], '{"msg":"You have no user"}'), self::echoed($panel, ['name' => 'amir_1', 'start_date' => $today, 'package_days' => 29, 'usage_limit_GB' => 1.0, 'enable' => true]));

            $client = $this->driver()->connect($server, new PanelHttp($panel->client(), new NullLogger()))->createClient([], new ClientSpec('amir_1', 1 << 30, $deadline));

            $uuid = $panel->params(1)['uuid'];
            self::assertIsString($uuid);
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid, "{$zone}: a random one");
            self::assertSame($today, $panel->params(1)['start_date'], "{$zone}: the panel's date (an unknown zone: a usual install's)");
            self::assertSame('https://sub.example.com/Us3rP4th/' . $uuid . '/', $client->subscriptionUrl);
        }

        // Tried before it is saved: no id, nothing made — the connection test works all the same.
        $panel = new FakePanel();
        $panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"uuid":"' . strtolower(self::KEY) . '","mode":"super_admin"}'), new Response(200, ['Content-Type' => 'application/json'], '{"version":"14.2.0"}'));
        $this->driver()->connect(new Server(['name' => 'HD', 'driver' => 'hiddify', 'base_url' => self::ADDRESS, 'api_token' => self::KEY]), new PanelHttp($panel->client(), new NullLogger()))->testConnection();
        self::assertCount(2, $panel->calls());
    }

    public function testTheUserPathAStoredServersPanelToldOutlivesTheRequestUntilTheServerIsCheckedAgain(): void
    {
        foreach (glob($this->app()->container()->get('panel.tokens') . '/*.path') ?: [] as $kept) {
            unlink($kept); // what an earlier test of this run kept
        }
        $server = new Server(['name' => 'HD', 'driver' => 'hiddify', 'base_url' => self::ADDRESS, 'api_token' => self::KEY]);
        $server->id = 31;
        $json = static fn(mixed $body): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
        $users = $json(['users' => [], 'link_domains' => [['domain' => 'panel.example.com', 'kind' => 'current', 'base' => 'https://panel.example.com/Us3rP4th/']]]);

        $panel = new FakePanel();
        $panel->raw($json(['version' => '14.2.0']), $users);
        self::assertTrue($this->driver()->connect($server, new PanelHttp($panel->client(), new NullLogger()))->servesSubscriptions());
        self::assertCount(2, $panel->calls());

        // The next request's client (another process, a webhook): no call at all.
        $panel = new FakePanel();
        self::assertTrue($this->driver()->connect($server, new PanelHttp($panel->client(), new NullLogger()))->servesSubscriptions());
        self::assertSame([], $panel->calls());

        // Checked again on the servers screen: asked afresh.
        $panel = new FakePanel();
        $panel->raw($json(['uuid' => strtolower(self::KEY), 'mode' => 'admin']), $json(['version' => '14.2.0']), $users);
        $provider = $this->driver()->connect($server, new PanelHttp($panel->client(), new NullLogger()));
        $provider->testConnection();
        self::assertTrue($provider->servesSubscriptions());
        self::assertSame(['GET /Ad7Pq2Lm9Xc/api/v2/admin/me/', 'GET /Ad7Pq2Lm9Xc/api/v2/panel/info/', 'GET /Ad7Pq2Lm9Xc/api/v2/admin/users/'], $panel->calls(), 'the version read once');

        // Another key on that server is another admin: asked afresh too.
        $server->api_token = strtolower('AAAAAAAA-4D5E-4F60-8A1B-2C3D4E5F6A7B');
        $panel = new FakePanel();
        $panel->raw($json(['version' => '14.2.0']), $users);
        $this->driver()->connect($server, new PanelHttp($panel->client(), new NullLogger()))->servesSubscriptions();
        self::assertCount(2, $panel->calls());
    }

    /**
     * A 14.x panel whose users page — every user on it — did not come in time: the failure as it came, then kept a few
     * minutes as none, so the sales meanwhile do not each wait for it again (the server serves no link the shop knows,
     * as one that tells none); asked afresh after, or at once when the server is checked again. A panel out of reach
     * altogether keeps nothing.
     */
    public function testAUsersPageThatDidNotComeInTimeIsNotAskedForAgainAFewMinutes(): void
    {
        Carbon::setTestNow(new Carbon('2026-12-03 10:00:00', 'UTC'));
        $tokens = $this->app()->container()->get('panel.tokens');
        $clear = static function () use ($tokens): void {
            foreach (glob($tokens . '/*.path') ?: [] as $kept) {
                unlink($kept);
            }
        };
        $server = new Server(['name' => 'HD', 'driver' => 'hiddify', 'base_url' => self::ADDRESS, 'api_token' => self::KEY]);
        $server->id = 32;
        $connect = fn(FakePanel $panel) => $this->driver()->connect($server, new PanelHttp($panel->client(), new NullLogger()));
        $json = static fn(mixed $body): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
        $version = static fn(): Response => $json(['version' => '14.2.0']);
        $users = static fn(): Response => $json(['users' => [], 'link_domains' => [['domain' => 'panel.example.com', 'kind' => 'current', 'base' => 'https://panel.example.com/Us3rP4th/']]]);
        $timeout = static fn(): ConnectException => new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received', new Request('GET', 'x'));

        foreach (['a timeout' => $timeout(), 'a proxy that gave up' => new Response(504, ['Content-Type' => 'text/html'], '<html><body><h1>504 Gateway Time-out</h1></body></html>')] as $case => $late) {
            $clear();
            $panel = new FakePanel();
            $panel->raw($version());
            $late instanceof Response ? $panel->raw($late) : $panel->refuse($late);
            self::failure(static fn() => $connect($panel)->servesSubscriptions());

            $panel = new FakePanel();
            self::assertFalse($connect($panel)->servesSubscriptions(), "{$case}: another request's client");
            self::assertSame([], $panel->calls(), "{$case}: not asked again");

            Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::NONE_SECONDS));
            $panel = new FakePanel();
            $panel->raw($version(), $users());
            self::assertTrue($connect($panel)->servesSubscriptions(), "{$case}: a few minutes later, asked again");
        }

        // Checked again on the servers screen: asked afresh at once.
        $clear();
        $panel = new FakePanel();
        $panel->raw($version());
        $panel->refuse($timeout());
        self::failure(static fn() => $connect($panel)->servesSubscriptions());
        $panel = new FakePanel();
        $panel->raw($json(['uuid' => strtolower(self::KEY), 'mode' => 'admin']), $version(), $users());
        $provider = $connect($panel);
        $provider->testConnection();
        self::assertTrue($provider->servesSubscriptions());

        // No connection made at all: nothing kept, the next request asks again.
        $clear();
        $panel = new FakePanel();
        $panel->raw($version());
        $panel->refuse(new ConnectException('cURL error 7: Failed to connect to panel.example.com port 443: Connection refused', new Request('GET', 'x')));
        self::failure(static fn() => $connect($panel)->servesSubscriptions());
        $panel = new FakePanel();
        $panel->raw($version(), $users());
        self::assertTrue($connect($panel)->servesSubscriptions());
    }

    /**
     * A path told a day ago whose panel is late to tell it again keeps the server's sales going: the path told before is
     * served at once and a few minutes more, by every request, then asked for again.
     */
    public function testALateAnswerPastThePathsDayServesThePathToldBefore(): void
    {
        Carbon::setTestNow(new Carbon('2026-12-03 10:00:00', 'UTC'));
        foreach (glob($this->app()->container()->get('panel.tokens') . '/*.path') ?: [] as $kept) {
            unlink($kept);
        }
        $server = new Server(['name' => 'HD', 'driver' => 'hiddify', 'base_url' => self::ADDRESS, 'api_token' => self::KEY]);
        $server->id = 33;
        $connect = fn(FakePanel $panel) => $this->driver()->connect($server, new PanelHttp($panel->client(), new NullLogger()));
        $json = static fn(mixed $body): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
        $users = static fn(): Response => $json(['users' => [], 'link_domains' => [['domain' => 'panel.example.com', 'kind' => 'current', 'base' => 'https://panel.example.com/Us3rP4th/']]]);

        $panel = new FakePanel();
        $panel->raw($json(['version' => '14.2.0']), $users());
        self::assertTrue($connect($panel)->servesSubscriptions());

        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::KEEP_SECONDS + 60));
        $panel = new FakePanel();
        $panel->raw($json(['version' => '14.2.0']));
        $panel->refuse(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received', new Request('GET', 'x')));
        self::assertTrue($connect($panel)->servesSubscriptions(), 'the request that met the late answer');
        self::assertCount(2, $panel->calls());

        $panel = new FakePanel();
        self::assertTrue($connect($panel)->servesSubscriptions(), 'another request');
        self::assertSame([], $panel->calls());

        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::NONE_SECONDS));
        $panel = new FakePanel();
        $panel->raw($json(['version' => '14.2.0']), $users());
        self::assertTrue($connect($panel)->servesSubscriptions());
        self::assertCount(2, $panel->calls(), 'a few minutes later, asked again');
    }

    private function driver(): HiddifyDriver
    {
        return $this->service(HiddifyDriver::class);
    }

    /**
     * What Hiddify answers a create with: the user stored, at the UUID the request it answers sent (minted in the call,
     * unknown beforehand), `$fields` on it.
     *
     * @param array<string, mixed> $fields
     */
    private static function echoed(FakePanel $panel, array $fields): Response
    {
        $done = false;

        return new Response(200, ['Content-Type' => 'application/json'], new PumpStream(static function () use (&$done, $panel, $fields): string|false {
            if ($done) {
                return false;
            }
            $done = true;
            $sent = $panel->params(count($panel->history) - 1);

            return (string) json_encode(['uuid' => $sent['uuid'] ?? null] + $fields);
        }));
    }

    /** @param \Closure(): mixed $call */
    private static function failure(\Closure $call): ProviderException
    {
        try {
            $call();
        } catch (ProviderException $e) {
            return $e;
        }

        self::fail('expected a ProviderException');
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
        return (new HiddifyDriver(new Encrypter(str_repeat("\x2a", 32))))->describe()->form->check($input, $kept ?? static fn(): mixed => null);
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
