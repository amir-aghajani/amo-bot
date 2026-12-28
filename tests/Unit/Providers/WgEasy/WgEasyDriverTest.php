<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\WgEasy;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Providers\Drivers\WgEasy\WgEasyClient;
use App\Modules\Providers\Drivers\WgEasy\WgEasyDriver;
use App\Modules\Providers\Drivers\WgEasy\WgEasyProvider;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\Support\PlainPersian;
use Tests\TestCase;

/**
 * The wg-easy connector's card and form: the panel's address, its admin's username and password — the one way in —, the
 * shared options without an address for links the panel does not have; what the card warns of; the name rule; and a
 * stored password kept while left blank, as long as the address stays on its host.
 */
final class WgEasyDriverTest extends TestCase
{
    use PlainPersian;

    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false];

    private const LOGIN = ['auth_mode' => 'password', 'username' => 'admin', 'password' => 'a long password'];

    public function testItsCardSaysWhatThePanelNeedsAndWhatItCannotDo(): void
    {
        $card = (new WgEasyDriver())->describe()->toArray();

        self::assertSame(['wg-easy', 'wg-easy'], [$card['key'], $card['label']]);
        foreach ([
            [WgEasyClient::FLOOR, 'latest'],
            ['دومرحله‌ای', 'https'],
            ['حجم نامحدود', 'پرداخت به ازای مصرف'],
            ['از صفر شروع می‌شود', 'خاموش شدن'],
            ['تحویل سرویس', 'کانفیگ', 'AmneziaWG'],
            ['یک دستگاه', 'هم‌زمان'],
            ['Host', 'Config', 'از کار می‌افتند'],
            ['253', 'CIDR', '«ظرفیت»'],
            ['از لحظه ساخت', 'نه از اولین اتصال'],
            ['تغییر لینک'],
            ['نام تکراری'],
        ] as $says) {
            self::assertCount(1, array_filter($card['notes'], static fn(string $note): bool => array_filter($says, static fn(string $word): bool => !str_contains($note, $word)) === []), implode(', ', $says));
        }
        self::assertSame([], array_filter($card['notes'], static fn(string $note): bool => preg_match('/docker (run|compose|exec)|cli /i', $note) === 1), 'no command to run');
        self::assertEquals((object) [
            'mark' => 'WE', 'vendor' => 'wg-easy', 'docs_url' => 'https://github.com/wg-easy/wg-easy',
            'inbounds' => false, 'link_rotation' => false, 'configs' => true, 'no_quota' => true,
            'no_links' => "\u{2068}wg-easy\u{2069} لینک اشتراک ندارد و برای هر مشتری یک فایل کانفیگ \u{2068}WireGuard\u{2069} می‌سازد: «تحویل سرویس» این سرور را روی «کانفیگ» بگذارید.",
        ], $card['traits']);
        self::assertSame(['base_url', 'auth_mode', 'username', 'password', 'verify_tls', 'timeout', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'), 'neither a token nor an address for links');
        self::assertSame(['password'], array_column(array_column($card['fields'], null, 'name')['auth_mode']['options'], 'value'), 'the password way, alone');
    }

    /** No tanwin, harakat nor a hamza over a he, no Arabic ye or kaf: the panels' words are plain Persian. */
    public function testItsWordsArePlainPersian(): void
    {
        $card = (new WgEasyDriver())->describe()->toArray();
        foreach (['description' => $card['description'], 'noLinks' => (string) (new WgEasyDriver())->capabilities()->noLinks, ...$card['notes']] as $name => $words) {
            self::assertPlainPersian($words, (string) $name);
            self::assertLatinSetApart($words, (string) $name);
        }
        foreach ($card['fields'] as $field) {
            self::assertPlainPersian(json_encode($field, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $field['name']);
        }
    }

    public function testItClaimsAFileAndNothingThePanelDoesNotDo(): void
    {
        $abilities = (new WgEasyDriver())->capabilities();

        self::assertTrue($abilities->configs);
        self::assertSame(Delivery::Configs, $abilities->delivery, 'a server just added hands over its files: it has no link to');
        self::assertFalse($abilities->quota, 'the shop refuses a traffic limit before anyone pays for it');
        self::assertFalse($abilities->switches, 'its count starts from zero at each switch: pay as you go could not be billed');
        self::assertSame([false, false, false, false, false, false], [$abilities->inbounds, $abilities->linkRotation, $abilities->ipLimit, $abilities->wholeDays, $abilities->wholeDayTerms, $abilities->credentials]);
    }

    public function testANameIsLatinAndFitForAFile(): void
    {
        $names = (new WgEasyDriver())->capabilities()->names;

        self::assertSame([true, true, true], [$names->allows('a'), $names->allows('ali__reza-1.x'), $names->allows(str_repeat('a', 15))]);
        self::assertSame([false, false, false, false, false], [$names->allows(''), $names->allows(str_repeat('a', 16)), $names->allows('ali reza'), $names->allows('علی'), $names->allows("ali\n[Peer]")]);
    }

    public function testTheAdminsLoginIsKeptWithTheOptions(): void
    {
        self::assertSame([
            'base_url' => 'https://vpn.example.com:51821',
            'auth_mode' => 'password',
            'username' => 'admin',
            'password' => 'a long password',
            'meta.verify_tls' => true,
            'meta.timeout' => 30,
            'proxy_enabled' => false,
        ], self::check(['base_url' => ' https://vpn.example.com:51821/ '] + self::LOGIN + self::OPTIONS));

        self::assertEqualsCanonicalizing(['base_url', 'username', 'password', 'timeout'], array_keys(self::errors(['base_url' => 'vpn.example.com', 'auth_mode' => 'password', 'username' => '', 'timeout' => 1] + self::OPTIONS)));
        self::assertSame(['auth_mode'], array_keys(self::errors(['base_url' => 'https://vpn.example.com', 'auth_mode' => 'token', 'api_token' => 'tok'] + self::OPTIONS)), 'the panel has no tokens');
    }

    public function testTheAddressIsNoneOfThePanelsPages(): void
    {
        foreach (['/login', '/login/2fa', '/admin/general', '/me', '/clients/3', '/setup/1', '/api', '/api/client'] as $page) {
            self::assertArrayHasKey('base_url', self::errors(['base_url' => 'https://vpn.example.com' . $page] + self::LOGIN + self::OPTIONS), $page);
        }
        self::assertSame('https://example.com/wg', self::check(['base_url' => 'https://example.com/wg'] + self::LOGIN + self::OPTIONS)['base_url'], 'a proxy may put it under a path');
    }

    public function testAStoredPasswordStaysOnItsHostAndItsWay(): void
    {
        $stored = ['base_url' => 'https://vpn.example.com'] + self::LOGIN;
        $kept = static fn(Field $field): mixed => $stored[$field->key] ?? null;
        $blank = ['auth_mode' => 'password', 'username' => 'admin', 'password' => ''];

        self::assertSame('a long password', self::check(['base_url' => 'https://VPN.example.com:443'] + $blank + self::OPTIONS, $kept)['password']);
        foreach ([['base_url' => 'https://evil.example'], ['base_url' => 'http://vpn.example.com'], ['base_url' => 'https://vpn.example.com', 'verify_tls' => false]] as $moved) {
            $errors = self::errors($moved + $blank + self::OPTIONS, $kept);
            self::assertSame([PanelConnection::MOVED . 'رمز عبور را دوباره وارد کنید.'], $errors['password'] ?? null);
        }
    }

    public function testAStoredServersPanelIsAskedAtItsAddressWithItsLogin(): void
    {
        $this->app(); // registers the encrypter the Server casts need
        $panel = new FakePanel();
        $panel->raw(new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], '[]'));

        $provider = (new WgEasyDriver())->connect(new Server(['driver' => 'wg-easy', 'base_url' => 'https://vpn.example.com/wg/', 'username' => 'admin', 'password' => 'a long password', 'meta' => []]), new PanelHttp($panel->client(), new NullLogger()));

        self::assertInstanceOf(WgEasyProvider::class, $provider);
        self::assertSame([], $provider->listClients());
        self::assertSame(['GET /wg/api/client'], $panel->calls());
        self::assertSame('Basic ' . base64_encode('admin:a long password'), $panel->request(0)->getHeaderLine('Authorization'));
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
        return (new WgEasyDriver())->describe()->form->check($input, $kept ?? static fn(): mixed => null);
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
