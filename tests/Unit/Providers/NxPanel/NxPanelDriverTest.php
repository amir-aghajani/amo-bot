<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\NxPanel;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Providers\Drivers\NxPanel\NxPanelDriver;
use App\Modules\Providers\Support\PanelConnection;
use Tests\TestCase;

/**
 * The NX-Panel connector's card and form: the panel's address with its secret path, an API token as the one way in, the
 * shared options; every refusal at once; and the stored token kept while left blank, as long as the address stays on
 * its host and the way there stays the same.
 */
final class NxPanelDriverTest extends TestCase
{
    private const TOKEN = 'nxt_4f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a8c0b3d5e';

    /** The connection's options, which every save sends. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false];

    public function testItsCardSaysWhatThePanelNeeds(): void
    {
        $card = (new NxPanelDriver())->describe()->toArray();

        self::assertSame(['nxpanel', 'NX-Panel'], [$card['key'], $card['label']]);
        self::assertNotSame('NX-Panel', $card['description'], 'a sentence of its own');
        self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => str_contains($note, '0.1.0') && str_contains($note, 'Nexora')), 'the versions it needs');
        self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => str_contains($note, 'Access ← API tokens') && str_contains($note, 'users:write') && str_contains($note, 'templates:read')), 'where the token is made, and with which scopes');
        self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => str_contains($note, 'تمپلیت')), 'templates are what a plan picks');
        self::assertNotEmpty(array_filter($card['notes'], static fn(string $note): bool => str_contains($note, 'رایگان') && str_contains($note, '50')), 'the free tier\'s user cap');
        self::assertEquals((object) ['mark' => 'NX', 'vendor' => 'nx-panel', 'docs_url' => 'https://docs.nx-panel.org/reference/api', 'inbounds' => true, 'link_rotation' => true, 'configs' => true], $card['traits']);
        self::assertSame(['base_url', 'auth_mode', 'api_token', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_column($card['fields'], 'name'), 'no username or password: the shop takes its token alone');
        self::assertSame(['token' => "توکن \u{2068}API\u{2069}"], array_column(array_column($card['fields'], null, 'name')['auth_mode']['options'], 'label', 'value'), 'one way in, named');
    }

    public function testNoTextCarriesDiacritics(): void
    {
        $card = (new NxPanelDriver())->describe()->toArray();
        $texts = [$card['description'], ...$card['notes'], ...array_filter(array_merge(...array_map(static fn(array $field): array => array_values(array_filter($field, is_string(...))), $card['fields'])))];

        foreach ($texts as $text) {
            self::assertDoesNotMatchRegularExpression('/[\x{064B}-\x{065F}\x{0670}\x{0654}\x{0655}]/u', $text, 'plain Persian: no harakat, tanwin or hamza marks');
        }
    }

    public function testItSellsTemplatesWithAnIpLimitAndRenewsLinks(): void
    {
        $capabilities = (new NxPanelDriver())->capabilities();

        self::assertSame([true, true, true, false], [$capabilities->inbounds, $capabilities->ipLimit, $capabilities->linkRotation, $capabilities->oneInbound]);
    }

    /** 3 at least: a search for a name of a digit or two matches most users' notes, so `{n}`'s 7 goes as 007. */
    public function testANameIs3To64LettersDigitsAndTheSeparatorsItsMigrationKeeps(): void
    {
        $names = (new NxPanelDriver())->capabilities()->names;

        self::assertSame([true, true, true, true, true], [$names->allows('ali'), $names->allows('007'), $names->allows('ali.reza@x-1_2'), $names->allows('ali__1'), $names->allows(str_repeat('a', 64))]);
        self::assertSame([false, false, false, false, false, false, false], [$names->allows(''), $names->allows('7'), $names->allows('42'), $names->allows(str_repeat('a', 65)), $names->allows('ali reza'), $names->allows('ali+1'), $names->allows('علی_1')]);
        self::assertSame(['alireza', 'ali1', '007', '042'], [$names->fit('ali reza'), $names->fit('ali/1'), $names->fit('7'), $names->fit('42')]);
    }

    public function testATokenConnectionIsKeptWithTheOptions(): void
    {
        $values = self::check(['base_url' => ' https://panel.example.com:28431/k3Yp9/ ', 'auth_mode' => 'token', 'api_token' => self::TOKEN, 'verify_tls' => false, 'timeout' => '۴۵', 'subscription_url' => 'https://sub.example.com/sub/', 'proxy_enabled' => false]);

        self::assertSame([
            'base_url' => 'https://panel.example.com:28431/k3Yp9',
            'auth_mode' => 'token',
            'api_token' => self::TOKEN,
            'meta.verify_tls' => false,
            'meta.timeout' => 45,
            'meta.subscription_url' => 'https://sub.example.com/sub',
            'proxy_enabled' => false,
        ], $values);
    }

