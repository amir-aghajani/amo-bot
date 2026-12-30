<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Drivers\Registry;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Rates\Services\RateUpdater;
use Tests\TestCase;

/**
 * A payment method paid straight on a blockchain for a test, over ChainDriver: registered beside the shop's own drivers
 * for the test alone. Called first in setUp(), before anything that holds the drivers is made.
 *
 * @phpstan-require-extends TestCase
 */
trait PaysOnChain
{
    /** A transaction's hash as an explorer shows it. */
    protected const HASH = '7c2d4206c03a883dd9066d920c5a6d2a0b2b9f1e3f1d5e0c4b7a69788f1a2b3c';

    protected function onChain(): ChainDriver
    {
        $chain = new ChainDriver();
        $drivers = $this->app()->container()->get('payment.drivers')->all();
        $this->swap('payment.drivers', new Registry([...$drivers, $chain]), GatewayRegistry::class);

        return $chain;
    }

    /** The method, switched on, asking Tether at `$rate` Toman. */
    protected function chainMethod(string $label = 'تتر TRC20', string $rate = '100000'): PaymentMethod
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]]]);

        return PaymentMethod::query()->create(['driver' => ChainGateway::key(), 'label' => $label, 'config' => [], 'enabled' => true, 'sort' => 9]);
    }

    /** What the payment asks to be sent: its order's sum in Tether and the part that tells it apart. */
    protected static function units(Payment $payment): string
    {
        return $payment->currency_amount . '17';
    }
}
