<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\VpnUi;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Security\Encrypter;
use App\Modules\Providers\Drivers\VpnUi\VpnUiClient;
use App\Modules\Providers\Drivers\VpnUi\VpnUiDriver;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelTokens;
use Tests\TestCase;

/**
 * The VPN-UI connector's card and form: the panel's address with its base path, a super admin's username and password —
 * the one way in, it has no API tokens — with the secret of its two-factor login, the shared options; every refusal at
 * once; and stored secrets kept while left blank, as long as the address stays on its host.
 */
final class VpnUiDriverTest extends TestCase
{
    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false];

    private const LOGIN = ['base_url' => 'https://vu.example:2083/aX9k2m', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw'];

    public function testItsCardSaysWhatThePanelNeeds(): void
    {
        $card = self::driver()->describe()->toArray();

        self::assertSame(['vpn-ui', 'VPN-UI'], [$card['key'], $card['label']]);
        foreach ([
            'the versions it needs' => [VpnUiClient::FLOOR],
            'which connector a 3x-ui wants' => ['3x-ui', '3X-UI'],
            'who may sign in' => ['Super Admin', 'Reseller'],
            'the domain a panel may be held to' => ['Listen Domain'],
            'its subscription server is off at first' => ['Subscription', 'خاموش'],
            'no configs apart' => ['لینک اشتراک', 'نه کانفیگ جدا'],
            'which limits a plan\'s devices set, each counted apart' => ['IP limit', 'User Limit', 'جدا می‌شمارد', 'صفر هم بی‌نهایت نیست: 16 دستگاه'],
            'where none holds' => ['WireGuard', 'AmneziaWG', 'GRE', 'IKEv2', 'کاربر اضافه'],
            'what an inbound\'s multiplier does' => ['Traffic Multiplier'],
            'which inbounds are not listed' => ['WireGuard', 'Xray', 'نشان داده نمی‌شوند'],
            'what a change cuts, and where usage is best sold' => ['دوباره راه می‌اندازد', 'پرداخت به ازای مصرف'],
        ] as $what => $words) {
            self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => array_filter($words, static fn(string $word): bool => !str_contains($note, $word)) === []), $what);
        }
        self::assertEquals((object) ['mark' => 'VU', 'vendor' => 'Sir-MmD', 'docs_url' => 'https://github.com/Sir-MmD/vpn-ui', 'inbounds' => true, 'link_rotation' => true, 'configs' => false, 'no_links' => self::driver()->capabilities()->noLinks], $card['traits']);
        self::assertSame(['base_url', 'auth_mode', 'username', 'password', 'totp_secret', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'), 'no API token: VPN-UI has none');
        $mode = array_column($card['fields'], null, 'name')['auth_mode'];
        self::assertSame(['password' => 'نام کاربری و رمز'], array_column($mode['options'], 'label', 'value'), 'the password way, alone');
    }

    /** No tanwin, harakat nor a hamza over a he, and Persian's own ye and kaf. */
    public function testItsWordsArePlainPersian(): void
    {
        $card = self::driver()->describe()->toArray();
        $words = implode("\n", [$card['description'], ...$card['notes'], (string) self::driver()->capabilities()->noLinks, ...array_map(static fn(array $field): string => json_encode($field, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $card['fields'])]);

        self::assertSame(0, preg_match('/[\x{064B}-\x{0652}\x{0654}\x{0670}\x{06C0}\x{06C2}\x{064A}\x{0643}]/u', $words));
        self::assertSame(substr_count($words, "\u{2068}"), substr_count($words, "\u{2069}"), 'each Latin word set apart whole');
    }

    public function testANameFitsEveryProtocolAndEveryAddressItIsAPartOf(): void
    {
        $abilities = self::driver()->capabilities();
        $names = $abilities->names;

        self::assertSame([true, true, true], [$names->allows('amir_1'), $names->allows('a.b-c@d'), $names->allows(str_repeat('a', 200))]);
        self::assertSame([false, false, false, false, false, false], array_map($names->allows(...), ['..', 'a b', 'a/b', 'a>b', 'a:b', 'علی_1']), 'a login has no space, a path no slash, NaiveProxy\'s login no colon');
        self::assertSame(['alireza1', '007'], [$names->fit('ali reza/1'), $names->fit('7')]);
        self::assertSame([true, true, true, true], [$abilities->inbounds, $abilities->linkRotation, $abilities->ipLimit, $abilities->switches]);
        self::assertSame([false, false, false, false, false, false], [$abilities->configs, $abilities->packages, $abilities->credentials, $abilities->wholeDays, $abilities->wholeDayTerms, $abilities->oneInbound]);
        self::assertNotNull($abilities->noLinks);
    }

    public function testAnAdminsLoginIsKeptWithItsTotpSecretAsAnAuthenticatorShowsIt(): void
    {
        $values = self::check(['base_url' => ' https://panel.example.com:2083/aX9k2m/ ', 'auth_mode' => 'password', 'username' => ' admin ', 'password' => 'S3cret pass', 'totp_secret' => 'jbsw y3dp-ehpk 3pxp', 'verify_tls' => false, 'timeout' => '۴۵', 'subscription_url' => 'https://sub.example.com/sub/', 'proxy_enabled' => false]);

        self::assertSame([
            'base_url' => 'https://panel.example.com:2083/aX9k2m',
            'auth_mode' => 'password',
            'username' => 'admin',
            'password' => 'S3cret pass',
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'meta.verify_tls' => false,
            'meta.timeout' => 45,
            'meta.subscription_url' => 'https://sub.example.com/sub',
            'proxy_enabled' => false,
        ], $values);
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        $errors = self::errors(['base_url' => 'panel.example.com', 'auth_mode' => 'password', 'username' => '', 'totp_secret' => 'not base32!', 'verify_tls' => true, 'timeout' => 1, 'subscription_url' => 'sub.example.com', 'proxy_enabled' => false]);
        self::assertEqualsCanonicalizing(['base_url', 'username', 'password', 'totp_secret', 'timeout', 'subscription_url'], array_keys($errors));

        // An API token is no way into VPN-UI: neither the way nor a token is taken.
        self::assertSame(['auth_mode'], array_keys(self::errors(['auth_mode' => 'token', 'api_token' => 'tok'] + self::LOGIN + self::OPTIONS)));
        self::assertArrayNotHasKey('api_token', self::check(['api_token' => 'tok'] + self::LOGIN + self::OPTIONS));
    }

    public function testTheAddressIsThePanelsBaseWithoutItsPages(): void
    {
        foreach (['https://vu.example:2083/aX9k2m/panel', 'https://vu.example:2083/aX9k2m/panel/clients', 'https://vu.example:2083/aX9k2m/login', 'https://vu.example:2083/panel/inbounds', 'https://admin:secret@vu.example:2083/aX9k2m'] as $url) {
            self::assertArrayHasKey('base_url', self::errors(['base_url' => $url] + self::LOGIN + self::OPTIONS), $url);
        }
        foreach (['https://vu.example:2083', 'https://vu.example:2083/panel', 'https://vu.example/a/b'] as $url) {
            self::assertSame($url, self::check(['base_url' => $url] + self::LOGIN + self::OPTIONS)['base_url']);
        }
    }

    public function testStoredSecretsAreKeptWhileTheAddressStaysOnItsHostAndNeverSentElsewhere(): void
    {
        $kept = ['password' => 'stored', 'totp_secret' => 'JBSWY3DPEHPK3PXP'] + self::LOGIN;
        $admin = static fn(Field $field): mixed => $kept[$field->key] ?? null;
        $blank = ['password' => '', 'totp_secret' => ''] + self::LOGIN + self::OPTIONS;

        $values = self::check(['base_url' => 'https://vu.example:2083/another'] + $blank, $admin);
        self::assertSame(['stored', 'JBSWY3DPEHPK3PXP'], [$values['password'], $values['totp_secret']], 'another path is the same panel');

        foreach (['another host' => ['base_url' => 'https://evil.example:2083/aX9k2m'], 'another way' => ['proxy_enabled' => true, 'proxy_host' => 'proxy.example.com', 'proxy_port' => 1080], 'no TLS check' => ['verify_tls' => false]] as $case => $moved) {
            $errors = self::errors($moved + $blank, $admin);
            self::assertSame(['password', 'totp_secret'], array_keys($errors), $case);
            self::assertStringStartsWith(PanelConnection::MOVED, $errors['totp_secret'][0], $case);
        }
    }

    public function testAStoredServerSignsInWithItsUsernameAndPassword(): void
    {
        $this->app(); // registers the encrypter the Server casts need

        $credentials = PanelCredentials::of(new Server(['driver' => 'vpn-ui', 'base_url' => 'https://vu.example', 'username' => 'admin', 'password' => 'pw']));

        self::assertSame([AuthMode::Password, 'admin', 'pw'], [$credentials->mode, $credentials->username, $credentials->password]);
    }

    /** The connector, for its card and form alone: no session is ever kept. */
    private static function driver(): VpnUiDriver
    {
        return new VpnUiDriver(new PanelTokens(new Encrypter(''), ''));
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
