<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Contracts\Door;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Store\Models\Website;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletTransfers;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;

/**
 * «نمایش قیمت» through the Store API: `GET /` says the shop's web style, either door alike, and what the API words for a
 * customer says its amounts in it — a checkout's refusals, a top-up's bounds, a way to pay's, a discount code's, the
 * wheel's, a gift's and the draw's prize, money sent's —, never in the bot's styles; while its numbers, and the amounts it
 * reads, stay whole Toman.
 */
final class StorePriceDisplayTest extends HttpTestCase
{
    private Website $website;

    private User $customer;

    private Server $server;

    private Plan $plan;

    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website();
        $this->customer = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan([], $this->server);
        $this->card = $this->cardMethod();
        $this->bearer($this->customerSession($this->customer));
    }

    public function testTheShopSaysHowItShowsAPriceTheSameThroughEitherDoor(): void
    {
        $app = $this->miniApp();
        $shown = fn(Door ...$doors): array => array_map(fn(Door $door): mixed => $this->decode($this->get($this->storeApi($door)))['shop']['price_display'], $doors);
        $full = ['currency' => 'toman', 'zeros' => 0, 'unit' => 'تومان'];

        self::assertSame([$full, $full], $shown($this->website, $app), 'full Toman until the admin chooses, through either door');

        $this->botSettings('prices', ['price_custom_currency' => 'rial', 'price_custom_zeros' => 4, 'price_custom_unit' => 'هزار ریال', 'price_web' => 'custom']);
        $custom = ['currency' => 'rial', 'zeros' => 4, 'unit' => 'هزار ریال'];
        self::assertSame([$custom, $custom], $shown($this->website, $app), 'the custom style chosen for the web: the mini app and the website are one display');

        $this->botSettings('prices', ['price_web' => 'main', 'price_bot_messages' => 'custom', 'price_bot_buttons' => 'custom', 'price_main_zeros' => 3, 'price_main_unit' => 'ت']);
        $main = ['currency' => 'toman', 'zeros' => 3, 'unit' => 'ت'];
        self::assertSame([$main, $main], $shown($this->website, $app), "the main style as the admin set it: the bot's choices are the bot's");

        $agents = CurrentBot::run($this->agentBot(), fn(): Website => $this->website());
        self::assertSame([$full], $shown($agents), "an agent's shop shows its own");
    }

    public function testACheckoutRefusalSaysItsAmountInTheWebStyleThroughEitherDoor(): void
    {
        $this->webStyle();
        $wallet = $this->walletMethod();
        $this->wallet($this->customer, '50000');

        $short = sprintf(CheckoutRefusedException::SHORT, '۷۰ ت');
        $this->assertRefusedUnder('method_id', $short, $this->placeOrder($this->website, $this->plan, $this->server, $wallet));
        $throughTheApp = $this->send('POST', $this->storeApi($this->miniApp(), '/orders'), ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'method_id' => $wallet->id], ['Idempotency-Key' => 'key-2']);
        $this->assertRefusedUnder('method_id', $short, $throughTheApp, message: 'the mini app alike');

        $repriced = sprintf(CheckoutRefusedException::REPRICED, '۱۲۰ ت');
        $this->assertRefusedUnder('expected_amount', $repriced, $this->placeOrder($this->website, $this->plan, $this->server, $wallet, ['expected_amount' => '100000'], 'key-3'), 409);
    }

    public function testWhatTheServicesWordForTheCustomerSaysItsAmountsInTheWebStyle(): void
    {
        $this->webStyle();

        $this->assertRefusedUnder('amount', 'مبلغ شارژ باید بین ۱۰ ت و ۵۰۰٬۰۰۰ ت باشد.', $this->placeTopUp($this->website, 5000, $this->card), message: "the top-up's bounds");

        $this->card->forceFill(['max_amount' => '100000'])->save();
        $this->assertRefusedUnder('method_id', '«کارت به کارت (ملت)» برای مبلغ‌های تا ۱۰۰ ت است؛ روش دیگری انتخاب کنید.', $this->placeOrder($this->website, $this->plan, $this->server, $this->card), message: "the way to pay's bounds");

        $this->discountCode('BIG', overrides: ['min_amount' => '200000']);
        $checked = $this->postJson($this->storeApi($this->website, '/discount-codes/check'), ['code' => 'BIG', 'for' => 'purchase', 'plan_id' => $this->plan->id]);
        $this->assertRefusedUnder('code', sprintf(DiscountCodes::TOO_LITTLE, '۲۰۰ ت'), $checked, message: "the code's least order");
    }

    public function testTheWheelAGiftAndTheDrawSayTheirAmountsInTheWebStyle(): void
    {
        $this->webStyle();
        $this->wheelOn();
        $this->wheelPrize();
        self::assertSame('بردید: ۱۰ هزار تومان. ۱۰ ت به کیف پول شما اضافه شد؛ موجودی: ۱۰ ت.', $this->decode($this->postJson($this->storeApi($this->website, '/wheel/spin')))['words'], "the slice's label is the admin's own words");

        $this->bearer($this->customerSession($this->wallet($this->customer(['telegram_id' => 7003]), '3000')));
        $this->wheelOn(['wheel_cost' => 5000]);
        $this->assertRefusedUnder('status', 'موجودی کیف پول برای چرخش کافی نیست: هزینه هر چرخش ۵ ت است و ۲ ت کم دارید.', $this->postJson($this->storeApi($this->website, '/wheel/spin')));

        $this->giftCodesOn();
        $this->giftCode();
        self::assertSame('۵۰ ت شارژ کیف پول', $this->decode($this->postJson($this->storeApi($this->website, '/gift-codes/redeem'), ['code' => 'NOWRUZ7K3M9QXAPT']))['gift']['words']);

        $this->lotteryOn();
        self::assertSame('۵۰ ت شارژ کیف پول', $this->decode($this->get($this->storeApi($this->website, '/lottery')))['prize']);
    }

    public function testTheBotsStylesAreNotTheWebs(): void
    {
        $this->botSettings('prices', ['price_bot_messages' => 'custom', 'price_bot_buttons' => 'custom']);
        $this->wallet($this->customer, '50000');

        $this->assertRefusedUnder('method_id', sprintf(CheckoutRefusedException::SHORT, Money::format(70000)), $this->placeOrder($this->website, $this->plan, $this->server, $this->walletMethod()));
        $this->assertRefusedUnder('amount', 'مبلغ شارژ باید بین ۱۰٬۰۰۰ تومان و ۵۰۰٬۰۰۰٬۰۰۰ تومان باشد.', $this->placeTopUp($this->website, 5000, $this->card));
    }

    public function testTheApiNumbersAndTheAmountsItReadsStayWholeToman(): void
    {
        $this->webStyle();

        $checkout = $this->decode($this->placeOrder($this->website, $this->plan, $this->server, $this->card, ['expected_amount' => '120000']))['checkout'];
        self::assertSame(['120000.00', '120000.00', '1200000'], [$checkout['order']['amount'], $checkout['transfer']['amount'], $checkout['transfer']['amount_rial']], "`expected_amount` is the plan's 120,000 Toman; the Rial to copy exact");

        $topUp = $this->decode($this->placeTopUp($this->website, '50000', $this->card))['checkout'];
        self::assertSame(['50000.00', '500000'], [$topUp['order']['amount'], $topUp['transfer']['amount_rial']], 'a top-up of 50,000 Toman, not 50,000 of what the screen shows');

        $this->card->forceFill(['max_amount' => '100000'])->save();
        $methods = $this->decode($this->get($this->storeApi($this->website, '/payment-methods?for=wallet_topup&amount=50000')))['methods'];
        self::assertSame([[$this->card->id, '100000.00']], array_map(static fn(array $method): array => [$method['id'], $method['max_amount']], $methods), '`amount` read as whole Toman, the bounds said in it');

        $this->walletTransfersOn();
        $this->wallet($this->customer, '100000');
        $sara = $this->customer(['telegram_id' => 7070, 'first_name' => 'Sara']);
        $send = fn(int $amount, string $key): ResponseInterface => $this->send('POST', $this->storeApi($this->website, '/wallet/transfer'), ['telegram_id' => 7070, 'amount' => $amount], ['Idempotency-Key' => $key]);
        $this->assertRefusedUnder('amount', sprintf(WalletTransfers::BELOW, '۱۰ ت'), $send(5000, 'send-1'), message: '5,000 Toman is below the least, said as the screen shows it');
        self::assertSame('30000.00', $this->decode($send(30000, 'send-2'))['transfer']['amount'] ?? null, 'money sent is 30,000 Toman');
        self::assertSame(['70000.00', '30000.00'], [$this->customer->balance(), $sara->balance()]);

        self::assertSame('120000.00', $this->decode($this->get($this->storeApi($this->website, '/plans')))['groups'][0]['plans'][0]['price']);
        self::assertSame(['10000.00', '500000000.00'], array_values(array_intersect_key($this->decode($this->get($this->storeApi($this->website, '/wallet')))['top_up'] ?? [], ['min' => 1, 'max' => 1])));
    }

    /** The web shows the custom style, «۸۸۰ ت»: Toman, three zeros dropped; the bot's messages and buttons full Toman. */
    private function webStyle(): void
    {
        $this->botSettings('prices', ['price_custom_currency' => 'toman', 'price_custom_zeros' => 3, 'price_custom_unit' => 'ت', 'price_web' => 'custom']);
    }
}
