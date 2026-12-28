<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\XPanel;

use App\Modules\Providers\Drivers\XPanel\XPanelApiException;
use App\Modules\Providers\Drivers\XPanel\XPanelClient;
use App\Modules\Providers\Drivers\XPanel\XPanelDriver;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\PanelSecrets;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\PanelFailures;
use Tests\Support\PlainPersian;

/**
 * The X-Panel transport: where the token goes, and every way the panel, or something in front of it, answers, as a typed
 * failure — a refusal, a name taken and a user that is not there among them, each of which it says with a 200.
 */
final class XPanelClientTest extends TestCase
{
    use CatchesPanelFailures;
    use PlainPersian;

    private FakeXPanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakeXPanel();
    }

    public function testTheTokenGoesInThePathOfAGetAndTheFormOfAPost(): void
    {
        $this->panel->has();
        $client = $this->panel->client();
        $client->get('listuser');
        self::assertTrue($client->write('deactive', 'amir_1', 'User Deactivated', ['email' => null]));
        $client->kill('amir_1');

        [$get, $post, $kill] = array_column($this->panel->history, 'request');
        self::assertSame('/api/' . FakeXPanel::TOKEN . '/listuser', $get->getUri()->getPath());
        self::assertSame(['/api/deactive', ''], [$post->getUri()->getPath(), $post->getUri()->getQuery()]);
        self::assertStringStartsWith('application/x-www-form-urlencoded', $post->getHeaderLine('Content-Type'));
        self::assertSame('token=' . FakeXPanel::TOKEN . '&username=amir_1', (string) $post->getBody(), 'a field with nothing to say is left out');
        self::assertSame(['GET', '/api/' . FakeXPanel::TOKEN . '/kill/user/amir_1'], [$kill->getMethod(), $kill->getUri()->getPath()]);
        foreach ([$get, $post, $kill] as $request) {
            self::assertSame('application/json', $request->getHeaderLine('Accept'), 'without it a refused field is a redirect');
        }
    }

    public function testATokenThatIsNotThereIsSaidSoBeforeAnyCall(): void
    {
        foreach ([null, ''] as $token) {
            $failure = self::failure(fn() => $this->panel->client($token)->get('listuser'));
            self::assertInstanceOf(AuthenticationException::class, $failure);
            self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        }
        self::assertSame([], $this->panel->history);
    }

    /** The panel ends a call it refuses with a page, and a 200: never a success, whatever was asked. */
    public function testARefusedTokenOrAddressIsARefusalThoughItIsA200(): void
    {
        $this->panel->has();
        $client = $this->panel->client('1767000000ZZZZZZZZZZZZZZZ');
        foreach ([
            'a read' => static fn() => $client->user('amir_1'),
            'a write' => static fn() => $client->write('delete', 'amir_1', 'User Deleted'),
            'the write by GET' => static fn() => $client->kill('amir_1'),
        ] as $case => $call) {
            $failure = self::failure($call, $case);
            self::assertInstanceOf(AuthenticationException::class, $failure, $case);
            self::assertSame([AuthenticationFailure::Token, 200], [$failure->failure, $failure->httpStatus], $case);
            self::assertStringContainsString("\u{2068}IP\u{2069} مجاز", $failure->hint, $case);
            self::assertTrue($failure->unavailable(), $case);
            self::assertFalse($failure->mayHaveBeenDone(), $case);
        }
        self::assertCount(1, $this->panel->users);
    }

    /** A user whose note holds the page's heading is a user all the same. */
    public function testTheRefusalsWordsInsideJsonAreNoRefusal(): void
    {
        $this->panel->has(['desc' => 'Limit Access']);

        self::assertCount(2, $this->panel->client()->user('amir_1'));
    }

    public function testThePanelsOwnWordsForAUserAndANameAreHeldWhole(): void
    {
        self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $this->panel->client()->user('amir_1')));

        $this->panel->fail(FakeXPanel::json(['message' => 'User Exist']));
        $taken = self::failure(fn() => $this->panel->client()->write('adduser', 'amir_1', 'User Created'));
        self::assertInstanceOf(XPanelApiException::class, $taken);
        self::assertSame(409, $taken->httpStatus);

        $this->panel->fail(FakeXPanel::json(['message' => 'Not Exist User table']));
        $other = self::failure(fn() => $this->panel->client()->write('active', 'amir_1', 'User Activated'));
        self::assertInstanceOf(UnexpectedResponseException::class, $other);
        self::assertTrue($other->mayHaveBeenDone(), 'a success in words the shop does not know');
    }

    public function testAWriteIsDoneOnItsOwnWordsAndASilentOneSaysNothing(): void
    {
        $this->panel->fail(FakeXPanel::json(['message' => 'User Deleted']))->fail(new Response(200, [], ''), 1)->fail(FakeXPanel::json(['message' => 'User Activated']), 2);
        $client = $this->panel->client();

        self::assertTrue($client->write('delete', 'amir_1', 'User Deleted'));
        self::assertFalse($client->write('delete', 'amir_1', 'User Deleted'));
        self::assertTrue(self::failure(static fn() => $client->write('delete', 'amir_1', 'User Deleted'))->mayHaveBeenDone(), 'another action\'s words');
    }

    public function testAFieldThePanelWouldNotTakeIsItsRefusal(): void
    {
        $this->panel->fail(FakeXPanel::json(['message' => 'The expdate field must be a date after today.', 'errors' => ['expdate' => ['x']]], 422));
        $failure = self::failure(fn() => $this->panel->client()->write('edituser', 'amir_1', 'User Updated'));

        self::assertInstanceOf(XPanelApiException::class, $failure);
        self::assertSame([422, 'The expdate field must be a date after today.', false, false], [$failure->httpStatus, $failure->panelMessage, $failure->mayHaveBeenDone(), $failure->hidesAnothersClient()]);
        self::assertStringContainsString('POST /api/edituser', $failure->getMessage());
    }

    public function testAnUnknownRouteARedirectAndAnotherSiteAreAWrongAddress(): void
    {
        foreach ([
            '/cp' => FakeXPanel::json(['message' => 'The route api/x/listuser could not be found.'], 404),
            'https' => new Response(301, ['Location' => 'https://xp.example:8083/api/' . FakeXPanel::TOKEN . '/listuser']),
            'پورت' => new Response(200, ['Content-Type' => 'text/html'], '<html><title>Google</title><body>Search</body></html>'),
        ] as $hint => $answer) {
            $this->panel->fail($answer);
            $failure = self::failure(fn() => $this->panel->client()->get('listuser'), $hint);
            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $hint);
            self::assertStringContainsString($hint, $failure->hint);
            self::assertTrue($failure->unavailable(), $hint);
            self::assertStringNotContainsString(FakeXPanel::TOKEN, $failure->location . $failure->getMessage() . $failure->excerpt);
        }
    }

    /** The token is in the address of a GET, so whatever repeats that address repeats it; a new password is in a form. */
    public function testNoFailureCarriesTheTokenOrACustomersPassword(): void
    {
        $said = 'bad ' . FakeXPanel::TOKEN . ' and NEWPASS234567 at /api/' . FakeXPanel::TOKEN . '/user';
        foreach ([
            'its refusal' => FakeXPanel::json(['message' => $said], 400),
            'its error' => FakeXPanel::json(['message' => $said], 500),
            'a page' => new Response(502, ['Content-Type' => 'text/html'], "<html><body>{$said}</body></html>"),
            'a redirect' => new Response(302, ['Location' => '/login?back=/api/' . FakeXPanel::TOKEN . '/user&p=NEWPASS234567']),
            'no answer' => PanelFailures::curl('cURL error 7: Failed to connect for https://xp.example:8082/api/' . FakeXPanel::TOKEN . '/user NEWPASS234567'),
        ] as $case => $answer) {
            foreach (['read', 'write'] as $kind) {
                $this->panel->fail($answer);
                $client = $this->panel->client();
                $failure = self::failure(static fn() => $kind === 'read' ? $client->get('listuser') : $client->write('edituser', 'amir_1', 'User Updated', ['password' => 'NEWPASS234567']), $case);
                $words = $failure->getMessage() . (string) json_encode(get_object_vars($failure), JSON_UNESCAPED_SLASHES);
                self::assertStringNotContainsString(FakeXPanel::TOKEN, $words, "{$case}: {$kind}");
                if ($kind === 'write') {
                    self::assertStringNotContainsString('NEWPASS234567', $words, $case);
                }
                if ($case === 'its refusal') {
                    self::assertStringContainsString(PanelSecrets::MASK, $words, 'its words stay but for the secrets');
                }
            }
        }
    }

    public function testAnAnswerCutShortQuotesNothingAndNoAnswerIsAConnection(): void
    {
        foreach (['read' => false, 'write' => true] as $kind => $mayHave) {
            $this->panel->fail(new Response(200, ['Content-Type' => 'application/json'], '[{"username":"amir_1","password":"OLDPASS'))->fail(PanelFailures::curl('cURL error 6: Could not resolve host: xp.example'), 1);
            $client = $this->panel->client();
            $call = static fn() => $kind === 'read' ? $client->get('listuser') : $client->write('active', 'amir_1', 'User Activated');

            $short = self::failure($call);
            self::assertInstanceOf(UnexpectedResponseException::class, $short);
            self::assertStringNotContainsString('OLDPASS', $short->getMessage() . $short->excerpt);
            self::assertSame($mayHave, $short->mayHaveBeenDone(), $kind);
            self::assertInstanceOf(ConnectionException::class, self::failure($call));
        }
    }

    public function testEveryHintIsPlainPersian(): void
    {
        $hints = [];
        foreach ([XPanelApiException::class, XPanelClient::class] as $class) {
            foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
                if (str_starts_with($constant->getName(), 'HINT_')) {
                    $hints[$class . '::' . $constant->getName()] = $constant->getValue();
                }
            }
        }
        $hints['no links'] = (new XPanelDriver())->capabilities()->noLinks;
        self::assertGreaterThanOrEqual(11, count($hints), 'each class\'s hints, private ones too');

        foreach ($hints as $name => $hint) {
            self::assertIsString($hint, $name);
            self::assertNotSame('', $hint, $name);
            self::assertPlainPersian($hint, $name);
            self::assertLatinSetApart($hint, $name);
        }
    }
}
