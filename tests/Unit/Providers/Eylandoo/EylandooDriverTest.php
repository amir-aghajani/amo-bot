<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Eylandoo;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Providers\Drivers\Eylandoo\EylandooDriver;
use App\Modules\Providers\Drivers\Eylandoo\EylandooQuota;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\Support\PlainPersian;
use Tests\TestCase;

/**
 * The Eylandoo connector's card and form: the panel's address alone, an API key — the one way in —, the panel server's
 * clock and the shared options; every refusal at once; a stored key kept while left blank on the same host.
 */
final class EylandooDriverTest extends TestCase
{
    use PlainPersian;

    private const KEY = 'y0ur_s3cur3_ap1_k3y_h3r3';

    private const FORM = ['base_url' => 'https://panel.example.com:5000', 'auth_mode' => 'token', 'api_token' => self::KEY, 'verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false];

    public function testItsCardSaysWhatThePanelNeedsAndWhatWasNotTried(): void
    {
        $card = (new EylandooDriver())->describe()->toArray();
        $notes = implode("\n", $card['notes']);

        self::assertSame(['eylandoo', 'Eylandoo'], [$card['key'], $card['label']]);
        foreach (['EylanPanel', 'OVPN Manager'] as $name) {
            self::assertStringContainsString($name, $card['description']);
        }
        self::assertStringContainsString('آزمایشی', $card['notes'][0], 'first of all');
        self::assertStringContainsString('پیش از فروش', $card['notes'][0]);
        self::assertStringNotContainsString('گواهی', $notes, 'one older revision alone speaks of a certificate');
        foreach ([
            'روی پنل واقعی امتحان نشده' => 'nothing was tried live',
            'متن‌باز نیست' => 'the panel is closed',
            'credit' => 'a reseller on credit',
            '100 اتصال' => 'no device limit',
            '«تعداد کاربر» بیشتر از 99 روی این پنل یعنی بدون محدودیت' => 'nor any past the largest one',
            'با کلید حساب دیگری از پنل عوض نکنید' => 'another account\'s key loses every service',
            'برای هر پروتکل جداست' => 'devices are counted per protocol',
            'HWID' => 'where a changed phone is cleared',
            'هیچ‌وقت تمام نمی‌شود' => 'a term no connection starts',
            'نیمه‌شب' => 'ends are days',
            'فقط آن‌هایی را که روی پنل نصب' => 'protocols the panel may not run',
            'باید لینک اشتراک تحویل بدهد' => 'configs are sing-box\'s alone',
            'مستندات نمی‌گوید رمزها' => 'what a new link may leave working',
        ] as $words => $why) {
            self::assertStringContainsString($words, $notes, $why);
        }
        self::assertEquals((object) ['mark' => 'EY', 'vendor' => 'eylandoo', 'docs_url' => 'https://eylandoo.github.io/', 'inbounds' => true, 'link_rotation' => true, 'configs' => true], $card['traits']);
        self::assertSame(['base_url', 'auth_mode', 'api_token', 'panel_timezone', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'), 'no username: a key is the one way in');
    }

    public function testItsWordsArePlainPersian(): void
    {
        $card = (new EylandooDriver())->describe()->toArray();
        foreach ([$card['description'], ...$card['notes']] as $words) {
            self::assertPlainPersian($words, $words);
            self::assertLatinSetApart($words, $words);
        }
        foreach ($card['fields'] as $field) {
            self::assertPlainPersian(json_encode($field, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $field['name']);
        }
    }

    public function testWhatItsPanelsCanDo(): void
    {
        $abilities = (new EylandooDriver())->capabilities();

        self::assertSame([true, true, true, true, true, true], [$abilities->inbounds, $abilities->linkRotation, $abilities->ipLimit, $abilities->wholeDays, $abilities->configs, $abilities->switches]);
        self::assertSame(EylandooQuota::STEP, $abilities->quotaStep, 'a quota reads back rounded up');
        self::assertSame(99, $abilities->mostDevices, 'more is no limit');
        self::assertSame([false, false, false, false], [$abilities->credentials, $abilities->packages, $abilities->addDays, $abilities->oneInbound]);
        self::assertSame([true, true, false, false, false], [$abilities->names->allows('Amir_1-x'), $abilities->names->allows(str_repeat('a', 80)), $abilities->names->allows(str_repeat('a', 81)), $abilities->names->allows('a.b'), $abilities->names->allows('علی')]);
    }

    /** A new link leaves the sing-box configs working: not offered where those are what the customer was given. */
    public function testAServerDeliveringConfigsRenewsNoLink(): void
    {
        $this->app(); // registers the encrypter the Server casts need
        foreach (Delivery::cases() as $delivery) {
            $server = new Server(['driver' => 'eylandoo', 'base_url' => self::FORM['base_url'], 'meta' => ['delivery' => $delivery->value]]);

            self::assertSame(!$delivery->configs(), (new EylandooDriver())->capabilitiesOf($server)->linkRotation, $delivery->value);
            self::assertNull((new EylandooDriver())->problemOf($server));
        }
    }

    public function testTheKeyTheClockAndTheOptionsAreKept(): void
    {
        self::assertSame([
            'base_url' => 'https://panel.example.com:5000',
            'auth_mode' => 'token',
            'api_token' => self::KEY,
            'meta.panel_timezone' => 'UTC',
            'meta.verify_tls' => true,
            'meta.timeout' => 30,
            'meta.subscription_url' => 'https://sub.example.com/sub',
            'proxy_enabled' => false,
        ], self::check(['base_url' => ' https://panel.example.com:5000/ ', 'panel_timezone' => 'UTC', 'subscription_url' => 'https://sub.example.com/sub/'] + self::FORM));
        self::assertSame(['Asia/Tehran', 'Asia/Tehran'], [self::check(self::FORM)['meta.panel_timezone'], self::check(['panel_timezone' => ''] + self::FORM)['meta.panel_timezone']], 'left out or blank: Tehran');
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        self::assertEqualsCanonicalizing(['base_url', 'api_token', 'panel_timezone', 'timeout'], array_keys(self::errors(['base_url' => 'panel.example.com', 'api_token' => 'a key', 'panel_timezone' => 'Europe/Paris', 'timeout' => 1] + self::FORM)));
        self::assertSame(['auth_mode'], array_keys(self::errors(['auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw'] + self::FORM)), 'a login is no way in');
        // Every documented route is at the panel's root: a path is its sign-in page's.
        foreach (['https://panel.example.com:5000/my_panel', 'https://panel.example.com/api/v1', 'https://panel.example.com/sub/x/y'] as $url) {
            self::assertSame(['base_url'], array_keys(self::errors(['base_url' => $url] + self::FORM)), $url);
        }
    }

    public function testAStoredKeyIsKeptOnItsHostAndNeverSentToAnother(): void
    {
        $kept = static fn(Field $field): mixed => ['base_url' => 'https://panel.example.com:5000', 'auth_mode' => 'token', 'api_token' => 'stored-key'][$field->key] ?? null;

        self::assertSame('stored-key', self::check(['api_token' => ''] + self::FORM, $kept)['api_token']);
        foreach ([['base_url' => 'https://evil.example:5000'], ['base_url' => 'http://panel.example.com:5000'], ['verify_tls' => false], ['proxy_enabled' => true, 'proxy_host' => 'proxy.example.com', 'proxy_port' => 1080]] as $moved) {
            $errors = self::errors($moved + ['api_token' => ''] + self::FORM, $kept);
            self::assertSame(['api_token'], array_keys($errors));
            self::assertStringStartsWith(PanelConnection::MOVED, $errors['api_token'][0]);
        }
    }

    /** The zone kept with the server is the one its ends are written in; one no longer offered is Tehran. */
    public function testAStoredServerWritesItsEndsOnItsPanelsClock(): void
    {
        $this->app(); // registers the encrypter the Server casts need
        foreach (['UTC' => '2030-01-02', 'Asia/Tehran' => '2030-01-03', 'Europe/Paris' => '2030-01-03'] as $zone => $date) {
            $panel = new FakePanel();
            $panel->raw(...array_map(self::json(...), [
                ['success' => true, 'total_users' => 1, 'allowed_resources' => ['nodes' => [], 'wg_instances' => [], 'singbox_inbounds' => []]],
                ['success' => false, 'message' => 'No.'],
            ]));
            $server = new Server(['driver' => 'eylandoo', 'base_url' => self::FORM['base_url'], 'api_token' => self::KEY, 'meta' => ['panel_timezone' => $zone]]);
            $provider = (new EylandooDriver())->connect($server, new PanelHttp($panel->client(), new NullLogger()));
            try {
                $provider->createClient(['openvpn'], new ClientSpec('amir_1', expiry: Expiry::at(new \DateTimeImmutable('2030-01-01 22:00:00 UTC'))));
            } catch (\RuntimeException) {
                // Refused: what was sent is what is looked at.
            }

            self::assertSame($date, $panel->params(1)['expiry_date_str'], $zone);
            self::assertSame(self::KEY, $panel->request(1)->getHeaderLine('X-API-KEY'));
        }
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * @param array<string, mixed> $input
     * @param (\Closure(Field<mixed>): mixed)|null $kept
     * @return array<string, mixed>
     */
    private static function check(array $input, ?\Closure $kept = null): array
    {
        return (new EylandooDriver())->describe()->form->check($input, $kept ?? static fn(): mixed => null);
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
