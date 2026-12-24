<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Oidc;

use App\Core\Http\AnswerCap;
use App\Core\Support\Files;
use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * An OpenID provider's signing keys (its JWK set), kept in a file per provider under the container's `jwks.path` for
 * KEEP_SECONDS so a sign-in does not ask the provider each time. A token naming a key the kept set lacks (the provider
 * rotated its keys) has the set read again — but not within REFRESH_SECONDS of the last try, read or out of reach, so
 * neither made-up key ids nor a provider the host cannot reach make the shop ask on every request (each ask out of reach
 * holds a request for the whole outgoing timeout). While the provider is out of reach the kept set stands in, however
 * old; with none kept, a sign-in within REFRESH_SECONDS of the failed try is out of reach without asking.
 *
 * Only asymmetric signing keys are taken: a symmetric key or an encryption key in the set is left out.
 */
final class Jwks
{
    private const KEEP_SECONDS = 3600;

    /** The least time between two asks of one provider's set, whatever came of the last. */
    public const REFRESH_SECONDS = 60;

    /** The most of an answer read, bytes: a provider publishes a few keys, some kilobytes. */
    private const ANSWER_MOST = 256 * 1024;

    /** The algorithms a signing key may use: asymmetric ones — a published key is public, never a shared secret. */
    private const ALGORITHMS = ['RS256', 'RS384', 'RS512', 'PS256', 'ES256', 'ES256K', 'ES384', 'EdDSA'];

    public function __construct(
        private readonly ClientInterface $http,
        private readonly LoggerInterface $logger,
        /** Where the sets are kept (the container's `jwks.path`). */
        private readonly string $directory,
    ) {}

    /**
     * The provider's signing keys by `kid`, read again first when the kept set is older than KEEP_SECONDS, or lacks `$kid`
     * — either only once REFRESH_SECONDS have passed since the last try.
     *
     * @return array<string, Key>
     * @throws ProviderUnreachableException when no set can be had
     */
    public function keys(OidcProvider $provider, ?string $kid = null): array
    {
        $now = now()->getTimestamp();
        $kept = $this->kept($provider);
        if ($kept !== null) {
            $keys = self::parse($kept['set'] ?? []);
            $fresh = $kept['set'] !== null && $kept['read_at'] !== null && $now - $kept['read_at'] < self::KEEP_SECONDS && ($kid === null || isset($keys[$kid]));
            // A try "later" than now (the clock set back) holds nothing up.
            $sinceTried = $now - $kept['tried_at'];
            if ($fresh || ($sinceTried >= 0 && $sinceTried < self::REFRESH_SECONDS)) {
                return $kept['set'] !== null ? $keys : throw new ProviderUnreachableException("{$provider->jwksUri} was out of reach a moment ago; it is asked again " . self::REFRESH_SECONDS . ' seconds after the last try.');
            }
        }

        try {
            $set = $this->fetch($provider);
        } catch (ProviderUnreachableException $e) {
            // Tried now, whatever is kept: not asked again within REFRESH_SECONDS, however many sign-ins come meanwhile.
            $this->keep($provider, $kept['set'] ?? null, $kept['read_at'] ?? null, $now);
            if ($kept === null || $kept['set'] === null) {
                throw $e;
            }
            $this->logger->warning('The signing keys of {issuer} could not be read again; the ones kept stand in: {message}', ['issuer' => $provider->name(), 'message' => $e->getMessage()]);

            return self::parse($kept['set']);
        }

        $this->keep($provider, $set, $now, $now);

        return self::parse($set);
    }

    /**
     * The provider's set as published now; one without a usable key counts as none.
     *
     * @return array<string, mixed>
     * @throws ProviderUnreachableException
     */
    private function fetch(OidcProvider $provider): array
    {
        try {
            $response = $this->http->request('GET', $provider->jwksUri, [
                // The keys are the provider's own address's: another it sends on to signs nobody in.
                'allow_redirects' => false,
                'headers' => ['Accept' => 'application/json'],
            ] + AnswerCap::options(self::ANSWER_MOST, $stopped));
        } catch (GuzzleException $e) {
            throw new ProviderUnreachableException("{$provider->jwksUri}: {$e->getMessage()}", 0, $e);
        }
        if (AnswerCap::past($response, self::ANSWER_MOST)) {
            throw new ProviderUnreachableException("{$provider->jwksUri} answered more than a set of keys.");
        }

        $set = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($set) || self::parse($set) === []) {
            throw new ProviderUnreachableException("{$provider->jwksUri} answered {$response->getStatusCode()} without a signing key.");
        }

