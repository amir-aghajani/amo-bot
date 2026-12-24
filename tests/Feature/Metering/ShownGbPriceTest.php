<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Auth\StaffGrant;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Support\ShownGbPrice;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Models\Website;
use App\Modules\Store\Services\CustomerCheckout;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Support\Validation;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;

/**
 * A usage plan is ordered only by a client that names the price per GB it showed (`expected_gb_price`, ShownGbPrice): one
 * written before those plans reads one as free, with no quota and no end. Held at the website's checkout, in the
 * customer's words, and where support makes an order by hand — the panels and the website's admin pages —, in support's;
 * a request made again is answered by its order whatever the price per GB is since, and a plan by the term asks nothing.
 */
final class ShownGbPriceTest extends HttpTestCase
{
    use MeteredServices;

    private Website $website;
    private User $ali;
    private Server $server;
    private Plan $usage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website();
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '50000');
        $this->server = $this->sellingServer();
        $this->usage = $this->usagePlan($this->server);
        $this->botSettings('payg', ['payg_enabled' => true]);
    }

    public function testAWebsiteThatDoesNotNameThePricePerGbSellsNoUsagePlan(): void
    {
        $this->bearer($this->customerSession($this->ali));

        $refused = $this->placeOrder($this->website, $this->usage, $this->server, $this->walletMethod(), ['expected_amount' => '0.00', ShownGbPrice::FIELD => null]);
        $words = 'این پلن «پرداخت به ازای مصرف» است و هر گیگابایت مصرفش با قیمت ۵٬۰۰۰ تومان از کیف پول شما برداشته می‌شود، ولی این صفحه آن را نشان نداده است. صفحه را تازه کنید؛ اگر باز همین پیام آمد، این پلن را از ربات فروشگاه بخرید.';
        $this->assertRefusedUnder(ShownGbPrice::FIELD, $words, $refused);
        self::assertSame($words, $this->decode($refused)['message'], 'what a page that knows no such field shows');
        $old = $this->send('POST', $this->storeApi($this->website, '/orders'), ['plan_id' => $this->usage->id, 'server_id' => $this->server->id, 'method_id' => $this->walletMethod()->id, 'expected_amount' => '0'], ['Idempotency-Key' => 'old-1']);
        $this->assertRefusedUnder(ShownGbPrice::FIELD, $words, $old, message: 'the request a website of before sends');
        $this->assertRefusedUnder(ShownGbPrice::FIELD, $words, $this->placeOrder($this->website, $this->usage, $this->server, $this->walletMethod(), [ShownGbPrice::FIELD => ' ']), message: 'blank is none');

        $this->assertRefusedUnder(ShownGbPrice::FIELD, Validation::notWholeToman('قیمت نمایش‌داده‌شده هر گیگابایت (expected_gb_price)'), $this->placeOrder($this->website, $this->usage, $this->server, $this->walletMethod(), [ShownGbPrice::FIELD => '5000.5']));
        self::assertSame([0, 0], [Order::query()->count(), Subscription::query()->count()], 'nothing ordered');

        $term = $this->plan(['name' => 'ماهانه', 'price' => '10000'], $this->server);
        self::assertSame(200, $this->placeOrder($this->website, $term, $this->server, $this->walletMethod(), [ShownGbPrice::FIELD => '7'], 'term-1')->getStatusCode(), 'nothing asked of a plan by the term, whatever was sent');
    }

    public function testAPricePerGbChangedSinceItWasShownIsRefusedWithThePriceNow(): void
    {
        $this->bearer($this->customerSession($this->ali));
        $this->usage->forceFill(['gb_price' => '6000.00'])->save();

        $refused = $this->placeOrder($this->website, $this->usage, $this->server, $this->walletMethod(), [ShownGbPrice::FIELD => '5000.00']);
        $this->assertRefusedUnder(ShownGbPrice::FIELD, 'قیمت هر گیگابایت این پلن تغییر کرده و الان ۶٬۰۰۰ تومان است؛ پلن را دوباره ببینید و اگر هنوز می‌خواهید، دوباره سفارش دهید.', $refused);
        self::assertSame(0, Order::query()->count());

        // In the shop's website price style, as every amount the website reads.
        $this->botSettings('prices', ['price_custom_currency' => 'toman', 'price_custom_zeros' => 3, 'price_custom_unit' => 'ت', 'price_web' => 'custom']);
        $this->assertRefusedUnder(ShownGbPrice::FIELD, sprintf(CustomerCheckout::GB_REPRICED, '۶ ت'), $this->placeOrder($this->website, $this->usage, $this->server, $this->walletMethod(), [ShownGbPrice::FIELD => 5000]));

        $made = $this->placeOrder($this->website, $this->usage, $this->server, $this->walletMethod(), [ShownGbPrice::FIELD => '۶٬۰۰۰']);
        self::assertSame(200, $made->getStatusCode(), (string) $made->getBody());
        self::assertTrue(Subscription::query()->sole()->isMetered(), 'the price now, read as any amount is');
    }

    public function testARequestMadeAgainIsAnsweredByItsOrderWhateverThePricePerGbIsSince(): void
    {
        $this->bearer($this->customerSession($this->ali));
        $first = $this->decode($this->placeOrder($this->website, $this->usage, $this->server, $this->walletMethod(), [ShownGbPrice::FIELD => '5000.00'], 'again-1'))['checkout'];
        $this->usage->forceFill(['gb_price' => '6000.00'])->save();

        foreach (['5000.00', null] as $sent) {
            $again = $this->placeOrder($this->website, $this->usage, $this->server, $this->walletMethod(), [ShownGbPrice::FIELD => $sent], 'again-1');
            self::assertSame([200, $first['order']['id']], [$again->getStatusCode(), $this->decode($again)['checkout']['order']['id'] ?? null], (string) $again->getBody());
        }
        self::assertSame(1, Order::query()->count());
    }

    public function testAnOrderByHandNamesItToo(): void
    {
        $this->loginAsAdmin();
        $this->byHand(fn(array $body, string $key): ResponseInterface => $this->send('POST', "/api/admin/users/{$this->ali->id}/orders", $body, ['X-Requested-With' => 'XMLHttpRequest', 'Idempotency-Key' => $key]));
    }

    public function testAnOrderByHandFromTheWebsitesAdminPagesNamesItToo(): void
    {
        $this->loginAsStaff($this->website, $this->customer(['telegram_id' => 6060, 'username' => 'boss']));
        $this->website->forceFill(['staff_grants' => [StaffGrant::ManualOrders->value]])->save();
        $this->byHand(fn(array $body, string $key): ResponseInterface => $this->send('POST', $this->storeApi($this->website, "/admin/users/{$this->ali->id}/orders"), $body, ['Idempotency-Key' => $key]));
    }

    /**
     * An order by hand of the usage plan, asked through `$order` (its body, its key): refused without its price per GB and
     * at another than it is now, made at it, and made once whatever it is since.
     *
     * @param \Closure(array<string, mixed>, string): ResponseInterface $order
     */
    private function byHand(\Closure $order): void
    {
        $body = ['plan_id' => $this->usage->id, 'server_id' => $this->server->id, 'payment' => 'free'];

        $this->assertRefusedUnder(ShownGbPrice::FIELD, sprintf(ManualOrders::GB_PRICE_UNSEEN, '۵٬۰۰۰ تومان'), $order($body, 'hand-1'));
        $this->assertRefusedUnder(ShownGbPrice::FIELD, sprintf(ManualOrders::GB_REPRICED, '۵٬۰۰۰ تومان'), $order($body + [ShownGbPrice::FIELD => '4000.00'], 'hand-2'));
        self::assertSame(0, Order::query()->count(), 'nothing made');

        $made = $order($body + [ShownGbPrice::FIELD => '5000.00'], 'hand-3');
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        $this->usage->forceFill(['gb_price' => '6000.00'])->save();
        $again = $order($body + [ShownGbPrice::FIELD => '5000.00'], 'hand-3');
        self::assertSame($this->decode($made)['order']['id'], $this->decode($again)['order']['id'] ?? null, (string) $again->getBody());
        self::assertSame(1, Order::query()->count());
    }
}
