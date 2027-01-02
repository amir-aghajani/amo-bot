<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\MeteredGates;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServerFreezes;
use App\Modules\Telegram\Handlers\ExtrasHandler;
use App\Modules\Telegram\Handlers\MenuHandler;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Telegram\Handlers\ServiceTransferHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;

/**
 * A «پرداخت به ازای مصرف» service's screen in the bot: its state — on, off for the balance (with why and the top-up), off
 * a moment more though the wallet pays again, support's off, frozen with its server —, its price per GB, what it used and
 * what that cost so far, the balance; «➕ افزایش موجودی» and «🗑️ حذف سرویس», never renew, extras, «تمدید خودکار» or
 * «انتقال سرویس» — whose buttons from before are refused in MeteredGates' words. Its delete asks first, charges what it
 * used last and removes it (gathering its customer's charges, their last), or says why not; «سرویس‌های من» and the wallet
 * say it is paid as used.
 */
final class BotUsageServiceTest extends BotTestCase
{
    use MeteredServices;

    private Server $server;
    private Plan $plan;
    private User $ali;
    private Subscription $metered;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->plan = $this->usagePlan($this->server);
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '50000');
        // Three and a half GB used so far, three charged (15,000 Toman), half waiting for the next charge.
        $this->metered = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_m');
        $this->metered->forceFill(['meter_billed_bytes' => 3 * Traffic::GIGABYTE, 'meter_unbilled_bytes' => Traffic::GIGABYTE / 2, 'meter_spent' => '15000.00'])->save();
    }

    public function testItsScreenSaysItsMeterAndOffersTheTopUpAndTheDeleteAlone(): void
    {
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));

        self::assertSame(BotTexts::paragraphs($this->screen(BotText::ServiceStatusUsageOn, '50000'), self::text(BotText::ServiceRotateHint)), $this->params(0)['text']);
        $offered = $this->callbacks(0);
        self::assertContains(TopUpHandler::START, $offered, '«➕ افزایش موجودی»');
        self::assertContains(SubscriptionHandler::serviceCallback($this->metered->id, 'delete'), $offered, '«🗑️ حذف سرویس»');
        self::assertContains(SubscriptionHandler::serviceCallback($this->metered->id, 'refresh'), $offered);
        self::assertNotContains(SubscriptionHandler::serviceCallback($this->metered->id, 'renew'), $offered, 'no renewal');
        self::assertSame([], array_filter($offered, static fn(string $data): bool => str_contains($data, 'autorenew') || str_starts_with($data, 'extra:') || str_starts_with($data, ServiceTransferHandler::PREFIX)), 'no extras, switch or transfer');
        self::assertSame(self::text(BotText::ServiceDelete), $this->inlineKeyboard(0)[count($this->inlineKeyboard(0)) - 2][0]['text'], 'the delete over the way back');
    }

    public function testSwitchedOffForTheBalanceItSaysWhyBesideTheTopUp(): void
    {
        $this->wallet($this->ali, '0');
        $this->metered->forceFill(['meter_off_at' => now()->subMinute(), 'meter_panel_off' => true])->save();
        $this->mirrored($this->metered, enabled: false);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));

        self::assertSame(BotTexts::paragraphs($this->screen(BotText::ServiceStatusUsageOff, '0'), self::text(BotText::ServiceUsageOffHint, ['need' => $this->need()])), $this->params(0)['text'], 'no «تغییر لینک» hint while it is off');
        self::assertSame(Money::format('3500'), $this->need(), 'the least charge (1,000) with the half GB not charged yet (2,500)');
        self::assertContains(TopUpHandler::START, $this->callbacks(0));
        self::assertNotContains(SubscriptionHandler::serviceCallback($this->metered->id, 'rotate'), $this->callbacks(0), 'its link is not changed while it is off');

        // A «تغییر لینک» from before it went off changes nothing.
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id, 'rotate')));
        self::assertSame([self::text(BotText::ServiceInactive)], $this->said());
    }

    public function testFrozenWithItsServerItAsksForATopUpOnlyWhileTheWalletIsWhatKeepsItOffAfterwards(): void
    {
        $this->service(ServerFreezes::class)->freeze($this->server, ['notify' => false], $this->panelActor());

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));
        self::assertSame(BotTexts::paragraphs($this->screen(BotText::ServiceStatusFrozen, '50000'), self::text(BotText::ServiceFrozenHint, ['note' => ''])), $this->params(0)['text']);
        self::assertNotContains(TopUpHandler::START, $this->callbacks(0), 'nothing for them to do');

        $this->wallet($this->ali, '0');
        $this->metered->refresh()->forceFill(['meter_off_at' => now(), 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true])->save();
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));
        self::assertSame(BotTexts::paragraphs($this->screen(BotText::ServiceStatusFrozen, '0'), self::text(BotText::ServiceFrozenUnpaidHint, ['need' => $this->need(), 'note' => ''])), $this->params(0)['text']);
        self::assertContains(TopUpHandler::START, $this->callbacks(0));

        // Topped up, or off for its agent's traffic, no more of it helps.
        $this->wallet($this->ali, '50000');
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));
        self::assertNotContains(TopUpHandler::START, $this->callbacks(0));
        $this->metered->refresh()->forceFill(['meter_off_reason' => Meter::POOL])->save();
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));
        self::assertStringEndsWith(self::text(BotText::ServiceFrozenHint, ['note' => '']), $this->params(0)['text']);
        self::assertNotContains(TopUpHandler::START, $this->callbacks(0));
    }

    public function testWhileTheShopDeletesServicesOffForTheBalanceItSaysWhenUnlessTheWalletIsToppedUp(): void
    {
        $this->botSettings('payg', ['payg_delete_after_days' => 3]);
        // The wallet emptied two days ago, the service switched off a day ago: three days from the switch-off.
        $this->wallet($this->ali, '0');
        WalletTransaction::query()->where('user_id', $this->ali->id)->update(['created_at' => now()->subDays(2)]);
        $this->metered->forceFill(['meter_off_at' => now()->subDay(), 'meter_panel_off' => true])->save();
        $this->mirrored($this->metered, enabled: false);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));

        $removal = self::text(BotText::ServiceUsageRemoval, ['date' => Persian::date(Carbon::parse('2026-12-14 12:00:00'), withTime: true)]);
        self::assertSame(BotTexts::paragraphs($this->screen(BotText::ServiceStatusUsageOff, '0'), self::text(BotText::ServiceUsageOffHint, ['need' => $this->need()]), $removal), $this->params(0)['text']);

        // Paused (the wallet pays again: the next run switches it on): nothing goes.
        $this->wallet($this->ali, '50000');
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));
        self::assertStringStartsWith($this->screen(BotText::ServiceStatusUsagePaused, '50000'), $this->params(0)['text']);
        self::assertStringNotContainsString($removal, $this->params(0)['text']);
    }

    public function testOffStillThoughTheWalletPaysAgainItSaysItGoesOnByItself(): void
    {
        // Topped up since the meter switched it off: its next run switches it on.
        $this->metered->forceFill(['meter_off_at' => now()->subMinute(), 'meter_panel_off' => true])->save();
        $this->mirrored($this->metered, enabled: false);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));
        self::assertStringStartsWith($this->screen(BotText::ServiceStatusUsagePaused, '50000'), $this->params(0)['text']);
        self::assertStringNotContainsString('🪫', $this->params(0)['text'], 'no word of a top-up');
        self::assertNotContains(TopUpHandler::START, $this->callbacks(0), 'nothing to top up: it goes on by itself');

        // Once the meter put it on again: on, whatever its panel took yet — as the website's and the panels' meter states
        // say.
        $this->metered->forceFill(['meter_off_at' => null])->save();
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));
        self::assertStringStartsWith($this->screen(BotText::ServiceStatusUsageOn, '50000'), $this->params(0)['text']);
    }

    public function testSwitchedOffBySupportItSaysSoWhateverTheWallet(): void
    {
        $this->metered->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();
        $this->mirrored($this->metered, enabled: false);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));

        self::assertStringStartsWith($this->screen(BotText::ServiceStatusDisabled, '50000'), $this->params(0)['text']);
        self::assertNotContains(TopUpHandler::START, $this->callbacks(0), 'a top-up never switches it on');
    }

    public function testAnAgentsShopWhoseSellingIsSuspendedOffersNoTopUp(): void
    {
        $bot = $this->agentBot(overrides: ['selling_suspended_at' => now()]);
        $service = CurrentBot::run($bot, function () use ($bot): Subscription {
            $sara = $this->customer(['username' => 'sara']);
            $service = $this->meteredService($sara, $this->usagePlan($this->server), $this->server, 'sara_m');
            $service->forceFill(['meter_off_at' => now()->subMinute(), 'meter_panel_off' => true])->save();
            self::assertSame($bot->id, (int) $service->bot_id);

            return $service;
        });
        $this->mirrored($service, enabled: false);

        $this->sendTo($bot, $this->tap(SubscriptionHandler::serviceCallback($service->id)));

        self::assertStringContainsString(self::text(BotText::ServiceStatusUsageOff), $this->params(0)['text'], 'off for the balance');
        self::assertNotContains(TopUpHandler::START, $this->callbacks(0), 'its shop takes no top-up now');
    }

    public function testItsDeleteAsksFirstAndTheWayBackLeavesIt(): void
    {
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id, 'delete')));

        self::assertSame([self::text(BotText::ServiceDeleteConfirm, ['client' => 'ali_m'])], $this->said());
        $yes = SubscriptionHandler::serviceCallback($this->metered->id, 'delete', 'yes');
        self::assertSame([SubscriptionHandler::serviceCallback($this->metered->id), $yes], $this->callbacks(0), 'back to its screen, or yes');

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id)));
        $this->send($this->tap($yes));

        self::assertSame(self::text(BotText::ServiceDeleteExpired), $this->popup(), 'the confirmation left behind deletes nothing');
        self::assertNotNull(Subscription::query()->find($this->metered->id));
        self::assertSame([], FakeProvider::$deleted);
    }

    public function testConfirmedItsLastUsageIsChargedAndItIsGoneWithTheChargesGathered(): void
    {
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id, 'delete')));
        // Two GB more used on its panel since it was last read.
        FakeProvider::put($this->server, new ClientInfo('ali_m', true, downloadBytes: 2 * Traffic::GIGABYTE, subscriptionUrl: 'https://fake.test/sub/ali_m'));

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id, 'delete', 'yes')));

        // The half GB waiting and the two read at the delete: 2.5 GB at 5,000 Toman.
        self::assertSame([self::text(BotText::ServiceDeleteDone, ['client' => 'ali_m', 'balance' => Money::format('37500')])], $this->said());
        self::assertSame([MenuHandler::subscriptionsCallback(1)], $this->callbacks(0), 'back to the list');
        self::assertNull(Subscription::query()->find($this->metered->id), 'off the shop');
        self::assertSame([['server' => $this->server->id, 'name' => 'ali_m']], FakeProvider::$deleted, 'and off its panel');
        self::assertSame('12500.00', Money::normalize(UsageCharge::query()->sole()->amount));
        $usage = Order::query()->where('type', OrderType::Usage->value)->sole();
        self::assertSame([$usage->id, '12500.00'], [UsageCharge::query()->sole()->order_id, Money::normalize($usage->amount)], 'their last: gathered at once');

        // The charge is a line of the wallet's history, as the meter wrote it.
        $this->send($this->tap(MainMenu::WALLET));
        self::assertStringContainsString(self::text(BotText::WalletHistoryDebit, [
            'amount' => Money::format('12500'),
            'entry' => sprintf(Meter::LINE, 'ali_m', Messages::bytes(2 * Traffic::GIGABYTE + Traffic::GIGABYTE / 2)),
            'when' => Persian::date(now()),
        ]), $this->said()[0]);
        self::assertStringNotContainsString(self::text(BotText::WalletUsageLine, ['count' => '۱']), $this->said()[0], 'no metered service left');
    }

    public function testAPanelThatDoesNotAnswerKeepsItAndSaysSo(): void
    {
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id, 'delete')));
        FakeProvider::$down = [$this->server->id];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id, 'delete', 'yes')));

        self::assertSame([self::text(BotText::ServiceDeleteFailed, ['reason' => MeteredGates::PANEL_DOWN_CUSTOMER])], $this->said());
        self::assertSame([SubscriptionHandler::serviceCallback($this->metered->id)], $this->callbacks(0), 'back to its screen');
        self::assertTrue(Subscription::query()->findOrFail($this->metered->id)->isMetered(), 'it stays, metered still');
        self::assertSame([[], 0], [FakeProvider::$deleted, UsageCharge::query()->count()]);
    }

    public function testAnOrderOfItNotFinishedWithKeepsIt(): void
    {
        Order::query()->create(['user_id' => $this->ali->id, 'type' => OrderType::Purchase, 'status' => OrderStatus::Failed, 'plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'subscription_id' => $this->metered->id, 'amount' => '0.00']);
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id, 'delete')));

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->metered->id, 'delete', 'yes')));

        self::assertSame([self::text(BotText::ServiceDeleteFailed, ['reason' => MeteredGates::DELETE_OPEN_ORDER])], $this->said());
        self::assertNotNull(Subscription::query()->find($this->metered->id));
    }

    public function testButtonsFromBeforeAreRefusedInMeteredGatesWords(): void
    {
        $this->transfersOn();
        $this->extraDevicesOnSale();

        // The menu's renewals list's, a payment reminder's checkout: no renewal of it.
        $this->send($this->tap(RenewalHandler::checkoutCallback($this->metered->id, 1)));
        self::assertSame(self::text(BotText::UsageRenewRefused), $this->popup());

        $this->send($this->tap(ExtrasHandler::checkoutCallback($this->metered->id, ExtraKind::Devices, 1)));
        self::assertSame(self::text(BotText::UsageExtrasRefused), $this->popup());

        // Whatever the switch's button sets: a bare one flips it on, an «off» one sets what it is.
        foreach ([SubscriptionHandler::serviceCallback($this->metered->id, 'autorenew'), SubscriptionHandler::autoRenewCallback($this->metered->id, false)] as $tap) {
            $this->send($this->tap($tap));
            self::assertSame(self::text(BotText::UsageAutoRenewRefused), $this->popup(), $tap);
        }
        self::assertFalse($this->metered->refresh()->auto_renew);

        $this->send($this->tap(ServiceTransferHandler::askCallback($this->metered->id)));
        self::assertSame([self::text(BotText::TransferRefused, ['reason' => MeteredGates::TRANSFER])], $this->said());
        self::assertSame(0, Order::query()->count(), 'nothing ordered');
    }

    public function testMyServicesAndTheWalletSayItIsPaidAsUsed(): void
    {
        $this->send($this->tap(MenuHandler::subscriptionsCallback(1)));
        self::assertSame(self::text(BotText::ServiceUsageButton, ['client' => 'ali_m']), $this->buttonLabels(0)[0]);

        $this->send($this->tap(MainMenu::WALLET));
        self::assertStringContainsString(self::text(BotText::WalletUsageLine, ['count' => '۱']), $this->said()[0]);
    }

    public function testItsLinkSentOnceItsPanelLostItAddsNothing(): void
    {
        $this->claimsOn();
        $this->metered->forceFill(['status' => SubscriptionStatus::Deleted, 'ended_at' => now()->subDay()])->save();
        FakeProvider::put($this->server, new ClientInfo('ali_m', true, subscriptionUrl: 'https://fake.test/sub/AbCdEf123456'));

        $this->send($this->message('https://fake.test/sub/AbCdEf123456'));

        self::assertSame([self::text(BotText::ClaimMetered)], $this->said(), 'support decides');
        self::assertSame([$this->metered->id], Subscription::query()->pluck('id')->all());
    }

    /** `%need%` of the service as it is now: what a top-up must come to to switch it on ($this->service(Meter::class)->resumeNeed()). */
    private function need(): string
    {
        return Money::format($this->service(Meter::class)->resumeNeed($this->metered->refresh()));
    }

    /** The service's screen in `$state`, the wallet at `$balance` — the fake panel's client never connected. */
    private function screen(BotText $state, string $balance): string
    {
        return self::text(BotText::ServiceUsageDetails, [
            'status' => self::text($state),
            'client' => 'ali_m',
            'plan' => 'مصرفی',
            'server' => $this->server->name,
            'unit_price' => Money::format('5000'),
            'used' => Messages::bytes(3 * Traffic::GIGABYTE + Traffic::GIGABYTE / 2),
            'spent' => Money::format('15000'),
            'balance' => Money::format($balance),
            'devices' => Messages::devices($this->plan->ip_limit),
            'last_online' => self::text(BotText::ServiceNeverConnected),
            'connection' => self::text(BotText::ServiceOffline),
        ]);
    }
}
