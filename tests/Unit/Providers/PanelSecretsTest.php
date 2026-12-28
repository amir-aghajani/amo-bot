<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Core\Drivers\Registry;
use App\Core\Forms\FieldType;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelSecrets;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * Whatever a panel says back at the shop — its server's token or password, plain or written another way, its secret path,
 * the token a sign-in gave —, no failure of any connector carries it, in its message or in what it keeps of the panel's
 * words: the check's answer, `last_error`, the reports and the log are all made of those.
 */
final class PanelSecretsTest extends TestCase
{
    use CatchesPanelFailures;

    /** With what an address, HTML and JSON each write otherwise. */
    private const SECRET = 'S3cr3t/T0k+en="9&x';
    private const PATH = 'H1ddenAdminPath';
    private const SESSION = 'eyJhbGciOiJIUzI1NiJ9.s1gn3dInT0ken.zzz';

    /** A two-factor secret as a form keeps one (Base32): a connector that signs in makes a code of it. */
    private const TOTP = 'JBSWY3DPEHPK3PXP';

    /** @return iterable<string, array{string, array<string, string>}> Every connector, by each secret its form keeps */
    public static function connectors(): iterable
    {
        foreach (['3x-ui', 'pasarguard', 'hmpanel', 'rebecca', 'remnawave', 'nxpanel', 'hiddify', 's-ui', 'guard', 'f-ui', 'w-ui', 'eylandoo', 'wgdashboard', 'x-panel', 'custom'] as $key) {
            yield "{$key}, a token" => [$key, ['api_token' => self::SECRET]];
            yield "{$key}, its proxy's password" => [$key, ['api_token' => 'eyJ.a.b', 'proxy_password' => self::SECRET]];
        }
        foreach (['3x-ui', 'pasarguard', 'marzban', 's-ui', 'guard', 'zagros', 'f-ui', 'vpn-ui', 'marzneshin', 'wg-easy', 'ibsng', 'custom'] as $key) {
            yield "{$key}, a password" => [$key, ['username' => 'root', 'password' => self::SECRET]];
        }
        foreach (['marzban', 'zagros', 'vpn-ui', 'marzneshin', 'wg-easy', 'ibsng'] as $key) {
            yield "{$key}, its proxy's password" => [$key, ['username' => 'root', 'password' => 'the password', 'proxy_password' => self::SECRET]];
        }
        yield 'remnawave, its gate key' => ['remnawave', ['api_token' => 'eyJ.a.b', 'password' => self::SECRET]];
        yield '3x-ui, its two-factor secret' => ['3x-ui', ['api_token' => 'eyJ.a.b', 'totp_secret' => self::SECRET]];
        yield 'vpn-ui, its two-factor secret' => ['vpn-ui', ['username' => 'root', 'password' => 'the password', 'totp_secret' => self::TOTP]];
    }

    /** @param array<string, string> $way */
    #[DataProvider('connectors')]
    public function testNoFailureCarriesWhatThePanelRepeatsOfItsServersSecrets(string $key, array $way): void
    {
        // The secret the panel repeats: the one this case keeps on its server.
        $secret = in_array(self::TOTP, $way, true) ? self::TOTP : self::SECRET;
        $name = $this->driver($key)->capabilities()->names->fit('amir_1');
        foreach (self::sayings($secret) as $case => $answer) {
            foreach ([
                'the connection test' => static fn(ProviderInterface $p) => $p->testConnection(),
                'a client' => static fn(ProviderInterface $p) => $p->findClient($name),
                'a write' => static fn(ProviderInterface $p) => $p->createClient(['1'], new ClientSpec($name)),
            ] as $call => $do) {
                $panel = new FakePanel();
                $panel->raw(...array_fill(0, 6, $answer));

                $failure = self::failure(fn() => $do($this->provider($key, $way, $panel)));
                self::assertNotSame([], $panel->calls(), "{$case}: {$call}: the panel was asked");
                self::assertHidden($failure, "{$case}: {$call}", $secret);
            }
        }
    }

