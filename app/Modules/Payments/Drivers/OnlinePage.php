<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers;

use App\Modules\Payments\DTO\CardTransfer;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\PayLink;
use App\Modules\Payments\DTO\PaymentInitiation;
use App\Modules\Payments\DTO\PaymentResult;
use App\Modules\Payments\Models\Payment;
use App\Support\Money;

/**
 * What every online gateway (Contracts\OnlineGateway) does alike with what its open() kept on a payment (Services\
 * OnlineInvoices): initiate() shows that page — at the payment's own sum, unless the gateway's details say the page asks
 * another —, nothing to pay on for a payment the gateway would not open; and settle() answers yes with the payment's
 * reference, the gateway having said it was paid before it runs (Services\OnlinePayments). A payment the gateway says
 * is not paid yet waits while that page takes money (whilePageOpen()). What several of them keep is read alike too: a
 * sum (sum()), a card to transfer to (keptCard(), shownCard()), what a customer's return named (returned()).
 */
trait OnlinePage
{
    /** A bank card's number, bare digits. */
    private const CARD = '/^\d{16}$/D';

    /** Its page, and the payment's own sum. */
    public function initiate(Payment $payment): PaymentInitiation
    {
        return $this->page($payment);
    }

    /** The gateway said it was paid before this runs: its latest id of it, kept as the payment's reference, settles it. */
    public function settle(Payment $payment): PaymentResult
    {
        return PaymentResult::success($payment->reference);
    }

    /**
     * Not paid — maybe not yet, the customer still on its page: waiting while the page takes money, closed after.
     * `$unasked`: the gateway was not asked, so neither is its word (OnlineVerdict::$unasked).
     */
    private static function whilePageOpen(Payment $payment, bool $unasked = false): OnlineVerdict
    {
        return $payment->link_expires_at?->isFuture() === true ? OnlineVerdict::waiting(unasked: $unasked) : OnlineVerdict::closed(unasked: $unasked);
    }

    /**
     * What the payment's returns named as `$field` (Contracts\NamingReturn), as the shop kept it (`invoice.heard`,
     * OnlinePayments::heardReturn()): each word of `$pattern` once, the first first.
     *
     * @return list<string>
     */
    private static function returned(Payment $payment, string $field, string $pattern): array
    {
        $heard = $payment->invoice['heard'] ?? null;
        $returned = [];
        foreach (is_array($heard) && array_is_list($heard) ? $heard : [] as $named) {
            $word = is_array($named) ? ($named[$field] ?? null) : null;
            if (is_string($word) && preg_match($pattern, $word) === 1 && !in_array($word, $returned, true)) {
                $returned[] = $word;
            }
        }

        return $returned;
    }

    /** A sum open() kept in whole Toman, as the page shows one; null for none. */
    private static function sum(mixed $toman): ?string
    {
        return is_int($toman) && $toman > 0 ? Money::normalize($toman) : null;
    }

    /**
     * The card a gateway gave to transfer to, as open() keeps it to show (shownCard()): its 16 digits, holder and bank,
     * each cut short; null for anything that is no card's number.
     *
     * @return array{number: string, holder: string|null, bank: string|null}|null
     */
    private static function keptCard(mixed $number, mixed $holder, mixed $bank = null): ?array
    {
        return is_string($number) && preg_match(self::CARD, $number) === 1
            ? ['number' => $number, 'holder' => self::cut($holder, 100), 'bank' => self::cut($bank, 50)]
            : null;
    }

    /** The card keptCard() kept, as the checkout shows one; null for none. */
    private static function shownCard(mixed $kept): ?CardTransfer
    {
        $card = is_array($kept) ? self::keptCard($kept['number'] ?? null, $kept['holder'] ?? null, $kept['bank'] ?? null) : null;

        return $card === null ? null : new CardTransfer($card['number'], $card['holder'], '', $card['bank']);
    }

    private static function cut(mixed $text, int $most): ?string
    {
        $text = is_string($text) ? mb_substr(trim($text), 0, $most) : '';

        return $text === '' ? null : $text;
    }

    /**
     * The page open() kept and until when it takes money, the sum to pay in Toman (`$amount`: the payment's own when null),
     * the card the gateway gave to show and, of the sum, its fee; nothing to pay on for a payment never opened there.
     */
    private function page(Payment $payment, ?string $amount = null, ?CardTransfer $card = null, ?string $fee = null): PaymentInitiation
    {
        return $payment->link === null
            ? PaymentInitiation::instant()
            : PaymentInitiation::link(new PayLink($payment->link, $payment->link_expires_at?->toDateTimeImmutable(), $amount ?? $payment->amount, $card, $fee));
    }
}
