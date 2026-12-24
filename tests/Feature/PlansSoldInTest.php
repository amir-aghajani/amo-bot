<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Rewards\Services\GiftCodes;
use App\Modules\Subscriptions\Enums\RenewalRefusal;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * Where a plan is sold («در خرید» / «در تمدید»): a plan only renewed is in no purchase list of the bot — an old button of
 * it says it is gone — yet renews its own services and is one to switch onto; a plan only bought is never a renewal — its
 * customers pick another plan of their inbounds, or are refused with none to pick —, nor one to switch onto. The owner's
 * own pickers (a gift code's plan) offer every plan.
 */
final class PlansSoldInTest extends BotTestCase
{
    private User $ali;
    private Server $server;
    /** Its services' plan: on the first inbound. */
    private Plan $own;
    /** On the first inbound too, sold in both. */
    private Plan $same;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->withoutQr();
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '500000.00');
        $this->server = $this->sellingServer();
        $first = $this->server->inbounds()->sole()->id;
        $this->own = $this->plan(['name' => 'برنز']);
        $this->planEntry($this->own, $this->server, [$first]);
        $this->same = $this->plan(['name' => 'نقره', 'price' => '90000.00', 'traffic_gb' => 50]);
        $this->planEntry($this->same, $this->server, [$first]);
    }

    public function testAPlanOnlyRenewedIsInNoPurchaseListAndItsOldButtonsSayItIsGone(): void
    {
        $wallet = $this->walletMethod();
        $this->send($this->tap(MainMenu::PLANS));
        self::assertContains(PurchaseHandler::planCallback($this->own->id), $this->callbacks(0), 'listed while it is bought');

        $this->own->forceFill(['for_purchase' => false])->save();

        $this->send($this->tap(MainMenu::PLANS));
        self::assertSame([PurchaseHandler::planCallback($this->same->id)], array_values(array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, PurchaseHandler::PLAN))), 'only renewed: not in the list');
        foreach (['its details' => PurchaseHandler::planCallback($this->own->id), 'its checkout' => $this->checkoutOf($this->own, $this->server), 'paying it' => $this->payButton($this->own, $this->server, $wallet)] as $button => $data) {
            $this->send($this->tap($data));

            self::assertSame([self::text(BotText::PlanGone)], $this->said(), $button);
        }
        self::assertSame([0, '500000.00'], [Order::query()->count(), $this->ali->balance()], 'nothing ordered, nothing charged');
    }

    public function testAPlanOnlyRenewedRenewsItsOwnServicesAndIsOneToSwitchOnto(): void
    {
        $this->own->forceFill(['for_purchase' => false])->save();
        $mine = $this->newService($this->own, 'ali_1');
        $other = $this->newService($this->same, 'ali_2');
        $claimed = $this->claimedSubscription($this->ali, $this->server, 'ali_link');
        $renewals = $this->service(CustomerRenewal::class);

        self::assertSame($this->own->id, $renewals->planFor($mine)?->id, 'its own services renew on it');
        self::assertNotNull($renewals->preview($mine));
        self::assertSame([$this->same->id, $this->own->id], $renewals->choices($other)->modelKeys(), 'one to switch onto');
        self::assertTrue($renewals->planChange($other));
        self::assertContains($this->own->id, $renewals->choices($claimed)->modelKeys(), 'and to pick for a service without a plan');
    }

    public function testAPlanOnlyBoughtIsNoRenewalItsCustomersPickAnotherOrAreRefused(): void
    {
        $this->own->forceFill(['for_renewal' => false])->save();
        $mine = $this->newService($this->own, 'ali_1');
        $other = $this->newService($this->same, 'ali_2');
        $claimed = $this->claimedSubscription($this->ali, $this->server, 'ali_link');
        $renewals = $this->service(CustomerRenewal::class);

        self::assertNull($renewals->planFor($mine), 'not its own renewal');
        self::assertSame([$mine->id => null, $other->id => $this->same->id], array_map(static fn(?Plan $plan): ?int => $plan?->id, $renewals->plansFor([$mine, $other])));
        self::assertSame(RenewalRefusal::PickAPlan, $renewals->refusal($mine), 'its customer picks another plan of its inbounds');
        self::assertSame([$this->same->id], array_map(static fn(Plan $plan): int => $plan->id, $renewals->picks($mine)['plans']));
        self::assertNull($renewals->preview($mine), 'nothing on its own plan');
        self::assertSame(RenewalRefusal::PlanNotOffered, $renewals->refusal($mine, $this->own->id), 'nor named');
        self::assertNotNull($renewals->preview($mine, $this->same->id));

        self::assertSame([$this->same->id], $renewals->choices($other)->modelKeys(), 'never one to switch onto');
        self::assertFalse($renewals->planChange($other));
        self::assertSame(RenewalRefusal::PlanNotOffered, $renewals->refusal($other, $this->own->id));
        self::assertSame([$this->same->id], $renewals->choices($claimed)->modelKeys(), 'nor to pick for a service without a plan');
        self::assertSame([$mine->id => true, $other->id => false, $claimed->id => false], $renewals->planChanges([$mine, $other, $claimed]), 'a page asks the same');

        // In the bot: the renewal opens on the plans to pick.
        $this->send($this->tap(SubscriptionHandler::serviceCallback($mine->id, 'renew')));
        self::assertSame([self::text(BotText::RenewPickPlan, ['client' => 'ali_1'])], $this->said());
        self::assertContains(RenewalHandler::checkoutCallback($mine->id, 0, $this->same->id), $this->callbacks(0));
        self::assertNotContains(RenewalHandler::checkoutCallback($mine->id, 0, $this->own->id), $this->callbacks(0));

        // Plans may not change on renewal: nothing to renew it on.
        $this->botSettings('renewal', ['renewal_plan_change' => false]);
        self::assertSame(RenewalRefusal::NotRenewable, $renewals->refusal($mine));
        self::assertSame(['plans' => [], 'builds' => false], $renewals->picks($mine));
    }

    public function testTheOwnersOwnPickersOfferEveryPlan(): void
    {
        $this->own->forceFill(['for_purchase' => false])->save();
        $this->giftCodesOn();
        $this->giftCode('ONLYRENEW234', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $this->own->id]);

        $redeemed = $this->service(GiftCodes::class)->redeem($this->ali, 'ONLYRENEW234');

        self::assertSame([OrderStatus::Fulfilled, $this->own->id], [$redeemed->given->order?->status, $redeemed->given->order?->plan_id], 'a gift code of a plan only renewed gives it all the same');
    }

    public function testAPlanMadeInMemoryIsSoldInBothAsItsRowWillBe(): void
    {
        $plan = $this->plan(['name' => 'تازه']);

        self::assertSame([true, true, true], [$plan->for_purchase, $plan->for_renewal, $plan->onSale()], 'before it is read again');
        self::assertSame([true, true], [$plan->refresh()->for_purchase, $plan->for_renewal]);
    }

    /**
     * An agent's warning that their traffic sells nothing (ServerSelector::shortage()) weighs the plans they sell: a small
     * plan only renewed sells no new service, so the smallest one bought decides.
     */
    public function testAnAgentsTrafficShortageWeighsThePlansBoughtNotThoseOnlyRenewed(): void
    {
        $bot = $this->agentBot(traffic: 20);
        $shortage = CurrentBot::run($bot, function (): ?array {
            $this->plan(['name' => 'بزرگ', 'traffic_gb' => 30]);
            $this->plan(['name' => 'کوچک', 'traffic_gb' => 10, 'for_purchase' => false]);

            return $this->service(ServerSelector::class)->shortage();
        });

        self::assertSame(['balance' => Traffic::bytesOfGb(20), 'smallest_plan' => Traffic::bytesOfGb(30)], $shortage, 'the 10 GB plan is only renewed: not even the smallest plan bought sells');
    }

    private function newService(Plan $plan, string $name): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $plan, $this->server, $name));
    }
}