    /** A sign-in's token is on no server: what the request carried is masked too. */
    public function testATokenASignInGaveIsHiddenAsTheServersOwnIs(): void
    {
        foreach (['marzban', 'pasarguard', 'guard', 'zagros', 'marzneshin'] as $key) {
            $panel = new FakePanel();
            $panel->raw(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['access_token' => self::SESSION, 'token' => self::SESSION])), new Response(400, ['Content-Type' => 'application/json'], (string) json_encode(['detail' => 'bad ' . self::SESSION, 'message' => 'bad ' . self::SESSION])));

            $failure = self::failure(fn() => $this->provider($key, ['username' => 'admin', 'password' => self::SECRET], $panel)->testConnection());

            self::assertStringNotContainsString(self::SESSION, self::said($failure), $key);
            self::assertStringContainsString(PanelSecrets::MASK, self::said($failure), "{$key}: its words stay but for the token");
        }

        // VPN-UI's sign-in gives a session cookie instead: a panel that repeats it has it masked the same.
        $panel = new FakePanel();
        $panel->raw(
            new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => 'vpn-ui=' . self::SESSION . '; Path=/; HttpOnly'], '{"success":true,"msg":"","obj":null}'),
            ...array_fill(0, 3, new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => false, 'msg' => 'bad session ' . self::SESSION, 'obj' => null]))),
        );
        $failure = self::failure(fn() => $this->provider('vpn-ui', ['username' => 'admin', 'password' => self::SECRET], $panel)->testConnection());
        self::assertStringNotContainsString(self::SESSION, self::said($failure), 'vpn-ui');
        self::assertStringContainsString(PanelSecrets::MASK, self::said($failure), 'vpn-ui: its words stay but for the cookie');
    }

    /** X-Panel's token is a part of the path of what is asked: a failure that names the address asked names it without. */
    public function testATokenInTheAddressAskedIsHidden(): void
    {
        $path = '/' . self::PATH . '/api/' . rawurlencode(self::SECRET) . '/user/amir_1';
        $page = static fn(int $status, string $said): Response => new Response($status, ['Content-Type' => 'text/html'], "<h1>{$said}</h1>");
        $answers = [
            'a server that names the address' => $page(404, "The requested URL {$path} was not found"),
            'one that names it decoded' => $page(500, 'GET ' . rawurldecode($path) . ' failed'),
            'an error in JSON' => new Response(500, ['Content-Type' => 'application/json'], (string) json_encode(['message' => "The route {$path} could not be found."])),
            'a redirect that keeps the path' => new Response(301, ['Location' => "https://de-1.example{$path}"]),
            'the transport\'s own words' => PanelFailures::curl(PanelFailures::TIMEOUT . " for https://de-1.example{$path}"),
        ];
        foreach ($answers as $case => $answer) {
            $panel = new FakePanel();
            PanelFailures::queue($panel, $answer);

            $failure = self::failure(fn() => $this->provider('x-panel', ['api_token' => self::SECRET], $panel)->findClient('amir_1'));

            self::assertStringContainsString(rawurlencode(self::SECRET), $panel->request(0)->getUri()->getPath(), "{$case}: the token was in the path");
            self::assertHidden($failure, $case);
        }
    }

    /**
     * IBSng's calls carry the admin's password in their body, as XML writes it: a page that prints the request, whole or
     * escaped, and a fault whose words quote it — the body, or the password it read — name it without.
     */
    public function testAPasswordInTheBodySentIsHidden(): void
    {
        $way = ['username' => 'root', 'password' => self::SECRET];
        $sent = new FakePanel();
        $sent->raw(new Response(500));
        self::failure(fn() => $this->provider('ibsng', $way, $sent)->findClient('amir_1'));
        $body = (string) $sent->request(0)->getBody();
        self::assertStringContainsString('<name>auth_pass</name><value><string>' . htmlspecialchars(self::SECRET, ENT_XML1 | ENT_NOQUOTES), $body, 'the password was in the body');
        $sentPart = substr($body, (int) strpos($body, '<name>auth_pass'), 120);

        $page = static fn(string $said): Response => new Response(500, ['Content-Type' => 'text/html'], $said);
        $fault = static fn(string $said): Response => new Response(200, ['Content-Type' => 'text/xml'], '<?xml version="1.0"?><methodResponse><fault><value><struct><member><name>faultCode</name><value><int>1</int></value></member><member><name>faultString</name><value><string>' . htmlspecialchars($said, ENT_XML1 | ENT_NOQUOTES) . '</string></value></member></struct></value></fault></methodResponse>');
        $answers = [
            'a page that prints the request' => $page($sentPart),
            'one that prints it escaped' => $page('<pre>' . htmlspecialchars($sentPart) . '</pre>'),
            'a fault that quotes the request' => $fault("bad call: {$sentPart}"),
            'a fault that quotes the password' => $fault("INCORRECT_PASSWORD|Wrong password '" . self::SECRET . "'"),
            'a fault of its code' => $fault("KeyError: {'auth_pass': '" . self::SECRET . "'}"),
        ];
        foreach ($answers as $case => $answer) {
            $panel = new FakePanel();
            $panel->raw($answer);

            self::assertHidden(self::failure(fn() => $this->provider('ibsng', $way, $panel)->findClient('amir_1')), $case);
        }
    }

    /** A page's start is cut after it is masked: a cut through a secret would leave a part no mask finds. */
    public function testASecretTheExcerptsEndFallsInIsHiddenWhole(): void
    {
        foreach (range(180, 199) as $before) {
            $panel = new FakePanel();
            $panel->raw(new Response(500, ['Content-Type' => 'text/html'], str_repeat('x', $before) . 'Tr0ub4dor-And-3'));

            $said = self::said(self::failure(fn() => $this->provider('3x-ui', ['api_token' => 'Tr0ub4dor-And-3'], $panel)->testConnection()));

            self::assertStringNotContainsString('Tr', $said, (string) $before);
        }
    }

    /** @return iterable<string, array{string, array<string, string>, string}> The connectors that cut the panel's own words to a line before a failure is made of them, and the key they read them under */
    public static function cutters(): iterable
    {
        yield 'guard' => ['guard', ['username' => 'root', 'password' => 'Tr0ub4dor-And-3'], 'detail'];
        yield 'custom' => ['custom', ['username' => 'root', 'password' => 'Tr0ub4dor-And-3'], 'detail'];
        yield 'hiddify' => ['hiddify', ['api_token' => 'e2b0a1f4-5c6d-4e7f-8a9b-0c1d2e3f4a5b', 'proxy_password' => 'Tr0ub4dor-And-3'], 'msg'];
    }

    /** @param array<string, string> $way */
    #[DataProvider('cutters')]
    public function testASecretTheCutOfAPanelsOwnWordsFallsInIsHiddenWhole(string $key, array $way, string $words): void
    {
        foreach (range(180, 299, 4) as $before) {
            $panel = new FakePanel();
            $panel->raw(...array_fill(0, 3, new Response(400, ['Content-Type' => 'application/json'], (string) json_encode([$words => str_repeat('x', $before) . ' Tr0ub4dor-And-3']))));

            $said = self::said(self::failure(fn() => $this->provider($key, $way, $panel)->testConnection()));

            self::assertStringNotContainsString('Tr', $said, (string) $before);
        }
    }

    /** What a connector masks of a call's own — a customer's UUID, short id or lookup — is masked before the cut too. */
    public function testACustomersSecretTheExcerptsEndFallsInIsHiddenWhole(): void
    {
        $link = ClientLink::find('https://sub.example.com/sub/Zq7Zq7Zq7Zq7Zq7Z') ?? self::fail('no link');
        $uuid = '7e1d2c3b-4a5f-4e6d-8c7b-9a0f1e2d3c4b';
        $cases = [
            'remnawave' => [['api_token' => 'eyJhbGciOiJIUzI1NiJ9.eyJ1dWlkIjoiYSJ9.ssssssssssssssssssssssssssssssssssssssssss0'], 'Zq7Zq7Zq7Zq7Zq7Z', static fn(ProviderInterface $p) => $p->findClientByLink($link)],
            'nxpanel' => [['api_token' => 'nx_0123456789abcdef'], 'Zq7Zq7Zq7Zq7Zq7Z', static fn(ProviderInterface $p) => $p->findClientByLink($link)],
            'hmpanel' => [['api_token' => 'hmp_AbCdEfGhIjKlMnOpQrSt'], 'Zq7Zq7Zq7Zq7Zq7Z', static fn(ProviderInterface $p) => $p->findClientByLink($link)],
            'hiddify' => [['api_token' => 'e2b0a1f4-5c6d-4e7f-8a9b-0c1d2e3f4a5b'], $uuid, static fn(ProviderInterface $p) => $p->findClient('amir_1')],
        ];
        foreach ($cases as $key => [$way, $secret, $call]) {
            foreach (range(180, 199) as $before) {
                $panel = new FakePanel();
                $panel->raw(new Response(502, ['Content-Type' => 'text/html'], '<p>' . str_repeat('x', $before) . " {$secret}</p>"));

                $said = self::said(self::failure(fn() => $call($this->provider($key, $way, $panel))));

                self::assertStringNotContainsString('x ' . $secret[0], $said, "{$key}: {$before} characters in");
            }
        }
    }

    /** 3X-UI's links are asked for by the client's subscription id, which is its link: a refusal names the call without it. */
    public function testTheSubscriptionIdACallNamesReachesNoFailure(): void
    {
        $panel = new FakePanel();
        $panel->ok(['client' => ['email' => 'alice', 'subId' => 'kq3xj8vr2mn9pl4w'], 'inboundIds' => [3]]);
        $panel->fail('no links for kq3xj8vr2mn9pl4w: database is locked');

        $said = self::said(self::failure(fn() => $this->provider('3x-ui', ['api_token' => 'tok-1234'], $panel)->configsOf('alice')));

        self::assertStringNotContainsString('kq3xj8vr2mn9pl4w', $said);
        self::assertStringContainsString('database is locked', $said);
    }

    /** A password of a common word masks that word in what is quoted, never in what the shop's rules read. */
    public function testAWeakPasswordHidesNoneOfThePanelsWordsFromTheShopsRules(): void
    {
        $refusal = static fn(string $detail): Response => new Response(403, ['Content-Type' => 'application/json'], (string) json_encode(['detail' => $detail]));
        $signedIn = new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"jwt-1"}');

        $panel = new FakePanel();
        $panel->raw($signedIn, $refusal('Admin is limited — all access blocked'));
        $blocked = self::failure(fn() => $this->provider('pasarguard', ['username' => 'root', 'password' => 'admin'], $panel)->findClient('ali_1'));
        self::assertTrue($blocked->unavailable(), 'the server is out of use');
        self::assertStringContainsString(PanelSecrets::MASK . ' is limited', self::said($blocked), 'quoted masked all the same');

        $panel->raw($signedIn, $refusal("You're not allowed"));
        $another = self::failure(fn() => $this->provider('pasarguard', ['username' => 'root', 'password' => 'allowed'], $panel)->findClient('ali_1'));
        self::assertInstanceOf(PanelApiException::class, $another);
        self::assertTrue($another->hidesAnothersClient());

        $panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"msg":"client not found"}'));
        self::assertNull($this->provider('3x-ui', ['username' => 'root', 'password' => 'client', 'api_token' => 'found'], $panel)->findClient('ali_1'));

        $panel->raw(new Response(404, ['Content-Type' => 'application/json'], '{"msg":"You have no user"}'));
        self::assertNull($this->provider('hiddify', ['api_token' => 'e2b0a1f4-5c6d-4e7f-8a9b-0c1d2e3f4a5b', 'proxy_password' => 'user'], $panel)->findClient('ali_1'));
    }

    /** @return iterable<string, array{string}> The secret `S3cr3t/T0k+en="9&x<z` as a panel's language or framework writes it */
    public static function spellings(): iterable
    {
        yield 'Go\'s JSON' => ['S3cr3t/T0k+en=\"9\u0026x\u003cz'];
        yield 'JSON with its slashes escaped' => ['S3cr3t\/T0k+en=\"9&x<z'];
        yield 'Go\'s html.EscapeString' => ['S3cr3t/T0k+en=&#34;9&amp;x&lt;z'];
        yield 'Go\'s html/template' => ['S3cr3t/T0k&#43;en=&#34;9&amp;x&lt;z'];
        yield 'an address' => ['S3cr3t%2fT0k%2ben%3d%229%26x%3cz'];
        yield 'an address inside another' => ['S3cr3t%252FT0k%252Ben%253D%25229%2526x%253Cz'];
        yield 'base64' => ['UzNjcjN0L1Qwaytlbj0iOSZ4PHo='];
        yield 'base64 without its padding' => ['UzNjcjN0L1Qwaytlbj0iOSZ4PHo'];
    }

    #[DataProvider('spellings')]
    public function testASecretIsHiddenHoweverItIsWritten(string $written): void
    {
        self::assertSame('bad ' . PanelSecrets::MASK . ' here', PanelSecrets::mask("bad {$written} here", ['S3cr3t/T0k+en="9&x<z']));
    }

    /** A panel names the session it refuses, not the whole Cookie header that carried it. */
    public function testEachCookieOfAHeaderIsHiddenByItself(): void
    {
        PanelSecrets::asked(new PanelConnection('https://de-1.example'), ['headers' => ['cookie' => 'session=abcdef123456==; csrf=zyxwv98765']]);

        self::assertSame('no session ' . PanelSecrets::MASK . ', no csrf ' . PanelSecrets::MASK, PanelSecrets::hide('no session abcdef123456==, no csrf zyxwv98765'));
    }

    public function testWhatIsNoSecretStaysAndTheMaskIsThePanelAskedLasts(): void
    {
        $panel = new FakePanel();
        $panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"msg":"database is locked, abc"}'));
        self::assertSame('database is locked, abc', ProviderErrorPresenter::explain(self::failure(fn() => $this->provider('3x-ui', ['api_token' => 'abc'], $panel)->testConnection()))['detail'], 'a secret of three letters would mask any word');

        $panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"msg":"S3cr3t-of-another"}'));
        $this->provider('3x-ui', ['api_token' => 'S3cr3t-of-another'], new FakePanel());
        self::assertSame('S3cr3t-of-another', ProviderErrorPresenter::explain(self::failure(fn() => $this->provider('3x-ui', ['api_token' => 'mine-alone'], $panel)->testConnection()))['detail']);
    }

    /** A connector whose form gets a secret kept elsewhere has its place named in PanelSecrets::COLUMNS, and a case above. */
    public function testEverySecretOfEveryConnectorsFormIsAmongThoseMaskedAndAsked(): void
    {
        $drivers = $this->app()->container()->get('panel.drivers');
        self::assertInstanceOf(Registry::class, $drivers);
        $kept = [];
        foreach ($drivers->all() as $driver) {
            self::assertInstanceOf(PanelDriver::class, $driver);
            foreach ($driver->describe()->form->fields as $field) {
                if ($field->type() === FieldType::Secret) {
                    self::assertContains($field->key, PanelSecrets::COLUMNS, "{$driver->key()}: {$field->name}");
                    $kept[] = "{$driver->key()} {$field->key}";
                }
            }
        }
        $asked = array_map(static fn(array $case): string => $case[0] . ' ' . (array_search(self::SECRET, $case[1], true) ?: array_search(self::TOTP, $case[1], true)), array_values(iterator_to_array(self::connectors())));

        self::assertEqualsCanonicalizing($kept, $asked, 'a connector\'s secret with no case in connectors(): add one');
        self::assertEqualsCanonicalizing(PanelSecrets::COLUMNS, array_values(array_unique(array_map(static fn(string $secret): string => explode(' ', $secret)[1], $kept))));
    }

    /** @return array<string, Response> A panel's words with the secrets in them, each way it may say them */
    private static function sayings(string $secret = self::SECRET): array
    {
        $words = static fn(string $said): array => array_fill_keys(['msg', 'message', 'detail', 'error'], $said) + ['success' => false, 'statusCode' => 400];
        $json = static fn(int $status, string $said): Response => new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($words($said)));
        $all = implode(' ', [$secret, rawurlencode($secret), base64_encode($secret), strtolower($secret), '/' . self::PATH . '/api']);

        return [
            'a page that prints the request' => new Response(500, ['Content-Type' => 'text/html'], '<pre>' . htmlspecialchars($all) . '</pre>'),
            'a page of a success' => new Response(200, ['Content-Type' => 'text/html'], "<pre>{$all}</pre>"),
            'a refusal' => $json(400, "bad token {$all}"),
            'a refusal in an envelope' => $json(200, "bad token {$all}"),
            'a refused token' => $json(401, "invalid token {$all}"),
            'a missing right' => $json(403, "Missing scope: {$all}"),
            'an error of its own' => $json(500, "panic {$all}"),
            'a redirect' => new Response(302, ['Location' => 'https://de-1.example/' . self::PATH . '/login?token=' . rawurlencode($secret) . '&b=' . base64_encode($secret)]),
        ];
    }

    /** An HTTP Basic header quoted back: the username and password in base64 together, where the password alone is not found. */
    public function testALoginQuotedAsHttpBasicWritesItIsHidden(): void
    {
        $basic = base64_encode('root:' . self::SECRET);
        $panel = new FakePanel();
        $panel->raw(new Response(500, ['Content-Type' => 'text/html'], "<pre>Authorization: Basic {$basic}</pre>"));

        $said = self::said(self::failure(fn() => $this->provider('marzban', ['username' => 'root', 'password' => self::SECRET], $panel)->testConnection()));

        self::assertStringNotContainsString(substr($basic, 8, 8), $said);
        self::assertStringContainsString('Authorization: Basic ' . PanelSecrets::MASK, $said);
    }

    private static function assertHidden(ProviderException $failure, string $case, string $secret = self::SECRET): void
    {
        $said = self::said($failure);
        foreach ([substr($secret, 0, 6), substr(base64_encode($secret), 0, 8), self::PATH] as $part) {
            self::assertStringNotContainsStringIgnoringCase($part, $said, $case);
        }
    }

    /** Everything a failure says or keeps, and the failures behind it. */
    private static function said(ProviderException $failure): string
    {
        $said = [ProviderErrorPresenter::describe($failure)];
        for ($e = $failure; $e !== null; $e = $e->getPrevious()) {
            $said[] = $e->getMessage();
            $said[] = match (true) {
                $e instanceof PanelApiException, $e instanceof AuthenticationException => $e->panelMessage,
                $e instanceof UnexpectedResponseException => "{$e->excerpt} {$e->location}",
                $e instanceof ConnectionException => $e->detail,
                default => '',
            };
        }

        return implode("\n", $said);
    }

    /** @param array<string, string> $way */
    private function provider(string $key, array $way, FakePanel $panel): ProviderInterface
    {
        // A custom panel whose recipe signs in the way its server is given: with a token, or with a username and password.
        $example = isset($way['api_token']) ? 'package' : 'marzban';
        $recipe = $key === 'custom' ? ['recipe' => json_decode((string) file_get_contents(dirname(__DIR__, 2) . "/Fixtures/custom-panel-{$example}.json"), true)] : [];
        $driver = $this->driver($key); // boots the app: the encrypter the Server's casts need
        $server = new Server(['name' => 'P', 'driver' => $key, 'base_url' => 'https://de-1.example/' . self::PATH, 'meta' => $recipe] + $way);

        return $driver->connect($server, new PanelHttp($panel->client(), new NullLogger()));
    }

    private function driver(string $key): PanelDriver
    {
        $drivers = $this->app()->container()->get('panel.drivers');
        self::assertInstanceOf(Registry::class, $drivers);
        $driver = $drivers->get($key);
        self::assertInstanceOf(PanelDriver::class, $driver);

        return $driver;
    }
}
