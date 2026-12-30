<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Bsc;

use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Enums\GatewayRefusal;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use GuzzleHttp\ClientInterface;

/**
 * One node of BNB Smart Chain, asked over JSON-RPC. Its answer counts only with the envelope and the id of the question:
 * a refusal — which comes with any HTTP status —, another site's JSON and a node out of reach are all "not answered".
 *
 * The owner's own node (`$own`) is asked its chain's id before anything else: a node of another chain answers every
 * question perfectly well. A public one is asked it when much rests on its answer (prove()). The own one's address may
 * hold the owner's key, so all of it is kept out of the log.
 *
 * One that was out of reach is not called again: each call would wait for it as long, a customer behind them all.
 */
final class BscNode
{
    /** BNB Smart Chain's id. */
    private const CHAIN = 56;

    /** The id of every question, one a request. */
    private const ID = 1;

    /** Seconds an answer, and a connection, is waited for: another node is asked after it. */
    private const TIMEOUT = 10;
    private const CONNECT_TIMEOUT = 5;

    private readonly string $name;

    /** @var list<string> What of its address is not logged */
    private readonly array $secrets;

    /** Whether it said it is of this chain. */
    private bool $proved = false;

    private bool $outOfReach = false;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $url,
        private readonly bool $own = false,
    ) {
        $this->name = $own ? 'The payment method\'s own BNB Smart Chain node' : 'The BNB Smart Chain node ' . parse_url($url, PHP_URL_HOST);
        $this->secrets = $own ? self::secrets($url) : [];
    }

    /**
     * Has the node say which chain it is of, once.
     *
     * @throws GatewayUnavailableException another, or no answer
     */
    public function prove(): void
    {
        if ($this->proved) {
            return;
        }
        $chain = self::number($this->call('eth_chainId', []));
        if ($chain !== self::CHAIN) {
            throw $this->unread('eth_chainId', sprintf('it is a node of chain %s, not of BNB Smart Chain (%d)', $chain ?? '?', self::CHAIN) . ($this->own ? ': set another address in the payment method, or empty it' : ''));
        }
        $this->proved = true;
    }

    /**
     * What the node answers to a question: any JSON value, null where it knows nothing of what was asked.
     *
     * @param list<mixed> $params
     * @throws GatewayUnavailableException
     */
    public function ask(string $method, array $params): mixed
    {
        if ($this->own) {
            $this->prove();
        }

        return $this->call($method, $params);
    }

    /**
     * A block, by its number or by a name the nodes give one (`finalized`).
     *
     * @return array{number: int, hash: string, at: int} `at`: its Unix time
     * @throws GatewayUnavailableException
     */
    public function block(int|string $block): array
    {
        $answer = $this->ask('eth_getBlockByNumber', [is_int($block) ? self::hex($block) : $block, false]);
        $number = is_array($answer) ? self::number($answer['number'] ?? null) : null;
        $at = is_array($answer) ? self::number($answer['timestamp'] ?? null) : null;
        $hash = is_array($answer) ? $answer['hash'] ?? null : null;
        if ($number === null || $at === null || !is_string($hash) || (is_int($block) && $number !== $block)) {
            throw $this->unread('eth_getBlockByNumber', "no block {$block} with its number, hash and time");
        }

        return ['number' => $number, 'hash' => strtolower($hash), 'at' => $at];
    }

    /** The exception of an answer that is not what `$method` answers. */
    public function unread(string $method, string $why): GatewayUnavailableException
    {
        return new GatewayUnavailableException("{$this->name} gave no answer to {$method} the shop can go by: {$why}");
    }

    /** A block's number or time as the chain writes one: hex after `0x`; null for anything else. Never for an amount. */
    public static function number(mixed $hex): ?int
    {
        return is_string($hex) && preg_match('/\A0x[0-9a-f]{1,15}\z/i', $hex) === 1 ? (int) hexdec(substr($hex, 2)) : null;
    }

    public static function hex(int $number): string
    {
        return '0x' . dechex($number);
    }

    /**
     * @param list<mixed> $params
     * @throws GatewayUnavailableException
     */
    private function call(string $method, array $params): mixed
    {
        if ($this->outOfReach) {
            throw new GatewayUnavailableException("{$this->name} was out of reach a moment ago, and is not asked again now");
        }
        try {
            [$status, $answer] = GatewayHttp::call($this->http, $this->name, 'POST', $this->url, [
                'json' => ['jsonrpc' => '2.0', 'id' => self::ID, 'method' => $method, 'params' => $params],
                'timeout' => self::TIMEOUT,
                'connect_timeout' => self::CONNECT_TIMEOUT,
            ], [], $this->secrets);
        } catch (GatewayUnavailableException $e) {
            $this->outOfReach = !$e->oversized;

            throw $e;
        }
        if ($status !== 200 || ($answer['jsonrpc'] ?? null) !== '2.0' || ($answer['id'] ?? null) !== self::ID || isset($answer['error']) || !array_key_exists('result', $answer)) {
            throw $this->refused($method, $status, $answer['error'] ?? $answer['message'] ?? null);
        }

        return $answer['result'];
    }

    /**
     * A refusal, in the node's own words cut short, and what it means for the owner. Only the owner's own node refuses the
     * method (GatewayRefusal): a public one's limit is on the server's address, which every shop there shares.
     */
    private function refused(string $method, int $status, mixed $error): GatewayUnavailableException
    {
        $said = GatewayHttp::said(is_array($error) ? $error['message'] ?? null : $error);
        [$refusal, $meaning] = match (true) {
            $this->own && ($status === 401 || $status === 403) => [GatewayRefusal::Key, ' — the key in its address is wrong, or its plan does not cover this: copy the address again from the provider'],
            $this->own && $status === 429 => [GatewayRefusal::Limited, ' — its plan\'s calls are used up for now'],
            $status === 429 => [GatewayRefusal::Trouble, ' — too many requests just now: a node address of your own in the payment method has a limit of its own'],
            default => [GatewayRefusal::Trouble, ''],
        };

        return new GatewayUnavailableException("{$this->name} did not answer {$method} (HTTP {$status})" . ($said === '' ? '' : ": {$said}") . $meaning, refusal: $refusal);
    }

    /**
     * The address, and whatever of it may be a key: what follows its host, each part of the path and each value of the
     * query — a node may write back any of them.
     *
     * @return list<string>
     */
    private static function secrets(string $url): array
    {
        $after = (string) preg_replace('~\Ahttps://[^/?]*[/?]?~i', '', $url);

        return array_values(array_filter([$url, $after, ...(preg_split('~[/?&=]~', $after) ?: [])], static fn(string $part): bool => $part !== ''));
    }
}
