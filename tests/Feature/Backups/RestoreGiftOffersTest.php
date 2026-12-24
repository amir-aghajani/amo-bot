<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Modules\Backups\BackupScope;
use App\Modules\Backups\ForeignKeys;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\DatabaseTestCase;
use Tests\Support\BackupFiles;
use Tests\Support\GiftRows;

/**
 * «هدیه همراه خرید» in a backup: a file brings back the offers, their gifts and what each order was given, with the code
 * and the free service's order it names. A file made before 0.13.0 holds none: the offers stay as they are now — a free
 * service's gift naming its plan while the file brings that back —, what orders were given goes with the orders, and the
 * restore says so first.
 */
final class RestoreGiftOffersTest extends DatabaseTestCase
{
    use BackupFiles;
    use GiftRows;

    private const KEPT = '«هدیه همراه خرید» در این پشتیبان نیست (پیش از نسخه 0.13.0 ساخته شده): هدیه‌هایی که الان تعریف شده‌اند همان‌طور که هستند می‌مانند.';

    private const TABLES = ['gift_offers', 'gift_items', 'order_gifts'];

    public function testAShopsBackupBringsItsOffersAndWhatItsOrdersWereGivenBack(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function (): void {
            $server = $this->fakeServer();
            $plan = $this->plan([], $server);
            $customer = $this->customer();
            $order = $this->purchaseOrder($customer, $plan, $server, ['status' => OrderStatus::Fulfilled]);
            $free = $this->purchaseOrder($customer, $plan, $server, ['status' => OrderStatus::Fulfilled, 'amount' => '0']);
            $code = $this->discountCode('GIFT-7K3M9Q');
            $code->forceFill(['user_id' => $customer->id, 'gifted' => true])->save();
            $offer = $this->giftOfferRow(items: [['kind' => GiftKind::Service, 'plan_id' => $plan->id], ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'code_days' => 30]], overrides: ['plan_ids' => [$plan->id], 'max_uses' => 10]);
            $this->orderGiftRow($order, $offer->items[0], columns: ['gift_order_id' => $free->id, 'plan_name' => $plan->name, 'worth' => $plan->price]);
            $this->orderGiftRow($order, $offer->items[1], columns: ['discount_code_id' => $code->id, 'percent' => true]);
        });
        $main = $this->giftOfferRow('اصلی');
        $before = $this->rows();
        $path = $this->backup(BackupScope::shop($bot->id));

        // Since the backup: the offer changed, its code gift dropped, another made.
        CurrentBot::run($bot, function (): void {
            GiftOffer::query()->firstOrFail()->update(['name' => 'تغییرکرده', 'max_uses' => null]);
            GiftItem::query()->where('kind', GiftKind::Code)->delete();
            $this->giftOfferRow('تازه');
        });
        [$restored, $warnings] = $this->restore($path);

        self::assertSame([1, 2, 2, []], [$restored['gift_offers'], $restored['gift_items'], $restored['order_gifts'], $warnings]);
        self::assertEquals($before, $this->rows(), 'the shop as it was then, the main shop\'s untouched');
        self::assertNotNull(GiftOffer::query()->find($main->id));
    }

    public function testAShopsRestoreOfAFileMadeBeforeTheGiftsKeepsItsOffers(): void
    {
        [$bot, $path, $offers] = $this->shopWithAnOlderFile();
        $main = $this->giftOfferRow('اصلی', [['kind' => GiftKind::Service, 'plan_id' => $this->plan()->id]]);

        [$restored, $warnings] = $this->restore($path);

        self::assertSame([self::KEPT], $warnings, 'said before restoring');
        self::assertSame([null, null, null], [$restored['gift_offers'] ?? null, $restored['gift_items'] ?? null, $restored['order_gifts'] ?: null]);
        self::assertSame($offers, $this->offers($bot), 'as they are now: the plan the file brings back named still, the one it does not none');
        self::assertSame([$main->items[0]->plan_id, 0], [GiftItem::query()->findOrFail($main->items[0]->id)->plan_id, OrderGift::query()->withoutGlobalScope(CurrentBot::SCOPE)->count()], 'the main shop\'s untouched; what the shop\'s orders were given went with them');
    }

    public function testTheWholeInstallationsRestoreOfSuchAFileKeepsThemButThoseOfAShopItDoesNotBringBack(): void
    {
        $offer = $this->giftOfferRow('اصلی', [['kind' => GiftKind::Service, 'plan_id' => $this->plan()->id]]);
        $since = $this->backup(BackupScope::installation());
        $before = $this->beforeGifts($since);
        $offer->update(['name' => 'تغییرکرده']);
        $bot = $this->agentBot();
        CurrentBot::run($bot, fn() => $this->giftOfferRow('نماینده'));

        [, $warnings] = $this->restore($before);
        self::assertSame([self::KEPT], $warnings);
        self::assertNull(Bot::query()->find($bot->id), 'a shop made since');
        self::assertSame([['تغییرکرده', [$offer->items[0]->plan_id]]], $this->offers(null), 'its offers went with it');

        [, $warnings] = $this->restore($since);
        self::assertSame([[], [['اصلی', [$offer->items[0]->plan_id]]]], [$warnings, $this->offers(null)], 'a file made since: its own');
    }

    /** Outside any transaction of a test's — no ON DELETE rule applied, as on MySQL — the same, and every key holds. */
    #[RunInSeparateProcess]
    public function testAShopsRestoreOutsideAnyTransactionKeepsItsOffersAsWell(): void
    {
        $this->db()->rollBack();
        try {
            [$bot, $path, $offers] = $this->shopWithAnOlderFile();
            self::assertFalse(ForeignKeys::deleteActs($this->db()), 'no transaction: the production path');

            $this->restore($path);

            self::assertSame($offers, $this->offers($bot));
        } finally {
            $this->db()->beginTransaction();
        }
    }

    /**
     * An agent's shop with a file of it made before 0.13.0, and since then an offer of three gifts — a service of the plan
     * the file holds, of one made since, and days — an order was given.
     *
     * @return array{Bot, string, list<array{string, list<int|null>}>} The shop, the file, and what offers() is after it
     */
    private function shopWithAnOlderFile(): array
    {
        $bot = $this->agentBot();
        $server = $this->fakeServer();
        $plan = CurrentBot::run($bot, fn() => $this->plan([], $server));
        $path = $this->beforeGifts($this->backup(BackupScope::shop($bot->id)));
        CurrentBot::run($bot, function () use ($plan, $server): void {
            $fresh = $this->plan(['name' => 'تازه'], $server);
            $offer = $this->giftOfferRow('نوروز', [['kind' => GiftKind::Service, 'plan_id' => $plan->id], ['kind' => GiftKind::Service, 'plan_id' => $fresh->id], ['kind' => GiftKind::Days, 'amount' => '5']]);
            $this->orderGiftRow($this->purchaseOrder($this->customer(), $plan, $server), $offer->items[2]);
        });

        return [$bot, $path, [['نوروز', [$plan->id, null, null]]]];
    }

    /**
     * The shop's offers (every shop's for null), each as its name and its gifts' plans in order.
     *
     * @return list<array{string, list<int|null>}>
     */
    private function offers(?Bot $bot): array
    {
        $offers = GiftOffer::query()->withoutGlobalScope(CurrentBot::SCOPE)->when($bot !== null, static fn($query) => $query->where('bot_id', $bot?->id))->with('items')->orderBy('id')->get();

        return array_values($offers->map(static fn(GiftOffer $offer): array => [$offer->name, array_values($offer->items->map(static fn(GiftItem $item): ?int => $item->plan_id)->all())])->all());
    }

    /** @return array<string, list<array<string, mixed>>> Every row of the gifts' tables, by table. */
    private function rows(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = array_values(array_map(static fn(object $row): array => (array) $row, $this->db()->table($table)->orderBy('id')->get()->all()));
        }

        return $rows;
    }

    /** The file as 0.12.1 wrote it: none of the gifts' tables. */
    private function beforeGifts(string $path): string
    {
        return $this->olderFile($path, '0.12.1', self::TABLES);
    }
}
