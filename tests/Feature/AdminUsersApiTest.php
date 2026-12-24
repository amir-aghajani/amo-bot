<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Page;
use App\Modules\Bots\CurrentBot;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Services\UserActions;
use App\Modules\Users\Services\WalletService;
use Tests\HttpTestCase;

/**
 * The users table: identifiers kept apart, counts and balance, one search box (name, handle, Telegram id, phone, id), the
 * filters, paging, banning and the admin role, and the wallet's ledger and manual adjustments.
 */
final class AdminUsersApiTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testRowsAreTheBotsCustomersWithTheirCountsNewestFirst(): void
    {
        $ali = $this->wallet($this->customer(['telegram_id' => 1001, 'username' => 'ali_r', 'phone' => '+989120000001']), '50000.00');
        $sara = $this->customer(['telegram_id' => 1002, 'first_name' => 'Sara', 'status' => UserStatus::Banned]);
        $nameless = $this->customer(['telegram_id' => 1003, 'first_name' => null]);
        // One order and two subscriptions (one active, one expired) for the counts.
        $server = $this->fakeServer();
        $plan = $this->plan();
        $this->purchaseOrder($ali, $plan, $server, ['status' => OrderStatus::Fulfilled]);
        $this->subscription($ali, $plan, $server, 'USER_1');
        $this->subscription($ali, $plan, $server, 'USER_2', ['status' => SubscriptionStatus::Expired]);

        $response = $this->get('/api/admin/users');

        self::assertSame(200, $response->getStatusCode());
        $data = $this->decode($response);
        self::assertSame([$nameless->id, $sara->id, $ali->id], array_column($data['users'], 'id'), 'newest first');
        self::assertSame([null, 'Sara', 'Ali'], array_column($data['users'], 'name'), 'an account that shows no name has none — never its handle or id in its place');
        self::assertSame(['page' => 1, 'per_page' => Page::PER_PAGE, 'total' => 3, 'last_page' => 1, 'sort' => 'joined', 'dir' => 'desc'], $data['meta']);

        $row = $data['users'][2];
        self::assertSame($ali->id, $row['id']);
        self::assertSame('ali_r', $row['username']);
        self::assertSame(1001, $row['telegram_id']);
        self::assertSame('+989120000001', $row['phone']);
        self::assertSame('active', $row['status']);
        self::assertSame('customer', $row['role']);
        self::assertSame('50000.00', $row['balance']);
        self::assertSame(['orders' => 1, 'subscriptions' => 2, 'active_subscriptions' => 1], $row['counts']);
        self::assertNotNull($row['created_at']);

        self::assertSame('banned', $data['users'][1]['status']);
    }

    public function testSearchFindsByNameHandlePhoneAndIds(): void
    {
        $ali = $this->customer(['telegram_id' => 777001, 'first_name' => 'علی', 'last_name' => 'رضایی', 'username' => 'ali_r', 'phone' => '+989120000001']);
        $this->customer(['telegram_id' => 777002, 'first_name' => 'Sara', 'username' => 'sara_k', 'phone' => '+989350000002']);

        $names = fn(string $term): array => array_column($this->decode($this->get('/api/admin/users?search=' . rawurlencode($term)))['users'], 'name');

        self::assertSame(['علی رضایی'], $names('رضا'));
        self::assertSame(['علی رضایی'], $names('@ali'), 'a pasted handle');
        self::assertSame(['Sara'], $names('+98935'), 'a phone prefix');
        self::assertSame(['علی رضایی'], $names('9120'), 'four digits are a piece of a phone number');
        self::assertSame(['Sara'], $names('09350000002'), 'a number as Iranians write it, the «+98…» kept found by it');
        self::assertSame(['Sara'], $names('0935 000 0002'), 'spaces and all');
        self::assertSame(['Sara'], $names('+98 935-000-0002'));
        self::assertSame(['Sara'], $names('00989350000002'), 'or dialled from abroad');
        self::assertSame([], $names('912'), 'three are an id, and none is ours');
        self::assertSame(['علی رضایی'], $names('0001'), 'a number\'s end, zeros and all');
        self::assertSame([], $names('0912'), 'a local start of three digits is no piece of every 912… number');
        self::assertSame(['Sara'], $names('777002'), 'a Telegram id');
        self::assertSame(['علی رضایی'], $names('۷۷۷۰۰۱'), 'Persian digits too');
        self::assertSame(['علی رضایی'], $names((string) $ali->id), 'or our own id');
        self::assertSame([], $names('nobody'));
    }

    public function testAHashAndANumberIsTheCustomerNumberedSoAlone(): void
    {
        $ali = $this->customer(['telegram_id' => 777001, 'first_name' => 'Ali']);
        // Her Telegram id is Ali's number.
        $this->customer(['telegram_id' => $ali->id, 'first_name' => 'Sara']);

        $names = fn(string $term): array => array_column($this->decode($this->get('/api/admin/users?search=' . rawurlencode($term)))['users'], 'name');

        self::assertSame(['Sara', 'Ali'], $names((string) $ali->id), 'a bare number: our id or a Telegram id');
        self::assertSame(['Ali'], $names("#{$ali->id}"), '«#n»: the customer numbered n, as every list takes it');
        self::assertSame([], $names('#999999'));
    }

    public function testTheStatusFilterAndPagingNarrowTheList(): void
    {
        foreach (range(1, 30) as $i) {
            $this->customer(['telegram_id' => 5000 + $i, 'first_name' => "U{$i}", 'status' => $i % 10 === 0 ? UserStatus::Banned : UserStatus::Active]);
        }

        $banned = $this->decode($this->get('/api/admin/users?status=banned'));
        self::assertSame(['U30', 'U20', 'U10'], array_column($banned['users'], 'name'));
        self::assertSame(3, $banned['meta']['total']);

        $page1 = $this->decode($this->get('/api/admin/users'));
        self::assertCount(Page::PER_PAGE, $page1['users']);
        self::assertSame(['page' => 1, 'per_page' => 25, 'total' => 30, 'last_page' => 2, 'sort' => 'joined', 'dir' => 'desc'], $page1['meta']);

        $page2 = $this->decode($this->get('/api/admin/users?page=2'));
        self::assertCount(5, $page2['users']);
        self::assertSame('U1', end($page2['users'])['name'], 'the oldest customer closes the list');

        $beyond = $this->decode($this->get('/api/admin/users?page=9'));
        self::assertSame(2, $beyond['meta']['page'], 'a page past the end lands on the last one');
        self::assertSame(30, $this->decode($this->unchecked()->get('/api/admin/users?status=nonsense'))['meta']['total'], 'an unknown status filters nothing');
    }

    public function testACustomerCanBeBannedAndReinstated(): void
    {
        $ali = $this->customer(['telegram_id' => 1001]);

        $banned = $this->patchJson("/api/admin/users/{$ali->id}", ['status' => 'banned']);
        self::assertSame(200, $banned->getStatusCode(), (string) $banned->getBody());
        $row = $this->decode($banned)['user'];
        self::assertSame('banned', $row['status']);
        self::assertSame(['orders' => 0, 'subscriptions' => 0, 'active_subscriptions' => 0], $row['counts'], 'the row comes back complete');
        self::assertTrue($ali->refresh()->isBanned());

        $active = $this->patchJson("/api/admin/users/{$ali->id}", ['status' => 'active']);
        self::assertSame('active', $this->decode($active)['user']['status']);

        $bad = $this->unchecked()->patchJson("/api/admin/users/{$ali->id}", ['status' => 'frozen']);
        self::assertSame(422, $bad->getStatusCode());
        self::assertArrayHasKey('status', $this->decode($bad)['errors']);

        self::assertSame(404, $this->patchJson('/api/admin/users/999999', ['status' => 'banned'])->getStatusCode());
    }

    public function testSupportSendsACustomerAMessageAndHearsWhatCameOfIt(): void
    {
        $this->telegram();
        $ali = $this->customer(['telegram_id' => 1001]);

        $sent = $this->postJson("/api/admin/users/{$ali->id}/message", ['text' => "  سلام\r\nسرویس شما فعال شد.  "]);
        self::assertSame(200, $sent->getStatusCode(), (string) $sent->getBody());
        self::assertSame(['delivery' => 'told'], $this->decode($sent));
        self::assertSame(["📩 پیام از طرف پشتیبانی:\n\nسلام\nسرویس شما فعال شد."], $this->telegram()->sentTo(1001), 'trimmed, its line breaks kept');
        $this->telegram()->reset();
        $this->postJson("/api/admin/users/{$ali->id}/message", ['text' => "سلام\rخداحافظ"]);
        self::assertSame(["📩 پیام از طرف پشتیبانی:\n\nسلام\nخداحافظ"], $this->telegram()->sentTo(1001), 'an old Mac\'s line break is one too');

        foreach (['', str_repeat('ا', UserActions::MESSAGE_MAX + 1)] as $text) {
            $refused = $this->unchecked()->postJson("/api/admin/users/{$ali->id}/message", ['text' => $text]);
            self::assertSame(422, $refused->getStatusCode());
            self::assertArrayHasKey('text', $this->decode($refused)['errors']);
        }
        $blank = $this->postJson("/api/admin/users/{$ali->id}/message", ['text' => '   ']);
        self::assertSame(['متن پیام را بنویسید.'], $this->decode($blank)['errors']['text'], 'blank once trimmed');
        self::assertCount(1, $this->telegram()->sentTo(1001), 'none of them sent');

        // No Telegram, no email: nothing could go — but it is kept on their website.
        $web = $this->customer(['telegram_id' => null, 'first_name' => 'Web']);
        self::assertSame(['delivery' => 'no_telegram'], $this->decode($this->postJson("/api/admin/users/{$web->id}/message", ['text' => 'سلام'])));
        self::assertSame(1, Notification::query()->where('user_id', $web->id)->count());
    }

    public function testACustomerIsExcusedFromThePhoneRuleAndHeldToItAgain(): void
    {
        $ali = $this->customer(['telegram_id' => 1001]);
        self::assertFalse($this->decode($this->get("/api/admin/users/{$ali->id}"))['user']['phone_exempt'], 'held to it, as everyone');

        $excused = $this->putJson("/api/admin/users/{$ali->id}/phone-exempt", ['phone_exempt' => true]);
        self::assertSame(200, $excused->getStatusCode(), (string) $excused->getBody());
        self::assertTrue($this->decode($excused)['user']['phone_exempt']);
        self::assertTrue($ali->refresh()->phone_exempt);

        self::assertFalse($this->decode($this->unchecked()->putJson("/api/admin/users/{$ali->id}/phone-exempt", ['phone_exempt' => 'false']))['user']['phone_exempt'], '"false" is off, never a truthy string');
        $bad = $this->unchecked()->putJson("/api/admin/users/{$ali->id}/phone-exempt", ['phone_exempt' => 'maybe']);
        self::assertSame(422, $bad->getStatusCode());
        self::assertArrayHasKey('phone_exempt', $this->decode($bad)['errors']);
        self::assertFalse($ali->refresh()->phone_exempt);

        // An agent's panel excuses customers of their own shop.
        $bot = $this->agentBot();
        $customer = CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => 1002]));
        $this->loginAsAgent($bot);
        self::assertTrue($this->decode($this->putJson("/api/agent/users/{$customer->id}/phone-exempt", ['phone_exempt' => true]))['user']['phone_exempt']);
    }

    public function testANumberThePhoneRuleDoesNotTakeNowIsSaidOnTheRow(): void
    {
        $sam = $this->customer(['telegram_id' => 1001, 'phone' => '+14155550101']);
        $this->customer(['telegram_id' => 1002, 'phone' => '+989120000000']);
        $this->customer(['telegram_id' => 1003]);
        $refused = fn(): array => array_column($this->decode($this->get('/api/admin/users'))['users'], 'phone_refused', 'telegram_id');
        self::assertSame([1003 => false, 1002 => false, 1001 => false], $refused(), 'no rule, any number');

        $this->botSettings('general', ['phone_required' => true, 'phone_iran_only' => true]);
        self::assertSame([1003 => false, 1002 => false, 1001 => true], $refused(), 'one with no number is asked for one, not for another');

        $excused = $this->putJson("/api/admin/users/{$sam->id}/phone-exempt", ['phone_exempt' => true]);
        self::assertFalse($this->decode($excused)['user']['phone_refused'], 'excused, never asked');
    }

    public function testTheBotsAdminRoleIsGivenAndTakenFromTheTable(): void
    {
        $ali = $this->customer(['telegram_id' => 1001]);

        $promoted = $this->putJson("/api/admin/users/{$ali->id}/role", ['role' => 'admin']);
        self::assertSame(200, $promoted->getStatusCode(), (string) $promoted->getBody());
        self::assertSame('admin', $this->decode($promoted)['user']['role']);
        self::assertTrue($ali->refresh()->isAdmin());

        $demoted = $this->putJson("/api/admin/users/{$ali->id}/role", ['role' => 'customer']);
        self::assertSame('customer', $this->decode($demoted)['user']['role']);

        $bad = $this->unchecked()->putJson("/api/admin/users/{$ali->id}/role", ['role' => 'owner']);
        self::assertSame(422, $bad->getStatusCode());
        self::assertArrayHasKey('role', $this->decode($bad)['errors']);
        self::assertFalse($ali->refresh()->isAdmin());

        // The role is its own address: a status change carries none, and changes nothing but the status.
        $refused = $this->unchecked()->patchJson("/api/admin/users/{$ali->id}", ['role' => 'admin']);
        self::assertSame(['status'], array_keys($this->decode($refused)['errors']));
        self::assertFalse($ali->refresh()->isAdmin());
        self::assertSame(422, $this->unchecked()->patchJson("/api/admin/users/{$ali->id}", [])->getStatusCode());

        // An agent's panel gives the role in their own shop.
        $bot = $this->agentBot();
        $customer = CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => 1002]));
        $this->loginAsAgent($bot);
        self::assertSame('admin', $this->decode($this->putJson("/api/agent/users/{$customer->id}/role", ['role' => 'admin']))['user']['role']);
        self::assertSame(404, $this->putJson("/api/agent/users/{$ali->id}/role", ['role' => 'admin'])->getStatusCode(), "the main shop's customer is not theirs");
    }

    /**
     * What one of the shop's admins may not decide from the bot's management the owner decides on the panel: the role of
     * a Telegram account linked as the owner, and a ban on it or on an agent's own account in their bot.
     */
    public function testThePanelDecidesTheOwnersAccountsAndAnAgentsOwnAccount(): void
    {
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $linked = $this->customer(['telegram_id' => 7001, 'first_name' => 'Amir']);
        $this->linkOwner(7001);

        $set = $this->putJson("/api/admin/users/{$linked->id}/role", ['role' => 'admin']);
        self::assertSame([200, 'admin'], [$set->getStatusCode(), $this->decode($set)['user']['role']], 'the role of the owner\'s linked account');
        $taken = $this->putJson("/api/admin/users/{$linked->id}/role", ['role' => 'customer']);
        self::assertSame([200, UserRole::Customer], [$taken->getStatusCode(), $linked->refresh()->role]);
        self::assertSame(200, $this->patchJson("/api/admin/users/{$linked->id}", ['status' => 'banned'])->getStatusCode());
        self::assertSame(UserStatus::Banned, $linked->refresh()->status, 'and a ban on it');

        $bot = $this->agentBot();
        $agents = CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => self::AGENT_TELEGRAM_ID]));
        $this->openShop($bot);
        self::assertSame(200, $this->patchJson("/api/admin/users/{$agents->id}", ['status' => 'banned'])->getStatusCode());
        self::assertSame(UserStatus::Banned, CurrentBot::run($bot, static fn(): UserStatus => $agents->refresh()->status), 'an agent\'s own account in their bot, the owner working that shop');
    }

    public function testTheTableNarrowsToTheBotsAdmins(): void
    {
        $this->customer(['telegram_id' => 1001, 'first_name' => 'Ali']);
        $this->admin(['telegram_id' => 1002, 'first_name' => 'Sara']);

        self::assertSame(['Sara'], array_column($this->decode($this->get('/api/admin/users?role=admin'))['users'], 'name'));
        self::assertSame(['Ali'], array_column($this->decode($this->get('/api/admin/users?role=customer'))['users'], 'name'));
        self::assertSame(2, $this->decode($this->unchecked()->get('/api/admin/users?role=owner'))['meta']['total'], 'an unknown role filters nothing');
    }

    public function testTheWalletCanBeReadAndAdjustedFromTheTable(): void
    {
        $ali = $this->customer(['telegram_id' => 1001]);
        $this->service(WalletService::class)->credit($ali, 20000, 'هدیه');

        $wallet = $this->decode($this->get("/api/admin/users/{$ali->id}/wallet"));
        self::assertSame('20000.00', $wallet['user']['balance']);
        self::assertCount(1, $wallet['transactions']);
        self::assertSame(['type' => 'credit', 'amount' => '20000.00', 'balance_after' => '20000.00', 'description' => 'هدیه', 'reviewer' => null], array_intersect_key($wallet['transactions'][0], array_flip(['type', 'amount', 'balance_after', 'description', 'reviewer'])), 'a line the shop wrote itself is nobody\'s');

        $logs = $this->logs();
        $credited = $this->postJson("/api/admin/users/{$ali->id}/wallet", ['type' => 'credit', 'amount' => '۵۰٬۰۰۰', 'description' => 'جبران قطعی']);
        self::assertSame(201, $credited->getStatusCode(), (string) $credited->getBody());
        $data = $this->decode($credited);
        self::assertTrue($logs->hasInfoThatContains("A credit of 50000.00 on the wallet of customer #{$ali->id} by " . self::ADMIN_USERNAME . " (line #{$data['transaction']['id']})"), 'logged with who did it, as every decision about an account');
        self::assertSame('70000.00', $data['user']['balance']);
        self::assertSame('جبران قطعی', $data['transaction']['description']);
        self::assertSame('70000.00', $data['transaction']['balance_after']);
        self::assertSame(self::ADMIN_USERNAME, $data['transaction']['reviewer'], 'a line written by hand keeps who wrote it');
        self::assertSame(['جبران قطعی', 'هدیه'], array_column($data['transactions'], 'description'), 'the ledger comes back, newest first');

        $debited = $this->postJson("/api/admin/users/{$ali->id}/wallet", ['type' => 'debit', 'amount' => 10000]);
        self::assertSame('60000.00', $this->decode($debited)['user']['balance']);
        self::assertSame(WalletService::LINE_DEBIT_BY_SUPPORT, $this->decode($debited)['transaction']['description'], 'a note is written when none is given');

        // Past the balance: a debt, an ordinary customer's too — its line says what it left.
        $debt = $this->decode($this->postJson("/api/admin/users/{$ali->id}/wallet", ['type' => 'debit', 'amount' => 100000, 'description' => 'اصلاح اشتباه']));
        self::assertSame(['-40000.00', '-40000.00', '100000.00'], [$debt['user']['balance'], $debt['transaction']['balance_after'], $debt['transaction']['amount']]);
        self::assertSame('-40000.00', $ali->balance());

        $fraction = $this->postJson("/api/admin/users/{$ali->id}/wallet", ['type' => 'credit', 'amount' => '1000.50']);
        self::assertSame(['amount'], array_keys($this->decode($fraction)['errors'] ?? []), 'Toman has no fraction: the bot would round it away');
        self::assertSame('-40000.00', $ali->balance());

        $bad = $this->unchecked()->postJson("/api/admin/users/{$ali->id}/wallet", ['type' => 'gift', 'amount' => '-5', 'description' => str_repeat('x', 200)]);
        self::assertSame(422, $bad->getStatusCode());
        self::assertSame(['type', 'amount', 'description'], array_keys($this->decode($bad)['errors']));

        self::assertSame(404, $this->get('/api/admin/users/999999/wallet')->getStatusCode());
    }

    /**
     * A debit by hand may leave anyone a debt, down to a billion Toman exactly; past that it is refused with the balance
     * as a debt, nothing moved. A credit then lands onto the debt, paying it off first.
     */
    public function testADebitByHandLeavesADebtNoDeeperThanABillion(): void
    {
        $ali = $this->customer(['telegram_id' => 1001]);

        $deepest = $this->postJson("/api/admin/users/{$ali->id}/wallet", ['type' => 'debit', 'amount' => UserActions::DEBT_MAX]);
        self::assertSame(201, $deepest->getStatusCode(), (string) $deepest->getBody());
        self::assertSame(['-1000000000.00', '-1000000000.00'], [$this->decode($deepest)['user']['balance'], $this->decode($deepest)['transaction']['balance_after']], 'as deep as the most');

        $this->assertRefusedUnder('amount', 'بدهی کاربر از ۱٬۰۰۰٬۰۰۰٬۰۰۰ تومان بیشتر نمی‌شود؛ موجودی فعلی: ۱٬۰۰۰٬۰۰۰٬۰۰۰ تومان بدهی.', $this->postJson("/api/admin/users/{$ali->id}/wallet", ['type' => 'debit', 'amount' => 1]));
        self::assertSame(['-1000000000.00', 1], [$ali->balance(), WalletTransaction::query()->where('user_id', $ali->id)->count()], 'nothing moved');

        $credited = $this->decode($this->postJson("/api/admin/users/{$ali->id}/wallet", ['type' => 'credit', 'amount' => 50000]));
        self::assertSame('-999950000.00', $credited['user']['balance'], 'a credit pays the debt off first');
    }

    /** An agent's wallet is debited by hand past their credit: a debt their buying cannot spend from. */
    public function testAnAgentIsDebitedByHandPastTheirCredit(): void
    {
        $reza = $this->wallet($this->agent(credit: '100000', overrides: ['telegram_id' => 1002]), '20000');
        self::assertTrue($this->decode($this->get("/api/admin/users/{$reza->id}"))['wallet_adjustable'], "the panel changes an agent's wallet, as the website does not");

        $debited = $this->postJson("/api/admin/users/{$reza->id}/wallet", ['type' => 'debit', 'amount' => 300000]);

        self::assertSame(201, $debited->getStatusCode(), (string) $debited->getBody());
        self::assertSame(['-280000.00', '-180000.00'], [$reza->balance(), $reza->spendable()], 'past the credit: nothing to spend');
    }

    /** Who of the shop's admins wrote each line by hand, by their account's name — read once for the whole ledger. */
    public function testEachAdminsLineCarriesTheirNameReadOnceForTheLedger(): void
    {
        $ali = $this->customer(['telegram_id' => 1001]);
        $this->admin(['telegram_id' => 7101, 'first_name' => 'Reza', 'last_name' => null]);
        $sara = $this->admin(['telegram_id' => 7102, 'username' => 'sara', 'first_name' => 'Sara', 'last_name' => 'Ahmadi']);
        $wallet = $this->service(WalletService::class);
        $wallet->credit($ali, 20000, 'هدیه');
        $wallet->credit($ali, 5000, 'جبران', 'tg:7101');
        $wallet->credit($ali, 5000, 'جبران', "user#{$sara->id}");
        $wallet->credit($ali, 5000, 'جبران', self::ADMIN_USERNAME);
        $this->db()->enableQueryLog();
        try {
            $lines = $this->decode($this->get("/api/admin/users/{$ali->id}/wallet"))['transactions'];
            $named = array_filter(array_column($this->db()->getQueryLog(), 'query'), static fn(string $query): bool => str_contains($query, '"telegram_id" in'));
        } finally {
            $this->db()->disableQueryLog();
            $this->db()->flushQueryLog();
        }

        self::assertSame([null, 'Sara Ahmadi', 'Reza', null], array_column($lines, 'reviewer_name'), "the admins' names; none for the owner or a line the shop wrote");
        self::assertCount(1, $named, 'one query for the names of every line');

        $written = $this->decode($this->postJson("/api/admin/users/{$ali->id}/wallet", ['type' => 'credit', 'amount' => 1000]))['transaction'];
        self::assertSame([self::ADMIN_USERNAME, null], [$written['reviewer'], $written['reviewer_name']], 'a line just written, as the ledger shows it');
    }
}
