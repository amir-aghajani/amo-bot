<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Discounts\Models\LoyaltyTier;
use App\Modules\Discounts\Services\Loyalty;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Users\Models\User;
use Tests\HttpTestCase;

/**
 * The users table's loyalty tiers: each row's `loyalty` and the `loyalty` filter (a tier's id, or `none`) say exactly
 * what Loyalty::tierOf() says of each customer — what they kept of their orders (a prorated refund's share no spending),
 * on the tier whose threshold they reached and not the next one's, none for one who goes without the perks —, read for a
 * page at once and narrowing the list's total. On the suite's prefixed tables.
 */
final class AdminUsersLoyaltyTest extends HttpTestCase
{
    private LoyaltyTier $silver;
    private LoyaltyTier $gold;

    /** @var array<string, User> */
    private array $customers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
        $this->silver = $this->loyaltyTier('نقره‌ای', '100000');
        $this->gold = $this->loyaltyTier('طلایی', '250000');
    }

    public function testTheFilterAndTheRowsSayWhatEachCustomersTierIs(): void
    {
        $this->spread();

        self::assertSame([
            'nothing' => null,
            'decoys' => null,
            'below' => null,
            'at_silver' => 'نقره‌ای',
            'silver' => 'نقره‌ای',
            'at_gold' => 'طلایی',
            'prorated' => 'نقره‌ای',
            'cents' => 'طلایی',
            'agent' => 'طلایی',
            'partner' => 'نقره‌ای',
            'vip' => 'نقره‌ای',
        ], $this->tierNames(), 'what they kept: a refunded order, a wallet top-up and an unpaid one none of it');
        $this->assertTheListAgrees();
    }

    public function testOneWhoGoesWithoutThePerksStandsOnNoTierInTheList(): void
    {
        $this->spread();
        $this->botSettings('agent_perks', ['agents_without_perks' => true]);

        $names = $this->tierNames();
        self::assertSame([null, null, 'نقره‌ای'], [$names['agent'], $names['partner'], $names['vip']], 'an agent and a «همکار» member on none; a plain group changes nothing');
        $this->assertTheListAgrees();

        $this->botSettings('agent_perks', ['agents_without_perks' => false]);
        self::assertSame(['طلایی', 'نقره‌ای'], [$this->tierNames()['agent'], $this->tierNames()['partner']]);
        $this->assertTheListAgrees();
    }

    public function testATierFromNothingSpentHoldsThoseWhoBoughtNothing(): void
    {
        $this->spread();
        $base = $this->loyaltyTier('پایه', '0');

        self::assertSame([$base->name, $base->name, $base->name], [$this->tierNames()['nothing'], $this->tierNames()['decoys'], $this->tierNames()['below']]);
        $this->assertTheListAgrees();
        self::assertSame([], $this->ids('none'), 'below the lowest threshold: nobody');

        $this->botSettings('agent_perks', ['agents_without_perks' => true]);
        $this->assertTheListAgrees();
        self::assertEqualsCanonicalizing([$this->customers['agent']->id, $this->customers['partner']->id], $this->ids('none'), 'only those without the perks');
    }

    public function testOfTwoTiersFromNothingSpentTheLaterHoldsThoseWhoBoughtNothing(): void
    {
        $this->spread();
        $this->loyaltyTier('پایه', '0');
        // The form refuses a second tier at a threshold; one may stand all the same (made before the rule, or by hand).
        $later = $this->loyaltyTier('آغاز', '0');

        self::assertSame([$later->name, $later->name, $later->name], [$this->tierNames()['nothing'], $this->tierNames()['decoys'], $this->tierNames()['below']]);
        $this->assertTheListAgrees();
    }

    public function testAShopWithoutTiersHasEveryoneOnNone(): void
    {
        $this->spread();
        $gold = $this->gold->id;
        LoyaltyTier::query()->delete();

        $rows = $this->decode($this->get('/api/admin/users'))['users'];
        self::assertSame([null], array_values(array_unique(array_column($rows, 'loyalty'), SORT_REGULAR)));
        self::assertCount(count($this->customers), $this->ids('none'), 'everyone');
        self::assertSame([], $this->ids((string) $gold), 'a tier the shop no longer has finds nobody');
    }

    public function testTheFilterNarrowsTheTotalAndAnythingElseIsIgnored(): void
    {
        $this->spread();
        $vip = $this->customerGroup('VIP2', [$this->customers['silver'], $this->customers['gold_vip'] = $this->buyer(1101, '400000')]);

        $meta = $this->decode($this->get("/api/admin/users?loyalty={$this->silver->id}"))['meta'];
        self::assertSame(5, $meta['total'], 'at the threshold, on it, a prorated refund below the next, a «همکار» member and a plain group');
        self::assertSame([$this->customers['silver']->id], $this->ids((string) $this->silver->id, "&group={$vip->id}"), 'with the other filters');
        self::assertSame([], $this->ids('999'), 'a tier the shop does not have');
        foreach (['', 'abc', '0', '-1', 'NONE'] as $ignored) {
            self::assertCount(count($this->customers), $this->ids($ignored), "«{$ignored}» narrows nothing");
        }
    }

    public function testACustomersPageAndAnEditSayTheirTier(): void
    {
        $ali = $this->buyer(1001, '120000');
        $partners = $this->customerGroup('همکار', overrides: ['agent_pricing' => true]);

        $page = $this->decode($this->get("/api/admin/users/{$ali->id}"));
        self::assertSame(['id' => $this->silver->id, 'name' => 'نقره‌ای'], $page['user']['loyalty']);
        self::assertSame($page['loyalty']['tier']['id'] ?? null, $page['user']['loyalty']['id'], "the row agrees with the customer's standing");

        $this->botSettings('agent_perks', ['agents_without_perks' => true]);
        $joined = $this->decode($this->putJson("/api/admin/users/{$ali->id}/groups", ['group_ids' => [$partners->id]]));
        self::assertNull($joined['user']['loyalty'], 'in a «همکار» group now: none');
        self::assertNull($this->decode($this->get("/api/admin/users/{$ali->id}"))['loyalty']['tier']);

        $left = $this->decode($this->putJson("/api/admin/users/{$ali->id}/groups", ['group_ids' => []]));
        self::assertSame($this->silver->id, $left['user']['loyalty']['id'] ?? null, 'out of it: their tier again');
        self::assertSame($this->silver->id, $this->decode($this->get("/api/admin/users/{$ali->id}/wallet"))['user']['loyalty']['id'] ?? null);
    }

    public function testAPageOfCustomersReadsTheirTiersInTheSameQueriesHoweverManyThereAre(): void
    {
        $this->botSettings('agent_perks', ['agents_without_perks' => true]);
        $this->buyer(1001, '120000');
        $queries = function (): int {
            $this->db()->flushQueryLog();
            $this->get('/api/admin/users');

            return count(array_filter(array_column($this->db()->getQueryLog(), 'query'), static fn(string $query): bool => str_starts_with($query, 'select')));
        };
        $this->db()->enableQueryLog();
        try {
            $queries(); // whatever a first request reads once
            $one = $queries();
            $this->spread();
            $many = $queries();
        } finally {
            $this->db()->disableQueryLog();
            $this->db()->flushQueryLog();
        }

        self::assertSame($one, $many);
    }

    /**
     * Customers below the lowest tier, on each, exactly at a threshold, a prorated refund lowering what they kept, a sum
     * of cents landing on a threshold, an agent, a «همکار» member and a plain group's.
     */
    private function spread(): void
    {
        $this->customers += [
            'nothing' => $this->customer(['telegram_id' => 2001, 'first_name' => 'Nothing']),
            'decoys' => $this->buyer(2002, '0'),
            'below' => $this->buyer(2003, '99999'),
            'at_silver' => $this->buyer(2004, '100000'),
            'silver' => $this->buyer(2005, '150000'),
            'at_gold' => $this->buyer(2006, '250000'),
            'prorated' => $this->buyer(2007, '300000', '50000.50'),
            'cents' => $this->buyer(2008, '100000.00', '16666.66', ['83333.33', '83333.33']),
            'agent' => $this->agent(overrides: ['telegram_id' => 2009, 'first_name' => 'Agent']),
            'partner' => $this->buyer(2010, '120000'),
            'vip' => $this->buyer(2011, '120000'),
        ];
        $this->spend($this->customers['agent'], '300000');
        foreach (['decoys', 'below'] as $decoys) {
            $this->spend($this->customers[$decoys], '500000', ['status' => OrderStatus::Refunded]);
            $this->spend($this->customers[$decoys], '500000', ['type' => OrderType::WalletTopUp]);
            $this->spend($this->customers[$decoys], '500000', ['status' => OrderStatus::Pending]);
        }
        $this->customerGroup('همکار', [$this->customers['partner']], ['agent_pricing' => true]);
        $this->customerGroup('VIP', [$this->customers['vip']]);
    }

    /**
     * A customer who bought an order at `$amount` — `$refunded` of it given back by a prorated refund —, after orders at
     * `$before`.
     *
     * @param list<string> $before
     */
    private function buyer(int $telegramId, string $amount, ?string $refunded = null, array $before = []): User
    {
        $user = $this->customer(['telegram_id' => $telegramId, 'first_name' => "Buyer {$telegramId}"]);
        foreach ($before as $earlier) {
            $this->spend($user, $earlier);
        }
        $this->spend($user, $amount, $refunded === null ? [] : ['refunded_amount' => $refunded]);

        return $user;
    }

    /** @param array<string, mixed> $overrides */
    private function spend(User $user, string $amount, array $overrides = []): void
    {
        Order::query()->create($overrides + ['user_id' => $user->id, 'type' => OrderType::Purchase, 'status' => OrderStatus::Fulfilled, 'amount' => $amount, 'fulfilled_at' => now()]);
    }

    /** @return array<string, string|null> Each customer's tier as Loyalty::tierOf() puts them on it, by name */
    private function tierNames(): array
    {
        $loyalty = $this->service(Loyalty::class);

        return array_map(static fn(User $user): ?string => $loyalty->tierOf(User::query()->findOrFail($user->id))?->name, array_diff_key($this->customers, ['gold_vip' => 0]));
    }

    /**
     * The `loyalty` filter for each tier and for `none` finds exactly the customers Loyalty::tierOf() puts there, and each
     * row's `loyalty` is their tier.
     */
    private function assertTheListAgrees(): void
    {
        $loyalty = $this->service(Loyalty::class);
        $expected = [];
        foreach (User::query()->get() as $user) {
            $tier = $loyalty->tierOf($user);
            $expected[$user->id] = $tier === null ? null : ['id' => $tier->id, 'name' => $tier->name];
        }

        $rows = $this->decode($this->get('/api/admin/users'))['users'];
        self::assertEquals($expected, array_column($rows, 'loyalty', 'id'), "each row's tier");
        // The tiers screen counts each tier's customers as the filter lists them (LoyaltyTiers::population()).
        $counted = array_column($this->decode($this->get('/api/admin/loyalty/tiers'))['tiers'], 'customers', 'id');
        foreach (LoyaltyTier::query()->get() as $tier) {
            self::assertEqualsCanonicalizing(array_keys(array_filter($expected, static fn(?array $on): bool => $on !== null && $on['id'] === $tier->id)), $this->ids((string) $tier->id), "the customers on {$tier->name}");
            self::assertSame(count($this->ids((string) $tier->id)), $counted[$tier->id], "the tiers screen's count of {$tier->name}");
        }
        self::assertEqualsCanonicalizing(array_keys(array_filter($expected, static fn(?array $on): bool => $on === null)), $this->ids('none'), 'the customers on none');
    }

    /** @return list<int> The ids the users list finds with `loyalty=$value` (and `$more` of the query string) */
    private function ids(string $value, string $more = ''): array
    {
        $data = $this->decode($this->get('/api/admin/users?loyalty=' . rawurlencode($value) . $more));
        self::assertSame(count($data['users']), $data['meta']['total'], 'the whole list on one page, and its total narrowed with it');

        return array_column($data['users'], 'id');
    }
}
