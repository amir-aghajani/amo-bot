<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers;

use App\Modules\Payments\DTO\CardTransfer;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\PayLink;
use App\Modules\Payments\DTO\PaymentInitiation;
use App\Modules\Payments\DTO\PaymentResult;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlinePayments;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What every online gateway (Contracts\OnlineGateway) does alike with what its open() kept on a payment (Services\
 * OnlineInvoices): initiate() shows that page — at the payment's own sum, unless the gateway's details say the page asks
 * another —, nothing to pay on for a payment the gateway would not open; and settle() answers yes with the payment's
 * reference, the gateway having said it was paid before it runs (Services\OnlinePayments). A payment the gateway says
 * is not paid yet waits while that page takes money (whilePageOpen()), to a later end when its gateway gives the page one
 * (openUntil()). Money a gateway asked twice said is in, and would not confirm, is not forgotten (confirming()), nor taken
 * for never paid once it went back (wentBack()). What several of them keep is read alike too: a sum (sum()), a card to
 * transfer to (keptCard(), shownCard()), what a customer's return named (returned()).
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
     * `$confirm`'s answer, for money the gateway just said, in this same ask, is in: should it fail — the verify refused or
     * unanswered —, its failure says the money (GatewayUnavailableException::$moneyIn), so no second page opens beside it,
     * the payment is asked about for the review hours, and what the gateway closes after that is support's, never taken
     * for unpaid. A hold is thrown as it is.
     *
     * @template T
     * @param \Closure(): T $confirm
     * @return T
     * @throws GatewayUnavailableException
     */
    private static function confirming(\Closure $confirm): mixed
    {
        try {
            return $confirm();
        } catch (GatewayUnavailableException $e) {
            throw $e->held ? $e : new GatewayUnavailableException($e->detail, $e, refusal: $e->refusal, moneyIn: true);
        }
    }

    /**
     * The gateway gives the payment's money back to the payer, or did (`$said`, for the log): closed, for the customer to
     * pay again — but one it had said money was in on (OnlinePayments::hasMoneyIn()) is held saying the money went back
     * (UnverifiedHold::MoneyBack): support looks at the gateway before giving the customer anything, the money most likely
     * theirs already.
     *
     * @throws GatewayUnavailableException held
     */
    private static function wentBack(Payment $payment, string $said): OnlineVerdict
    {
        return OnlinePayments::hasMoneyIn($payment)
            ? throw new GatewayUnavailableException($said, held: true, unverified: UnverifiedHold::MoneyBack)
            : OnlineVerdict::closed();
    }

    /**
     * The page's end moved to a later one its gateway gave it (`link_expires_at`), quietly — asking is no news of the
     * payment —: the customer is led back to that page, the shop asks at its pace and keeps the order (Payment::
     * keepsOrder()) as long as the gateway takes money on it. Never moved earlier, whatever another ask wrote meanwhile.
     */
    private static function openUntil(Payment $payment, \DateTimeImmutable $end): void
    {
        if ($payment->link_expires_at !== null && $end <= $payment->link_expires_at->toDateTimeImmutable()) {
            return;
        }
        $payment->newQuery()->whereKey($payment->id)
            ->where(static fn(Builder $page) => $page->whereNull('link_expires_at')->orWhere('link_expires_at', '<', $end))
            ->toBase()
            ->update(['link_expires_at' => $end]);
        $payment->link_expires_at = Carbon::instance($end);
        $payment->syncOriginalAttribute('link_expires_at');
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
