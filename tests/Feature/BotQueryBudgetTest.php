<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\ChangeFeed;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Reports\ReportSender;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Telegram\Update\Update;
use Illuminate\Database\Events\QueryExecuted;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\GiftRows;

/**
 * What an update costs the bot, in queries and in calls to Telegram — a budget for each screen a customer meets most.
 * Every update claims its id, reads its chat's pace (a chat faster than a person goes unanswered: ReceivedUpdates) and
 * reads the customer and their chat, a query each, writing nothing unless something changed; a screen then reads its
 * own rows in a fixed few queries however many there are — the menu, the shop's mini app's row: whether its «📱
 * اپلیکیشن فروشگاه» shows, which a panel's own card switches, not the bot's settings; the settings — every text,
 * keyboard and rule — are not read per update at all, but once each time the poller reads them afresh. A message is
 * answered in one call, a tap in two (the screen put in place, the tap answered). A budget raised is a decision: say
 * what the new query buys.
 */
final class BotQueryBudgetTest extends BotTestCase
{
    use GiftRows;

    protected function setUp(): void
    {
        parent::setUp();

        // A live shop has every area's number already — the installation's and its own —: its first write there is not
        // what an update costs.
        foreach (array_unique(ChangeFeed::AREAS) as $area) {
            $this->db()->table('change_versions')->insertOrIgnore([['area' => $area, 'version' => 1], ['area' => "{$area}.1", 'version' => 1]]);
        }
        // And the bot has its settings, as the poller holds them between two reads.
        $this->service(Settings::class)->get('bot.enabled');
    }

    public function testAStartIsTheUpdateTheCustomerAndTheirChat(): void
    {
        [$queries, $calls] = $this->cost($this->message('/start'));
        // A newcomer: their row made (and counted for the panel), their arrival offered to the report group, their chat made
        // — and the menu's mini app, whether its button shows.
        self::assertLessThanOrEqual(10, count($queries), self::listed($queries));
        self::assertSame(['sendMessage'], $calls);

        [$queries, $calls] = $this->cost($this->message('/start'));
        self::assertLessThanOrEqual(5, count($queries), self::listed($queries));
        self::assertSame(['telegram_updates'], self::written($queries), 'a customer back: nothing written but the update\'s id');
        self::assertSame(['sendMessage'], $calls);

        [$queries, $calls] = $this->cost($this->message('سلام'));
        self::assertLessThanOrEqual(5, count($queries), 'any other text shows the menu: ' . self::listed($queries));
        self::assertSame(['sendMessage'], $calls);
    }

    public function testTheSettingsAreReadOnceForEveryTextKeyboardAndRuleNotPerUpdate(): void
    {
        $this->send($this->message('/start'));
        $this->service(Settings::class)->refresh();

        // The update's four and the menu's mini app (testAStartIsTheUpdateTheCustomerAndTheirChat()), and the settings.
        self::assertCount(6, $this->cost($this->message('/start'))[0], 'read afresh: one query for every one of them');
        self::assertCount(5, $this->cost($this->message('/start'))[0], 'then none, until the next time');
    }

    public function testEachScreenReadsItsRowsInAFixedFewQueriesWhateverTheirNumber(): void
    {
        $this->withoutQr();
        $germany = $this->sellingServer('آلمان');
        $plan = $this->plan(on: [$germany]);
        $customer = $this->wallet($this->customer(), '500000');
        $service = $this->subscription($customer, $plan, $germany, 'ali_1');
        FakeProvider::mirror($service);
        $this->send($this->message('/start'));

        $budgets = [
            // Each price less the customer's largest automatic discount: the shop's running sales and its loyalty tiers
            // (what the customer spent too, once it has one), read once for the list — and the gift offers that run, once too
            // («هدیه همراه خرید»; while none does, nothing else of them is read).
            MainMenu::PLANS => 13,
            PurchaseHandler::planCallback($plan->id) => 13,
            MainMenu::SUBSCRIPTIONS => 6,
            // The panel asked as the screen opens, the row synced — and whether the shop has a device customers see,
            // for «📚 آموزش اتصال» (one exists query, no rows) —, and whether a gift for renewing early runs now
            // (EarlyRenewalGifts: one query, and nothing else while none does).
            SubscriptionHandler::serviceCallback($service->id) => 13,
            // And the shop's loyalty tiers — what the customer spent too, once it has one —, and how many of their services
            // the wallet pays as they are used («پرداخت به ازای مصرف»).
            MainMenu::WALLET => 8,
            MainMenu::HOME => 4,
            // Last: the chat waits at the checkout from here, and leaving it is a write — and its price less the automatic
            // discount (the sales, the tiers), the gift offers that run, «🏷 کد تخفیف دارم» offered while the shop has a code.
            PurchaseHandler::serverCallback($plan->id, $germany->id) => 15,
        ];
        $few = [];
        foreach ($budgets as $tap => $budget) {
            [$queries, $calls] = $this->cost($this->tap($tap));
            self::assertLessThanOrEqual($budget, count($queries), "{$tap}:\n" . self::listed($queries));
            self::assertSame(['editMessageText', 'answerCallbackQuery'], $calls, $tap);
            $few[$tap] = count($queries);
        }

        // Many more of every row: plans on more servers, services, the wallet's lines.
        $holland = $this->sellingServer('هلند');
        foreach (range(2, 7) as $n) {
            $more = $this->plan(['name' => "پلن {$n}"], [$germany, $holland]);
            $this->subscription($customer, $more, $holland, "ali_{$n}");
            $this->wallet($customer, (string) (500000 + $n * 1000));
        }
        $this->send($this->message('/start'));

        foreach ($few as $tap => $queries) {
            self::assertLessThanOrEqual($queries, count($this->cost($this->tap($tap))[0]), "{$tap}: more rows, no more queries");
        }
    }

