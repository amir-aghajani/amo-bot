<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Ibsng;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Providers\Drivers\Ibsng\IbsngClient;
use App\Modules\Providers\Drivers\Ibsng\IbsngDriver;
use App\Modules\Providers\Drivers\Ibsng\IbsngProvider;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PlainPersian;
use Tests\TestCase;

/**
 * The IBSng connector's card and form: the address of its API, a GOD admin's username and password — never the ones
 * every new IBSng comes with —, and the shared options but the subscription links' address.
 */
final class IbsngDriverTest extends TestCase
{
    use CatchesPanelFailures;
    use PlainPersian;

    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false];
    private const LOGIN = ['base_url' => 'https://ibs.example/shop-rpc', 'auth_mode' => 'password', 'username' => 'shop', 'password' => 'S3cret pass'];

    public function testItsCardSaysWhatAnOwnerMustKnowBeforeConnectingIt(): void
    {
        $card = (new IbsngDriver())->describe()->toArray();
        $notes = implode("\n", $card['notes']);

        self::assertSame(['ibsng', 'IBSng'], [$card['key'], $card['label']]);
        foreach ([
            'A1.24' => 'the one version', 'تجاری' => 'the commercial ones are not supported yet', '127.0.0.1:1235' => 'where its API listens',
            'IBS_SERVER_IP' => 'the setting that opens it', 'HTTPS' => 'the way to open it', 'GOD' => 'whose sign-in', 'هر فرمانی' => 'what a GOD admin can do',
            'system / system' => 'the first sign-in', 'نام کاربری و رمز' => 'what a customer gets', 'آموزش' => 'where the VPN server\'s address is told',
            'قیمت صفر' => 'which groups are sold on', 'Max BW KBytes/Sec' => 'what a quota is held by within a session, as the panel\'s form names it', 'Assumed KPS' => 'and as its list does',
            'فقط یک گروه را می‌توانید برای فروش علامت بزنید' => 'one group of it is for sale', "بیشتر از \u{2068}254\u{2069} روی این پنل یعنی بدون محدودیت" => 'the most devices it holds anyone to', 'از لحظه ساخت یا تمدید' => 'when a term begins', 'mikrotik_snmp_enabled' => 'what loses traffic on MikroTik', 'Interim Update' => 'and what keeps it', 'pppd' => 'where nothing does', 'تا پایان خودش می‌ماند' => 'an open session may last',
        ] as $word => $why) {
            self::assertStringContainsString($word, $notes, $why);
        }
        self::assertSame(['base_url', 'auth_mode', 'username', 'password', 'verify_tls', 'timeout', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'), 'no token, and no address of links');
        $traits = (array) $card['traits'];
        self::assertSame([true, true, false, true], [$traits['inbounds'], $traits['link_rotation'], $traits['configs'], $traits['credentials']]);
        self::assertStringContainsString('تحویل سرویس', $traits['no_links']);
    }

    public function testItsWordsArePlainPersian(): void
    {
        $card = (new IbsngDriver())->describe()->toArray();
        foreach ([$card['description'], ...$card['notes'], (string) (new IbsngDriver())->capabilities()->noLinks] as $sentence) {
            self::assertPlainPersian($sentence, $sentence);
            self::assertLatinSetApart($sentence, $sentence);
        }
        foreach ($card['fields'] as $field) {
            self::assertPlainPersian(json_encode($field, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $field['name']);
        }
    }

    public function testWhatItClaims(): void
    {
        $can = (new IbsngDriver())->capabilities();

        self::assertSame([true, true, true, true, true, true], [$can->inbounds, $can->oneInbound, $can->linkRotation, $can->ipLimit, $can->credentials, $can->switches]);
        self::assertSame(Delivery::Credentials, $can->delivery, 'a server just added can sell');
        self::assertSame(254, $can->mostDevices, 'the panel\'s own most, 255, is "no limit"');
        self::assertSame([false, false, false, false, false], [$can->configs, $can->packages, $can->addDays, $can->wholeDays, $can->wholeDayTerms]);
        self::assertSame([true, true, false, false, false, false], [$can->names->allows('ali'), $can->names->allows('ali__1'), $can->names->allows('al'), $can->names->allows('ali-1'), $can->names->allows('ali.1'), $can->names->allows(str_repeat('a', 33))]);
    }

    public function testTheFormKeepsTheAddressAndTheSignIn(): void
    {
        self::assertSame([
            'base_url' => 'http://203.0.113.9:1235',
            'auth_mode' => 'password',
            'username' => 'shop',
            'password' => 'S3cret pass',
            'meta.verify_tls' => true,
            'meta.timeout' => 30,
            'proxy_enabled' => false,
        ], self::check(['base_url' => ' http://203.0.113.9:1235/ '] + self::LOGIN + self::OPTIONS));
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        self::assertEqualsCanonicalizing(['base_url', 'username', 'password', 'timeout'], array_keys(self::errors(['base_url' => 'ibs.example', 'auth_mode' => 'password', 'username' => '', 'verify_tls' => true, 'timeout' => 1, 'proxy_enabled' => false])));
        self::assertSame(['auth_mode'], array_keys(self::errors(['auth_mode' => 'token', 'api_token' => 'x'] + self::LOGIN + self::OPTIONS)));
    }

    public function testTheWebPagesAreNotItsApi(): void
    {
        foreach (['http://ibs.example/IBSng', 'http://ibs.example/IBSng/admin/', 'https://ibs.example/ibsng/admin/index.php'] as $url) {
            self::assertSame(['base_url'], array_keys(self::errors(['base_url' => $url] + self::LOGIN + self::OPTIONS)), $url);
        }
        self::assertSame('https://ibs.example/IBSng-rpc', self::check(['base_url' => 'https://ibs.example/IBSng-rpc'] + self::LOGIN + self::OPTIONS)['base_url']);
    }

    /** Anyone who reaches the port with it has the whole server: refused as it is typed, kept, or tried. */
    public function testTheSignInEveryIbsngComesWithIsRefused(): void
    {
        foreach ([['system', 'system'], [' system ', ' system ']] as [$username, $password]) {
            $errors = self::errors(['username' => $username, 'password' => $password] + self::LOGIN + self::OPTIONS);
            self::assertSame(['password' => [IbsngClient::HINT_FACTORY]], $errors);
        }
        $kept = self::kept(['password' => 'system'] + self::LOGIN);
        self::assertSame(['password'], array_keys(self::errors(['username' => 'system', 'password' => ''] + self::LOGIN + self::OPTIONS, $kept)), 'the kept password under that name');
        self::assertSame('S3cret pass', self::check(['username' => 'system'] + self::LOGIN + self::OPTIONS)['password'], 'its own admin, with a password of the owner\'s');

        $this->app(); // the encrypter the Server's casts need
        $panel = new FakePanel();
        $server = new Server(['name' => 'I', 'driver' => 'ibsng', 'base_url' => 'https://ibs.example', 'username' => 'system', 'password' => 'system', 'meta' => []]);
        $failure = self::failure(static fn() => (new IbsngDriver())->connect($server, new PanelHttp($panel->client(), new NullLogger()))->testConnection());
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(IbsngClient::HINT_FACTORY, $failure->hint);
        self::assertSame([], $panel->calls(), 'nor is it sent');
    }

    public function testAStoredPasswordStaysWithItsHost(): void
    {
        $kept = self::kept(self::LOGIN);

        self::assertSame('S3cret pass', self::check(['base_url' => 'https://ibs.example/other', 'password' => ''] + self::LOGIN + self::OPTIONS, $kept)['password']);
        foreach (['http://ibs.example/shop-rpc', 'https://evil.example/shop-rpc'] as $url) {
            $errors = self::errors(['base_url' => $url, 'password' => ''] + self::LOGIN + self::OPTIONS, $kept);
            self::assertSame(['password' => [PanelConnection::MOVED . 'رمز عبور را دوباره وارد کنید.']], $errors, $url);
        }
    }

    public function testAStoredServerIsConnectedWithItsSignIn(): void
    {
        $this->app();
        $panel = new FakePanel();
        $panel->raw(IbsngAnswers::fault('NORMAL_USERNAME_DOESNT_EXISTS|User with Internet username ali_1 does not exists'));
        $provider = (new IbsngDriver())->connect(new Server(['name' => 'I', 'driver' => 'ibsng', 'meta' => []] + array_diff_key(self::LOGIN, ['auth_mode' => 1])), new PanelHttp($panel->client(), new NullLogger()));

        self::assertInstanceOf(IbsngProvider::class, $provider);
        self::assertNull($provider->findClient('ali_1'));
        [$method, $asked] = IbsngAnswers::called($panel->request(0));
        self::assertSame(['user.getUserInfo', 'shop', 'S3cret pass'], [$method, $asked['auth_name'], $asked['auth_pass']]);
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
     * @param array<string, mixed> $input
     * @param (\Closure(Field<mixed>): mixed)|null $kept
     * @return array<string, mixed>
     */
    private static function check(array $input, ?\Closure $kept = null): array
    {
        return (new IbsngDriver())->describe()->form->check($input, $kept ?? static fn(): mixed => null);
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
