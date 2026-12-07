<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Guard;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Security\Encrypter;
use App\Modules\Providers\Drivers\Guard\GuardDriver;
use App\Modules\Providers\Drivers\Marzban\MarzbanTokens;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use Tests\TestCase;

/**
 * The Guard connector's card and form: the panel's address without its pages, an admin's API key or its username and
 * password, the shared options; every refusal at once; the stored key kept while left blank as long as the address stays
 * on its host and the way there stays the same; and the names the panel takes — lower case alone.
 */
final class GuardDriverTest extends TestCase
{
    private const KEY = 'gk_3f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a';

    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false];

    public function testItsCardSaysWhatThePanelIsAndNeeds(): void
    {
        $card = self::driver()->describe()->toArray();

        self::assertSame(['guard', 'Guard'], [$card['key'], $card['label']]);
        self::assertNotSame('Guard', $card['description'], 'a sentence of its own');
        $says = static fn(string ...$words): bool => array_filter($card['notes'], static fn(string $note): bool => array_filter($words, static fn(string $word): bool => !str_contains($note, $word)) === []) !== [];
        self::assertTrue($says('GuardCore', 'پشتیبانی نمی‌شود'), 'the new Guard only, not GuardCore');
        self::assertTrue($says('seller', 'سرویس‌هایی که به آن فروشنده داده شده'), 'a seller sees the services given to it');
        self::assertTrue($says('اولین اتصال'), 'a term from the first use');
        self::assertTrue($says('محدودیت دستگاه ندارد'), 'no device limit');
        self::assertTrue($says('حروف کوچک'), 'lower-case names');
        self::assertTrue($says('پروفایل ادمین'), 'where the key is');
        self::assertTrue($says('«تغییر لینک» نیست', 'کانفیگ'), 'no rotation where configs are delivered, and why');
        self::assertTrue($says('«حذف خودکار منقضی‌ها»', '«حذف خودکار محدودشده‌ها»', '«فعال‌سازی خودکار کاربران در انتظار»'), 'the panel\'s own clean-up, in its own words');
        self::assertEquals((object) ['mark' => 'GD', 'vendor' => 'erfjab', 'inbounds' => true, 'link_rotation' => true, 'configs' => true], $card['traits'], 'no docs: the panel has no public project');
        self::assertSame(['base_url', 'auth_mode', 'api_token', 'username', 'password', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'));
        self::assertSame(['token' => "کلید \u{2068}API\u{2069}", 'password' => 'نام کاربری و رمز'], array_column(array_column($card['fields'], null, 'name')['auth_mode']['options'], 'label', 'value'), 'both ways in, the key first');
    }

    public function testNoTextCarriesDiacriticsAndNoneAsksForAConsole(): void
    {
        $card = self::driver()->describe()->toArray();
        $texts = [$card['description'], ...$card['notes'], ...array_filter(array_merge(...array_map(static fn(array $field): array => array_values(array_filter($field, is_string(...))), $card['fields'])))];

        foreach ($texts as $text) {
            self::assertDoesNotMatchRegularExpression('/[\x{064B}-\x{065F}\x{0670}\x{0654}\x{0655}]/u', $text, 'plain Persian: no harakat, tanwin or hamza marks');
            self::assertDoesNotMatchRegularExpression('/\b(ssh|terminal|sudo|docker|systemctl)\b/i', $text, 'no console command: shops run on shared hosting');
        }
    }

    public function testItSellsServicesAndRenewsLinksWithoutADeviceLimit(): void
    {
        $capabilities = self::driver()->capabilities();

        self::assertSame([true, true, false, false, false], [$capabilities->inbounds, $capabilities->linkRotation, $capabilities->ipLimit, $capabilities->oneInbound, $capabilities->wholeDays]);
        self::assertNull($capabilities->noLinks);
    }

    /**
     * A revoke renews the access key alone, never the server key its configs carry: a server whose customers get configs
     * («تحویل سرویس» «کانفیگ», or both) offers no «تغییر لینک» — the old configs would go on working —; one handing the
     * link alone does. Nothing of Guard's own keeps a server from selling.
     */
    public function testAServerDeliveringConfigsRenewsNoLink(): void
    {
        $this->app(); // registers the encrypter the Server casts need
        $driver = self::driver();
        $server = static fn(?string $delivery): Server => new Server(['name' => 'GD', 'driver' => 'guard', 'base_url' => 'https://guard.example', 'api_token' => self::KEY, 'serves_subscriptions' => true, 'meta' => $delivery === null ? [] : ['delivery' => $delivery]]);

        $rotates = static fn(?string $delivery): bool => $driver->capabilitiesOf($server($delivery))->linkRotation;
        self::assertSame([true, true, false, false], [$rotates(null), $rotates('subscription'), $rotates('configs'), $rotates('both')]);
        self::assertSame(array_diff_key($driver->capabilities()->traits(), ['link_rotation' => true]), array_diff_key($driver->capabilitiesOf($server('configs'))->traits(), ['link_rotation' => true]), 'else the same connector');
        foreach ([null, 'subscription', 'configs', 'both'] as $delivery) {
            self::assertNull($driver->problemOf($server($delivery)), (string) $delivery);
        }
        self::assertTrue($driver->capabilities()->linkRotation, 'what the connector can do at most, for the picker');
    }

    /** The panel's own rule, `^[a-z0-9_]{3,30}$`: the shop's names lowered to fit, one in capitals not allowed as it is (a typed one is lowered first: ClientNamingTest). */
    public function testANameIs3To30LowerCaseLettersDigitsAndUnderscores(): void
    {
        $names = self::driver()->capabilities()->names;

        self::assertSame([true, true, true, true], [$names->allows('ali'), $names->allows('amir_1'), $names->allows('a__1'), $names->allows(str_repeat('a', 30))]);
        self::assertSame([false, false, false, false, false, false], [$names->allows('ab'), $names->allows(str_repeat('a', 31)), $names->allows('Amir_1'), $names->allows('ali-1'), $names->allows('ali.1'), $names->allows('علی_1')]);
        self::assertSame(['amir_1', 'user_7', 'test_amir_2', '007', str_repeat('a', 30)], [$names->fit('Amir_1'), $names->fit('USER_7'), $names->fit('test_Amir_2'), $names->fit('7'), $names->fit(str_repeat('A', 40))]);
    }

    public function testAKeyConnectionIsKeptWithTheOptions(): void
    {
        $values = self::check(['base_url' => ' https://guard.example/ ', 'auth_mode' => 'token', 'api_token' => self::KEY, 'verify_tls' => false, 'timeout' => '۴۵', 'subscription_url' => 'https://sub.example.com/guard/', 'proxy_enabled' => false]);

        self::assertSame([
            'base_url' => 'https://guard.example',
            'auth_mode' => 'token',
            'api_token' => self::KEY,
            'meta.verify_tls' => false,
            'meta.timeout' => 45,
            'meta.subscription_url' => 'https://sub.example.com/guard',
            'proxy_enabled' => false,
        ], $values);
    }

    public function testAnAdminsSignInIsTheOtherWayIn(): void
    {
        $values = self::check(['base_url' => 'https://guard.example', 'auth_mode' => 'password', 'username' => 'seller1', 'password' => 'S3ller-Pass'] + self::OPTIONS);

        self::assertSame(['password', 'seller1', 'S3ller-Pass'], [$values['auth_mode'], $values['username'], $values['password']]);
        self::assertArrayNotHasKey('api_token', $values, 'one way in at a time');

        self::assertEqualsCanonicalizing(['username', 'password'], array_keys(self::errors(['base_url' => 'https://guard.example', 'auth_mode' => 'password'] + self::OPTIONS)));
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        $errors = self::errors(['base_url' => 'guard.example', 'auth_mode' => 'token', 'api_token' => 'short', 'verify_tls' => true, 'timeout' => 1, 'subscription_url' => 'sub.example.com', 'proxy_enabled' => false]);

        self::assertEqualsCanonicalizing(['base_url', 'api_token', 'timeout', 'subscription_url'], array_keys($errors));
        self::assertSame(['api_token'], array_keys(self::errors(['base_url' => 'https://guard.example', 'auth_mode' => 'token', 'api_token' => 'X-API-Key ' . self::KEY] + self::OPTIONS)), 'a space: pasted with the header\'s name');
    }

    public function testTheAddressIsThePanelsWithoutItsPagesNorCredentials(): void
    {
        foreach (['https://guard.example/api', 'https://guard.example/api/subscriptions', 'https://guard.example/docs/index.html', 'https://guard.example/login', 'https://guard.example/dashboard/', 'https://admin:secret@guard.example'] as $url) {
            self::assertArrayHasKey('base_url', self::errors(['base_url' => $url, 'auth_mode' => 'token', 'api_token' => self::KEY] + self::OPTIONS), $url);
        }

        self::assertSame('https://guard.example:8443/panel', self::check(['base_url' => 'https://guard.example:8443/panel', 'auth_mode' => 'token', 'api_token' => self::KEY] + self::OPTIONS)['base_url'], 'a path of a proxy in front');
    }

    public function testTheKeyIsKeptWhileTheAddressStaysOnItsHostAndNeverSentAnotherWay(): void
    {
        $kept = self::kept(['base_url' => 'https://guard.example', 'auth_mode' => 'token', 'api_token' => self::KEY]);

        self::assertSame(self::KEY, self::check(['base_url' => 'https://guard.example/other', 'auth_mode' => 'token'] + self::OPTIONS, $kept)['api_token'], 'a blank key keeps the stored one');

        foreach (['https://evil.example', 'https://guard.example:8443', 'http://guard.example'] as $url) {
            $errors = self::errors(['base_url' => $url, 'auth_mode' => 'token'] + self::OPTIONS, $kept);
            self::assertSame(['api_token'], array_keys($errors), $url);
            self::assertSame(PanelConnection::MOVED . "کلید \u{2068}API\u{2069} را دوباره وارد کنید.", $errors['api_token'][0]);
        }
        self::assertSame(['api_token'], array_keys(self::errors(['verify_tls' => false, 'base_url' => 'https://guard.example', 'auth_mode' => 'token'] + self::OPTIONS, $kept)), 'the TLS certificate no longer checked');
    }

    /** The connector with a token store that keeps nothing: its card and form ask no panel. */
    private static function driver(): GuardDriver
    {
        return new GuardDriver(new MarzbanTokens(new Encrypter(''), ''));
    }

    /**
     * What a server keeps, by the form's keys.
     *
     * @param array<string, mixed> $stored
     * @return \Closure(Field<mixed>): mixed
     */
    private static function kept(array $stored): \Closure
    {
        return static fn(Field $field): mixed => $stored[$field->key] ?? null;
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
        return self::driver()->describe()->form->check($input, $kept ?? static fn(): mixed => null);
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
