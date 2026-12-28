<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Ibsng;

use App\Modules\Providers\Drivers\Ibsng\IbsngApiException;
use App\Modules\Providers\Drivers\Ibsng\IbsngClient;
use App\Modules\Providers\Drivers\Ibsng\IbsngProvider;
use App\Modules\Providers\Drivers\Ibsng\Method;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelSecrets;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\Support\PlainPersian;

/**
 * The IBSng transport: one signed call at a time, of the few methods the shop has a use for, and every way the panel, or
 * something in front of it, can answer, as a typed failure.
 */
final class IbsngClientTest extends TestCase
{
    use CatchesPanelFailures;
    use PlainPersian;

    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
    }

    /** The admin the shop signs in as may do anything on that server: what it can be asked is this list, whole. */
    public function testTheMethodsItCanCallAreTheseAlone(): void
    {
        self::assertSame([
            'util.version',
            'perm.hasPerm',
            'group.listGroups',
            'group.getGroupInfo',
            'charge.listChargeRules',
            'user.getUserInfo',
            'user.searchUser',
            'report.getOnlineUsers',
            'user.addNewUsers',
            'user.updateUserAttrs',
            'user.delUser',
            'user.killUser',
            'normal_user.changePassword',
        ], array_column(Method::cases(), 'value'));

        $files = glob(dirname(__DIR__, 4) . '/app/Modules/Providers/Drivers/Ibsng/*.php') ?: [];
        self::assertCount(6, $files);
        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression('/debug.?code|changePermission|saveDefs|addNewAdmin/i', (string) file_get_contents($file), basename($file));
        }
    }

    public function testACallIsSignedAndPostedToTheAddressItself(): void
    {
        $this->panel->raw(IbsngAnswers::ok(['30d', 'VIP']));

        self::assertSame(['30d', 'VIP'], $this->client()->call(Method::Groups, ['active' => true]));

        self::assertSame(['POST /shop-rpc/'], $this->panel->calls());
        self::assertSame('text/xml', $this->panel->request(0)->getHeaderLine('Content-Type'));
        self::assertSame(['group.listGroups', ['active' => true, 'auth_type' => 'ADMIN', 'auth_pass' => 'S3cret & pass', 'auth_name' => 'shop']], IbsngAnswers::called($this->panel->request(0)));
    }

    public function testWithoutASignInNothingIsAsked(): void
    {
        $failure = self::failure(fn() => $this->client(password: '')->call(Method::Groups));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertSame([], $this->panel->calls());
    }

    public function testAnAdminNotLetInSaysWhy(): void
    {
        foreach ([
            'INCORRECT_PASSWORD|Incorrect password' => [AuthenticationFailure::Login, ''],
            'ADMIN_USERNAME_INVALID|Admin Username shop is invalid' => [AuthenticationFailure::Login, ''],
            'ADMIN_LOCKED|Admin account is locked' => [AuthenticationFailure::Login, 'قفل'],
            'ADDRESS_BANNED|You are not authorized to login from this address' => [AuthenticationFailure::Login, 'LIMIT LOGIN ADDR'],
            "DONT_HAVE_PERMISSION|Admin doesn't have permission" => [AuthenticationFailure::Scope, 'GOD'],
            'ACCESS_DENIED|Access Denied' => [AuthenticationFailure::Scope, 'GOD'],
        ] as $said => [$kind, $hint]) {
            foreach ([Method::Groups, Method::UpdateUser] as $method) {
                $this->panel->raw(IbsngAnswers::fault($said));
                $failure = self::failure(fn() => $this->client()->call($method), $said);

                self::assertInstanceOf(AuthenticationException::class, $failure, $said);
                self::assertSame([$kind, $said], [$failure->failure, $failure->panelMessage]);
                self::assertSame($hint === '', $failure->hint === '', $said);
                self::assertStringContainsString($hint, $failure->hint);
                self::assertFalse($failure->mayHaveBeenDone(), 'refused before anything is done');
            }
        }
    }

    public function testOnlyThePanelsWordsForAMissingUserAreOne(): void
    {
        foreach (['NORMAL_USERNAME_DOESNT_EXISTS|User with Internet username ali does not exists', 'USERID_DOESNT_EXISTS|User with user id 7 does not exists'] as $said) {
            $this->panel->raw(IbsngAnswers::fault($said));
            self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $this->client()->call(Method::UserInfo)), $said);
        }
        foreach (['GROUP_NAME_INVALID|Group name x is invalid', 'relation "users" does not exist', 'VOIP_USERNAME_DOESNT_EXISTS|User with VoIP username x does not exists'] as $said) {
            $this->panel->raw(IbsngAnswers::fault($said));
            self::assertInstanceOf(IbsngApiException::class, self::failure(fn() => $this->client()->call(Method::UserInfo)), $said);
        }
    }

    /** A refusal in IBSng's own words did nothing; Python's or the database's error may have come after the change was kept. */
    public function testAFaultWithoutAKeyLeavesAWriteOpen(): void
    {
        foreach ([
            'NORMAL_USERNAME_EXISTS|Internet username(s) ali already exist' => [409, false],
            'ACCESS_TO_USER_DENIED|You have not access to user id 7' => [403, false],
            'INVALID_MULTI_LOGIN|Invalid Multi Login Value' => [422, false],
            'Handler --user-- has not method --updateUserAttrs--' => [404, false],
            'Handler --normal_user-- not found' => [404, false],
            "'normal_password'" => [500, true],
            'ERROR:  deadlock detected' => [500, true],
            'INTERNAL_ERROR|Internal Error' => [500, true],
        ] as $said => [$status, $maybe]) {
            $this->panel->raw(IbsngAnswers::fault($said), IbsngAnswers::fault($said));
            $write = self::failure(fn() => $this->client()->call(Method::UpdateUser), $said);
            $read = self::failure(fn() => $this->client()->call(Method::UserInfo), $said);

            self::assertInstanceOf(IbsngApiException::class, $write, $said);
            self::assertSame([$status, $said, $maybe], [$write->httpStatus, $write->panelMessage, $write->mayHaveBeenDone()]);
            self::assertSame($status === 403, $write->hidesAnothersClient(), 'only another admin\'s user is one');
            self::assertFalse($read->mayHaveBeenDone(), 'a read writes nothing');
            self::assertFalse($write->unavailable());
        }
    }

    /** Behind a proxy or not, the port that listens to its own server alone is what an owner meets first. */
    public function testAClosedPortSaysHowToOpenIt(): void
    {
        foreach (['cURL error 7: Failed to connect to ibs.example port 1235: Connection refused', 'cURL error 28: Connection timed out after 10001 milliseconds', PanelFailures::TIMEOUT] as $said) {
            $this->panel->refuse(PanelFailures::curl($said));
            $failure = self::failure(fn() => $this->client()->call(Method::UpdateUser), $said);

            self::assertInstanceOf(ConnectionException::class, $failure, $said);
            self::assertStringContainsString('IBS_SERVER_IP', $failure->hint);
            self::assertSame($said === PanelFailures::TIMEOUT, $failure->mayHaveBeenDone(), "{$said}: the hint changes nothing of it");
        }
        $this->panel->refuse(PanelFailures::curl('cURL error 6: Could not resolve host: ibs.example'));
        $failure = self::failure(fn() => $this->client()->call(Method::Groups));
        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame('', $failure->hint, 'a name not found is no closed port');
    }

    /** HTTP 500 without a word is IBSng's own error, of the one call: no web server's page, nor the server out of reach. */
    public function testIbsngsOwnErrorIsOfTheCallAlone(): void
    {
        foreach ([[Method::UserInfo, false], [Method::UpdateUser, true]] as [$method, $maybe]) {
            $this->panel->raw(new Response(500, [], ''));
            $failure = self::failure(fn() => $this->client()->call($method));

            self::assertInstanceOf(IbsngApiException::class, $failure);
            self::assertSame([500, false, $maybe], [$failure->httpStatus, $failure->unavailable(), $failure->mayHaveBeenDone()]);
        }
    }

    /** Behind the web server of its own machine, IBSng takes every caller for itself. */
    public function testAnAdminHeldToAddressesIsToldWhichOneIbsngSees(): void
    {
        $this->panel->raw(IbsngAnswers::fault('ADDRESS_BANNED|You are not authorized to login from this address'));
        $failure = self::failure(fn() => $this->client()->call(Method::Groups));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertStringContainsString('هاست فروشگاه', $failure->hint);
        self::assertStringContainsString('127.0.0.1', $failure->hint);
    }

    public function testAnswersThatAreNotTheApiAreUnexpectedEachWithItsCause(): void
    {
        $page = static fn(int $status): Response => new Response($status, ['Content-Type' => 'text/html'], '<html><body><h1>It works</h1></body></html>');
        foreach ([
            'the web pages' => [$page(200), 'XML-RPC', 'It works'],
            'a path the web server does not have' => [$page(404), 'XML-RPC', 'It works'],
            'an address not allowed' => [$page(403), 'مجاز کنید', 'It works'],
            'the core down behind its proxy' => [$page(503), 'روشن است', 'It works'],
            'a redirect' => [new Response(301, ['Location' => 'https://ibs.example/shop-rpc/']), 'https', ''],
        ] as $case => [$answer, $hint, $excerpt]) {
            $this->panel->raw($answer);
            $failure = self::failure(fn() => $this->client()->call(Method::Groups), $case);

            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $case);
            self::assertStringContainsString($hint, $failure->hint, $case);
            self::assertSame($excerpt, $failure->excerpt, $case);
            self::assertTrue($failure->unavailable());
        }
    }

    /** An answer of the panel's holds its customers' passwords: cut short, none of it is quoted, and a write may be done. */
    public function testAnAnswerCutShortQuotesNothing(): void
    {
        $whole = (string) IbsngAnswers::ok(['normal_password' => 'customers-pass'])->getBody();
        foreach ([[Method::UpdateUser, true], [Method::UserInfo, false]] as [$method, $maybe]) {
            // Cut anywhere, within the declaration or its first element too.
            $cuts = array_map(static fn(int $length): string => substr($whole, 0, $length), range(0, strlen(rtrim($whole)) - 1));
            foreach ([...$cuts, '{"error":"x"}'] as $body) {
                $this->panel->raw(new Response(200, [], $body));
                $failure = self::failure(fn() => $this->client()->call($method), $body);

                self::assertInstanceOf(UnexpectedResponseException::class, $failure, $body);
                self::assertStringNotContainsString('customers', $failure->getMessage() . $failure->excerpt);
                self::assertSame($maybe, $failure->mayHaveBeenDone(), $body);
            }
        }
    }

    /** The free IBSng is told by its words as it said them: a password that is one of them hides it in what people read. */
    public function testTheFreeIbsngIsKnownWhateverTheAdminsPassword(): void
    {
        foreach (['S3cret & pass', 'handler', 'method', 'Hand', 'version'] as $password) {
            $this->setUp();
            $this->panel->raw(IbsngAnswers::fault('Handler --util-- has not method --version--'), IbsngAnswers::ok(['VIP']), IbsngAnswers::ok(true));

            (new IbsngProvider($this->client($password), new NullLogger()))->testConnection();

            self::assertCount(3, $this->panel->calls(), $password);
        }
    }

    public function testAnAnswerPastWhatIsReadIsRefused(): void
    {
        $this->panel->raw(IbsngAnswers::ok(str_repeat('x', 5000)));
        $client = new IbsngClient(new PanelHttp($this->panel->client(), new NullLogger(), 4096), new PanelConnection('https://ibs.example'), new PanelCredentials(AuthMode::Password, username: 'shop', password: 'pw'));

        self::assertInstanceOf(ResponseTooLargeException::class, self::failure(static fn() => $client->call(Method::Groups)));
    }

    /** The panel may write back what it was sent: neither the admin's password nor the customer's new one is quoted. */
    public function testNoFailureQuotesAPassword(): void
    {
        $this->panel->raw(IbsngAnswers::fault('bad call S3cret & pass / new-customer-pass'));

        $failure = self::failure(fn() => $this->client()->call(Method::ChangePassword, ['password' => 'new-customer-pass'], ['new-customer-pass']));

        self::assertInstanceOf(IbsngApiException::class, $failure);
        self::assertSame('bad call ' . PanelSecrets::MASK . ' / ' . PanelSecrets::MASK, $failure->panelMessage);
        self::assertStringNotContainsString('pass /', $failure->getMessage());
    }

    public function testEveryHintIsPlainPersian(): void
    {
        $hints = ['commercial' => IbsngApiException::commercial('1.30')->hint, 'commercial, unsaid' => IbsngApiException::commercial('')->hint];
        foreach ([IbsngApiException::class, IbsngClient::class] as $class) {
            foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
                if (str_starts_with($constant->getName(), 'HINT_')) {
                    $hints[$class . '::' . $constant->getName()] = $constant->getValue();
                }
            }
        }
        self::assertGreaterThanOrEqual(18, count($hints));

        foreach ($hints as $name => $hint) {
            self::assertIsString($hint, $name);
            self::assertNotSame('', $hint, $name);
            self::assertPlainPersian($hint, $name);
            self::assertLatinSetApart($hint, $name);
        }
    }

    private function client(string $password = 'S3cret & pass'): IbsngClient
    {
        $connection = new PanelConnection('https://ibs.example/shop-rpc', secrets: $password === '' ? [] : [$password]);

        return new IbsngClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Password, username: 'shop', password: $password));
    }
}
