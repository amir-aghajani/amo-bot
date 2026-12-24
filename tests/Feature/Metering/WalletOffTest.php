<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * A shop's wallet switched off as a way to pay: it is what pays for a usage plan's service, so the shop sells none — as
 * with their sale off —, its owner told the wallet is why, while the services it sold go on being charged. Each shop by
 * its own wallet, an agent's by theirs, and asked once a shop whatever the number of its plans.
 */
final class WalletOffTest extends HttpTestCase
{
    use MeteredServices;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->server = $this->sellingServer('Berlin');
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000']);
        $this->loginAsAdmin();
    }

    public function testNoUsagePlanIsSoldAndTheOwnerIsToldTheWalletIsWhy(): void
    {
        $website = $this->website();
        $usage = $this->usagePlan($this->server);
        $term = $this->plan(['name' => 'ماهانه'], $this->server);
        self::assertSame([null, null], [$this->reasonOf($usage), $this->reasonOf($term)], 'both sold while the wallet is on');

        $id = $this->walletMethod()->id;
        self::assertSame(200, $this->json('PATCH', "/api/admin/payment-methods/{$id}", ['enabled' => false])->getStatusCode());
        self::assertSame([ServerSelector::USAGE_WALLET_OFF, null], [$this->reasonOf($usage), $this->reasonOf($term)], 'a plan by the term is sold as before');

        $this->bearer($this->customerSession($this->customer(['username' => 'ali'])));
        $listed = array_merge(...array_column($this->decode($this->get($this->storeApi($website, '/plans')))['groups'], 'plans'));
        self::assertSame(['ماهانه'], array_column($listed, 'name'), 'the website and the mini app offer it no more');
        $refused = $this->placeOrder($website, $usage, $this->server, $this->cardMethod());
        self::assertSame(422, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertSame(0, Order::query()->count(), 'nor sell it');
        self::assertSame('پلن «مصرفی» الان فروخته نمی‌شود.', $this->refusalOf($usage), 'whichever door asks');
        self::assertSame($this->server->id, $this->service(ServerSelector::class)->resolve($usage, $this->server->id, paid: true)['server']->id, 'what was paid is delivered');
        self::assertSame($this->server->id, $this->service(ServerSelector::class)->resolve($usage, $this->server->id, priced: false)['server']->id, 'support may still make one by hand');

        $this->botSettings('payg', ['payg_enabled' => false]);
        self::assertStringContainsString('«پرداخت به ازای مصرف» در تنظیمات ربات خاموش است', (string) $this->reasonOf($usage), 'their sale off is said first');
        $this->botSettings('payg', ['payg_enabled' => true]);
        $this->json('PATCH', "/api/admin/payment-methods/{$id}", ['enabled' => true]);
        self::assertNull($this->reasonOf($usage), 'sold again with the wallet');
    }

    public function testTheServicesSoldGoOnBeingCharged(): void
    {
        $ali = $this->wallet($this->customer(['telegram_id' => 1001, 'username' => 'ali']), '50000');
        $service = $this->meteredService($ali, $this->usagePlan($this->server), $this->server, 'ali_1');
        $this->walletMethod()->forceFill(['enabled' => false])->save();
        FakeProvider::put($this->server, new ClientInfo('ali_1', true, downloadBytes: 3 * Traffic::GIGABYTE, subscriptionUrl: 'https://fake.test/sub/ali_1'));

        Carbon::setTestNow(now()->addMinute());
        $this->service(MeterUsageTask::class)->run();

        self::assertSame('35000.00', $ali->refresh()->balance(), 'three GB at 5,000');
        self::assertTrue($service->refresh()->runs());
    }

    public function testEachShopSellsThemByItsOwnWallet(): void
    {
        $main = $this->usagePlan($this->server);
        $bot = $this->agentBot(traffic: 20);
        $theirs = CurrentBot::run($bot, function (): Plan {
            $this->botSettings('payg', ['payg_enabled' => true]);
            $this->plan(['name' => 'بزرگ', 'traffic_gb' => 50], $this->server);

            return $this->usagePlan($this->server);
        });
        $shortage = fn(): ?array => CurrentBot::run($bot, fn(): ?array => $this->service(ServerSelector::class)->shortage());
        self::assertNull($shortage(), 'any traffic left sells their usage plan');

        $this->walletMethod()->forceFill(['enabled' => false])->save();
        self::assertSame(ServerSelector::USAGE_WALLET_OFF, $this->reasonOf($main));
        self::assertNull(CurrentBot::run($bot, fn(): ?string => $this->judged($theirs)), 'the main shop\'s wallet is not theirs');

        $this->walletMethod()->forceFill(['enabled' => true])->save();
        CurrentBot::run($bot, fn() => $this->walletMethod()->forceFill(['enabled' => false])->save());
        self::assertNull($this->reasonOf($main), 'nor theirs the main shop\'s');
        self::assertSame(ServerSelector::USAGE_WALLET_OFF, CurrentBot::run($bot, fn(): ?string => $this->judged($theirs)));
        self::assertNotNull($shortage(), 'no usage plan to sell: the 50 GB plan is all they have, their traffic short of it');

        // Judged from anywhere, by the plan's own shop.
        $both = CurrentBot::everywhere(fn(): array => $this->service(ServerSelector::class)->judge(Plan::query()->with(['servers', 'bot'])->whereKey([$main->id, $theirs->id])->get()));
        self::assertSame([null, ServerSelector::USAGE_WALLET_OFF], [$both[$main->id] ?? null, $both[$theirs->id] ?? null]);
        self::assertNotSame(Bot::MAIN, $theirs->bot_id);
    }

    public function testTheWalletIsAskedOnceAShopWhateverTheNumberOfItsPlans(): void
    {
        $asked = function (): int {
            $db = $this->db();
            $db->flushQueryLog();
            $db->enableQueryLog();
            $this->service(ServerSelector::class)->offers(Plan::purchasable()->get());
            $log = array_column($db->getQueryLog(), 'query');
            $db->disableQueryLog();

            return count(array_filter($log, static fn(string $query): bool => str_contains($query, 'payment_methods')));
        };
        $this->plan(['name' => 'ماهانه'], $this->server);
        self::assertSame(0, $asked(), 'not at all without a usage plan');

        $this->usagePlan($this->server);
        self::assertSame(1, $asked());
        foreach (range(1, 9) as $n) {
            $this->usagePlan($this->server, ['name' => "مصرفی {$n}"]);
        }
        self::assertSame(1, $asked(), 'ten of them: once');
    }

    /** Why the plan is not sold now, as the panel's list says it. */
    private function reasonOf(Plan $plan): ?string
    {
        $rows = array_column($this->decode($this->get('/api/admin/plans'))['plans'], 'unsellable_reason', 'id');

        return $rows[$plan->id];
    }

    private function judged(Plan $plan): ?string
    {
        return $this->service(ServerSelector::class)->judge(Plan::query()->with('servers')->whereKey($plan->id)->get())[$plan->id] ?? null;
    }

    /** What a sale of the plan at its price is refused with; null while it is sold. */
    private function refusalOf(Plan $plan): ?string
    {
        try {
            $this->service(ServerSelector::class)->resolve($plan, $this->server->id);

            return null;
        } catch (NoServerAvailableException $e) {
            return $e->getMessage();
        }
    }
}