    public function testEveryRefusedFieldIsReportedAtOnce(): void
    {
        $errors = self::errors(['base_url' => 'panel.example.com', 'auth_mode' => 'token', 'api_token' => 'short', 'verify_tls' => true, 'timeout' => 1, 'subscription_url' => 'sub.example.com', 'proxy_enabled' => false]);

        self::assertEqualsCanonicalizing(['base_url', 'api_token', 'timeout', 'subscription_url'], array_keys($errors));

        self::assertSame(['base_url', 'api_token'], array_keys(self::errors(['base_url' => '', 'auth_mode' => 'token'] + self::OPTIONS)));
        self::assertSame(['api_token'], array_keys(self::errors(['base_url' => 'https://nx.example', 'auth_mode' => 'token', 'api_token' => 'Bearer ' . self::TOKEN] + self::OPTIONS)), 'a space: pasted with the header\'s word');
        self::assertSame(['api_token'], array_keys(self::errors(['base_url' => 'https://nx.example', 'auth_mode' => 'token', 'api_token' => str_repeat('a', 513)] + self::OPTIONS)));
    }

    public function testThereIsNoPasswordWayIn(): void
    {
        $errors = self::errors(['base_url' => 'https://nx.example', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw'] + self::OPTIONS);

        self::assertSame(['auth_mode'], array_keys($errors));

        $values = self::check(['base_url' => 'https://nx.example', 'auth_mode' => 'token', 'api_token' => self::TOKEN, 'username' => 'admin', 'password' => 'pw'] + self::OPTIONS);
        self::assertArrayNotHasKey('username', $values, 'no field of its own to keep them in');
        self::assertArrayNotHasKey('password', $values);
    }

    public function testTheAddressIsThePanelsWithItsSecretPathAndNoneOfItsPagesNorCredentials(): void
    {
        foreach (['https://nx.example/k3Yp9/api', 'https://nx.example/k3Yp9/api/v1', 'https://nx.example/sub/abc123def456', 'https://nx.example/k3Yp9/users', 'https://nx.example/k3Yp9/login', 'https://nx.example/k3Yp9/templates/', 'https://admin:secret@nx.example/k3Yp9'] as $url) {
            self::assertArrayHasKey('base_url', self::errors(['base_url' => $url, 'auth_mode' => 'token', 'api_token' => self::TOKEN] + self::OPTIONS), $url);
        }

        self::assertSame('https://nx.example:28431/k3Yp9', self::check(['base_url' => 'https://nx.example:28431/k3Yp9', 'auth_mode' => 'token', 'api_token' => self::TOKEN] + self::OPTIONS)['base_url']);
        self::assertSame('https://api.nx.example', self::check(['base_url' => 'https://api.nx.example', 'auth_mode' => 'token', 'api_token' => self::TOKEN] + self::OPTIONS)['base_url'], 'an API route on a host of its own');
    }

    public function testEditingKeepsTheStoredTokenWhileTheAddressStaysOnItsHost(): void
    {
        $kept = self::kept(['base_url' => 'https://nx.example/k3Yp9', 'auth_mode' => 'token', 'api_token' => self::TOKEN]);

        self::assertSame(self::TOKEN, self::check(['base_url' => 'https://nx.example/k3Yp9', 'auth_mode' => 'token'] + self::OPTIONS, $kept)['api_token'], 'a blank token keeps the stored one');
        self::assertSame(self::TOKEN, self::check(['base_url' => 'https://NX.example:443/other', 'auth_mode' => 'token'] + self::OPTIONS, $kept)['api_token'], 'the same host under another path is still the panel');

        $other = 'nxt_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
        self::assertSame($other, self::check(['base_url' => 'https://evil.example', 'auth_mode' => 'token', 'api_token' => $other] + self::OPTIONS, $kept)['api_token'], 'a new token goes anywhere');
    }

    public function testTheTokenIsNeverSentToAnAddressThatMovedNorAnotherWayThere(): void
    {
        $kept = self::kept(['base_url' => 'https://nx.example/k3Yp9', 'auth_mode' => 'token', 'api_token' => self::TOKEN]);

        foreach (['https://evil.example/k3Yp9', 'https://nx.example:8443/k3Yp9', 'http://nx.example/k3Yp9'] as $url) {
            $errors = self::errors(['base_url' => $url, 'auth_mode' => 'token'] + self::OPTIONS, $kept);
            self::assertSame(['api_token'], array_keys($errors), $url);
            self::assertSame(PanelConnection::MOVED . "توکن \u{2068}API\u{2069} را دوباره وارد کنید.", $errors['api_token'][0]);
        }

        $proxied = ['proxy_enabled' => true, 'proxy_host' => 'proxy.example.com', 'proxy_port' => 1080];
        self::assertSame(['api_token'], array_keys(self::errors($proxied + ['base_url' => 'https://nx.example/k3Yp9', 'auth_mode' => 'token'] + self::OPTIONS, $kept)), 'a proxy switched on');
        self::assertSame(['api_token'], array_keys(self::errors(['verify_tls' => false, 'base_url' => 'https://nx.example/k3Yp9', 'auth_mode' => 'token'] + self::OPTIONS, $kept)), 'the TLS certificate no longer checked');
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
        return (new NxPanelDriver())->describe()->form->check($input, $kept ?? static fn(): mixed => null);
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
