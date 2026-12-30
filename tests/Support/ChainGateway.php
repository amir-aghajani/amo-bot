<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Contracts\FindsLateMoney;
use App\Modules\Payments\Contracts\NamingByPayer;
use App\Modules\Payments\Drivers\OnlinePage;
use App\Modules\Payments\DTO\CoinTransfer;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\PayLink;
use App\Modules\Payments\DTO\PaymentInitiation;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;

/**
 * The gateway of ChainDriver: a payment made straight on a blockchain that looks at no network — its page the shop's
 * own, a part of a cent over the amount asked, and check(), arrived() and cameFor() answering what the test says of it
 * (ChainDriver::$verdict, $arrived, $came).
 */
final class ChainGateway implements FindsLateMoney, NamingByPayer
{
    use OnlinePage;

    public const NETWORK = 'TRON (TRC20)';
    public const ADDRESS = 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf';

    public function __construct(private readonly ChainDriver $chain) {}

    public static function key(): string
    {
        return 'testchain';
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        if ($this->chain->isOut) {
            throw new GatewayUnavailableException('the network cannot be read');
        }

        return new OnlineInvoice($request->viaShop(), now()->addMinutes(60)->toDateTimeImmutable(), null, ['units' => $request->currencyAmount . '17']);
    }

    public function initiate(Payment $payment): PaymentInitiation
    {
        if ($payment->link === null) {
            return PaymentInitiation::instant();
        }
        /** @var numeric-string $amount */
        $amount = (string) ($payment->invoice['units'] ?? '0');

        return PaymentInitiation::link(new PayLink(
            $payment->link,
            $payment->link_expires_at?->toDateTimeImmutable(),
            $payment->amount,
            coin: new CoinTransfer(Currency::USDT, self::NETWORK, self::ADDRESS, $amount, $this->chain->memo, $this->chain->uri),
        ));
    }

    public function named(Payment $payment, array $params): ?array
    {
        return null;
    }

    /** One hash of 64 hex characters, wherever it stands in what was given. */
    public function typed(Payment $payment, string $id): ?array
    {
        return preg_match('/(?<![0-9a-f])[0-9a-f]{64}(?![0-9a-f])/i', $id, $hash) === 1 ? ['tx' => strtolower($hash[0])] : null;
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $this->chain->asked[] = self::returned($payment, 'tx', '/^[0-9a-f]{64}$/');

        return $this->chain->verdict === null ? self::whilePageOpen($payment) : ($this->chain->verdict)($payment);
    }

    public function arrived(): array
    {
        $this->chain->looked++;

        return $this->chain->arrived === null ? [] : ($this->chain->arrived)();
    }

    public function cameFor(Payment $payment): array
    {
        return $this->chain->came === null ? [] : ($this->chain->came)($payment);
    }
}
