<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Wui;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Providers\Drivers\Wui\WuiClient;
use App\Modules\Providers\Drivers\Wui\WuiDriver;
use App\Modules\Providers\Support\PanelConnection;
use PHPUnit\Framework\TestCase;

/**
 * The W-UI connector's card and form: the panel's address with its secret path and without its pages, an API token — the
 * owner's or an operator's — as the one way in, the shared options; every refusal at once; the stored token kept while
 * left blank as long as it goes the same way to the same host; and the names the shop gives on it.
 */
final class WuiDriverTest extends TestCase
{
    private const TOKEN = 'wui_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM';

    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false];

    public function testItsCardSaysWhatThePanelIsAndNeeds(): void
    {
        $card = (new WuiDriver())->describe()->toArray();

        self::assertSame(['w-ui', 'W-UI'], [$card['key'], $card['label']]);
        $says = static fn(string ...$words): bool => array_filter($card['notes'], static fn(string $note): bool => array_filter($words, static fn(string $word): bool => !str_contains($note, $word)) === []) !== [];
        self::assertTrue($says(WuiClient::FLOOR), 'the oldest release');
        self::assertTrue($says('wui_', 'wuo_', '90 روز'), 'whose token, and that an operator\'s ends');
        self::assertTrue($says('Units spent', 'دو بار'), 'what a renewal costs an operator counted by the sale');
        self::assertTrue($says('Subscription', 'خاموش'), 'the subscription service, off on a new panel');
        self::assertTrue($says('Users', '50', 'MASQUE'), 'what the plan\'s users are there, and where sharing is not stopped');
        self::assertTrue($says('اولین اتصال', 'روزهای کامل'));
        self::assertTrue($says('wireguard://', 'AmneziaWG', 'لینک اشتراک'), 'what has no config of its own');
        self::assertTrue($says('Pasarguard', 'بعد از فروش', 'لینک اشتراک'), 'a node\'s inbound has no config at the sale');
        self::assertTrue($says('Pasarguard', '«تغییر لینک» ندارد', 'دو بار زدن'), 'what a customer brought in from a node cannot have');
        self::assertTrue($says('توکن این سرور را', 'حذف‌شده'), 'the server stays with the same token\'s holder');
        self::assertTrue($says('«تغییر لینک»', 'MASQUE', 'IKEv2', 'اضافه کرده‌اید حذف می‌شوند'), 'files added by hand go with a new link');
        self::assertTrue($says('نام تکراری'));
        self::assertEquals((object) ['mark' => 'WU', 'vendor' => 'AbolfazlTafakori', 'docs_url' => 'https://github.com/AbolfazlTafakori/w-ui', 'inbounds' => true, 'link_rotation' => true, 'configs' => true, 'no_links' => (new WuiDriver())->capabilities()->noLinks], $card['traits']);
        self::assertSame(['base_url', 'auth_mode', 'api_token', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'));
        self::assertSame(['token'], array_column(array_column($card['fields'], null, 'name')['auth_mode']['options'], 'value'), 'no sign-in: the panel wants a cookie beside its token');
    }

    public function testItsWordsArePlainPersian(): void
    {
        $card = (new WuiDriver())->describe()->toArray();
        $texts = [$card['description'], (string) (new WuiDriver())->capabilities()->noLinks, ...$card['notes'], ...array_merge(...array_map(static fn(array $field): array => array_values(array_filter([$field['hint'] ?? null, $field['label'] ?? null], is_string(...))), $card['fields']))];

        self::assertGreaterThan(20, count($texts));
        foreach ($texts as $text) {
            self::assertSame(0, preg_match('/[\x{064B}-\x{0655}\x{0670}\x{06C0}\x{06C2}\x{064A}\x{0643}]/u', $text), $text);
            self::assertDoesNotMatchRegularExpression('/\b(ssh|terminal|sudo|docker|systemctl)\b/i', $text, 'no console command: shops run on shared hosting');
        }
        foreach ([$card['description'], ...$card['notes']] as $text) {
            self::assertDoesNotMatchRegularExpression('/[A-Za-z]/', (string) preg_replace('/\x{2068}[^\x{2069}]*\x{2069}/u', '', $text), "a Latin word outside its isolates: {$text}");
        }
    }

    public function testItClaimsWhatThePanelCanDo(): void
    {
        $can = (new WuiDriver())->capabilities();

        self::assertSame([true, true, true, true, true, true], [$can->inbounds, $can->linkRotation, $can->ipLimit, $can->configs, $can->switches, $can->wholeDayTerms]);
        self::assertSame([false, false, false, false], [$can->oneInbound, $can->wholeDays, $can->packages, $can->credentials], 'its deadlines are exact');
        self::assertNotNull($can->noLinks);
    }

    public function testANameIsLatinAndAtMost64Characters(): void
    {
        $names = (new WuiDriver())->capabilities()->names;

        foreach (['a', 'amir_1', 'Amir.B-2@shop', 'a__1', str_repeat('a', 64)] as $name) {
            self::assertTrue($names->allows($name), $name);
        }
        foreach (['', 'علی', 'amir 1', 'a/b', '50%', str_repeat('a', 65)] as $name) {
            self::assertFalse($names->allows($name), $name);
        }
        self::assertSame('amir_1', $names->fit('amir_1 علی'));
    }

    public function testAConnectionIsKeptWithTheOptions(): void
    {
        foreach ([self::TOKEN, 'wuo_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtB-_'] as $token) {
            self::assertSame([
                'base_url' => 'https://vpn.example.com:2053/k3x9',
                'auth_mode' => 'token',
                'api_token' => $token,
                'meta.verify_tls' => false,
                'meta.timeout' => 45,
                'meta.subscription_url' => 'https://sub.example.com/subscribe',
                'proxy_enabled' => false,
            ], self::check(['base_url' => ' https://vpn.example.com:2053/k3x9/ ', 'auth_mode' => 'token', 'api_token' => $token, 'verify_tls' => false, 'timeout' => '۴۵', 'subscription_url' => 'https://sub.example.com/subscribe/', 'proxy_enabled' => false]));
        }
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        self::assertEqualsCanonicalizing(['base_url', 'api_token', 'timeout', 'subscription_url'], array_keys(self::errors(['base_url' => 'vpn.example.com', 'auth_mode' => 'token', 'api_token' => 'short', 'verify_tls' => true, 'timeout' => 1, 'subscription_url' => 'sub.example.com', 'proxy_enabled' => false])));

        foreach (['', 'Bearer ' . self::TOKEN, substr(self::TOKEN, 4), 'wux_' . substr(self::TOKEN, 4), 'wui_short'] as $token) {
            self::assertSame(['api_token'], array_keys(self::errors(['base_url' => 'https://vpn.example.com', 'auth_mode' => 'token', 'api_token' => $token] + self::OPTIONS)), $token);
        }
        self::assertSame(['auth_mode'], array_keys(self::errors(['base_url' => 'https://vpn.example.com', 'auth_mode' => 'password', 'username' => 'a', 'password' => 'b'] + self::OPTIONS)));
    }

    public function testTheAddressIsThePanelsWithItsSecretPathAndWithoutItsPages(): void
    {
        foreach (['https://vpn.example.com/k3x9/clients', 'https://vpn.example.com/k3x9/clients/7', 'https://vpn.example.com/k3x9/login', 'https://vpn.example.com/k3x9/settings/subscription', 'https://vpn.example.com/api', 'https://admin:secret@vpn.example.com'] as $url) {
            self::assertArrayHasKey('base_url', self::errors(['base_url' => $url, 'auth_mode' => 'token', 'api_token' => self::TOKEN] + self::OPTIONS), $url);
        }
        foreach (['https://vpn.example.com', 'http://10.0.0.5:2053/my-panel', 'https://vpn.example.com/clients-area'] as $url) {
            self::assertSame($url, self::check(['base_url' => $url, 'auth_mode' => 'token', 'api_token' => self::TOKEN] + self::OPTIONS)['base_url']);
        }
    }

    public function testTheTokenIsKeptWhileItGoesTheSameWayAndNeverSentAnother(): void
    {
        $stored = ['base_url' => 'https://vpn.example.com:2053/k3x9', 'auth_mode' => 'token', 'api_token' => self::TOKEN];
        $kept = static fn(Field $field): mixed => $stored[$field->key] ?? null;

        self::assertSame(self::TOKEN, self::check(['base_url' => 'https://vpn.example.com:2053/new-path', 'auth_mode' => 'token'] + self::OPTIONS, $kept)['api_token'], 'the secret path changed: the same panel');
        foreach ([['base_url' => 'https://evil.example:2053/k3x9'], ['base_url' => 'http://vpn.example.com:2053/k3x9'], ['base_url' => 'https://vpn.example.com/k3x9'], ['verify_tls' => false], ['proxy_enabled' => true, 'proxy_host' => 'proxy.example', 'proxy_port' => 1080]] as $moved) {
            $errors = self::errors($moved + ['base_url' => 'https://vpn.example.com:2053/k3x9', 'auth_mode' => 'token'] + self::OPTIONS, $kept);
            self::assertSame(['api_token'], array_keys($errors), (string) json_encode($moved));
            self::assertStringStartsWith(PanelConnection::MOVED, $errors['api_token'][0]);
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
        return (new WuiDriver())->describe()->form->check($input, $kept ?? static fn(): mixed => null);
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
