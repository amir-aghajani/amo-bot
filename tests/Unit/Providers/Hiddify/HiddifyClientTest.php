<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Hiddify;

use App\Core\Application;
use App\Modules\Providers\Drivers\Hiddify\HiddifyApiException;
use App\Modules\Providers\Drivers\Hiddify\HiddifyClient;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;

/**
 * The Hiddify transport: an admin's UUID, in lower case, as the `Hiddify-API-Key` of every call under the admin path, a
 * User-Agent Hiddify's bot list does not know, and every way the panel — or HAProxy's decoy site in front of it — can
 * answer, as a typed failure that quotes no user's UUID and none of an error's statement.
 */
final class HiddifyClientTest extends TestCase
{
    use CatchesPanelFailures;

    private const BASE = 'https://hd.test/Ad7Pq2Lm9Xc';
    private const KEY = '6F1C2A3B-4D5E-4F60-8A1B-2C3D4E5F6A7B';
    private const USER = 'b1c0e3f4-1234-4abc-8def-0123456789ab';

    /**
     * ua-parser's spider patterns (uap-core regexes.yaml, the device parser Hiddify's `is_bot` reads), the ones a
     * connector's name could meet; matched case-insensitively.
     */
    private const SPIDERS = '/bot|BUbiNG|zao|borg|DBot|oegp|silk|Xenu|zeal|^NING|CCBot|crawl|htdig|lycos|slurp|teoma|voila|yahoo|Sogou|CiBra|Nutch|^Java\/|^JNLP\/|Daumoa|Daum|Genieo|ichiro|larbin|pompos|Scrapy|snappy|speedy|spider|vortex|crawler|favicon|indexer|Riddler|scooter|scraper|scrubby|WhatWeb|WinHTTP|archiver|Netvibes|charlotte|findlinks|Retreiver|TLSProber|WordPress|wsr\-agent|netresearch|searchsight|http%20client|Python-urllib|dataparksearch|converacrawler|AppEngine-Google|heritrix|NewsGator|PagePeeker|Reaper|ZooShot|holmes|Pingdom|StatusCake|WhatsApp|masscan|Qwantify|Yeti|OgScrper|RecipeRadar/i';

    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
    }

    public function testTheKeyInLowerCaseAndTheShopsAgentGoWithEveryCallUnderTheAdminPath(): void
    {
        $this->panel->raw(self::json(200, [['uuid' => self::USER, 'name' => 'amir_1']]), self::json(200, ['uuid' => self::USER, 'enable' => false]));
        $client = $this->client();

        self::assertSame([['uuid' => self::USER, 'name' => 'amir_1']], $client->get(HiddifyClient::ADMIN . '/user/'));
        $client->patch(HiddifyClient::ADMIN . '/user/' . self::USER . '/', ['enable' => false]);

        self::assertSame(['GET /Ad7Pq2Lm9Xc/api/v2/admin/user/', 'PATCH /Ad7Pq2Lm9Xc/api/v2/admin/user/' . self::USER . '/'], $this->panel->calls(), 'every route with its slash');
        foreach ([0, 1] as $i) {
            $request = $this->panel->request($i);
            self::assertSame(strtolower(self::KEY), $request->getHeaderLine('Hiddify-API-Key'), '10.x looks the key up as it is sent');
            self::assertSame('Amo-Connector/' . Application::VERSION, $request->getHeaderLine('User-Agent'));
            self::assertSame('application/json', $request->getHeaderLine('Accept'));
            self::assertSame('', $request->getHeaderLine('Authorization'));
        }
        self::assertSame(['enable' => false], $this->panel->params(1));
    }

    public function testTheShopsAgentIsNoBotHiddifyRefuses(): void
    {
        self::assertSame(1, preg_match(self::SPIDERS, Application::NAME . '/' . Application::VERSION), 'the shop\'s own User-Agent is refused: «bot»');
        self::assertSame(0, preg_match(self::SPIDERS, HiddifyClient::userAgent()));
    }

    public function testJsonSentAsAPageIsStillTheAnswer(): void
    {
        // 10.x answers all-configs with json.dumps() text, which Flask sends as text/html.
        $this->panel->raw(new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '{"chconfigs": [{"proxy_path_client": "Us3rP4th"}]}'), new Response(200, [], ''));

        self::assertSame(['chconfigs' => [['proxy_path_client' => 'Us3rP4th']]], $this->client()->get(HiddifyClient::ADMIN . '/all-configs/'));
        self::assertSame([], $this->client()->post(HiddifyClient::ADMIN . '/user/', ['name' => 'a']));
    }

    public function testAKeyThatIsNotThereIsSaidSoBeforeAnyCall(): void
    {
        $client = new HiddifyClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw'));

        $failure = self::failure(fn() => $client->get(HiddifyClient::ADMIN . '/me/'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertSame([], $this->panel->calls());
    }

    public function testARefusedKeyIsTheAuthenticationOn14AndBefore(): void
    {
        foreach (['14.x' => self::json(401, ['detail' => [], 'message' => 'Unauthorized']), 'before 14 (sic)' => self::json(403, ['msg' => 'Unathorized'])] as $case => $answer) {
            $this->panel->raw($answer);

            $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/me/'));

            self::assertInstanceOf(AuthenticationException::class, $failure, $case);
            self::assertSame(AuthenticationFailure::Token, $failure->failure);
            self::assertStringContainsString('«کلید API» همان UUID آخر لینک پنل ادمین است', $failure->hint);
            self::assertStringNotContainsStringIgnoringCase(self::KEY, $failure->getMessage());
            self::assertTrue($failure->unavailable());
        }
    }

    public function testAnyOther403IsAnotherAdminsUserNotAKeyRefused(): void
    {
        $this->panel->raw(self::json(403, ['msg' => 'You don\'t have permission to access this user']));

        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/user/' . self::USER . '/'));

        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertTrue($failure->hidesAnothersClient(), 'the shop counts such a name as taken');
        self::assertFalse($failure->unavailable());
        self::assertStringContainsString('زیرمجموعه ادمین', $failure->hint);
        self::assertSame('Hiddify GET /api/v2/admin/user/…/ failed: You don\'t have permission to access this user', $failure->getMessage(), 'the user\'s UUID is masked');
    }

    public function testAChildNodeFailsEveryCallAndSaysToUseTheParentPanel(): void
    {
        foreach ([
            'an admin\'s or agent\'s key there' => 'Only the super admin can manage a node; use the parent panel',
            'a write there' => 'Users and admins are managed on the parent panel; on a node they are read-only',
        ] as $case => $said) {
            $this->panel->raw(self::json(403, ['detail' => [], 'message' => $said]));

            $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/me/'));

            self::assertInstanceOf(HiddifyApiException::class, $failure, $case);
            self::assertTrue($failure->unavailable(), "{$case}: every call fails so");
            self::assertFalse($failure->hidesAnothersClient(), "{$case}: no name is taken by it");
            self::assertStringContainsString('پنل اصلی', $failure->hint);
        }
    }

    public function testOnlyHiddifysOwnWordsMeanNoSuchUser(): void
    {
        $this->panel->raw(self::json(404, ['detail' => [], 'message' => 'User not found']));
        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/user/' . self::USER . '/'));
        self::assertInstanceOf(NotFoundException::class, $failure);
        self::assertStringNotContainsString(self::USER, $failure->getMessage());

        $this->panel->raw(self::json(404, ['msg' => 'You have no user']));
        self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/user/')), 'an empty list');

        // A route the panel does not have — a panel too old, or Flask's own 404 — is no missing user.
        $this->panel->raw(self::json(404, ['detail' => [], 'message' => 'Not Found']));
        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/users/'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame(404, $failure->httpStatus);
        self::assertStringContainsString('10.50', $failure->hint);

        // Hiddify 11 answers one with a 500 quoting Werkzeug's 404.
        $this->panel->raw(self::json(500, ['msg' => '404 Not Found: The requested URL was not found on the server.']));
        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/users/'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame(404, $failure->httpStatus);
        self::assertSame('', $failure->excerpt);
    }

    public function testThePathOfAnotherSiteIsHiddifysDecoyAWrongAdminPath(): void
    {
        $this->panel->raw(new Response(200, ['Content-Type' => 'text/html'], '<html><head><title>Welcome</title></head><body><h1>My Blog</h1></body></html>'));
        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/me/'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame(200, $failure->httpStatus);
        self::assertStringContainsString('سایت پوششی', $failure->hint);
        self::assertTrue($failure->unavailable());

        $this->panel->raw(new Response(404, ['Content-Type' => 'text/html'], '<html><body><h1>404 Not Found</h1>nginx</body></html>'));
        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/me/'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertStringContainsString('تا پیش از UUID ادمین', $failure->hint);

        $this->panel->raw(new Response(403, ['Content-Type' => 'text/html'], '<html><body>Forbidden ' . self::USER . '</body></html>'));
        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/me/'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertStringNotContainsString(self::USER, $failure->excerpt, 'a page quoting a UUID keeps it to itself');

        $this->panel->raw(new Response(502, [], ''));
        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/me/'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame([502, ''], [$failure->httpStatus, $failure->hint]);
    }

    public function testJsonCutShortQuotesNoneOfIt(): void
    {
        $this->panel->raw(new Response(200, ['Content-Type' => 'application/json'], '[{"uuid": "' . self::USER . '", "wg_pk": "c2VjcmV0LWtleQ==", "ed25519_private_key": "-----BEGIN OPENSSH PRIVATE KEY-----\nb3Blbn'));

        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/user/'));

        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('an answer that is not whole JSON', $failure->excerpt);
        self::assertStringNotContainsString('c2VjcmV0', $failure->getMessage());
        self::assertStringNotContainsString('PRIVATE', $failure->getMessage());
        self::assertFalse($failure->mayHaveBeenDone(), 'a read changes nothing');

        $this->panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"uuid": "' . self::USER . '", "wg_pk": "c2Vj'));
        self::assertTrue(self::failure(fn() => $this->client()->post(HiddifyClient::ADMIN . '/user/', []))->mayHaveBeenDone(), 'a write answered as done');
    }

    public function testARedirectIsUnexpectedAndItsAddressKeepsNoUsersUuid(): void
    {
        $this->panel->raw(new Response(308, ['Location' => 'https://hd.test/Ad7Pq2Lm9Xc/api/v2/admin/user/' . self::USER . '/']));

        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/user/' . self::USER));

        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertTrue($failure->isRedirect());
        self::assertSame('https://hd.test/Ad7Pq2Lm9Xc/api/v2/admin/user/…/', $failure->location);
    }

    public function testAPathThatIsNotTheAdminsAndARefusedAgentFailEveryCall(): void
    {
        $this->panel->raw(self::json(400, ['msg' => 'invalid request']));
        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/me/'));
        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertTrue($failure->unavailable());
        self::assertFalse($failure->hidesAnothersClient());
        self::assertStringContainsString('مسیر ادمین نیست', $failure->hint);

        $this->panel->raw(self::json(400, ['detail' => [], 'message' => 'invalid']));
        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/me/'));
        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertTrue($failure->unavailable());
        self::assertStringContainsString('User-Agent', $failure->hint);
    }

    public function testAUuidTakenAlreadyIsAClashThatMadeNothing(): void
    {
        $this->panel->raw(self::json(400, ['msg' => 'The user exists']));
        $failure = self::failure(fn() => $this->client()->post(HiddifyClient::ADMIN . '/user/', ['uuid' => self::USER]));
        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertSame([400, 'The user exists'], [$failure->httpStatus, $failure->panelMessage]);
        self::assertFalse($failure->mayHaveBeenDone());

        // A 13.x panel's deleted user keeps its UUID: the database refuses it, and Hiddify quotes the whole statement.
        $this->panel->raw(self::json(500, ['msg' => '(pymysql.err.IntegrityError) (1062, "Duplicate entry \'' . self::USER . '\' for key \'uuid\'") [SQL: INSERT INTO user (uuid, name, ed25519_private_key) VALUES (%s, %s, %s)] [parameters: (\'' . self::USER . '\', \'amir_1\', \'-----BEGIN OPENSSH PRIVATE KEY-----\')]']));
        $failure = self::failure(fn() => $this->client()->post(HiddifyClient::ADMIN . '/user/', ['uuid' => self::USER]));
        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertFalse($failure->mayHaveBeenDone(), 'the database refused it');
        self::assertSame('Duplicate entry', $failure->panelMessage);
        self::assertStringNotContainsString(self::USER, $failure->getMessage());
        self::assertStringNotContainsString('PRIVATE KEY', $failure->getMessage());
    }

    public function testAServerErrorOnAWriteMayHaveBeenDoneAndQuotesOnlyAShortSentenceOfItsOwn(): void
    {
        $this->panel->raw(self::json(502, ['msg' => 'Unknown issue! User is not patched']));
        $failure = self::failure(fn() => $this->client()->patch(HiddifyClient::ADMIN . '/user/' . self::USER . '/', ['enable' => true]));
        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());
        self::assertSame('Unknown issue! User is not patched', $failure->panelMessage);

        $this->panel->raw(self::json(500, ['msg' => "(pymysql.err.OperationalError) (2013, 'Lost connection')\n[SQL: UPDATE user SET wg_pk=%s]\n[parameters: ('c2VjcmV0')]"]));
        $failure = self::failure(fn() => $this->client()->delete(HiddifyClient::ADMIN . '/user/' . self::USER . '/'));
        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());
        self::assertSame('', $failure->panelMessage, 'an exception\'s whole text may quote what it failed on');
        self::assertStringNotContainsString('c2VjcmV0', $failure->getMessage());

        $this->panel->raw(self::json(500, ['msg' => 'boom']));
        self::assertFalse(self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/user/'))->mayHaveBeenDone(), 'a read changes nothing');
    }

    public function testALimitOfTheKeysAdminIsRefusedWithWhatToDo(): void
    {
        $this->panel->raw(self::json(400, ['msg' => 'Active user limit reached: disable another user or raise max active users']));

        $failure = self::failure(fn() => $this->client()->patch(HiddifyClient::ADMIN . '/user/' . self::USER . '/', ['enable' => true]));

        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertStringContainsString('سقف', $failure->hint);
        self::assertStringStartsWith('پنل درخواست را رد کرد. ادمین «کلید API» به سقف', ProviderErrorPresenter::explain($failure)['message']);
    }

    public function testAValidationNamesTheFieldsItRefusedNeverTheValues(): void
    {
        // Marshmallow (before 14): a field and its messages.
        $this->panel->raw(self::json(422, ['detail' => ['json' => ['usage_limit_GB' => ['Not a valid number.'], 'lang' => ['Unknown field.']]], 'message' => 'Validation error']));
        $failure = self::failure(fn() => $this->client()->post(HiddifyClient::ADMIN . '/user/', ['usage_limit_GB' => 'x']));
        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertSame('Validation error: usage_limit_GB: Not a valid number.; lang: Unknown field.', $failure->panelMessage);

        // Pydantic (14): each issue with where, why — and the value, left out.
        $this->panel->raw(self::json(422, ['detail' => ['json' => [['loc' => ['uuid'], 'msg' => 'Value error, invalid uuid', 'type' => 'value_error', 'input' => 'wg-secret-value']]], 'message' => 'Validation error']));
        $failure = self::failure(fn() => $this->client()->patch(HiddifyClient::ADMIN . '/user/' . self::USER . '/', ['uuid' => 'x']));
        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertSame('Validation error: uuid: Value error, invalid uuid', $failure->panelMessage);
        self::assertStringNotContainsString('wg-secret-value', $failure->getMessage());
    }

    public function testNothingAnsweringIsAConnectionFailure(): void
    {
        $this->panel->refuse(PanelFailures::curl('cURL error 7: Failed to connect to hd.test port 443: Connection refused'));

        $failure = self::failure(fn() => $this->client()->get(HiddifyClient::ADMIN . '/me/'));

        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Refused, $failure->failure);
    }

    public function testTheServersTimeoutAndTlsChoiceTuneEveryRequestAndRedirectsAreNotFollowed(): void
    {
        $this->panel->raw(self::json(200, ['status' => 200, 'msg' => 'ok']));
        $client = new HiddifyClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE, verifyTls: false, timeout: 7), new PanelCredentials(AuthMode::Token, token: self::KEY));

        $client->delete(HiddifyClient::ADMIN . '/user/' . self::USER . '/');

        $options = $this->panel->options(0);
        self::assertFalse($options['verify']);
        self::assertSame(7.0, $options['timeout']);
        self::assertFalse($options['allow_redirects']);
        self::assertFalse($options['http_errors']);
    }

    private function client(): HiddifyClient
    {
        return new HiddifyClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Token, token: self::KEY));
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
