<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\KeyedRequest;
use App\Core\Database\KeyedRequests;
use App\Core\Database\Ledger;
use App\Modules\Accounts\Enums\ChallengePurpose;
use App\Modules\Accounts\Enums\WayIn;
use App\Modules\Accounts\Exceptions\AccountRefusedException;
use App\Modules\Accounts\Models\AccountMerge;
use App\Modules\Accounts\Models\AuthChallenge;
use App\Modules\Accounts\Services\AccountMerger;
use App\Modules\Accounts\Services\AuthChallenges;
use App\Modules\Accounts\Services\CustomerSessions;
use App\Modules\Accounts\Services\Identities;
use App\Modules\Agency\Models\AgencyRequest;
use App\Modules\Agency\Services\AgencyActions;
use App\Modules\Bots\Models\Bot;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Models\Cashback;
use App\Modules\Rewards\Models\LotteryDraw;
use App\Modules\Rewards\Models\LotteryWinner;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Telegram\Broadcasts\Audience;
use App\Modules\Telegram\Broadcasts\BroadcastMode;
use App\Modules\Telegram\Broadcasts\BroadcastService;
use App\Modules\Telegram\Models\Broadcast;
use App\Modules\Telegram\Models\BroadcastPin;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Services\WalletService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\Deadlocks;

/**
 * Merging two accounts: the older stays, everything the other owned moves (one ledger, no duplicate rows), its ways in
 * and profile fill empty slots, recorded and logged; refusals (itself, banned, conflicting ways in, two agents).
 */
final class AccountMergerTest extends DatabaseTestCase
{
    use Deadlocks;

