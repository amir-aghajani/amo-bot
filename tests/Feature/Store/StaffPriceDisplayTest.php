<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Admin\Api\DashboardController;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Prices\PriceStyle;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Tests\HttpTestCase;

/**
 * «نمایش قیمت» and the website's admin API (`/admin`, StaffMiddleware): an admin reads full Toman, so the customer style
 * the Store API's door set for the shop's web is gone under it — no customer style at all (CustomerPriceStyle::without()),
 * not a canonical one —, and what a service words for a customer through it (a top-up's bounds, a way to pay's, a
 * checkout's refusal) says full Toman, while the customer routes beside it keep the web style. No admin operation words
 * through them today: a probe under the dashboard's controller asks them as one would.
 */
final class StaffPriceDisplayTest extends HttpTestCase
{
    public function testTheAdminApiAnswersWithNoCustomerStyleUnderACustomWebStyle(): void
    {
        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->telegram();
        $website = $this->website();
        $card = $this->cardMethod();
        $card->forceFill(['max_amount' => '100000'])->save();
        $this->botSettings('prices', ['price_custom_currency' => 'toman', 'price_custom_zeros' => 3, 'price_custom_unit' => 'ت', 'price_web' => 'custom']);

        $this->bearer($this->customerSession($this->customer(['telegram_id' => 7002, 'first_name' => 'Ali'])));
        $this->assertRefusedUnder('amount', 'مبلغ شارژ باید بین ۱۰ ت و ۵۰۰٬۰۰۰ ت باشد.', $this->placeTopUp($website, 5000, $card), message: "a customer's route: the web style, «۸۸۰ ت»");

        $probe = new class ($this->service(DashboardController::class), $this->service(OrderService::class), $card) {
            public bool $reached = false;

            public ?PriceStyle $style = null;

            /** @var list<string> */
            public array $words = [];

            public function __construct(
                private readonly DashboardController $dashboard,
                private readonly OrderService $orders,
                private readonly PaymentMethod $card,
            ) {}

            public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
            {
                $this->reached = true;
                $this->style = CustomerPriceStyle::current();
                $this->words = [$this->orders->topUpBounds(), MethodUnavailableException::outOfBounds($this->card)->getMessage(), CheckoutRefusedException::repriced('120000')->getMessage()];

                return ($this->dashboard)($request, $response);
            }
        };
        $this->swap(DashboardController::class, $probe);

        $this->loginAsStaff($website, $this->customer(['telegram_id' => 7001, 'first_name' => 'Sara']));
        $answer = $this->get($this->storeApi($website, '/admin/dashboard'));
        self::assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        self::assertTrue($probe->reached, 'the admin operation ran');
        self::assertNull($probe->style, "no customer style under the admin API: the web's is gone, not merely canonical");
        self::assertSame([
            'مبلغ شارژ باید بین ۱۰٬۰۰۰ تومان و ۵۰۰٬۰۰۰٬۰۰۰ تومان باشد.',
            '«کارت به کارت (ملت)» برای مبلغ‌های تا ۱۰۰٬۰۰۰ تومان است؛ روش دیگری انتخاب کنید.',
            sprintf(CheckoutRefusedException::REPRICED, '۱۲۰٬۰۰۰ تومان'),
        ], $probe->words, "a customer's wording reached under it says full Toman");
        self::assertNull(CustomerPriceStyle::current(), 'nothing held over after the answer');
    }
}
