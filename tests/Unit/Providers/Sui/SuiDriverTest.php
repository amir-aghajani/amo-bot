<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Sui;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Providers\Drivers\Sui\SuiDriver;
use App\Modules\Providers\Support\PanelConnection;
use Tests\TestCase;

/**
 * The S-UI connector's card and form: the panel's address with its web base path, a 32-character API token or an
 * admin's username and password, the shared options; every refusal at once; and the stored secrets kept while left
 * blank, as long as the address stays on its host and the way there stays the same.
 */
final class SuiDriverTest extends TestCase
{
    private const TOKEN = 'Xk3pQ9vLm2Rt7Wz5Ab8Cd1Ef4Gh6Jk0N';

    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false];

    public function testItsCardSaysWhatThePanelNeeds(): void
    {
        $card = (new SuiDriver())->describe()->toArray();

        self::assertSame(['s-ui', 'S-UI'], [$card['key'], $card['label']]);
        self::assertStringContainsString('sing-box', $card['description']);
        $notes = implode("\n", $card['notes']);
        self::assertStringContainsString('1.6.8', $notes, 'the versions it needs');
        self::assertStringContainsString("با نوع «\u{2068}F-UI\u{2069}»", $notes, 'an F-UI has a connector of its own');
        self::assertStringContainsString("اینباندهای \u{2068}mixed\u{2069}، \u{2068}socks\u{2069} و \u{2068}http\u{2069} را تنها نفروشید", $notes, 'an inbound its last client may leave open to anyone');
        self::assertStringContainsString('«ادمین‌ها»', $notes, 'where the token is made');
        self::assertStringContainsString('انقضای 0', $notes, 'a token that never ends');
        self::assertStringContainsString('بخش تصادفی', $notes, 'every client\'s link has a secret part');
        self::assertStringContainsString('«تغییر لینک»', $notes);
        self::assertStringNotContainsString('الگوی نام', $notes, 'no advice on the name pattern: the connector keeps links secret itself');
        self::assertStringContainsString('نام هاستی', $notes, 'the host S-UI writes into configs');
        self::assertStringContainsString('محدودیت دستگاه', $notes);
        self::assertStringContainsString('روزشمار', $notes, 'a term from the first connection in whole days');
        self::assertDoesNotMatchRegularExpression('/[\x{064B}-\x{0652}\x{0654}\x{0670}]/u', $notes . $card['description'], 'plain Persian, without diacritics');
        self::assertEquals((object) ['mark' => 'SU', 'vendor' => 'alireza0', 'docs_url' => 'https://github.com/alireza0/s-ui', 'inbounds' => true, 'link_rotation' => true, 'configs' => true], $card['traits']);
        self::assertSame(['base_url', 'auth_mode', 'api_token', 'username', 'password', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'));
        self::assertSame(['token' => 'توکن API', 'password' => 'نام کاربری و رمز'], array_column(array_column($card['fields'], null, 'name')['auth_mode']['options'], 'label', 'value'));
    }

    public function testItSellsInboundsAndRenewsLinksWithoutAnIpLimit(): void
    {
        $capabilities = (new SuiDriver())->capabilities();

        self::assertSame([true, true, false, false], [$capabilities->inbounds, $capabilities->linkRotation, $capabilities->ipLimit, $capabilities->oneInbound]);
        self::assertTrue($capabilities->configs, 'the links on a client\'s own row');
    }

    /** With its tail (13 more), the name S-UI gets is at most 64 characters. */
    public function testANameIsOneTo51LettersDigitsDotsDashesAndUnderscores(): void
    {
        $names = (new SuiDriver())->capabilities()->names;

        self::assertSame([1, 51], [$names->min, $names->max]);
        self::assertSame([true, true, true, true, true], [$names->allows('a'), $names->allows('ali.reza_1-2'), $names->allows('ali__1'), $names->allows(str_repeat('a', 51)), $names->allows('ali-123456789abc')]);
        self::assertSame([false, false, false, false, false, false], [
            $names->allows(''),
            $names->allows(str_repeat('a', 52)),
            $names->allows('ali reza'),
            $names->allows('ali@x'),
            $names->allows('ali/1'),
            $names->allows('علی_1'),
        ], 'a space, an @ or a slash would make another link');
        self::assertSame(['alireza', '7', 'ali__1', str_repeat('a', 51)], [$names->fit('ali reza'), $names->fit('7'), $names->fit('ali__1'), $names->fit(str_repeat('a', 60))]);
    }

    public function testATokenConnectionIsKeptWithTheOptions(): void
    {
        $values = self::check(['base_url' => ' https://panel.example.com:2095/app/ ', 'auth_mode' => 'token', 'api_token' => self::TOKEN, 'verify_tls' => false, 'timeout' => '۴۵', 'subscription_url' => 'https://sub.example.com/sub/', 'proxy_enabled' => false]);

        self::assertSame([
            'base_url' => 'https://panel.example.com:2095/app',
            'auth_mode' => 'token',
            'api_token' => self::TOKEN,
            'meta.verify_tls' => false,
            'meta.timeout' => 45,
            'meta.subscription_url' => 'https://sub.example.com/sub',
            'proxy_enabled' => false,
        ], $values);
    }

    public function testAPasswordConnectionIsKeptWithoutAToken(): void
    {
        $values = self::check(['base_url' => 'http://203.0.113.7:2095/app', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'p@ss w0rd'] + self::OPTIONS);

        self::assertSame(['admin', 'p@ss w0rd'], [$values['username'], $values['password']]);
        self::assertArrayNotHasKey('api_token', array_filter($values, static fn(mixed $value): bool => $value !== null && $value !== ''));
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        $errors = self::errors(['base_url' => 'panel.example.com', 'auth_mode' => 'token', 'api_token' => 'Xk3pQ9vLm2Rt', 'verify_tls' => true, 'timeout' => 1, 'subscription_url' => 'sub.example.com', 'proxy_enabled' => false]);

        self::assertEqualsCanonicalizing(['base_url', 'api_token', 'timeout', 'subscription_url'], array_keys($errors));
        self::assertStringContainsString('32', $errors['api_token'][0]);

        foreach ([self::TOKEN . 'x', substr(self::TOKEN, 1) . '-', 'hmp_q8Xv2kL0bN7rT4yZ1aS6dF3gH9jK5mP2'] as $token) {
            self::assertSame(['api_token'], array_keys(self::errors(['base_url' => 'https://s.example/app', 'auth_mode' => 'token', 'api_token' => $token] + self::OPTIONS)), $token);
        }
        self::assertSame(['password'], array_keys(self::errors(['base_url' => 'https://s.example/app', 'auth_mode' => 'password', 'username' => 'admin'] + self::OPTIONS)));
    }

    public function testTheAddressIsThePanelsBaseWithNoneOfItsApiOrPagesNorCredentials(): void
    {
        foreach (['https://s.example/app/apiv2', 'https://s.example/app/apiv2/status', 'https://s.example/app/api', 'https://s.example/app/login', 'https://s.example/app/clients', 'https://s.example/app/inbounds/', 'https://s.example/app/settings', 'https://s.example/app/admins', 'https://admin:secret@s.example/app'] as $url) {
            self::assertArrayHasKey('base_url', self::errors(['base_url' => $url, 'auth_mode' => 'token', 'api_token' => self::TOKEN] + self::OPTIONS), $url);
        }

        // Any web base path the panel was set to, or none behind a proxy of its own.
        foreach (['https://s.example:2095/app', 'https://s.example:2095/Xy9kP2', 'https://s.example'] as $url) {
            self::assertSame($url, self::check(['base_url' => $url, 'auth_mode' => 'token', 'api_token' => self::TOKEN] + self::OPTIONS)['base_url']);
        }
    }

    public function testEditingKeepsTheStoredTokenWhileTheAddressStaysOnItsHost(): void
    {
        $kept = self::kept(['base_url' => 'https://s.example:2095/app', 'auth_mode' => 'token', 'api_token' => self::TOKEN]);

        self::assertSame(self::TOKEN, self::check(['base_url' => 'https://s.example:2095/app', 'auth_mode' => 'token'] + self::OPTIONS, $kept)['api_token'], 'a blank token keeps the stored one');
        self::assertSame(self::TOKEN, self::check(['base_url' => 'https://S.example:2095/other', 'auth_mode' => 'token'] + self::OPTIONS, $kept)['api_token'], 'another web base path is still the panel');
    }

    public function testTheSecretsAreNeverSentToAnAddressThatMovedNorAnotherWayThere(): void
    {
        $kept = self::kept(['base_url' => 'https://s.example:2095/app', 'auth_mode' => 'token', 'api_token' => self::TOKEN]);
        foreach (['https://evil.example:2095/app', 'https://s.example:8443/app', 'http://s.example:2095/app'] as $url) {
            $errors = self::errors(['base_url' => $url, 'auth_mode' => 'token'] + self::OPTIONS, $kept);
            self::assertSame(['api_token'], array_keys($errors), $url);
            self::assertSame(PanelConnection::MOVED . 'توکن API را دوباره وارد کنید.', $errors['api_token'][0]);
        }

        $login = self::kept(['base_url' => 'https://s.example:2095/app', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw']);
        self::assertSame(['password'], array_keys(self::errors(['base_url' => 'https://evil.example:2095/app', 'auth_mode' => 'password', 'username' => 'admin'] + self::OPTIONS, $login)));
        self::assertSame(['password'], array_keys(self::errors(['verify_tls' => false, 'base_url' => 'https://s.example:2095/app', 'auth_mode' => 'password', 'username' => 'admin'] + self::OPTIONS, $login)), 'the TLS certificate no longer checked');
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
        return (new SuiDriver())->describe()->form->check($input, $kept ?? static fn(): mixed => null);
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
