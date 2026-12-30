<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Drivers\Stars\StarsPayments;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Telegram\Admin\Ui\Nav;
use Tests\BotTestCase;
use Tests\Support\ChainGateway;
use Tests\Support\FakeStars;
use Tests\Support\PaysOnChain;

/**
 * A payment made straight on a blockchain in the bot's management: its card says the exact amount, the network, the
 * address and the comment it asked — what support looks the transfer up by —, and what support may give is a hash, never
 * an id of a gateway's panel. Held, it says what came and what was named on it. And a payment in Telegram Stars, which has
 * no gateway of its own either.
 */
final class SalesCoinPaymentTest extends BotTestCase
{
    use PaysOnChain;

    public function testThePaymentsCardSaysWhatWasToBeSentAndTakesItsHash(): void
    {
        $chain = $this->onChain();
        $chain->memo = '48213705';
        $payment = $this->opened();

        $this->tapAs(Nav::to('pyv', 'show', $payment->id));
        foreach ([self::units($payment), ChainGateway::ADDRESS, '48213705'] as $copied) {
            self::assertStringContainsString("<code>{$copied}</code>", $this->lastSaid());
        }
        self::assertStringContainsString(ChainGateway::NETWORK, $this->lastSaid());
        self::assertStringContainsString('ثبت هش تراکنش', (string) $this->windowButton(Nav::to('pyv', 'tx', $payment->id))['text']);

        $this->tapAs(Nav::to('pyv', 'tx', $payment->id));
        self::assertStringContainsString('هش (TxID)', $this->lastSaid());
        self::assertStringNotContainsString('پنل درگاه', $this->lastSaid());
        self::assertStringContainsString('برای بررسی پشتیبانی نگه داشته می‌شود', $this->lastSaid(), 'what a hash of another amount does');

        // Found and not final: never "not paid", on the answer and on the card.
        $chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        $this->sayAs(self::HASH);
        self::assertStringContainsString('در شبکه پیدا شد ولی هنوز نهایی نیست', implode("\n", $this->said()));
        self::assertStringContainsString('پول رسیده و هنوز نهایی نشده است', implode("\n", $this->said()));
        self::assertStringNotContainsString('درگاه', implode("\n", $this->said()), 'a blockchain has no gateway');
        self::assertStringContainsString('استعلام از شبکه', (string) $this->windowButton(Nav::to('pyv', 'ck', $payment->id))['text']);

        $this->tapAs(Nav::to('pyv', 'tx', $payment->id));
        $chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $this->sayAs(self::HASH);
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertNotNull($payment->reviewer, 'whoever of support gave it');
    }

    /** Final and less than the sum is no "not final yet": waiting ends nothing. */
    public function testATransferOfLessThanTheSumIsSaidSo(): void
    {
        $chain = $this->onChain();
        $payment = $this->opened();
        $chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true, short: true);

        $this->tapAs(Nav::to('pyv', 'ck', $payment->id));

