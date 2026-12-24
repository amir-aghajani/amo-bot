<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Orders\Models\Order;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Handlers\ExtrasHandler;
use App\Modules\Telegram\Handlers\ServiceTransferHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Texts\BotText;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * The bot asks the same rules as every door: a service the wallet pays as it is used is offered no extras, no «تمدید
 * خودکار» switch and no «انتقال سرویس» on its screen, and a renewal or an extra asked for anyway (a button from before) is
 * refused in MeteredGates' words, nothing ordered. The report group's customer card deletes one as support does — and,
 * the customer's last, gathers their charges into their usage order at once.
 */
final class GatesBotTest extends BotTestCase
{
    use MeteredServices;

    public function testItsScreenOffersNothingItRefusesAndATapOnOneIsRefused(): void
    {
        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->withoutQr();
        $this->extraDevicesOnSale();
        $this->transfersOn();
        $server = $this->sellingServer();
        $ali = $this->wallet($this->customer(['username' => 'ali']), '500000.00');
        $metered = $this->meteredService($ali, $this->usagePlan($server), $server, 'ali_m');

        $this->send($this->tap(SubscriptionHandler::serviceCallback($metered->id)));
        $offered = $this->callbacks(0);
        foreach (ExtraKind::cases() as $kind) {
            self::assertNotContains(ExtrasHandler::screenCallback($metered->id, $kind), $offered, $kind->value);
        }
        self::assertNotContains(SubscriptionHandler::autoRenewCallback($metered->id, true), $offered);
        self::assertNotContains(ServiceTransferHandler::askCallback($metered->id), $offered);

        $this->send($this->tap(SubscriptionHandler::autoRenewCallback($metered->id, true)));
        self::assertSame(self::text(BotText::UsageAutoRenewRefused), $this->popup(), 'the switch not turned on');
        self::assertFalse($metered->refresh()->auto_renew);

        $this->send($this->tap(ExtrasHandler::screenCallback($metered->id, ExtraKind::Devices)));
        self::assertSame(self::text(BotText::UsageExtrasRefused), $this->popup(), 'no devices sold, though it has a device limit');

        $this->send($this->tap(SubscriptionHandler::serviceCallback($metered->id, 'renew')));
        self::assertSame(self::text(BotText::UsageRenewRefused), $this->popup() ?? $this->lastSaid());
        self::assertSame(0, Order::query()->count(), 'nothing ordered');
    }

    public function testTheCustomerCardsDeleteOfTheirLastGathersTheirCharges(): void
    {
        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $threads = $this->reportGroup();
        $this->admin(['telegram_id' => self::GROUP_ADMIN, 'username' => 'boss']);
        $server = $this->sellingServer();
        $ali = $this->customer(['telegram_id' => 7070, 'username' => 'ali']);
        $metered = $this->meteredService($ali, $this->usagePlan($server), $server, 'ali_m');
        $open = $this->openCharge($ali);

        // «🗑 حذف» on its card, and its yes.
        $this->send($this->groupTap("us:r:{$ali->id}:{$metered->id}", 5252, $threads['users']));
        $this->send($this->groupTap($this->carrying("us:rs:{$ali->id}:{$metered->id}"), 5252, $threads['users']));

        self::assertNull(Subscription::query()->find($metered->id), 'gone');
        $this->assertGathered($ali, $open);
    }
}