    public function testAPageOfPlansReadsItsGiftsOnceHoweverManyPlansAndOffers(): void
    {
        $germany = $this->sellingServer('آلمان');
        $this->plan(on: [$germany]);
        $this->customer();
        $offer = fn(string $name): GiftOffer => $this->giftOfferRow($name, [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Wallet, 'amount' => '20000']], ['first_purchase_only' => true, 'max_uses' => 9]);
        $offer('یک');
        [$few] = $this->cost($this->tap(MainMenu::PLANS));

        $holland = $this->sellingServer('هلند');
        foreach (range(2, 7) as $n) {
            $this->plan(['name' => "پلن {$n}"], [$germany, $holland]);
            $offer("پیشنهاد {$n}");
        }
        [$many] = $this->cost($this->tap(MainMenu::PLANS));

        self::assertStringEndsWith('🎁', $this->inlineKeyboard(0)[6][0]['text']);
        self::assertLessThanOrEqual(count($few), count($many), self::listed($many));
    }

    public function testAPurchaseFromTheWalletStaysWithinItsBudget(): void
    {
        $this->withoutQr();
        $germany = $this->sellingServer('آلمان');
        $plan = $this->plan(on: [$germany]);
        $this->wallet($this->customer(), '500000');
        $checkout = PurchaseHandler::serverCallback($plan->id, $germany->id);
        $this->send($this->tap($checkout));

        [$queries, $calls] = $this->cost($this->tap(CallbackData::build($checkout, $this->walletMethod()->id)));

        // The server judged again, the order opened, paid and settled in one transaction, the panel's client made and the
        // service written in another, each commit's areas counted in one statement, the outcome in place of the checkout —
        // and the shop's loyalty tiers, for one the delivery may have reached (cashback, switched off, reads nothing); the
        // price less the customer's automatic discount, judged again as it is paid (the running sales, the tiers); the
        // order row locked first, against the deadlock with a cancel (PaymentService::createForOrder()); and one read of
        // what the customer's «پرداخت به ازای مصرف» services owe, charged before the wallet pays (UnpaidUsage); the gift
        // offers that run as the order is made, and the gifts it was promised as it is delivered and as its message says
        // them: one read each (none here); and the place the order takes among the customer's as it is paid, read and moved
        // on under their lock, so of several paid at once one is their first purchase (OrderService::markPaid()); and the
        // client written down on the order before the panel is asked for it (KeptClients), what an earlier try wrote there read
        // first (ProvisioningService::keptNow()); and as its delivery is claimed,
        // whose it is now (an account merged since: Order::belongsNow()) and the payment that paid it, for what a referral
        // earns of it (OrderService::carryOutEarning()); and whose it is once more as its service is written, the panel asked
        // in between; and the checkout's open order looked for before its transaction, to be locked ahead of the customer's row
        // as every settlement takes the two (OrderService::openLocked()).
        self::assertLessThanOrEqual(67, count($queries), self::listed($queries));
        self::assertSame(['deleteMessage', 'sendMessage', 'answerCallbackQuery'], $calls);
    }

    public function testWhatThePollerSendsAfterEveryBatchReadsTwoRowsWhenNothingWaits(): void
    {
        $sender = $this->service(ReportSender::class);
        self::assertCount(1, $this->queriesOf(static fn() => $sender->flush()), 'no report group: its row');

        $this->reportGroup();
        self::assertCount(2, $this->queriesOf(static fn() => $sender->flush()), 'a group: its row, and the queue');
    }

    /** @return array{list<string>, list<string>} The statements the update cost, and the calls to Telegram it made */
    private function cost(Update $update): array
    {
        return [$this->queriesOf(fn() => $this->send($update)), $this->calls()];
    }

    /**
     * @param \Closure(): mixed $work
     * @return list<string> The statements `$work` ran
     */
    private function queriesOf(\Closure $work): array
    {
        // The change feed counts what the setup wrote before the next statement: that one is not the work's.
        $this->db()->select('select 1');
        $queries = [];
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        }, $work);

        return $queries;
    }

    /**
     * @param list<string> $queries
     * @return list<string> The tables they wrote to
     */
    private static function written(array $queries): array
    {
        $tables = [];
        foreach ($queries as $sql) {
            if (preg_match('/^\s*(?:insert(?:\s+or\s+\w+)?\s+into|update|delete\s+from)\s+"' . self::TABLE_PREFIX . '(\w+)"/i', $sql, $match) === 1) {
                $tables[] = $match[1];
            }
        }

        return array_values(array_unique($tables));
    }

    /** @param list<string> $queries */
    private static function listed(array $queries): string
    {
        return implode("\n", $queries);
    }
}
