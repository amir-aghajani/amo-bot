<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Payments\Contracts\NamingByPayer;
use App\Modules\Payments\DTO\CoinTransfer;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\CurrencyKind;
use App\Support\Text;

/**
 * Payments made straight on a blockchain as their payer and support see them (DTO\CoinTransfer): what a payment asked
 * there, and the hash of the transfer the payer made, given by them where its gateway takes it (Contracts\NamingByPayer).
 * One rule for every door — the bot, the Store API, the mini app —: the hash is kept on the payment and its gateway asked
 * with it as a return's word is (OnlinePayments::heardReturn()), never believed.
 */
final class CoinTransfers
{
    /** Hashes a payment's payer may give per WINDOW seconds, from every door together: each one asks the network. */
    public const TRIES = 5;
    private const WINDOW = 600;

    /** The most characters read of what the payer gave: a hash, or an explorer's link with one in it. */
    public const TYPED_MOST = 2000;

    /** What was given is no transaction's hash. */
    public const NOT_A_HASH = 'این هش تراکنش نیست. هش (TxID) متن بلندی از حروف و عددهای انگلیسی است که کیف پول یا صرافی بعد از ارسال، در جزئیات برداشت نشان می‌دهد؛ خود آن یا لینک تراکنش را کامل کپی کنید.';

    /**
     * Beside the address, the amount and the comment, shown again while the whole sum is still to be sent
     * (OnlinePayments::sendsWhole()): true of one transfer of less, and of a part and then the rest. The bot's
     * BotText::PayCoinShort says it more shortly; once the time is over, PaymentConfirmingException::SHORT.
     */
    public const CAME_SHORT = 'واریزی برای این پرداخت رسید که به اندازه کل مبلغ نیست و واریزها با هم جمع نمی‌شوند. تا پایان مهلت، کل مقدار را یک‌جا به همان آدرس و با همان کامنت بفرستید و باقی را جدا نفرستید؛ اگر کل آن را تازه فرستاده‌اید، چند دقیقه صبر کنید. اگر نمی‌خواهید دوباره بفرستید یا درباره واریز قبلی سوالی دارید، به پشتیبانی پیام بدهید.';

    /** The payment takes no hash: another way to pay, or one no longer waiting. */
    public const NOT_TAKEN = 'برای این پرداخت هش تراکنش ثبت نمی‌شود.';

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly OnlinePayments $online,
        private readonly RateLimiter $limiter,
    ) {}

    /**
     * What the payment asked on its blockchain, as its gateway reads it off the payment (initiate() calls nothing); null
     * for a payment made any other way, one never opened, or one whose driver is no longer installed.
     */
    public function of(Payment $payment): ?CoinTransfer
    {
        // Asked in a coin first: only then is a gateway made of the method's settings, its secrets read.
        if ($payment->link === null || $payment->currency?->kind() !== CurrencyKind::Crypto || $this->gateways->find($payment->method->driver) === null) {
            return null;
        }

        return $this->gateways->forPayment($payment)->initiate($payment)->link?->coin;
    }

    /**
     * Whether the payer may give the hash of their transfer now: a gateway that takes it, the payment opened there, not
     * paid — its page closed or its order gone too: a transfer made late, or for another amount, is found so — and not
     * held for support.
     */
    public function takesHash(Payment $payment): bool
    {
        return $payment->link !== null && $payment->status->awaitsGateway() && !OnlinePayments::isHeld($payment)
            && $this->gateways->namedByPayer($payment->method->driver);
    }

    /**
     * Keeps the hash the payer gave (`$typed`: bare, or in an explorer's link) on the payment and asks its gateway with
     * it: what the payment came to — waiting with money in (OnlinePayments::hasMoneyIn()) for a transfer found and not
     * final yet. The shop asks with it by itself for OnlinePayments::NAMED_HOURS from then, given again too. A payment
     * settled meanwhile is paid, nothing asked; one support has not decided yet is said to be theirs, its order open or
     * closed. What is no hash is refused before it counts against TRIES.
     *
     * @throws ValidationException 422 on `transaction`: not a hash; on `status`: the payment takes none
     * @throws TooManyAttemptsException 429
     * @throws GatewayUnavailableException `held`: the payment is support's — or the network could not be asked, `lost`
     *                                     when the hash was not kept either
     */
    public function name(Payment $payment, string $typed): OnlineState
    {
        if ($payment->status->isSettled() && $this->gateways->namedByPayer($payment->method->driver)) {
            return OnlineState::Paid;
        }
        if (OnlinePayments::awaitsDecision($payment)) {
            throw new GatewayUnavailableException("Payment #{$payment->id} is held for support: no hash is taken on it.", held: true);
        }
        $gateway = $this->takesHash($payment) ? $this->gateways->forPayment($payment) : null;
        if (!$gateway instanceof NamingByPayer) {
            throw ValidationException::on('status', self::NOT_TAKEN);
        }
        $typed = trim(Text::undirected($typed));
        $word = $typed === '' || mb_strlen($typed) > self::TYPED_MOST ? null : $gateway->typed($payment, $typed);
        if ($word === null) {
            throw ValidationException::on('transaction', self::NOT_A_HASH);
        }
        $this->limiter->enforce([['payments|hash|' . $payment->id, self::TRIES, self::WINDOW]], 'برای این پرداخت چند هش پشت هم فرستاده‌اید');

        return $this->online->heardReturn($payment, $word);
    }

    /**
     * What a payment asked, as every API answers it: the coin's code and the network by name, the address, the exact
     * amount as it is sent, and the comment the transfer must carry (null for none).
     *
     * @return array{currency: string, network: string, address: string, amount: string, memo: string|null}
     */
    public static function present(CoinTransfer $coin): array
    {
        return [
            'currency' => $coin->coin->value,
            'network' => $coin->network,
            'address' => $coin->address,
            'amount' => $coin->amount,
            'memo' => $coin->memo,
        ];
    }
}
