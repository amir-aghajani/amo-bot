<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A bot's Telegram Stars as the Bot API has them: the links it made (createInvoiceLink, refused where Telegram documents a
 * refusal) and its transactions (getStarTransactions: the oldest first, `limit` of them after `offset`, no filter). A test
 * pays a link by its payload, as many times as it likes — Telegram ends none —, gives a payment back, fills the list with
 * other sales, or has Telegram leave some out of its answers. Under a FakeTelegram (under()), or a transport of its own that
 * answers any other call a plain yes.
 */
final class FakeStars
{
    /** The Telegram account that pays unless a test names another. */
    public const PAYER = 616161;

    /** @var list<array<string, string>> What each link was made with */
    public array $links = [];

    /** @var list<array<string, mixed>> The StarTransactions, the oldest first */
    public array $transactions = [];

    /** @var list<int> The offset of each reading of the list */
    public array $read = [];

    /** @var list<int> The places of transactions Telegram cannot read: left out of its answers, counted by its offsets */
    public array $leftOut = [];

    private int $charges = 0;

    /** These Stars as the ones of the bots `$telegram` answers for. */
    public static function under(FakeTelegram $telegram): self
    {
        $stars = new self();
        $telegram->on('createInvoiceLink', $stars->link(...));
        $telegram->on('getStarTransactions', $stars->transactions(...));

        return $stars;
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        parse_str((string) $request->getBody(), $params);
        $answer = match (basename($request->getUri()->getPath())) {
            'createInvoiceLink' => $this->link($params),
            'getStarTransactions' => $this->transactions($params),
            default => ['message_id' => 1],
        };

        return new FulfilledPromise($answer instanceof Response ? $answer : FakeTelegram::ok($answer));
    }

    /**
     * Someone pays the link of `$payload`: what Telegram's list then says of it, for the Stars it asks unless told
     * otherwise. Returns the transaction's id.
     */
    public function pay(string $payload, ?int $stars = null, int $payer = self::PAYER): string
    {
        $id = 'stx' . str_pad((string) ++$this->charges, 40, 'Zk9_', STR_PAD_LEFT);
        $this->transactions[] = [
            'id' => $id,
            'amount' => $stars ?? $this->asked($payload),
            'date' => time(),
            'source' => ['type' => 'user', 'transaction_type' => 'invoice_payment', 'user' => ['id' => $payer, 'is_bot' => false, 'first_name' => 'Payer'], 'invoice_payload' => $payload],
        ];

        return $id;
    }

    /** The payment `$id` given back: its id again, the Stars going to the payer. */
    public function refund(string $id): void
    {
        foreach ($this->transactions as $sale) {
            if ($sale['id'] === $id && isset($sale['source'])) {
                $this->transactions[] = ['id' => $id, 'amount' => $sale['amount'], 'date' => time(), 'receiver' => $sale['source']];

                return;
            }
        }
        throw new \LogicException("No transaction {$id} to give back.");
    }

    /** `$count` other sales of the bot, of no payment of the shop. */
    public function fill(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->pay('another-bots-order', 5);
        }
    }

    /** The Stars the link of `$payload` asks. */
    public function asked(string $payload): int
    {
        foreach ($this->links as $link) {
            if ($link['payload'] === $payload) {
                return (int) json_decode($link['prices'], true)[0]['amount'];
            }
        }
        throw new \LogicException("No link was made with {$payload}.");
    }

    /** @param array<array-key, mixed> $params */
    private function link(array $params): string|Response
    {
        $prices = json_decode((string) ($params['prices'] ?? ''), true);
        $refusal = match (true) {
            !in_array(mb_strlen((string) ($params['title'] ?? '')), range(1, 32), true) => 'invoice title is invalid',
            !in_array(mb_strlen((string) ($params['description'] ?? '')), range(1, 255), true) => 'invoice description is invalid',
            !in_array(strlen((string) ($params['payload'] ?? '')), range(1, 128), true) => 'INVOICE_PAYLOAD_INVALID',
            ($params['currency'] ?? null) !== 'XTR' || ($params['provider_token'] ?? '') !== '' => 'PAYMENT_PROVIDER_INVALID',
            !is_array($prices) || count($prices) !== 1 || !is_int($prices[0]['amount'] ?? null) || ($prices[0]['label'] ?? '') === '' => 'STARS_INVOICE_INVALID',
            $prices[0]['amount'] < 1 || $prices[0]['amount'] > 10_000 => 'CURRENCY_TOTAL_AMOUNT_INVALID',
            default => null,
        };
        if ($refusal !== null) {
            return FakeTelegram::error(400, 'Bad Request: ' . $refusal);
        }
        $this->links[] = array_map(strval(...), $params);

        return 'https://t.me/$Slug_' . count($this->links) . '-x';
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array{transactions: list<array<string, mixed>>}
     */
    private function transactions(array $params): array
    {
        $this->read[] = $offset = (int) ($params['offset'] ?? 0);

        $page = array_slice($this->transactions, $offset, (int) ($params['limit'] ?? 100), preserve_keys: true);

        return ['transactions' => array_values(array_diff_key($page, array_flip($this->leftOut)))];
    }
}