        self::assertStringContainsString('از مبلغ آن کمتر است و واریزها جمع نمی‌شوند', (string) $this->popup());
        self::assertStringContainsString('واریزی کمتر از مبلغ پرداخت رسیده است', $this->lastSaid());
        self::assertStringNotContainsString('نهایی', $this->popup() . $this->lastSaid());
    }

    /** No report group, say: the card alone says what the payment is held for, and what came for it once support had cancelled it. */
    public function testAHeldPaymentsCardSaysWhatCameAndWhichHashesWereGiven(): void
    {
        $chain = $this->onChain();
        $payment = $this->opened();
        $seen = static fn(string $amount, string $hash, ?int $first = null): SeenTransfer => new SeenTransfer(Currency::USDT, $amount, new \DateTimeImmutable('2026-05-01 08:30:00'), $hash, $first);
        $chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('a stray', held: true, unverified: UnverifiedHold::Unclaimed, seen: $seen('9.25', self::HASH, 41));
        $this->tapAs(Nav::to('pyv', 'tx', $payment->id));
        $this->sayAs(self::HASH);
        $this->tapAs(Nav::to('pyv', 'show', $payment->id));
        foreach (['هش ثبت‌شده: <code>' . self::HASH . '</code>', '<code>9.25</code> ' . "\u{2068}USDT\u{2069}", "پرداخت \u{200E}#41 را هم نگه داشته است"] as $words) {
            self::assertStringContainsString($words, $this->lastSaid());
        }

        // Its order open still: what is asked first says to look, and to give what is due, before what a cancel does.
        $this->tapAs(Nav::to('pyv', 'cx', $payment->id));
        self::assertMatchesRegularExpression('/برای بررسی شما نگه داشته شده است: آن را در شبکه بررسی کنید و فقط اگر پول آن پیش شماست و مال همین مشتری است.*این پرداخت لغو می‌شود؛ سفارشش هم لغو می‌شود/su', $this->lastSaid());

        $this->service(PaymentService::class)->cancelWithOrder($payment->refresh(), 'admin', 'رسید اشتباه بود');
        $own = str_repeat('5', 64);
        $chain->came = static fn(): array => [$seen(self::units($payment), $own)];
        $this->service(OnlinePayments::class)->moneyCame($payment);
        $this->tapAs(Nav::to('pyv', 'show', $payment->id));
        foreach (['<code>' . self::units($payment) . '</code>', '<code>' . $own . '</code>', '<code>9.25</code>', 'پس از آنکه پشتیبانی این پرداخت را لغو کرد، واریز تازه‌ای برای آن رسیده', 'رسید اشتباه بود'] as $words) {
            self::assertStringContainsString($words, $this->lastSaid());
        }

        // Its order closed before: whatever came may be a stranger's, so nothing is promised for the customer.
        $this->tapAs(Nav::to('pyv', 'cx', $payment->id));
        self::assertStringContainsString('فقط اگر پول آن پیش شماست و مال همین مشتری است', $this->lastSaid());
        self::assertStringNotContainsString('این پرداخت لغو می‌شود', $this->lastSaid());
    }

    /** Come late, it is given at today's worth: what its card counts at the rate it was opened at is not that. */
    public function testAHeldPaymentsWorthIsSaidToBeOfTheDayItWasOpened(): void
    {
        $chain = $this->onChain();
        $payment = $this->opened();
        $this->tapAs(Nav::to('pyv', 'show', $payment->id));
        self::assertStringContainsString('ارزش به تومان: <b>', $this->lastSaid());
        self::assertStringNotContainsString('هنگام باز شدن', $this->lastSaid());

        $seen = new SeenTransfer(Currency::USDT, self::units($payment), new \DateTimeImmutable('2026-05-01 08:30:00'), self::HASH, null, '50000.00', '30000.00');
        $chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('came late', held: true, unverified: UnverifiedHold::CameLate, seen: $seen);
        $this->tapAs(Nav::to('pyv', 'ck', $payment->id));
        $this->tapAs(Nav::to('pyv', 'show', $payment->id));

        foreach (['ارزش هنگام باز شدن: <b>', 'مقداری که رسیده است ضرب در «نرخ خوانده‌شده» همان ارز در «نرخ ارز»'] as $words) {
            self::assertStringContainsString($words, $this->lastSaid());
        }
        self::assertStringNotContainsString('ارزش به تومان', $this->lastSaid());
    }

    /** A payment in Telegram Stars has no gateway of its own: Telegram is what is asked, and what answers. */
    public function testAStarsPaymentSpeaksOfTelegram(): void
    {
        FakeStars::under($this->telegram());
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']]]);
        $payment = $this->opened($this->starsMethod());

        $this->tapAs(Nav::to('pyv', 'show', $payment->id));
        self::assertStringContainsString('شناسه در تلگرام', $this->lastSaid());
        self::assertStringContainsString('نتیجه‌اش را تلگرام می‌گوید', $this->lastSaid());
        self::assertStringContainsString('استعلام از تلگرام', (string) $this->windowButton(Nav::to('pyv', 'ck', $payment->id))['text']);
        self::assertStringNotContainsString('درگاه', $this->lastSaid());
        $this->tapAs(Nav::to('pyv', 'ck', $payment->id));
        self::assertStringContainsString('هنوز در تلگرام پرداخت نشده است', (string) $this->popup());
        $this->service(StarsPayments::class)->paid((string) $payment->reference, 'stx-not-listed-yet');
        $this->tapAs(Nav::to('pyv', 'ck', $payment->id));
        self::assertStringContainsString('به تلگرام رسیده است ولی هنوز نهایی نیست', (string) $this->popup());
    }

    private function opened(?PaymentMethod $method = null): Payment
    {
        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->owner();
        $ali = $this->customer(['first_name' => 'Ali']);
        $order = $this->topUpOrder($ali, '50000.00');

        return $this->service(Checkout::class)->pay($ali, $method ?? $this->chainMethod(), OrderType::WalletTopUp, '50000', static fn() => $order)->payment()->refresh();
    }
}
