<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Core\Support\Files;
use App\Modules\Accounts\Oidc\Jwks;
use App\Modules\Accounts\Oidc\OidcProvider;
use App\Modules\Accounts\Oidc\ProviderUnreachableException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\FakeTelegramLogin;

/**
 * Which keys of a published set are used: asymmetric signing keys only, a missing algorithm by key type, and a set with
 * no usable key counts as none.
 */
final class JwksTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/amobot-jwks-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (Files::in($this->directory) as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    public function testOnlyKeysThatSignAsymmetricallyAreTaken(): void
    {
        $good = self::publishedKey();
        $set = ['keys' => [
            ['kty' => 'oct', 'alg' => 'HS256', 'kid' => 'shared', 'k' => 'c2VjcmV0LXNoYXJlZC1ieS1ldmVyeW9uZS0xMjM0NTY3OA'],
            ['use' => 'enc', 'kid' => 'encrypting'] + $good,
            ['kid' => 'unreadable', 'n' => ['not', 'text']] + $good,
            ['kid' => 'no-algorithm'] + array_diff_key($good, ['alg' => true]),
            $good,
        ]];

        $keys = $this->jwks($set)->keys(OidcProvider::telegram());

        self::assertSame(self::sorted([FakeTelegramLogin::KID, 'no-algorithm']), self::sorted(array_keys($keys)));
        self::assertSame('RS256', $keys['no-algorithm']->getAlgorithm(), "an RSA key's own");
        self::assertCount(1, Files::in($this->directory, '.json'), 'kept for the next sign-in');
    }

    public function testASetWithNothingToSignWithIsNone(): void
    {
        $this->expectException(ProviderUnreachableException::class);

        $this->jwks(['keys' => [['kty' => 'oct', 'alg' => 'HS256', 'kid' => 'shared', 'k' => 'c2VjcmV0']]])->keys(OidcProvider::telegram());
    }

    /** The keys are the provider's own address's: a redirect is not followed, wherever it leads. */
    public function testARedirectIsNoSetOfKeys(): void
    {
        $answers = new MockHandler([new Response(302, ['Location' => 'https://elsewhere.example/keys']), new Response(200, [], (string) json_encode(['keys' => [self::publishedKey()]]))]);

        try {
            $this->answering($answers)->keys(OidcProvider::telegram());
            self::fail('The keys of another address were taken.');
        } catch (ProviderUnreachableException) {
            self::assertCount(1, $answers, 'the other address was not asked');
        }
    }

    public function testAnAnswerFarPastASetOfKeysIsNotRead(): void
    {
        $this->expectException(ProviderUnreachableException::class);
        $this->expectExceptionMessage('more than a set of keys');

        $this->jwks(['keys' => [self::publishedKey()], 'more' => str_repeat('x', 256 * 1024)])->keys(OidcProvider::telegram());
    }

    /** @param array<string, mixed> $set What the provider publishes */
    private function jwks(array $set): Jwks
    {
        return $this->answering(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($set))]));
    }

    /** The keys of a provider that gives `$answers`, one a request. */
    private function answering(MockHandler $answers): Jwks
    {
        return new Jwks(new Client(['handler' => HandlerStack::create($answers)]), new NullLogger(), $this->directory);
    }

    /** @return array<string, string> The JWK the fake Telegram publishes */
    private static function publishedKey(): array
    {
        $answer = (new FakeTelegramLogin())(new Request('GET', OidcProvider::telegram()->jwksUri), [])->wait();
        $set = json_decode((string) $answer->getBody(), true);

        return $set['keys'][0];
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