        return $set;
    }

    /**
     * What is kept for the provider: its set and when it was read (both null while none ever was), and when it was last
     * asked — read or out of reach (a file kept before the tries were kept knows its read alone).
     *
     * @return array{read_at: int|null, tried_at: int, set: array<string, mixed>|null}|null
     */
    private function kept(OidcProvider $provider): ?array
    {
        $kept = json_decode((string) Files::read($this->file($provider)), true);
        if (!is_array($kept)) {
            return null;
        }
        $read = is_int($kept['read_at'] ?? null) && is_array($kept['set'] ?? null) ? ['read_at' => $kept['read_at'], 'set' => $kept['set']] : ['read_at' => null, 'set' => null];
        $tried = is_int($kept['tried_at'] ?? null) ? $kept['tried_at'] : $read['read_at'];

        return $tried === null ? null : $read + ['tried_at' => $tried];
    }

    /** @param array<string, mixed>|null $set The set read at `$readAt`, or null while none ever was; `$triedAt`, the last ask */
    private function keep(OidcProvider $provider, ?array $set, ?int $readAt, int $triedAt): void
    {
        try {
            Files::writeAtomically($this->file($provider), (string) json_encode(['read_at' => $readAt, 'tried_at' => $triedAt, 'set' => $set]));
        } catch (\RuntimeException $e) {
            // An unwritable folder costs a key read per sign-in, never the sign-in itself.
            $this->logger->warning('The signing keys of {issuer} could not be kept: {message}', ['issuer' => $provider->name(), 'message' => $e->getMessage()]);
        }
    }

    private function file(OidcProvider $provider): string
    {
        return $this->directory . '/' . hash('sha256', $provider->jwksUri) . '.json';
    }

    /**
     * The set's usable signing keys by `kid` (a key without one by its position in the set).
     *
     * @param array<string, mixed> $set
     * @return array<string, Key>
     */
    private static function parse(array $set): array
    {
        $keys = [];
        foreach (is_array($set['keys'] ?? null) ? $set['keys'] : [] as $index => $jwk) {
            if (!is_array($jwk) || !self::isText($jwk) || ($jwk['use'] ?? 'sig') !== 'sig') {
                continue;
            }
            $algorithm = $jwk['alg'] ?? self::algorithmOf($jwk);
            if (!in_array($algorithm, self::ALGORITHMS, true)) {
                continue;
            }
            try {
                $key = JWK::parseKey(['alg' => $algorithm] + $jwk);
            } catch (\UnexpectedValueException|\InvalidArgumentException|\DomainException) {
                continue;
            }
            if ($key !== null) {
                $keys[(string) ($jwk['kid'] ?? $index)] = $key;
            }
        }

        return $keys;
    }

    /**
     * Whether the key's members the library reads are all text, as a JWK's must be.
     *
     * @param array<array-key, mixed> $jwk
     */
    private static function isText(array $jwk): bool
    {
        foreach (['kty', 'use', 'alg', 'kid', 'n', 'e', 'crv', 'x', 'y'] as $member) {
            if (isset($jwk[$member]) && !is_string($jwk[$member])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The algorithm of a key that names none, by its type and curve; null for a type not accepted here.
     *
     * @param array<array-key, mixed> $jwk
     */
    private static function algorithmOf(array $jwk): ?string
    {
        return match ($jwk['kty'] ?? null) {
            'RSA' => 'RS256',
            'EC' => match ($jwk['crv'] ?? null) {
                'P-256' => 'ES256',
                'P-384' => 'ES384',
                'secp256k1' => 'ES256K',
                default => null,
            },
            'OKP' => ($jwk['crv'] ?? null) === 'Ed25519' ? 'EdDSA' : null,
            default => null,
        };
    }
}
