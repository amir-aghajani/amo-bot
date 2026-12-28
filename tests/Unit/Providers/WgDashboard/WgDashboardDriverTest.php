<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\WgDashboard;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Support\SystemSleeper;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardClient;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardDriver;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Support\PanelConnection;
use PHPUnit\Framework\TestCase;
use Tests\Support\PlainPersian;

/**
 * The WGDashboard connector's card and form: the panel's address with its prefix and without its pages, an API key as
 * the one way in, the shared options; every refusal at once; the stored key kept while left blank as long as it goes the
 * same way to the same host; and the names the shop gives on it.
 */
final class WgDashboardDriverTest extends TestCase
{
    use PlainPersian;

    private const KEY = FakeDashboard::KEY;

    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false];

    public function testItsCardSaysWhatThePanelIsAndNeeds(): void
    {
        $card = (new WgDashboardDriver(new SystemSleeper()))->describe()->toArray();

        self::assertSame(['wgdashboard', 'WGDashboard'], [$card['key'], $card['label']]);
        $says = static fn(string ...$words): bool => array_filter($card['notes'], static fn(string $note): bool => array_filter($words, static fn(string $word): bool => !str_contains($note, $word)) === []) !== [];
        self::assertTrue($says(WgDashboardClient::FLOOR, 'ایراد امنیتی'), 'the oldest release, and why');
        self::assertTrue($says('همه پنل را باز می‌کند', 'HTTPS'), 'what the key opens');
        self::assertTrue($says('«تحویل سرویس»', '.conf'), 'what customers get');
        self::assertTrue($says('AmneziaWG', 'خاموش می‌آید'), 'what is not sold');
        self::assertTrue($says('Peer Remote Endpoint', 'NAT'));
        self::assertTrue($says('Notes', 'دست نزنید'), 'the shop\'s record is not to be edited');
        self::assertTrue($says('Schedule Jobs', '3 دقیقه', 'یک ساعت دیرتر'));
        self::assertTrue($says('نه از اولین اتصال', '«تغییر لینک»'));
        self::assertTrue($says('Allow Access', 'بدون حد'));
        self::assertTrue($says('نام تکراری'));
        self::assertEquals((object) ['mark' => 'WD', 'vendor' => 'WGDashboard', 'docs_url' => 'https://docs.wgdashboard.dev', 'inbounds' => true, 'link_rotation' => false, 'configs' => true, 'no_links' => (new WgDashboardDriver(new SystemSleeper()))->capabilities()->noLinks], $card['traits']);
        self::assertSame(['base_url', 'auth_mode', 'api_token', 'verify_tls', 'timeout', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'));
        self::assertSame(['token'], array_column(array_column($card['fields'], null, 'name')['auth_mode']['options'], 'value'), 'no sign-in');
    }

    public function testItsWordsArePlainPersian(): void
    {
        $card = (new WgDashboardDriver(new SystemSleeper()))->describe()->toArray();
        $texts = [$card['description'], (string) (new WgDashboardDriver(new SystemSleeper()))->capabilities()->noLinks, ...$card['notes'], ...array_merge(...array_map(static fn(array $field): array => array_values(array_filter([$field['hint'] ?? null, $field['label'] ?? null], is_string(...))), $card['fields']))];

        self::assertGreaterThan(20, count($texts));
        foreach ($texts as $text) {
            self::assertPlainPersian($text, $text);
            self::assertDoesNotMatchRegularExpression('/\b(ssh|terminal|sudo|docker|systemctl)\b/i', $text, 'no console command: shops run on shared hosting');
        }
        foreach ([$card['description'], ...$card['notes']] as $text) {
            self::assertLatinSetApart($text, $text);
        }
    }

    public function testItClaimsWhatThePanelCanDo(): void
    {
        $can = (new WgDashboardDriver(new SystemSleeper()))->capabilities();

        self::assertSame([true, true, true, true], [$can->inbounds, $can->oneInbound, $can->configs, $can->switches]);
        self::assertSame([false, false, false, false, false, false], [$can->linkRotation, $can->ipLimit, $can->wholeDays, $can->wholeDayTerms, $can->packages, $can->credentials]);
        self::assertSame(Delivery::Configs, $can->delivery, 'a server just added can sell');
        self::assertStringContainsString('کانفیگ', (string) $can->noLinks, 'what to choose instead');
    }

    /** What the WireGuard app on Android takes as a tunnel's name, which is its file's. */
    public function testANameIsOneTheAppTakesAsATunnels(): void
    {
        $names = (new WgDashboardDriver(new SystemSleeper()))->capabilities()->names;

        foreach (['a', 'amir_1', 'Amir.B-2', 'a__1', 'a=b+c', str_repeat('a', 15)] as $name) {
            self::assertTrue($names->allows($name), $name);
        }
        foreach (['', 'علی', 'amir 1', 'a@b', 'a/b', str_repeat('a', 16)] as $name) {
            self::assertFalse($names->allows($name), $name);
        }
        self::assertSame('amir_1', $names->fit('amir_1 علی'));
    }

    public function testAConnectionIsKeptWithTheOptions(): void
    {
        self::assertSame([
            'base_url' => 'https://vpn.example.com:10086/wgd',
            'auth_mode' => 'token',
            'api_token' => self::KEY,
            'meta.verify_tls' => false,
            'meta.timeout' => 45,
            'proxy_enabled' => false,
        ], self::check(['base_url' => ' https://vpn.example.com:10086/wgd/ ', 'auth_mode' => 'token', 'api_token' => self::KEY, 'verify_tls' => false, 'timeout' => '۴۵', 'proxy_enabled' => false]));
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        self::assertEqualsCanonicalizing(['base_url', 'api_token', 'timeout'], array_keys(self::errors(['base_url' => 'vpn.example.com', 'auth_mode' => 'token', 'api_token' => 'short', 'timeout' => 1] + self::OPTIONS)));

        foreach (['', substr(self::KEY, 1), self::KEY . 'a', 'Bearer ' . self::KEY, substr(self::KEY, 1) . '='] as $key) {
            self::assertSame(['api_token'], array_keys(self::errors(['base_url' => 'https://vpn.example.com', 'auth_mode' => 'token', 'api_token' => $key] + self::OPTIONS)), $key);
        }
        self::assertSame(['auth_mode'], array_keys(self::errors(['base_url' => 'https://vpn.example.com', 'auth_mode' => 'password', 'username' => 'a', 'password' => 'b'] + self::OPTIONS)));
    }

    public function testTheAddressIsThePanelsWithItsPrefixAndWithoutItsPages(): void
    {
        foreach (['https://vpn.example.com/#/settings', 'https://vpn.example.com/wgd/api', 'https://vpn.example.com/client', 'https://vpn.example.com/api/handshake', 'https://admin:secret@vpn.example.com'] as $url) {
            self::assertArrayHasKey('base_url', self::errors(['base_url' => $url, 'auth_mode' => 'token', 'api_token' => self::KEY] + self::OPTIONS), $url);
        }
        foreach (['https://vpn.example.com', 'http://10.0.0.5:10086', 'https://vpn.example.com/clients-area'] as $url) {
            self::assertSame($url, self::check(['base_url' => $url, 'auth_mode' => 'token', 'api_token' => self::KEY] + self::OPTIONS)['base_url']);
        }
    }

    public function testTheKeyIsKeptWhileItGoesTheSameWayAndNeverSentAnother(): void
    {
        $stored = ['base_url' => 'https://vpn.example.com:10086', 'auth_mode' => 'token', 'api_token' => self::KEY];
        $kept = static fn(Field $field): mixed => $stored[$field->key] ?? null;

        self::assertSame(self::KEY, self::check(['base_url' => 'https://vpn.example.com:10086/wgd', 'auth_mode' => 'token'] + self::OPTIONS, $kept)['api_token'], 'its prefix changed: the same panel');
        foreach ([['base_url' => 'https://evil.example:10086'], ['base_url' => 'http://vpn.example.com:10086'], ['base_url' => 'https://vpn.example.com'], ['verify_tls' => false], ['proxy_enabled' => true, 'proxy_host' => 'proxy.example', 'proxy_port' => 1080]] as $moved) {
            $errors = self::errors($moved + ['base_url' => 'https://vpn.example.com:10086', 'auth_mode' => 'token'] + self::OPTIONS, $kept);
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
        return (new WgDashboardDriver(new SystemSleeper()))->describe()->form->check($input, $kept ?? static fn(): mixed => null);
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