    private AccountMerger $merger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->telegram();
        $this->merger = $this->service(AccountMerger::class);
    }

    public function testEverythingTheNewerAccountOwnedIsTheOldersAndItsWaysInFillTheEmptySlots(): void
    {
        $logs = $this->logs();
        Carbon::setTestNow('2026-09-01 10:00:00');
        $reza = $this->customer(['telegram_id' => 7001, 'first_name' => 'Reza']);
        // The older account: signed up on the website — its Telegram account, once theirs, taken off since.
        $sara = $this->webCustomer(['telegram_id' => 7002, 'username' => 'sara_tg', 'last_seen_at' => now()]);

        Carbon::setTestNow('2026-09-10 10:00:00');
        $ali = $this->agent(credit: '500000', overrides: ['telegram_id' => 7003, 'username' => 'ali', 'role' => UserRole::Admin, 'phone' => '+989120000003', 'referral_code' => 'alicode2', 'referred_by' => $reza->id]);
        $bot = $ali->ownBot ?? self::fail('The agent has no bot.');
        $level = $ali->agency_level_id;
        $nima = $this->customer(['telegram_id' => 7004, 'first_name' => 'Nima', 'referred_by' => $ali->id]);
        $sara->forceFill(['referred_by' => $ali->id])->save();
        // An account Ali took in before: its Google account is Ali's now, and the merge is recorded under Ali.
        Carbon::setTestNow('2026-09-11 10:00:00');
        $dara = $this->webCustomer(['email' => null, 'password_hash' => null, 'google_sub' => 'dara-google', 'first_name' => 'Dara']);
        $this->merger->merge($ali, $dara, AccountMerger::BY_CUSTOMER);
        $ali->refresh();

        Carbon::setTestNow('2026-09-12 10:00:00');
        $pinnedBoth = $this->broadcast($ali);
        $this->service(Identities::class)->remove($this->website(), $sara->refresh(), WayIn::Telegram);
        $pinnedAli = $this->broadcast($ali);
        $this->customerGroup('VIP', [$sara, $ali]);
        $team = $this->customerGroup('Team', [$ali]);
        $wallet = $this->service(WalletService::class);
        $wallet->credit($sara, '50000', 'sara in');
        $wallet->credit($ali, '30000', 'ali in');
        $wallet->debit($sara, '20000', 'sara out');
        $wallet->debit($ali, '10000', 'ali out');
        $server = $this->fakeServer();
        $plan = $this->plan([], $server);
        $order = $this->purchaseOrder($ali, $plan, $server);
        $payment = $this->cardPayment($order, $this->cardMethod());
        $service = $this->subscription($ali, $plan, $server, 'ali_1');
        $ticket = $this->ticket($ali, overrides: ['subscription_id' => $service->id]);
        $review = $this->review($ali);
        $gift = $this->giftCode('ALIGIFT2345', ['redeemed_by' => $ali->id, 'redeemed_at' => now()]);
        $spin = $this->wheelSpin($ali);
        $codes = $this->service(DiscountCodes::class);
        [$own, $forFriend] = [$codes->gift($ali, $order->id, true, '20', null, 30, forFriend: false), $codes->gift($ali, $order->id, true, '20', null, 30, forFriend: true)];
        $cashback = Cashback::query()->create(['order_id' => $order->id, 'user_id' => $ali->id, 'percent' => 10, 'amount' => '1000']);
        $draw = LotteryDraw::query()->create(['day' => '2026-09-12', 'entries' => 1, 'prize_kind' => RewardKind::Wallet, 'prize_amount' => '5000']);
        $win = LotteryWinner::query()->create(['lottery_draw_id' => $draw->id, 'user_id' => $ali->id, 'outcome' => 'جایزه']);
        $test = TestAccount::query()->create(['user_id' => $ali->id, 'server_id' => $server->id, 'traffic_bytes' => 1, 'duration_hours' => 1, 'on_hold' => true, 'issued_at' => now()]);
        $request = $this->agencyRequest($ali);
        $this->service(CustomerNotifier::class)->referralJoined($ali, $nima);
        $token = $this->customerSession($ali);
        $this->service(AuthChallenges::class)->issueCode(ChallengePurpose::PasswordReset, 'ali@example.com', $ali, [], AuthChallenges::CODE_SECONDS);
        Carbon::setTestNow('2026-09-20 10:00:00');
        $ali->forceFill(['last_seen_at' => now(), 'bot_blocked' => true])->save();

        $survivor = $this->merger->merge($ali, $sara->refresh(), AccountMerger::BY_CUSTOMER);

        self::assertSame($sara->id, $survivor->id, 'the older account stays, though the newer asked');
        self::assertNull(User::query()->find($ali->id), 'the newer is gone');
        self::assertSame([$sara->id], Order::query()->pluck('user_id')->unique()->values()->all());
        self::assertSame($sara->id, $payment->refresh()->order->user_id, 'a payment follows its order');
        self::assertSame($sara->id, $service->refresh()->user_id);
        self::assertSame([$sara->id, $service->id], [$ticket->refresh()->user_id, $ticket->subscription_id], 'its support tickets, with the service they are about');
        self::assertSame($sara->id, $review->refresh()->user_id, 'its reviews of the shop');
        self::assertSame([$sara->id, $sara->id], [$gift->refresh()->redeemed_by, $spin->refresh()->user_id], 'the gift code it took, its spins of the wheel');
        self::assertSame([$sara->id, $sara->id], [$own->refresh()->user_id, $forFriend->refresh()->not_user_id], 'the discount codes its orders gave: its own, and the friend\'s no use to it still');
        self::assertSame([$sara->id, $sara->id], [$cashback->refresh()->user_id, $win->refresh()->user_id], 'the cashback its orders earned, the nightly draws it won');
        self::assertSame($sara->id, $test->refresh()->user_id, 'its free tests count against the one it became');
        self::assertSame($sara->id, AgencyRequest::query()->findOrFail($request->id)->user_id);
        self::assertSame([$sara->id], Broadcast::query()->pluck('user_id')->unique()->values()->all(), 'the broadcasts it sent as a bot admin');
        self::assertSame([[$pinnedBoth->id, $sara->id], [$pinnedAli->id, $sara->id]], BroadcastPin::query()->whereIn('user_id', [$sara->id, $ali->id])->orderBy('broadcast_id')->get()->map(static fn(BroadcastPin $pin): array => [$pin->broadcast_id, $pin->user_id])->all(), 'one pin a broadcast: its own kept, the other moved');
        self::assertSame(['Team', 'VIP'], $survivor->groups->pluck('name')->sort()->values()->all(), 'each group once');
        self::assertSame([$sara->id], $team->users()->pluck('users.id')->all());
        self::assertSame($sara->id, $nima->refresh()->referred_by, 'the customers it brought');
        self::assertSame($sara->id, $bot->refresh()->user_id, 'its bot');
        self::assertSame($sara->id, $this->service(CustomerSessions::class)->find($token)?->user_id, 'its devices signed in, as the account that stays');
        self::assertSame([$sara->id], Notification::query()->pluck('user_id')->unique()->values()->all(), 'what the shop told it, in the feed of the account that stays');
        self::assertSame(0, AuthChallenge::query()->count(), "its sign-ins' secrets dropped");
        self::assertSame([$sara->id, $sara->id], AccountMerge::query()->orderBy('id')->pluck('user_id')->all(), 'the merge it took in before, and this one');

        self::assertSame([
            'telegram_id' => 7003, 'username' => 'ali', 'bot_blocked' => true, 'google_sub' => 'dara-google', 'email' => self::WEB_EMAIL,
            'first_name' => 'Sara', 'last_name' => 'Ahmadi', 'phone' => '+989120000003', 'referral_code' => 'alicode2', 'referred_by' => $reza->id,
            'agency_level_id' => $level, 'credit_limit' => '500000.00', 'role' => UserRole::Admin, 'last_seen_at' => '2026-09-20 10:00:00',
        ], [
            'telegram_id' => $survivor->telegram_id, 'username' => $survivor->username, 'bot_blocked' => $survivor->bot_blocked, 'google_sub' => $survivor->google_sub, 'email' => $survivor->email,
            'first_name' => $survivor->first_name, 'last_name' => $survivor->last_name, 'phone' => $survivor->phone, 'referral_code' => $survivor->referral_code, 'referred_by' => $survivor->referred_by,
            'agency_level_id' => $survivor->agency_level_id, 'credit_limit' => $survivor->credit_limit, 'role' => $survivor->role, 'last_seen_at' => $survivor->last_seen_at?->format('Y-m-d H:i:s'),
        ], 'each empty slot filled with what belongs to it — its own names, email and password stay');
        self::assertTrue(password_verify(self::WEB_PASSWORD, (string) $survivor->password_hash));

        $lines = WalletTransaction::query()->orderBy('id')->get();
        self::assertSame(array_fill(0, 4, $sara->id), $lines->pluck('user_id')->all(), 'one ledger');
        self::assertSame(['50000.00', '80000.00', '60000.00', '50000.00'], $lines->pluck('balance_after')->all(), 'every balance counted again, line by line');
        self::assertSame('50000.00', $survivor->balance(), 'the two balances together');

        $merge = AccountMerge::query()->latest('id')->firstOrFail();
        self::assertSame([$ali->id, AccountMerger::BY_CUSTOMER], [$merge->merged_user_id, $merge->actor]);
        self::assertSame(['telegram_id' => 7003, 'username' => 'ali', 'email' => null, 'google' => true, 'phone' => '+989120000003', 'first_name' => 'Ali', 'last_name' => null, 'created_at' => '2026-09-10T10:00:00+00:00'], $merge->merged, 'its ways in, its mobile among them');
        self::assertSame(['referrals' => 1, 'agency_requests' => 1, 'wallet_lines' => 2, 'wallet_transfers_sent' => 0, 'wallet_transfers_received' => 0, 'groups' => 1, 'sessions' => 1, 'merges' => 1, 'notifications' => 1, 'subscriptions' => 1, 'test_accounts' => 1, 'orders' => 1, 'request_keys' => 0, 'keyed_requests' => 0, 'commissions' => 0, 'tickets' => 1, 'reviews' => 1, 'broadcasts' => 2, 'pins' => 1, 'bots' => 1, 'gift_codes' => 1, 'gifted_codes' => 1, 'friend_codes' => 1, 'wheel_spins' => 1, 'cashbacks' => 1, 'usage_charges' => 0, 'lottery_wins' => 1, 'referral_bonuses' => 0, 'referral_bonuses_given' => 0, 'referral_rewards' => 0, 'referral_alerts' => 0, 'payment_method_rules' => 0, 'coin_payments' => 0], $merge->moved);
        self::assertTrue($logs->hasInfoThatContains('was merged into customer'));
    }

    /** Nobody is brought by a customer they brought: a referrer whose own chain leads back to the survivor is not taken. */
    public function testTheMergeNeverMakesAReferralLoop(): void
    {
        // Sara brought Reza, who brought Ali — Sara's own other account: Reza never becomes the one who brought her.
        Carbon::setTestNow('2026-09-01 10:00:00');
        $sara = $this->webCustomer();
        Carbon::setTestNow('2026-09-02 10:00:00');
        $reza = $this->customer(['telegram_id' => 7001, 'referred_by' => $sara->id]);
        $ali = $this->customer(['telegram_id' => 7002, 'referred_by' => $reza->id]);

        $this->merger->merge($sara, $ali, AccountMerger::BY_CUSTOMER);

        self::assertNull($sara->refresh()->referred_by);
        self::assertSame($sara->id, $reza->refresh()->referred_by, 'she brought him, as before');

        // Nima was brought by Dara, whom Omid — Nima's other account — brought: Dara is Nima's now, so Omid's own referrer
        // (Bita) brought Nima.
        Carbon::setTestNow('2026-09-03 10:00:00');
        $bita = $this->customer(['telegram_id' => 7003]);
        $nima = $this->webCustomer(['email' => 'nima@example.com']);
        Carbon::setTestNow('2026-09-04 10:00:00');
        $omid = $this->customer(['telegram_id' => 7004, 'referred_by' => $bita->id]);
        $dara = $this->customer(['telegram_id' => 7005, 'referred_by' => $omid->id]);
        $nima->forceFill(['referred_by' => $dara->id])->save();

        $this->merger->merge($nima, $omid, AccountMerger::BY_CUSTOMER);

        self::assertSame([$bita->id, $nima->id], [$nima->refresh()->referred_by, $dara->refresh()->referred_by]);
    }

    /**
     * A «همکار» group sets prices: a merge brings none into a shop admin's or an agent's account, whichever side is older —
     * an account that is neither leaves its «همکار» groups, its plain ones join; the admin's own, the panel's choice, stays.
     */
    public function testAMergeBringsNoHamkarGroupIntoAnAdminsOrAnAgentsAccount(): void
    {
        $colleagues = $this->customerGroup('همکاران', overrides: ['agent_pricing' => true]);
        $partners = $this->customerGroup('شرکا', overrides: ['agent_pricing' => true]);
        $vip = $this->customerGroup('VIP');

        // The customer's account is the older: it takes the admin's role on, and leaves «همکار».
        Carbon::setTestNow('2026-09-01 10:00:00');
        $web = $this->webCustomer();
        Carbon::setTestNow('2026-09-02 10:00:00');
        $admin = $this->admin(['telegram_id' => 7501]);
        $colleagues->users()->attach($web->id);
        $vip->users()->attach($web->id);
        $partners->users()->attach($admin->id);

        $survivor = $this->merger->merge($admin, $web, AccountMerger::BY_CUSTOMER);

        self::assertSame([$web->id, true], [$survivor->id, $survivor->isAdmin()]);
        self::assertSame(['شرکا', 'VIP'], $survivor->groups()->orderBy('customer_groups.id')->pluck('name')->all(), 'its plain group stays, the admin\'s own «همکار» comes along');

        // An agent's: the customer's «همکار» group stays behind as well.
        Carbon::setTestNow('2026-09-03 10:00:00');
        $agent = $this->agent(overrides: ['telegram_id' => 7502]);
        Carbon::setTestNow('2026-09-04 10:00:00');
        $other = $this->webCustomer(['email' => 'other@example.com']);
        $colleagues->users()->attach($other->id);
        $this->merger->merge($other, $agent, AccountMerger::BY_CUSTOMER);
        self::assertSame([], $agent->groups()->pluck('name')->all());

        // Two customers: their groups join as ever.
        Carbon::setTestNow('2026-09-05 10:00:00');
        $ali = $this->customer(['telegram_id' => 7503]);
        $reza = $this->webCustomer(['email' => 'reza@example.com']);
        $colleagues->users()->attach($reza->id);
        self::assertTrue($this->merger->merge($ali, $reza, AccountMerger::BY_CUSTOMER)->paysAgentPrices());
    }

    /**
     * A payment method's lists come with the merge, once per method: a method both accounts have a rule on keeps the
     * survivor's — but a block of either account's stands (a merge never lifts a block).
     */
    public function testThePaymentMethodListsComeOnceAMethodAndABlockStands(): void
    {
        Carbon::setTestNow('2026-09-01 10:00:00');
        $older = $this->customer(['telegram_id' => 7201]);
        Carbon::setTestNow('2026-09-02 10:00:00');
        $newer = $this->webCustomer();
        [$card, $other, $third] = [$this->cardMethod(), $this->cardMethod('کارت دوم'), $this->cardMethod('کارت سوم')];
        $rule = static fn(PaymentMethod $method, User $user, MethodRule $rule, ?string $note = null) => PaymentMethodUser::query()->create(['payment_method_id' => $method->id, 'user_id' => $user->id, 'rule' => $rule, 'note' => $note, 'created_by' => 'admin']);
        $rule($card, $older, MethodRule::Allow);
        $rule($card, $newer, MethodRule::Block, 'رسید جعلی');
        $rule($other, $older, MethodRule::Block);
        $rule($other, $newer, MethodRule::Allow);
        $rule($third, $newer, MethodRule::Allow);

        $this->merger->merge($older, $newer, AccountMerger::BY_CUSTOMER);

        $rules = PaymentMethodUser::query()->where('user_id', $older->id)->orderBy('payment_method_id')->get();
        self::assertSame([[$card->id, MethodRule::Block, 'رسید جعلی'], [$other->id, MethodRule::Block, null], [$third->id, MethodRule::Allow, null]], $rules->map(static fn(PaymentMethodUser $row): array => [$row->payment_method_id, $row->rule, $row->note])->all());
        self::assertSame(0, PaymentMethodUser::query()->where('user_id', $newer->id)->count());
    }

    public function testTheOlderAccountStaysWhicheverAsks(): void
    {
        Carbon::setTestNow('2026-09-01 10:00:00');
        $older = $this->customer(['telegram_id' => 7101]);
        $twin = $this->customer(['telegram_id' => 7102]);
        Carbon::setTestNow('2026-09-02 10:00:00');
        $newer = $this->webCustomer();

        self::assertSame($older->id, $this->merger->merge($older, $newer, AccountMerger::BY_CUSTOMER)->id);

        Carbon::setTestNow('2026-09-01 10:00:00');
        $sameMoment = $this->webCustomer(['email' => 'same@example.com']);
        self::assertSame($twin->id, $this->merger->merge($sameMoment, $twin, 'root')->id, 'the same moment: numbered first');
        self::assertSame('root', AccountMerge::query()->latest('id')->firstOrFail()->actor, "a panel's principal");
    }

    /**
     * A deadlock takes the whole merge back and it is made again: at the ledger's own lines, where two owners' money
     * meets, and at its last write, with everything moved already. The second try reads the two accounts anew, so each
     * line and each balance moves once.
     */
    #[TestWith(['update', 'wallet_transactions'])]
    #[TestWith(['insert into', 'account_merges'])]
    public function testAMergeADeadlockAbortedIsMadeAgainOnce(string $statement, string $table): void
    {
        $this->swap(ConnectionInterface::class, $this->outermost(), Ledger::class, WalletService::class, AccountMerger::class);
        $wallet = $this->service(WalletService::class);
        Carbon::setTestNow('2026-09-01 10:00:00');
        $older = $this->customer(['telegram_id' => 7101]);
        $wallet->credit($older, '50000', 'شارژ');
        Carbon::setTestNow('2026-09-02 10:00:00');
        $newer = $this->webCustomer();
        $wallet->credit($newer, '30000', 'شارژ');
        $wallet->debit($newer, '10000', 'خرید');
        $met = $this->deadlockOn("{$statement} " . self::sqlTable($table));

        $kept = $this->service(AccountMerger::class)->merge($newer, $older, AccountMerger::BY_CUSTOMER);

        self::assertSame(1, $met());
        self::assertSame([$older->id, self::WEB_EMAIL, '70000.00'], [$kept->id, $kept->email, $kept->balance()]);
        self::assertSame(['50000.00', '80000.00', '70000.00'], WalletTransaction::query()->where('user_id', $older->id)->oldest('id')->pluck('balance_after')->all());
        self::assertSame(2, AccountMerge::query()->sole()->moved['wallet_lines'] ?? null, 'the lines of the account that went, counted once');
        self::assertSame(1, User::query()->count());
    }

    public function testAnExcuseFromThePhoneRuleOfEitherAccountStays(): void
    {
        Carbon::setTestNow('2026-09-01 10:00:00');
        $older = $this->customer(['telegram_id' => 7101]);
        Carbon::setTestNow('2026-09-02 10:00:00');
        $newer = $this->webCustomer();
        $newer->forceFill(['phone_exempt' => true])->save();

        self::assertTrue($this->merger->merge($older, $newer, AccountMerger::BY_CUSTOMER)->refresh()->phone_exempt, 'support excused the account that went: the one that stays is');
    }

    public function testTheNextPurchaseComesAfterEveryOneOfBothAccounts(): void
    {
        Carbon::setTestNow('2026-09-01 10:00:00');
        $older = $this->customer(['telegram_id' => 7101]);
        Carbon::setTestNow('2026-09-02 10:00:00');
        $newer = $this->webCustomer();
        $newer->forceFill(['last_paid_turn' => 2_000_000_000_000_000])->save();

        $kept = $this->merger->merge($older, $newer, AccountMerger::BY_CUSTOMER);

        self::assertSame(2_000_000_000_000_001, User::takePaidTurn($kept->id), 'past the last place either took, though the clock is behind it');
    }

    /** The orders keep their places, so the first of both accounts' purchases is the first of the one they become. */
    public function testThePurchasesOfBothKeepTheOrderTheyWerePaidIn(): void
    {
        Carbon::setTestNow('2026-09-01 10:00:00');
        $older = $this->customer(['telegram_id' => 7101]);
        Carbon::setTestNow('2026-09-02 10:00:00');
        $newer = $this->webCustomer();
        $server = $this->fakeServer();
        $plan = $this->plan([], $server);
        $paid = function (User $user) use ($plan, $server): Order {
            Carbon::setTestNow(now()->addHour());

            return $this->purchaseOrder($user, $plan, $server, ['status' => OrderStatus::Fulfilled, 'paid_turn' => User::takePaidTurn($user->id)]);
        };
        // The account that goes bought first and last, the one that stays between the two.
        [$first, $second, $third] = [$paid($newer), $paid($older), $paid($newer)];
        self::assertFalse(OrderService::boughtBefore($second), 'the first of its own account');

        $kept = $this->merger->merge($older, $newer, AccountMerger::BY_CUSTOMER);

        self::assertSame([false, true, true], array_map(OrderService::boughtBefore(...), [$first->refresh(), $second->refresh(), $third->refresh()]));
        self::assertGreaterThan($third->paid_turn, User::takePaidTurn($kept->id));
    }

    /** A ticket or a review sent again under its key once the accounts are one is answered, never made twice. */
    public function testTheRequestsBothSentUnderAKeyAreKnownToTheOneTheyBecome(): void
    {
        Carbon::setTestNow('2026-09-01 10:00:00');
        $older = $this->customer(['telegram_id' => 7101]);
        Carbon::setTestNow('2026-09-02 10:00:00');
        $newer = $this->webCustomer();
        $keyed = $this->service(KeyedRequests::class);
        $request = static fn(string $key, User $of, string $what = 'ticket'): ?KeyedRequest => KeyedRequest::of($key, Bot::MAIN, $what, [], $of->id);
        $keyed->record($request('sent-by-the-newer', $newer), static fn(): int => 12);
        $keyed->record($request('sent-by-both', $older), static fn(): int => 13);
        $keyed->record($request('sent-by-both', $newer), static fn(): int => 14);
        $keyed->record(KeyedRequest::of('sent-by-support', Bot::MAIN, 'extend', []), static fn(): int => 15);

        $kept = $this->merger->merge($older, $newer, AccountMerger::BY_CUSTOMER);

        $again = static fn(): never => self::fail('done twice');
        self::assertSame('12', $keyed->record($request('sent-by-the-newer', $kept), $again));
        self::assertSame('13', $keyed->record($request('sent-by-both', $kept), $again), 'of a key both used, the one of the account that stays');
        self::assertSame('15', $keyed->record(KeyedRequest::of('sent-by-support', Bot::MAIN, 'extend', []), $again), 'nobody\'s stays nobody\'s');
        self::assertSame(1, AccountMerge::query()->sole()->moved['keyed_requests'] ?? null);
    }

    public function testAnAccountWithoutItsTimeGivesWayToTheOneNumberedFirst(): void
    {
        Carbon::setTestNow('2026-09-01 10:00:00');
        $first = $this->customer(['telegram_id' => 7101]);
        $second = $this->webCustomer();
        // Written outside AmoBot without its time.
        User::query()->whereKey($second->id)->update(['created_at' => null]);

        self::assertSame($first->id, $this->merger->merge($second->refresh(), $first, AccountMerger::BY_CUSTOMER)->id);
        self::assertNull(AccountMerge::query()->latest('id')->firstOrFail()->merged['created_at'], 'its record has no time for it either');
    }

    public function testEachServiceWhoseClientNamesItsOwnerOtherwiseIsRelabelled(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan([], $server);
        Carbon::setTestNow('2026-09-01 10:00:00');
        $sara = $this->webCustomer();
        $bought = $this->mirrored($this->subscription($sara, $plan, $server, 'web_1'));
        Carbon::setTestNow('2026-09-02 10:00:00');
        $ali = $this->customer(['telegram_id' => 7301, 'username' => 'ali']);
        $kept = $this->mirrored($this->subscription($ali, $plan, $server, 'ali_1'));

        $this->merger->merge($ali, $sara, AccountMerger::BY_CUSTOMER);

        self::assertSame(['web_1'], FakeProvider::updatedNames(), "the website's service only: Ali's names its Telegram account, the survivor's now");
        $spec = FakeProvider::lastUpdate('web_1');
        self::assertSame([7301, '7301 | ali'], [$spec->telegramId, $spec->comment]);
        self::assertSame([$sara->id, $sara->id], [$bought->refresh()->user_id, $kept->refresh()->user_id]);

        // The other way round: the older account holds the Telegram account, the newer's services were the website's.
        FakeProvider::$updated = [];
        Carbon::setTestNow('2026-09-03 10:00:00');
        $web = $this->webCustomer(['email' => null, 'password_hash' => null, 'google_sub' => 'sara-google']);
        $this->mirrored($this->subscription($web, $plan, $server, 'web_2'));
        $this->merger->merge($web, $sara->refresh(), AccountMerger::BY_CUSTOMER);
        self::assertSame(['web_2'], FakeProvider::updatedNames());
        self::assertSame('7301 | ali', FakeProvider::lastUpdate('web_2')->comment);
    }

    public function testAPanelThatFailsTheRelabelIsLoggedAndTheMergeStands(): void
    {
        $logs = $this->logs();
        $server = $this->sellingServer();
        Carbon::setTestNow('2026-09-01 10:00:00');
        $ali = $this->customer(['telegram_id' => 7401, 'username' => 'ali']);
        Carbon::setTestNow('2026-09-02 10:00:00');
        $sara = $this->webCustomer();
        $service = $this->mirrored($this->subscription($sara, $this->plan([], $server), $server, 'web_1'));
        FakeProvider::$down = [$server->id];

        $survivor = $this->merger->merge($sara, $ali, AccountMerger::BY_CUSTOMER);

        self::assertSame([$ali->id, $ali->id], [$survivor->id, $service->refresh()->user_id]);
        self::assertSame([], FakeProvider::$updated);
        self::assertTrue($logs->hasWarningThatContains('does not name them yet'));
    }

    public function testTheMergesTheRulesRefuseChangeNothing(): void
    {
        $ali = $this->customer(['telegram_id' => 7201]);
        $other = $this->customer(['telegram_id' => 7202]);
        $sara = $this->webCustomer(['google_sub' => 'sara-google']);
        $leila = $this->webCustomer(['email' => 'leila@example.com', 'google_sub' => 'leila-google']);
        $banned = $this->webCustomer(['email' => 'banned@example.com', 'status' => UserStatus::Banned]);

        self::assertSame(AccountRefusedException::SAME_ACCOUNT, $this->refusal($ali, $ali));
        self::assertSame(AccountRefusedException::BANNED, $this->refusal($ali, $banned));
        self::assertSame('هر کدام از دو حساب تلگرام جداگانه دارد؛ اول آن را از یکی از حساب‌ها جدا کنید.', $this->refusal($ali, $other));
        self::assertSame('هر کدام از دو حساب گوگل و ایمیل جداگانه دارد؛ اول آن را از یکی از حساب‌ها جدا کنید.', $this->refusal($sara, $leila));

        $agent = $this->agent(overrides: ['telegram_id' => 7203]);
        $levelled = $this->webCustomer(['email' => 'levelled@example.com', 'agency_level_id' => $agent->agency_level_id]);
        self::assertSame(AccountRefusedException::BOTH_AGENTS, $this->refusal($agent, $levelled), 'a level each');
        $this->service(AgencyActions::class)->revoke($agent, null);
        self::assertSame(AccountRefusedException::BOTH_AGENTS, $this->refusal($agent->refresh(), $levelled), 'a bot of their own, and a level');

        self::assertSame(7, User::query()->count(), 'nothing merged');
        self::assertSame(0, AccountMerge::query()->count());
        self::assertSame(1, Bot::query()->where('user_id', $agent->id)->count());
    }

    /** A pinned broadcast the bot admin sends to everyone, worked through: a pin in each chat it reached. */
    private function broadcast(User $admin): Broadcast
    {
        $broadcasts = $this->service(BroadcastService::class);
        $run = $broadcasts->start($admin, ['message_id' => 5, 'mode' => BroadcastMode::Copy, 'audience' => Audience::ALL, 'pin' => true], null);
        $broadcasts->process($run, 50);

        return $run;
    }

    /** What the merge of the two is refused with, from either side. */
    private function refusal(User $a, User $b): string
    {
        $words = [];
        foreach ([[$a, $b], [$b, $a]] as [$asking, $other]) {
            try {
                $this->merger->merge($asking, $other, AccountMerger::BY_CUSTOMER);
                self::fail('The merge was not refused.');
            } catch (AccountRefusedException $e) {
                $words[] = $e->getMessage();
            }
        }
        self::assertSame($words[0], $words[1], 'the same from either side');

        return $words[0];
    }
}
