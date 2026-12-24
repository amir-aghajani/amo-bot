<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Enums\DiscountType;
use App\Modules\Discounts\Exceptions\DiscountCodeRefusedException;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Providers\Models\Server;
use App\Modules\Users\Models\User;
use App\Support\Prices\PriceCurrency;
use App\Support\Prices\PriceStyle;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * The discount codes orders give («هدیه همراه خرید»): whose each is — the buyer's own, answered to anyone else as no code
 * at all, or a friend's, never its giver's —, judged at the checkout and again as the order takes it, the codes a customer
 * still has, and whether a customer is offered the code field for one.
 */
final class BoundDiscountCodesTest extends DatabaseTestCase
{
    private Server $server;
    private Plan $plan;
    private User $ali;
    private User $sara;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->withoutQr();
        $this->telegram();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(['price' => '100000.00'], $this->server);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
    }

    public function testACodeOfOnesOwnIsNoCodeForAnyoneElse(): void
    {
        $code = $this->codes()->gift($this->ali, 12, true, '20', '15000', 14, forFriend: false);

        self::assertSame('85000.00', $this->price($this->ali, $code->code), 'a fifth, at most 15,000');
        self::assertSame('85000.00', $this->price($this->ali, strtolower($code->code)), 'typed in any case');
        self::assertSame(DiscountCodes::NOT_FOUND, $this->refused($this->sara, $code->code));
        $code->update(['enabled' => false]);
        self::assertSame(DiscountCodes::NOT_FOUND, $this->refused($this->sara, $code->code), 'nothing about it is told to anyone else');
        self::assertSame(DiscountCodes::OFF, $this->refused($this->ali, $code->code));
    }

    public function testAFriendsCodeIsANewcomersAndNeverItsGivers(): void
    {
        $code = $this->codes()->gift($this->ali, 12, false, '30000', null, 7, forFriend: true);

        self::assertSame(DiscountCodes::FOR_A_FRIEND, $this->refused($this->ali, $code->code), 'the giver, newcomer or not');
        self::assertSame('70000.00', $this->price($this->sara, $code->code));
        $this->purchaseOrder($this->sara, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled]);
        self::assertSame(DiscountCodes::FIRST_ONLY, $this->refused($this->sara, $code->code));
        Carbon::setTestNow('2026-11-08 12:00:00');
        self::assertSame(DiscountCodes::ENDED, $this->refused($this->customer(['telegram_id' => 7002]), $code->code));
    }

    public function testTheOrderTakesTheCodeOnlyForWhoItIs(): void
    {
        $own = $this->codes()->gift($this->ali, 12, true, '20', null, 14, forFriend: false);
        $friends = $this->codes()->gift($this->ali, 12, true, '20', null, 14, forFriend: true);

        // Priced for one customer and taken by another: a checkout never does, and the order would not have it.
        foreach ([[$own, $this->ali, $this->sara, DiscountCodes::NOT_FOUND], [$friends, $this->sara, $this->ali, DiscountCodes::FOR_A_FRIEND]] as [$code, $whose, $taker, $words]) {
            $quote = $this->service(Pricing::class)->purchase($whose, $this->plan, $this->server, $code->code);
            try {
                $this->service(OrderService::class)->openPurchase($taker, $this->plan, $this->server, quote: $quote);
                self::fail('It was taken.');
            } catch (DiscountCodeRefusedException $e) {
                self::assertSame($words, $e->getMessage());
            }
            self::assertSame($code->id, $this->service(OrderService::class)->openPurchase($whose, $this->plan, $this->server, quote: $quote)->discount_code_id);
        }
    }

    public function testGuessingAnothersCodeCountsAsAWrongCode(): void
    {
        $code = $this->codes()->gift($this->ali, 12, true, '20', null, 14, forFriend: false);
        $try = fn() => $this->codes()->tried($this->sara, fn() => $this->service(Pricing::class)->purchase($this->sara, $this->plan, $this->server, $code->code));

        for ($i = 1; $i <= DiscountCodes::WRONG_CODES; $i++) {
            try {
                $try();
                self::fail('The code held.');
            } catch (DiscountCodeRefusedException $e) {
                self::assertSame(DiscountCodes::NOT_FOUND, $e->getMessage(), "guess {$i}");
            }
        }

        $this->expectException(TooManyAttemptsException::class);
        $try();
    }

    public function testTheCodeFieldIsOfferedForACodeOfTheCustomersAlone(): void
    {
        self::assertFalse($this->codes()->offered($this->ali), 'the shop has none');
        $this->codes()->gift($this->ali, 12, true, '20', null, 14, forFriend: false);

        self::assertSame([true, false], [$this->codes()->offered($this->ali), $this->codes()->offered($this->sara)], 'hers it is not');

        $this->codes()->gift($this->ali, 13, true, '20', null, 14, forFriend: true);
        self::assertSame([true, true], [$this->codes()->offered($this->ali), $this->codes()->offered($this->sara)], 'a friend\'s may be anyone\'s');
        DiscountCode::query()->whereNotNull('user_id')->delete();
        self::assertFalse($this->codes()->offered($this->ali), 'the one he gave is not his to use');
    }

    public function testACustomersOwnCodesAreThoseStillGoodForSomething(): void
    {
        $this->discountCode('NOWRUZ', 10);
        $codes = $this->codes();
        $friends = $codes->gift($this->ali, 1, false, '30000', null, 3, forFriend: true);
        $later = $codes->gift($this->ali, 2, true, '20', '50000', 14, forFriend: false);
        $sooner = $codes->gift($this->ali, 3, true, '10', null, 7, forFriend: false);
        $off = $codes->gift($this->ali, 4, true, '10', null, 7, forFriend: false);
        $used = $codes->gift($this->ali, 5, true, '10', null, 7, forFriend: false);
        $codes->gift($this->sara, 6, true, '10', null, 7, forFriend: false);
        $off->update(['enabled' => false]);
        $this->purchaseOrder($this->ali, $this->plan, $this->server, ['discount_code_id' => $used->id, 'status' => OrderStatus::Fulfilled]);
        $pending = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['discount_code_id' => $later->id]);

        self::assertSame([$sooner->id, $later->id, $friends->id], array_column($codes->ownOf($this->ali), 'id'), 'their own first, soonest to end first; one their unpaid order holds is theirs still');
        self::assertSame([
            'code' => $later->code,
            'words' => '۲۰٪ تا سقف ۵۰٬۰۰۰ تومان',
            'type' => DiscountType::Percent->value,
            'value' => '20.00',
            'max_discount' => '50000.00',
            'for_friend' => false,
            'ends_at' => '2026-11-15T12:00:00+00:00',
        ], DiscountCodes::own($later->refresh(), PriceStyle::canonical()));
        self::assertSame(['۳۰ هزار تومان', true], [DiscountCodes::own($friends->refresh(), new PriceStyle(PriceCurrency::Toman, 3, 'هزار تومان'))['words'], DiscountCodes::own($friends, PriceStyle::canonical())['for_friend']]);

        $pending->update(['status' => OrderStatus::Paid]);
        $this->purchaseOrder($this->sara, $this->plan, $this->server, ['discount_code_id' => $friends->id]);
        self::assertSame([$sooner->id], array_column($codes->ownOf($this->ali), 'id'), 'used, and the friend\'s taken');
    }

    public function testAnAgentsShopKnowsItsOwnGiftedCodesAlone(): void
    {
        $code = $this->codes()->gift($this->ali, 12, true, '20', null, 14, forFriend: false);
        $bot = $this->agentBot();

        self::assertSame([[], null], CurrentBot::run($bot, fn(): array => [$this->codes()->ownOf($this->ali), DiscountCode::query()->find($code->id)]));
    }

    private function codes(): DiscountCodes
    {
        return $this->service(DiscountCodes::class);
    }

    private function price(User $user, string $code): string
    {
        return $this->service(Pricing::class)->purchase($user, $this->plan, $this->server, $code)->amount();
    }

    private function refused(User $user, string $code): string
    {
        try {
            $this->price($user, $code);
        } catch (DiscountCodeRefusedException $e) {
            return $e->getMessage();
        }

        self::fail('The code held.');
    }
}
