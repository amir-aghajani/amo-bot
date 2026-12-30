<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Controllers\ReturnPage;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentConfirmingException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Store\Presenters\OrderPresenter;
use App\Support\QrSvg;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\ChainDriver;
use Tests\Support\ChainGateway;
use Tests\Support\PaysOnChain;

/**
 * A payment made straight on a blockchain on the shop's own page (`?go=1` of its callback address): what to send and
 * where, with the address's QR code, under a policy that runs and loads nothing; what came of it once it is asked, paid,
 * found or over. And in the panels: the coin, the exact amount and the address on the payment's row, its transaction a
 * hash.
 */
final class CoinPaymentPageTest extends HttpTestCase
{
    use PaysOnChain;

    private ChainDriver $chain;
    private PaymentMethod $method;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chain = $this->onChain();
        $this->telegram();
        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->method = $this->chainMethod();
    }

    public function testThePageSaysWhatToSendWhereWithTheAddressAsACode(): void
    {
        $payment = $this->opened();

        $page = $this->page($payment, '?go=1');
        $html = (string) $page->getBody();

        self::assertSame([200, ReturnPage::POLICY], [$page->getStatusCode(), $page->getHeaderLine('Content-Security-Policy')]);
        foreach ([(string) $payment->order_id, 'تتر (USDT)', ChainGateway::NETWORK, self::units($payment), ChainGateway::ADDRESS, '۵۰٬۰۰۰ تومان', 'مهلت پرداخت', 'هش تراکنش'] as $said) {
            self::assertStringContainsString($said, $html);
        }
        self::assertStringContainsString(QrSvg::markup(ChainGateway::ADDRESS), $html, 'the plain address, nothing else in the code');
        self::assertStringContainsString('href="' . $this->service(OnlineInvoices::class)->callbackUrl($payment) . '"', $html, 'the way to ask what came of it');
        self::assertStringNotContainsString('Memo', $html);
        self::assertStringNotContainsString('باز کردن در کیف پول', $html);
        self::assertDoesNotMatchRegularExpression('/<(script|img|link|iframe|form)\b|\bon[a-z]+=/i', $html, 'nothing run, nothing loaded');
        self::assertSame([], $this->chain->asked, 'reading it asks the network nothing');
    }

    public function testACommentAndAWalletLinkAreShownWhereThereAreSome(): void
    {
        $this->chain->memo = 'K7M2<b>';
        $this->chain->uri = 'ton://transfer/UQ?amount=1&text=K7';

        $html = (string) $this->page($this->opened(), '?go=1')->getBody();

        self::assertStringContainsString('K7M2&lt;b&gt;', $html);
        self::assertStringContainsString('href="ton://transfer/UQ?amount=1&amp;text=K7"', $html);
        // The transfer is known by it: said as the page's own words are, never as a label's small grey print.
        self::assertContains('کامنت را هم حتما وارد کنید؛ پرداخت با آن شناخته می‌شود.', self::paragraphs($html));
    }

    /** Where they give the hash: a customer of the website alone is never told of the bot, whatever the page says. */
    public function testACustomerWithoutTelegramIsSentToTheWebsiteAloneWithTheirHash(): void
    {
        $payment = $this->opened();
        $said = function (): array {
            $pages = [];
            foreach ([['?go=1', null], ['', null], ['', static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered')], ['', static fn(): OnlineVerdict => OnlineVerdict::closed()]] as [$query, $verdict]) {
                $this->chain->verdict = $verdict;
                $pages[] = strip_tags((string) $this->page(Payment::query()->sole(), $query)->getBody());
            }

            return $pages;
        };
        foreach ($said() as $page) {
            self::assertStringContainsString('هش تراکنش', $page);
            self::assertStringContainsString('(ربات یا سایت)', $page);
        }

        $payment->refresh()->forceFill(['status' => PaymentStatus::Pending, 'note' => null])->save();
        $payment->order->user->forceFill(['telegram_id' => null])->save();
        foreach ($said() as $page) {
            self::assertStringContainsString('هش تراکنش', $page);
            self::assertStringContainsString('در حساب خود در سایت فروشگاه', $page);
            self::assertStringNotContainsString('ربات', $page);
        }
    }

    /** The order's other payment with the coin, once the first's transfer is found: its address would be sent to as well. */
    public function testASecondPaymentsAddressIsShownNoMoreOnceTheFirstsTransferIsFound(): void
    {
        $first = $this->opened();
        $order = $first->order;
        // A few minutes left of its page: the order asked to be paid again opens another.
        Carbon::setTestNow(now()->addMinutes(58));
        $second = $this->service(Checkout::class)->pay($order->user, $this->method, OrderType::WalletTopUp, '50000', static fn() => $order)->payment()->refresh();
        self::assertNotSame($first->id, $second->id);
        $offered = fn(): array => [
            $this->service(OrderPresenter::class)->payment($second->refresh())['link'] !== null,
            str_contains((string) $this->page($second, '?go=1')->getBody(), ChainGateway::ADDRESS),
            str_contains((string) $this->page($second)->getBody(), 'href="' . $second->link . '"'),
        ];
        self::assertSame([true, true, true], $offered());

        $found = static fn(bool $short): \Closure => static fn(Payment $asked): OnlineVerdict => $asked->id === $first->id ? OnlineVerdict::waiting(moneyIn: true, short: $short) : OnlineVerdict::waiting();
        $this->chain->verdict = $found(short: false);
        $this->service(OnlinePayments::class)->check($first);
        self::assertSame([false, false, false], $offered());
        self::assertStringContainsString('تراکنش شما پیدا شد', (string) $this->page($second, '?go=1')->getBody(), 'what became of the first');

        // Less than the sum: the order is still to be paid, and the second's address takes it.
        $this->chain->verdict = $found(short: true);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->service(OnlinePayments::class)->check($first->refresh());
        self::assertSame([true, true, true], $offered());
    }

    public function testAskedAndNotFoundItLeadsBackToThePageUntilItsTimeIsUp(): void
    {
        $payment = $this->opened();
        $back = 'href="' . $payment->link . '"';

        $html = (string) $this->page($payment)->getBody();
        self::assertStringContainsString('هنوز تایید نشده است', $html);
        self::assertStringContainsString($back, $html);
        self::assertCount(1, $this->chain->asked);

        // Past the asks a minute allows: as it stands, never that this gateway tells the shop nothing by itself.
        for ($call = 0; $call < 7; $call++) {
            $html = (string) $this->page($payment)->getBody();
        }
        self::assertStringNotContainsString('خودکار به فروشگاه خبر نمی‌دهد', $html);

        Carbon::setTestNow(now()->addHours(2));
        $html = (string) $this->page($payment, '?go=1')->getBody();
        self::assertStringContainsString('این پرداخت دیگر باز نیست', $html);
        self::assertStringContainsString('دوباره نفرستید؛ هش تراکنش را', $html, 'what one who sent it does');
        self::assertStringNotContainsString('از حسابتان کم شده', $html, 'no bank\'s words');
        self::assertStringNotContainsString(ChainGateway::ADDRESS, $html, 'nothing more to be sent for it');
        self::assertStringNotContainsString($back, $html);
    }

    public function testATransferFoundOrPaidIsNeverAskedForAgain(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        $this->page($payment);

        $html = (string) $this->page($payment, '?go=1')->getBody();
        self::assertStringContainsString('تراکنش شما پیدا شد', $html);
        self::assertStringContainsString('دوباره نفرستید', $html);
        self::assertStringNotContainsString(ChainGateway::ADDRESS, $html, 'found, not final: not to be sent twice');

        // The network silent since, and past the asks a minute allows: found all the same.
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered');
        for ($call = 0; $call < 7; $call++) {
            self::assertStringContainsString('تراکنش شما پیدا شد', (string) $this->page($payment)->getBody());
        }
        Carbon::setTestNow(now()->addMinutes(2));

        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->page($payment, '?go=1')->getBody());
        self::assertSame('50000.00', $payment->order->user->refresh()->balance());
    }

    /** One held for support is not to be sent for again: neither its address nor a way to it is shown. */
    public function testAHeldPaymentsAddressIsShownNoMore(): void
    {
        $payment = $this->opened();
        self::assertStringContainsString(ChainGateway::ADDRESS, (string) $this->page($payment, '?go=1')->getBody());
        $payment->forceFill(['invoice' => ['held' => 'a stray'] + ($payment->invoice ?? [])])->save();

        $page = (string) $this->page($payment, '?go=1')->getBody();
        self::assertStringNotContainsString(ChainGateway::ADDRESS, $page);
        self::assertStringNotContainsString('href="' . $payment->link . '"', $page);
    }

    public function testATransferOfLessThanTheSumSaysWhatCompletesIt(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true, short: true);

        // What came and what to do first, each a paragraph of its own; support last, with the order's number to give it.
        $words = [
            'واریزی برای این پرداخت رسید که به اندازه کل مبلغ نیست و واریزها با هم جمع نمی‌شوند.',
            'تا پایان مهلت، کل مقدار را یک‌جا به همان آدرس و با همان کامنت بفرستید و باقی را جدا نفرستید.',
            'اگر کل آن را تازه فرستاده‌اید، چند دقیقه صبر کنید.',
            "اگر نمی‌خواهید دوباره بفرستید یا درباره واریز قبلی سوالی دارید، به پشتیبانی پیام بدهید. شماره سفارش شما \u{200E}#{$payment->order_id} است.",
        ];
        self::assertStringStartsWith(str_replace('نفرستید.', 'نفرستید؛', implode(' ', array_slice($words, 0, 3))), CoinTransfers::CAME_SHORT);
        $bot = 'href="https://t.me/amo_shop_bot"';

        // Asked, then as it stands past the asks a minute allows: the way back to the address beside it.
        for ($call = 0; $call < 8; $call++) {
            $html = (string) $this->page($payment)->getBody();
            self::assertSame($words, array_slice(self::paragraphs($html), 0, 4));
            self::assertStringContainsString('href="' . $payment->link . '"', $html);
            self::assertStringContainsString($bot, $html);
            self::assertStringNotContainsString('شبکه هنوز', $html);
        }
        $html = (string) $this->page($payment, '?go=1')->getBody();
        $paragraphs = self::paragraphs($html);
        self::assertSame($words, array_slice($paragraphs, 0, 4));
        self::assertStringStartsWith('مقدار زیر را', $paragraphs[4]);
        foreach ([$bot, ChainGateway::ADDRESS, self::units($payment), 'مهلت پرداخت'] as $shown) {
            self::assertStringContainsString($shown, $html);
        }

        // A customer of the website alone is not led to the bot.
        $user = $payment->order->user;
        $telegram = $user->telegram_id;
        $user->forceFill(['telegram_id' => null])->save();
        $html = (string) $this->page($payment, '?go=1')->getBody();
        self::assertSame([$words[3], false], [self::paragraphs($html)[3], str_contains($html, $bot)]);
        $user->forceFill(['telegram_id' => $telegram])->save();

        // The network silent: whether the whole sum has come is not known, never that it is being confirmed.
        Carbon::setTestNow(now()->addMinutes(2));
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered', moneyIn: true);
        $page = $this->page($payment);
        $html = (string) $page->getBody();
        self::assertSame(503, $page->getStatusCode());
        foreach (['به اندازه کل مبلغ نبود', 'الان معلوم نیست کل مبلغ رسیده است یا نه', 'href="' . $payment->link . '"'] as $shown) {
            self::assertStringContainsString($shown, $html);
        }
        self::assertStringContainsString(ChainGateway::ADDRESS, (string) $this->page($payment, '?go=1')->getBody());

        // Its time over: nothing more to send, support's.
        Carbon::setTestNow(now()->addMinutes(61));
        foreach (['', '?go=1'] as $query) {
            $html = (string) $this->page($payment, $query)->getBody();
            self::assertStringContainsString(sprintf(PaymentConfirmingException::SHORT, $payment->order_id), $html);
            self::assertStringNotContainsString(ChainGateway::ADDRESS, $html);
            self::assertStringNotContainsString('href="' . $payment->link . '"', $html);
        }
    }

    public function testANetworkThatDoesNotAnswerIsNoGatewayOutOfReach(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered');

        $page = $this->page($payment);

        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('شبکه الان پاسخ نمی‌دهد', (string) $page->getBody());
        self::assertStringContainsString('دوباره نفرستید', (string) $page->getBody());
    }

    public function testThePanelsRowTellsATransferFoundFromNothingComeYet(): void
    {
        $payment = $this->opened();
        $this->configureAdmin();
        $this->loginAsAdmin();
        $asked = function () use ($payment): array {
            $answer = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/transaction", ['transaction' => self::HASH]));

            return [$answer['state'], $answer['payment']['money_in']];
        };

        self::assertSame(['waiting', false], $asked());
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        self::assertSame(['waiting', true], $asked());
    }

    public function testThePanelsRowSaysWhatWasToBeSentAndTakesTheHash(): void
    {
        $this->chain->memo = '48213705';
        $payment = $this->opened();
        $this->configureAdmin();
        $this->loginAsAdmin();

        $row = $this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment'];
        self::assertSame(['currency' => 'USDT', 'network' => ChainGateway::NETWORK, 'address' => ChainGateway::ADDRESS, 'amount' => self::units($payment), 'memo' => '48213705'], $row['coin']);
        self::assertTrue($row['actions']['transaction']);

        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $answer = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/transaction", ['transaction' => self::HASH]));
        self::assertSame(['paid', 'paid'], [$answer['state'], $answer['payment']['status']]);

        $card = $this->cardPayment($this->topUpOrder($payment->order->user, '50000.00'), $this->cardMethod());
        self::assertNull($this->decode($this->get("/api/admin/payments/{$card->id}"))['payment']['coin']);
    }

    /** A wallet top-up of 50,000 Toman paid with the coin: its payment, opened. */
    private function opened(): Payment
    {
        $user = $this->customer();
        $order = $this->topUpOrder($user, '50000.00');

        return $this->service(Checkout::class)->pay($user, $this->method, OrderType::WalletTopUp, '50000', static fn() => $order)->payment()->refresh();
    }

    /** @return list<string> The page's paragraphs, in their order */
    private static function paragraphs(string $html): array
    {
        preg_match_all('~<p [^>]*>(.*?)</p>~su', $html, $found);

        return $found[1];
    }

    /** The payment's callback address as a browser opens it. */
    private function page(Payment $payment, string $query = ''): ResponseInterface
    {
        return $this->send('GET', parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH) . $query, null, ['Accept' => 'text/html']);
    }
}
