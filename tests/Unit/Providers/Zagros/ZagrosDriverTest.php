<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Zagros;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Security\Encrypter;
use App\Modules\Providers\Drivers\Zagros\ZagrosClient;
use App\Modules\Providers\Drivers\Zagros\ZagrosDriver;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelTokens;
use Tests\TestCase;

/**
 * The Zagros connector's card and form: the panel's root address, an admin's username and password — the one way in,
 * its API has no keys —, the limit its plans' devices set, the shared options; every refusal at once; and a stored
 * password kept while left blank, as long as the address stays on its host.
 */
final class ZagrosDriverTest extends TestCase
{
    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false];

    public function testItsCardSaysWhatThePanelNeeds(): void
    {
        $card = self::driver()->describe()->toArray();

        self::assertSame(['zagros', 'Zagros'], [$card['key'], $card['label']]);
        self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => str_contains($note, ZagrosClient::FLOOR)), 'the versions it needs');
        self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => str_contains($note, 'sudo')), 'whose users a non-sudo admin sees');
        self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => str_contains($note, 'از لحظه ساخت') && str_contains($note, 'نه از اولین اتصال')), 'a term counts from the sale here');
        self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => str_contains($note, 'HWID') && str_contains($note, 'تحویل سرویس') && str_contains($note, 'کانفیگ‌های داخل لینک')), 'the device limit holds at the subscription alone');
        self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => str_contains($note, 'NOTIFY_LOGIN') && str_contains($note, '.env')), 'a failed sign-in is reported with the password sent: where to switch that off');
        self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => str_contains($note, 'قالب') && str_contains($note, 'تاریخ انقضا')), 'the limits set on an admin that stop a sale');
        self::assertSame([], array_filter($card['notes'], static fn(string $note): bool => str_contains($note, 'انتقال')), 'no import brings services onto a Zagros server: none is offered');
        self::assertEquals((object) ['mark' => 'ZG', 'vendor' => 'ZagrosGM', 'docs_url' => 'https://github.com/ZagrosGM/Zagros', 'inbounds' => true, 'link_rotation' => true, 'configs' => true], $card['traits']);
        self::assertSame(['base_url', 'auth_mode', 'username', 'password', 'limit_devices_by', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'), 'no API token: Zagros has none');
        $mode = array_column($card['fields'], null, 'name')['auth_mode'];
        self::assertSame(['password' => 'نام کاربری و رمز'], array_column($mode['options'], 'label', 'value'), 'the password way, alone');
        self::assertSame('password', $mode['default']);
    }

    public function testTheOwnerChoosesWhichLimitHoldsAServiceToItsDevicesTheIpLimitUnlessSaid(): void
    {
        $field = array_column(self::driver()->describe()->toArray()['fields'], null, 'name')['limit_devices_by'];
        $form = ['base_url' => 'https://zg.example', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw'] + self::OPTIONS;

        self::assertSame(['ip' => "محدودیت \u{2068}IP\u{2069}", 'hwid' => "محدودیت دستگاه (\u{2068}HWID\u{2069})", 'both' => 'هر دو'], array_column($field['options'], 'label', 'value'));
        self::assertSame('ip', $field['default']);
        self::assertStringContainsString('لینک اشتراک تحویل بدهد', $field['hint'], 'the device limit binds only what reads the subscription');
        self::assertStringContainsString('با اولین تغییرش از فروشگاه', $field['hint'], 'when a changed choice reaches the services there are');

        foreach (['ip', 'hwid', 'both'] as $choice) {
            self::assertSame($choice, self::check(['limit_devices_by' => $choice] + $form)['meta.limit_devices_by']);
        }
        self::assertSame(['ip', 'ip'], [self::check($form)['meta.limit_devices_by'], self::check(['limit_devices_by' => ''] + $form)['meta.limit_devices_by']], 'left out or blank: the IP limit');
        self::assertSame(['limit_devices_by'], array_keys(self::errors(['limit_devices_by' => 'mac'] + $form)));
    }

    /** No tanwin, harakat nor a hamza over a he: the panels' words are plain Persian. */
    public function testItsWordsArePlainPersian(): void
    {
        $card = self::driver()->describe()->toArray();
        $words = implode("\n", [$card['description'], ...$card['notes'], ...array_map(static fn(array $field): string => json_encode($field, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $card['fields'])]);

        self::assertSame(0, preg_match('/[\x{064B}-\x{0652}\x{0654}\x{0670}\x{06C0}\x{06C2}]/u', $words));
    }

    public function testAUsernameIsThreeTo32LettersDigitsAndUnderscoresAndItsIpLimitSellsExtraDevices(): void
    {
        $abilities = self::driver()->capabilities();
        $names = $abilities->names;

        self::assertSame([true, true, true], [$names->allows('ali'), $names->allows('ali__reza_1'), $names->allows(str_repeat('a', 32))]);
        self::assertSame([false, false, false, false], [$names->allows('al'), $names->allows(str_repeat('a', 33)), $names->allows('ali-reza'), $names->allows('علی_1')]);
        self::assertSame(['alireza1', '007', 'amir_1'], [$names->fit('ali.reza-1'), $names->fit('7'), $names->fit('amir_1')], 'the shop\'s own names made to fit');
        self::assertTrue($abilities->ipLimit, 'a user is held to its plan\'s devices, whichever limit does it');
        self::assertTrue($abilities->switches, 'a user is switched off and on: pay as you go is sold on it');
        self::assertSame([false, false, false, false], [$abilities->packages, $abilities->credentials, $abilities->wholeDays, $abilities->oneInbound]);
        self::assertNull($abilities->noLinks, 'every user it answers about carries a link');
    }

    public function testAnAdminsUsernameAndPasswordAreKeptWithTheOptions(): void
    {
        $values = self::check(['base_url' => ' https://panel.example.com:8000/ ', 'auth_mode' => 'password', 'username' => ' admin ', 'password' => 'S3cret pass', 'verify_tls' => false, 'timeout' => '۴۵', 'subscription_url' => 'https://sub.example.com/sub/test/', 'proxy_enabled' => false]);

        self::assertSame([
            'base_url' => 'https://panel.example.com:8000',
            'auth_mode' => 'password',
            'username' => 'admin',
            'password' => 'S3cret pass',
            'meta.limit_devices_by' => 'ip',
            'meta.verify_tls' => false,
            'meta.timeout' => 45,
            'meta.subscription_url' => 'https://sub.example.com/sub/test',
            'proxy_enabled' => false,
        ], $values);
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        $errors = self::errors(['base_url' => 'panel.example.com', 'auth_mode' => 'password', 'username' => '', 'verify_tls' => true, 'timeout' => 1, 'subscription_url' => 'sub.example.com', 'proxy_enabled' => false]);

        self::assertEqualsCanonicalizing(['base_url', 'username', 'password', 'timeout', 'subscription_url'], array_keys($errors));

        // An API token is no way into Zagros: neither the way nor a token is taken.
        self::assertSame(['auth_mode'], array_keys(self::errors(['base_url' => 'https://zg.example', 'auth_mode' => 'token', 'api_token' => 'eyJhbGciOiJIUzI1NiJ9.e30.sig'] + self::OPTIONS)));
        self::assertArrayNotHasKey('api_token', self::check(['base_url' => 'https://zg.example', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw', 'api_token' => 'tok'] + self::OPTIONS));
    }

    public function testTheAddressIsThePanelsRootWithNeitherItsPagesNorCredentials(): void
    {
        foreach (['https://zg.example:8000/dashboard/', 'https://zg.example:8000/dashboard/#/', 'https://zg.example/api', 'https://zg.example/api/zagros', 'https://zg.example/docs', 'https://zg.example/redoc', 'https://admin:secret@zg.example:8000'] as $url) {
            self::assertArrayHasKey('base_url', self::errors(['base_url' => $url, 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw'] + self::OPTIONS), $url);
        }

        // A reverse proxy may put the whole panel under a path of its own.
        self::assertSame('https://example.com/zg', self::check(['base_url' => 'https://example.com/zg', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw'] + self::OPTIONS)['base_url']);
    }

    public function testEditingKeepsTheStoredPasswordWhileTheAddressStaysOnItsHost(): void
    {
        $admin = self::kept(['base_url' => 'https://zg.example', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'stored']);

        self::assertSame('stored', self::check(['base_url' => 'https://zg.example', 'auth_mode' => 'password', 'username' => 'admin', 'password' => ''] + self::OPTIONS, $admin)['password']);
        // The same host under another path is still the panel the password was given for.
        self::assertSame('stored', self::check(['base_url' => 'https://ZG.example:443/panel', 'auth_mode' => 'password', 'username' => 'admin'] + self::OPTIONS, $admin)['password']);
    }

    public function testAPasswordIsNeverSentToAnAddressThatMovedToAnotherHostNorAnotherWay(): void
    {
        $admin = self::kept(['base_url' => 'https://zg.example', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'stored']);

        foreach (['https://evil.example', 'https://zg.example:8443', 'http://zg.example'] as $url) {
            $errors = self::errors(['base_url' => $url, 'auth_mode' => 'password', 'username' => 'admin'] + self::OPTIONS, $admin);
            self::assertSame(['password'], array_keys($errors), $url);
            self::assertSame(PanelConnection::MOVED . 'رمز عبور را دوباره وارد کنید.', $errors['password'][0]);
        }

        $proxied = ['proxy_enabled' => true, 'proxy_host' => 'proxy.example.com', 'proxy_port' => 1080];
        self::assertSame(['password'], array_keys(self::errors($proxied + ['base_url' => 'https://zg.example', 'auth_mode' => 'password', 'username' => 'admin'] + self::OPTIONS, $admin)));
        self::assertSame(['password'], array_keys(self::errors(['verify_tls' => false, 'base_url' => 'https://zg.example', 'auth_mode' => 'password', 'username' => 'admin'] + self::OPTIONS, $admin)));
    }

    public function testAStoredServerSignsInWithItsUsernameAndPassword(): void
    {
        $this->app(); // registers the encrypter the Server casts need

        $credentials = PanelCredentials::of(new Server(['driver' => 'zagros', 'base_url' => 'https://zg.example', 'username' => 'admin', 'password' => 'pw']));

        self::assertSame([AuthMode::Password, 'admin', 'pw'], [$credentials->mode, $credentials->username, $credentials->password]);
        self::assertTrue($credentials->canLogin());
    }

    /** The connector, for its card and form alone: no token is ever kept. */
    private static function driver(): ZagrosDriver
    {
        return new ZagrosDriver(new PanelTokens(new Encrypter(''), ''));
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
