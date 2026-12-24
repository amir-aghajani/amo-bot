<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Fui;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Providers\Drivers\Fui\FuiDriver;
use App\Modules\Providers\Drivers\Fui\FuiVariant;
use App\Modules\Providers\Drivers\Sui\SuiApiException;
use App\Modules\Providers\Drivers\Sui\SuiDriver;
use Tests\TestCase;

/**
 * The F-UI connector's card and form: S-UI's way in — the panel's address with its web base path, a 32-character API
 * token or an admin's username and password, the shared options —, in F-UI's name; what it says of the protocols F-UI
 * adds; and S-UI's abilities.
 */
final class FuiDriverTest extends TestCase
{
    private const TOKEN = 'Xk3pQ9vLm2Rt7Wz5Ab8Cd1Ef4Gh6Jk0N';

    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false];

    public function testItsCardSaysWhatThePanelNeeds(): void
    {
        $card = (new FuiDriver())->describe()->toArray();

        self::assertSame(['f-ui', 'F-UI', 'f-ui'], [$card['key'], $card['label'], (new FuiDriver())->key()]);
        self::assertStringContainsString('mieru', $card['description']);
        $notes = str_replace(["\u{2068}", "\u{2069}"], '', implode("\n", $card['notes']));
        foreach ([
            '1.6.10.5' => 'the versions it needs',
            'Hiddify' => 'the apps that open its protocols',
            'Clash' => 'the apps whose subscription leaves them out',
            'برنامه رسمی sing-box' => 'the app that may refuse the whole link for one',
            'mixed، socks و http را تنها نفروشید' => 'an inbound its last client may leave open to anyone',
            'mieru، TrustTunnel، MTProto، mixed، socks، http، naive و shadowtls' => 'every kind of inbound a change restarts',
            '30 ثانیه' => 'the time a save may need',
            '«S-UI»' => 'a plain S-UI has a connector of its own',
            '«ادمین‌ها»' => 'where the token is made',
            'انقضای 0' => 'a token that never ends',
            'نام هاستی' => 'the host the panel writes into configs',
            'Sudoku، CottenDNS و Soar برای فروش نشان داده نمی‌شوند' => 'the protocols with one key for everyone',
            'پراکسی تلگرام' => 'where the customer finds the Telegram proxy',
            'از نو اجرا می‌کند' => 'an inbound restarted by every change of a client',
            'بخش تصادفی' => 'every client\'s link has a secret part',
            '«تغییر لینک»' => 'what a new link changes',
            'محدودیت دستگاه' => 'no device limit',
            'روزشمار' => 'a term from the first connection in whole days',
        ] as $words => $why) {
            self::assertStringContainsString($words, $notes, $why);
        }
        self::assertEquals((object) ['mark' => 'FU', 'vendor' => 'rahaanet2025', 'docs_url' => 'https://github.com/rahaanet2025/f-ui', 'inbounds' => true, 'link_rotation' => true, 'configs' => true], $card['traits']);
        self::assertSame(['base_url', 'auth_mode', 'api_token', 'username', 'password', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'));
    }

    public function testItsWordsArePlainPersian(): void
    {
        $card = (new FuiDriver())->describe()->toArray();
        $words = implode("\n", [$card['description'], ...$card['notes'], ...array_map(static fn(array $field): string => json_encode($field, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $card['fields'])]);

        self::assertSame(0, preg_match('/[\x{064B}-\x{0652}\x{0654}\x{0670}\x{06C0}\x{06C2}\x{064A}\x{0643}]/u', $words));
    }

    /** A Latin word outside an isolate moves in a right-to-left line, and a list of them reads in the wrong order. */
    public function testEveryLatinWordOfTheCardAndTheHintsIsIsolated(): void
    {
        $card = (new FuiDriver())->describe()->toArray();
        $hints = [];
        foreach (['1.6.10.4' => ['fuiIranDomains' => 'none'], '1.6.10.5' => []] as $version => $settings) {
            try {
                (new FuiVariant())->check(static fn(): string => $version, static fn(): array => $settings);
            } catch (SuiApiException $e) {
                $hints[] = $e->hint;
            }
        }
        self::assertCount(2, $hints);

        foreach ([$card['description'], ...$card['notes'], ...$hints] as $words) {
            $bare = (string) preg_replace('/\x{2068}[^\x{2068}\x{2069}]+\x{2069}/u', '', $words);
            self::assertSame(0, preg_match('/[A-Za-z\x{2068}\x{2069}]/u', $bare), $words);
        }
    }

    /** The same client row, link and save; its longest name with the tail (13 more) is the 64 characters mieru takes. */
    public function testItsAbilitiesAreSuis(): void
    {
        $capabilities = (new FuiDriver())->capabilities();

        self::assertEquals((new SuiDriver())->capabilities(), $capabilities);
        self::assertSame([true, true, true, true, false, false], [$capabilities->inbounds, $capabilities->linkRotation, $capabilities->configs, $capabilities->wholeDayTerms, $capabilities->ipLimit, $capabilities->wholeDays]);
        self::assertSame([1, 51], [$capabilities->names->min, $capabilities->names->max]);
    }

    public function testATokenOrAnAdminsSignInIsKeptWithTheOptions(): void
    {
        self::assertSame([
            'base_url' => 'https://panel.example.com:2095/app',
            'auth_mode' => 'token',
            'api_token' => self::TOKEN,
            'meta.verify_tls' => false,
            'meta.timeout' => 45,
            'meta.subscription_url' => 'https://sub.example.com/sub',
            'proxy_enabled' => false,
        ], self::check(['base_url' => ' https://panel.example.com:2095/app/ ', 'auth_mode' => 'token', 'api_token' => self::TOKEN, 'verify_tls' => false, 'timeout' => '۴۵', 'subscription_url' => 'https://sub.example.com/sub/', 'proxy_enabled' => false]));

        $login = self::check(['base_url' => 'http://203.0.113.7:2095/app', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'p@ss w0rd'] + self::OPTIONS);
        self::assertSame(['admin', 'p@ss w0rd'], [$login['username'], $login['password']]);
    }

    public function testARefusedFieldIsSaidInItsOwnName(): void
    {
        $errors = self::errors(['base_url' => 'https://s.example/app/clients', 'auth_mode' => 'token', 'api_token' => 'Xk3pQ9vLm2Rt'] + self::OPTIONS);

        self::assertEqualsCanonicalizing(['base_url', 'api_token'], array_keys($errors));
        self::assertStringContainsString('F-UI', $errors['api_token'][0]);
        self::assertStringNotContainsString('S-UI', $errors['api_token'][0]);
    }

    /**
     * The connector's form, checked: the values to keep by key.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function check(array $input): array
    {
        return (new FuiDriver())->describe()->form->check($input, static fn(Field $field): mixed => null);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, list<string>>
     */
    private static function errors(array $input): array
    {
        try {
            self::check($input);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        self::fail('expected a ValidationException');
    }
}
