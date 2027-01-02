<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Core\Database\Lease;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Subscriptions\DTO\KeptMove;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServerFreezes;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Screens;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;
use Tests\Fakes\FakeQuotalessDriver;
use Tests\Feature\Metering\MeteredServices;

/**
 * «📡 اشتراک‌ها» in the bot's management (Telegram\Admin\Sections\Sales): a service synced, switched off with a note typed
 * for the customer and on again; extended, a preset and an amount typed; moved to another server — on without a
 * previous server that does not answer —, several at once; handed to another customer; deleted, from the shop alone
 * when its panel does not answer; and the list narrowed by server — each through the panel's own routes, a shop's
 * admin's as the owner's, their own service (in an agent's shop they work too) read again and its link copied alone.
 */
final class SalesSubscriptionsTest extends BotTestCase
{
    use MeteredServices;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->fakePanel();
        $this->withoutQr();
        $this->ali = $this->customer(['first_name' => 'Ali', 'username' => 'ali_r']);
        $this->server = $this->fakeServer();
        $this->plan = $this->plan();
    }

    public function testAServiceWhoseTrafficRanOutSaysSoWhereItEnds(): void
    {
        $this->owner();
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1', ['traffic_limit_bytes' => 1_000, 'download_bytes' => 1_000]);

        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        self::assertStringContainsString('پایان: <b>' . Messages::expiry($service->expires_at, (int) $service->duration_hours, depleted: true) . '</b>', $this->said()[0], 'as the customer\'s own card says it');
        self::assertStringContainsString('(حجم تمام شده)', $this->said()[0]);
    }

    public function testAFrozenServicesLineSaysWhatIsLeftOfItAsARunningOnesDoes(): void
    {
        $this->owner();
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1');
        $line = function (): string {
            $this->send($this->tap(Nav::to('sb'), chat: 7001));
            $lines = array_filter($this->buttonLabels($this->buttonsCall()), static fn(string $label): bool => str_contains($label, 'ali_r_1'));

            return (string) strstr(array_values($lines)[0] ?? self::fail('not listed'), 'ali_r_1');
        };
        $running = $line();
        self::assertStringContainsString('روز مانده', $running);
        $service->forceFill(['status' => SubscriptionStatus::Frozen, 'frozen_at' => now()])->save();
        self::assertSame($running, $line());
    }

    public function testAServiceIsSyncedSwitchedOffWithANoteAndOnAgain(): void
    {
        $this->owner();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));

        $this->send($this->tap(Nav::to('sb'), chat: 7001));
        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        self::assertStringContainsString('<code>https://fake.test/sub/ali_r_1</code>', $this->said()[0], 'the link, copied at a tap');
        self::assertContains(Nav::to('sbv', 'sy', $service->id), $this->callbacks(0));

        $this->send($this->tap(Nav::to('sbv', 'sy', $service->id), chat: 7001));
        self::assertStringContainsString('از پنل به‌روز شد', (string) $this->popup());
        self::assertNotNull($service->refresh()->last_synced_at, 'read from its panel');

        $this->send($this->tap(Nav::to('sbv', 'di', $service->id), chat: 7001));
        self::assertStringContainsString('غیرفعال شود؟', $this->said()[0], 'asked first');
        $this->send($this->tap(Nav::to('sbv', 'din', $service->id), chat: 7001));
        $this->send($this->message('استفاده خارج از قوانین', chat: 7001));
        self::assertSame(SubscriptionStatus::Disabled, $service->refresh()->status, 'switched off through the panel\'s route');
        self::assertContains(Nav::to('sbv', 'en', $service->id), $this->callbacks($this->windowCall()));

        $this->send($this->tap(Nav::to('sbv', 'en', $service->id), chat: 7001));
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
        self::assertStringContainsString('دوباره فعال شد', (string) $this->popup());
    }

    public function testAnAdminExtendsAService(): void
    {
        $this->staff();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));
        $ends = $service->expires_at;

        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7100));
        self::assertContains(Nav::to('sbe', 'new', $service->id), $this->callbacks(0), 'no grant asked');

        $this->send($this->tap(Nav::to('sbe', 'new', $service->id), chat: 7100));
        self::assertNotContains(Nav::to('sbe', 'go', $service->id), $this->callbacks(0), 'nothing to give yet');
        $this->send($this->tap(Nav::to('sbe', 'd', $service->id, 7), chat: 7100));
        self::assertContains('● ۷ روز', $this->buttonLabels(0), 'the preset picked');
        $this->send($this->tap(Nav::to('sbe', 'gt', $service->id), chat: 7100));
        $this->send($this->message('۵ گیگ', chat: 7100));
        self::assertStringContainsString('۵ گیگابایت', implode("\n", $this->said()));

        $this->send($this->tap(Nav::to('sbe', 'go', $service->id), chat: 7100));
        $service->refresh();
        self::assertSame($ends?->copy()->addDays(7)->getTimestamp(), $service->expires_at?->getTimestamp(), 'extended through the panel\'s route');
        self::assertSame(35 * Traffic::GIGABYTE, (int) $service->traffic_limit_bytes);
        self::assertStringContainsString('زمان و حجم به سرویس', (string) $this->popup());

        // The same yes again (a second tap, an old window): the draft went with the first, so nothing is added twice.
        $this->send($this->tap(Nav::to('sbe', 'go', $service->id), chat: 7100));
        $service->refresh();
        self::assertSame($ends?->copy()->addDays(7)->getTimestamp(), $service->expires_at?->getTimestamp(), 'extended once');
        self::assertSame(35 * Traffic::GIGABYTE, (int) $service->traffic_limit_bytes);
        self::assertNotNull($this->popup(), 'refused, in the panel\'s words');
    }

    public function testAFractionOfAGigabyteIsTypedWithItsUnitAsTheCardSaysIt(): void
    {
        $this->staff();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));
        $limit = (int) $service->traffic_limit_bytes;
        $last = fn(): string => (string) (array_slice($this->said(), -1)[0] ?? '');

        $this->send($this->tap(Nav::to('sbe', 'new', $service->id), chat: 7100));
        foreach (['۱٫۵ گیگ' => '۱٫۵ گیگابایت', '2.5GB' => '۲٫۵ گیگابایت', '۰/۵ گیگابایت' => '۰٫۵ گیگابایت', '۳ گیگ' => '۳ گیگابایت', "۰٫۷۵ گ\u{064A}گ" => '۰٫۷۵ گیگابایت', '۱٫۲۵' => '۱٫۲۵ گیگابایت'] as $typed => $said) {
            $this->send($this->tap(Nav::to('sbe', 'gt', $service->id), chat: 7100));
            $this->send($this->message($typed, chat: 7100));
            self::assertStringContainsString($said, $last(), $typed);
        }
        $this->send($this->tap(Nav::to('sbe', 'gt', $service->id), chat: 7100));
        $this->send($this->message('یک و نیم گیگ', chat: 7100));
        self::assertStringContainsString('حجم را به گیگابایت بنویسید', $last(), 'words are no number');

        $this->send($this->tap(Nav::to('sbe', 'go', $service->id), chat: 7100));
        self::assertSame($limit + (int) (1.25 * Traffic::GIGABYTE), (int) $service->refresh()->traffic_limit_bytes, 'the last amount typed');
    }

    public function testAServiceMovesOnWithoutAPreviousServerThatDoesNotAnswer(): void
    {
        $this->owner();
        $target = $this->target();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));

        $this->send($this->tap(Nav::to('sbv', 'mv', $service->id), chat: 7001));
        self::assertContains(Nav::to('sbv', 'mvs', $service->id, $target->id), $this->callbacks(0));
        self::assertNotContains(Nav::to('sbv', 'mvs', $service->id, $this->server->id), $this->callbacks(0), 'not where it is');

        $this->send($this->tap(Nav::to('sbv', 'mvs', $service->id, $target->id), chat: 7001));
        self::assertStringContainsString('منتقل شود؟', $this->said()[0], 'asked first');

        FakeProvider::$down = [$this->server->id];
        $this->send($this->tap(Nav::to('sbv', 'mvg', $service->id, $target->id), chat: 7001));
        self::assertStringContainsString('بدون حذف از', $this->said()[0], 'the previous server\'s silence asks');
        self::assertSame($this->server->id, $service->refresh()->server_id, 'nothing moved unless the admin says so');

        $this->send($this->tap($this->marked(Nav::to('sbv', 'mvl', $service->id, $target->id)), chat: 7001));
        self::assertSame($target->id, $service->refresh()->server_id, 'moved through the panel\'s route');
        self::assertStringContainsString('منتقل شد', (string) $this->popup());
    }

    /** A move cut short, its server silent, and no third one: the service's own server is offered, and makes it anew. */
    public function testAServiceWhoseMoveWasCutShortMayBeMadeAnewWhereItIs(): void
    {
        $this->owner();
        $target = $this->target();
        $this->inbound($this->server, '1');
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));
        $move = new KeptMove($target->id, 'ali_r_1', 0, 0, null, null, null, 0, null, true);
        $service->forceFill(['moving' => $move->toArray()])->save();
        FakeProvider::$down = [$target->id];

        $this->send($this->tap(Nav::to('sbv', 'mv', $service->id), chat: 7001));
        self::assertContains(Nav::to('sbv', 'mvs', $service->id, $this->server->id), $this->callbacks(0));
        self::assertStringContainsString('همین‌جا دوباره ساخته شود', implode("\n", $this->said()), 'what picking it does');
        $this->send($this->tap(Nav::to('sbv', 'mvs', $service->id, $this->server->id), chat: 7001));
        $this->send($this->tap(Nav::to('sbv', 'mvg', $service->id, $this->server->id), chat: 7001));
        self::assertStringContainsString('روی همین سرور', $this->said()[0], 'the silent server asks');
        $this->send($this->tap($this->marked(Nav::to('sbv', 'mvl', $service->id, $this->server->id)), chat: 7001));

        self::assertSame([$this->server->id, null], [$service->refresh()->server_id, $service->getRawOriginal('moving')]);
        self::assertNotSame('ali_r_1', $service->remote_name);
    }

    public function testSeveralServicesMoveTogether(): void
    {
        $this->owner();
        $target = $this->target();
        $first = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));
        $second = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_2'));

        $this->send($this->tap(Nav::to('sb'), chat: 7001));
        self::assertContains(Nav::to('sbm'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('sbm'), chat: 7001));
        $this->send($this->tap(Nav::to('sbm', 'pa'), chat: 7001));
        self::assertStringContainsString('۲ سرویس انتخاب شده', $this->said()[0]);

        $this->send($this->tap(Nav::to('sbm', 'pick'), chat: 7001));
        self::assertContains(Nav::to('sbm', 'to', $target->id), $this->callbacks(0));
        $this->send($this->tap(Nav::to('sbm', 'to', $target->id), chat: 7001));
        self::assertStringContainsString('۲ سرویس به', $this->said()[0], 'asked first');

        $go = $this->marked(Nav::to('sbm', 'go', $target->id));
        $this->send($this->tap($go, chat: 7001));
        self::assertSame([$target->id, $target->id], [$first->refresh()->server_id, $second->refresh()->server_id], 'each moved through the panel\'s route');
        self::assertStringContainsString('منتقل شد: <b>۲ از ۲</b>', implode("\n", $this->said()));

        // The confirmation tapped again (a second tap, an old window): the move done stands, nothing sent again.
        $this->send($this->tap($go, chat: 7001));
        $screen = implode("\n", $this->said());
        self::assertStringContainsString('منتقل شد: <b>۲ از ۲</b>', $screen);
        self::assertStringNotContainsString('ناموفق', $screen);
        self::assertSame([$target->id, $target->id], [$first->refresh()->server_id, $second->refresh()->server_id]);

        $this->send($this->tap(Nav::to('sbm', 'end'), chat: 7001));
        self::assertContains(Nav::to('sbm'), $this->callbacks(0), 'back on the services list');
    }

    public function testServicesFrozenWithTheirServerAreMovedOffItTogether(): void
    {
        $this->owner();
        $target = $this->target();
        $first = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));
        $second = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_2'));
        $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_3', ['status' => SubscriptionStatus::Expired]);
        $freezes = $this->service(ServerFreezes::class);
        $freezes->freeze($this->server, ['notify' => false], $this->panelActor());
        $freezes->run(microtime(true) + 5, $this->server);

        $this->send($this->tap(Nav::to('sbm'), chat: 7001));
        self::assertStringContainsString('۲ سرویس فعال یا متوقف‌شده', $this->said()[0], 'the ended one is not among them');
        $this->send($this->tap(Nav::to('sbm', 'pa'), chat: 7001));
        $this->send($this->tap(Nav::to('sbm', 'to', $target->id), chat: 7001));
        $this->send($this->tap($this->marked(Nav::to('sbm', 'go', $target->id)), chat: 7001));

        self::assertStringContainsString('منتقل شد: <b>۲ از ۲</b>', implode("\n", $this->said()));
        foreach ([$first, $second] as $service) {
            self::assertSame([$target->id, SubscriptionStatus::Active], [$service->refresh()->server_id, $service->status], 'where it runs again');
        }
    }

    /** A service on a server selling fixed packages is not moved: it is not ticked, alone or with its page, and a tap says why. */
    public function testAServiceThatCannotBeMovedIsNotTicked(): void
    {
        $this->owner();
        $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));
        $registry = $this->service(ProviderRegistry::class);
        $registry->register(new FakePackageDriver());
        try {
            $kept = $this->subscription($this->ali, $this->plan, $this->fakeServer('فروشنده', ['driver' => FakePackageDriver::KEY]), 'ali_r_2');

            $this->send($this->tap(Nav::to('sbm'), chat: 7001));
            self::assertCount(1, array_filter($this->buttonLabels($this->buttonsCall()), static fn(string $label): bool => str_starts_with($label, '🔒 ali_r_2')), 'marked');
            $this->send($this->tap(Nav::to('sbm', 't', $kept->id), chat: 7001));
            self::assertSame(SubscriptionActions::PACKAGE_MOVE_FROM, $this->popup());
            $this->send($this->tap(Nav::to('sbm', 'pa'), chat: 7001));
            self::assertStringContainsString('۱ سرویس انتخاب شده', $this->said()[0], 'the page: the one that can be moved');
        } finally {
            $registry->unregister(FakePackageDriver::KEY);
        }
    }

    public function testAnAdminHandsAServiceToAnotherCustomer(): void
    {
        $this->staff();
        $sara = $this->customer(['telegram_id' => 5252, 'first_name' => 'Sara']);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));

        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7100));
        self::assertContains(Nav::to('sbv', 'tr', $service->id), $this->callbacks(0), 'no grant asked');
        $this->send($this->tap(Nav::to('sbv', 'tr', $service->id), chat: 7100));
        self::assertStringContainsString('شناسه عددی تلگرام مشتری جدید', $this->said()[0]);

        $this->send($this->message('sara', chat: 7100));
        self::assertStringContainsString('دوباره بفرستید', implode("\n", $this->said()), 'refused by the server\'s own look-up, the question still waiting');
        $this->send($this->message('52 52', chat: 7100));
        self::assertStringContainsString('دوباره بفرستید', implode("\n", $this->said()), 'two numbers, never 5252');
        self::assertStringNotContainsString('Sara', implode("\n", $this->said()));

        $this->send($this->message('۵۲۵۲', chat: 7100));
        self::assertStringContainsString('Sara', implode("\n", $this->said()), 'whom it names, before anything is sent');
        self::assertSame($this->ali->id, $service->refresh()->user_id);

        $this->send($this->tap(Nav::to('sbv', 'trg', $service->id, 5252), chat: 7100));
        self::assertSame($sara->id, $service->refresh()->user_id, 'handed over through the panel\'s route');
    }

    /**
     * A previous server left out goes without asking again, and one service's own trouble there (busy with another change)
     * is its own: the rest still move.
     */
    public function testABatchGoesOnPastAServiceThatIsBusyWithItsPreviousServerLeftOut(): void
    {
        $this->owner();
        $target = $this->target();
        [$first, $busy, $last] = array_map(fn(string $name): Subscription => $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, $name)), ['ali_r_1', 'ali_r_2', 'ali_r_3']);
        $this->send($this->tap(Nav::to('sbm'), chat: 7001));
        foreach ([$first, $busy, $last] as $service) {
            $this->send($this->tap(Nav::to('sbm', 't', $service->id), chat: 7001));
        }

        FakeProvider::$down = [$this->server->id];
        $this->send($this->tap(Nav::to('sbm', 'to', $target->id), chat: 7001));
        $this->send($this->tap($this->marked(Nav::to('sbm', 'go', $target->id)), chat: 7001));
        self::assertStringContainsString('این سرویس و ۲ سرویس دیگر همین سرور', $this->said()[0]);
        self::assertContains('🚫 لغو انتقال', $this->buttonLabels(0), 'the whole move, as the panel says it');

        self::assertNotNull(Lease::take($busy, 60), 'another change is working on it');
        $this->send($this->tap(Nav::to('sbm', 'yes', self::mark($first->id)), chat: 7001));
        self::assertSame([$target->id, $this->server->id, $target->id], [$first->refresh()->server_id, $busy->refresh()->server_id, $last->refresh()->server_id]);
        $screen = implode("\n", $this->said());
        self::assertStringContainsString('منتقل شد: <b>۲ از ۳</b>', $screen);
        self::assertStringNotContainsString('متوقف شد', $screen);
    }

    /** What the target cannot take of one service, its traffic limit or its meter, is its own with the previous server left out too. */
    public function testABatchLeavingASilentServerGoesOnPastTheServicesTheTargetCannotTake(): void
    {
        $this->owner();
        $registry = $this->service(ProviderRegistry::class);
        $registry->register(new FakeQuotalessDriver(switches: false));
        try {
            $target = $this->fakeServer('وایرگارد', ['driver' => FakeQuotalessDriver::KEY]);
            $unlimited = $this->plan(['name' => 'نامحدود', 'traffic_gb' => 0]);
            $first = $this->mirrored($this->subscription($this->ali, $unlimited, $this->server, 'ali_r_1'));
            $limited = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_2'));
            $metered = $this->meteredService($this->ali, $this->usagePlan(), $this->server, 'ali_r_3');
            $last = $this->mirrored($this->subscription($this->ali, $unlimited, $this->server, 'ali_r_4'));
            $services = [$first, $limited, $metered, $last];

            FakeProvider::$down = [$this->server->id];
            $this->startMoving($services, $target, chat: 7001);
            $this->send($this->tap(Nav::to('sbm', 'yes', self::mark($first->id)), chat: 7001));

            self::assertSame([$target->id, $this->server->id, $this->server->id, $target->id], array_map(static fn(Subscription $service): int => (int) $service->refresh()->server_id, $services));
            $screen = implode("\n", $this->said());
            self::assertStringContainsString('منتقل شد: <b>۲ از ۴</b>', $screen);
            self::assertStringContainsString(Fmt::e(ServerSelector::NO_QUOTA_MOVE), $screen);
            self::assertStringContainsString(Fmt::e(ServerSelector::USAGE_NO_SWITCH), $screen);
            self::assertStringNotContainsString('متوقف شد', $screen);
        } finally {
            $registry->unregister(FakeQuotalessDriver::KEY);
        }
    }

    /** An agent answers once the previous server is back: its client may not stay there, for this service nor for the next. */
    public function testAnAgentsBatchStopsAtAPreviousServerThatAnswersAgain(): void
    {
        $bot = $this->agentBot();
        $target = $this->target();
        $services = CurrentBot::run($bot, function (): array {
            $reza = $this->customer(['telegram_id' => 2001, 'first_name' => 'Reza']);
            $plan = $this->plan(['name' => 'پلن نماینده']);

            return array_map(fn(string $name): Subscription => $this->mirrored($this->subscription($reza, $plan, $this->server, $name)), ['reza_1', 'reza_2', 'reza_3']);
        });
        FakeProvider::$down = [$this->server->id];
        $this->startMoving($services, $target, self::AGENT_TELEGRAM_ID, $bot);

        FakeProvider::$down = [];
        Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES + 1));
        $this->sendTo($bot, $this->tap(Nav::to('sbm', 'yes', self::mark($services[0]->id)), chat: self::AGENT_TELEGRAM_ID));

        $screen = implode("\n", $this->said());
        self::assertSame(1, substr_count($screen, Fmt::e(sprintf(SubscriptionActions::LEAVE_REFUSED, 'آلمان'))), 'why, once');
        self::assertStringContainsString('متوقف شد', $screen);
        self::assertSame(array_fill(0, 3, $this->server->id), array_map(static fn(Subscription $service): int => (int) $service->refresh()->server_id, $services));
        self::assertSame([], FakeProvider::$created, 'no second client on the target');
    }

    public function testAServiceWhosePanelDoesNotAnswerIsDeletedFromTheShopAlone(): void
    {
        $this->owner();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));

        $this->send($this->tap(Nav::to('sbv', 'de', $service->id), chat: 7001));
        self::assertStringContainsString('این کار برگشت ندارد', $this->said()[0], 'asked first, in the panel\'s words');

        FakeProvider::$down = [$this->server->id];
        $this->send($this->tap($this->carrying(Nav::to('sbv', 'deg', $service->id, 0)), chat: 7001));
        self::assertStringContainsString('فقط از فروشگاه حذف شود؟', $this->said()[0]);
        self::assertTrue(Subscription::query()->whereKey($service->id)->exists(), 'nothing deleted unless the admin says so');

        $this->send($this->tap($this->carrying(Nav::to('sbv', 'dex', $service->id, 0)), chat: 7001));
        self::assertFalse(Subscription::query()->whereKey($service->id)->exists(), 'deleted through the panel\'s route');
        self::assertStringContainsString('باید خودتان حذفش کنید', (string) $this->popup());
        self::assertContains(Nav::to('sbm'), $this->callbacks($this->windowCall()), 'the services list');
    }

    public function testTheListIsNarrowedByServer(): void
    {
        $this->owner();
        $target = $this->target();
        $here = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1');
        $there = $this->subscription($this->ali, $this->plan, $target, 'ali_r_2');

        $this->send($this->tap(Nav::to('sbf'), chat: 7001));
        self::assertContains(Nav::to('sbf', 's', 'server', $target->id), $this->callbacks(0));
        $this->send($this->tap(Nav::to('sbf', 's', 'server', $target->id), chat: 7001));
        $this->send($this->tap(Nav::to('sb'), chat: 7001));
        self::assertStringContainsString('سرور: هلند', $this->said()[0]);
        self::assertContains(Nav::to('sbv', 'show', $there->id, 'from.sb'), $this->callbacks(0));
        self::assertNotContains(Nav::to('sbv', 'show', $here->id, 'from.sb'), $this->callbacks(0));
    }

    public function testTheListIsOrderedEveryWayThePanelOrdersIt(): void
    {
        $this->owner();
        $first = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1');
        $second = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_2');
        $third = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_3');
        $first->forceFill(['expires_at' => now()->addDays(20), 'download_bytes' => 5 * Traffic::GIGABYTE])->save();
        $second->forceFill(['expires_at' => now()->addDays(5), 'download_bytes' => 1 * Traffic::GIGABYTE])->save();
        $third->forceFill(['expires_at' => now()->addDays(40), 'download_bytes' => 9 * Traffic::GIGABYTE])->save();
        $rows = fn(): array => array_values(array_filter($this->callbacks($this->windowCall()), static fn(string $data): bool => str_starts_with($data, 'a:sbv:')));
        $ids = static fn(Subscription ...$services): array => array_map(static fn(Subscription $service): string => Nav::to('sbv', 'show', $service->id, 'from.sb'), $services);

        $this->send($this->tap(Nav::to('sbf'), chat: 7001));
        foreach (['created.asc', 'expires.asc', 'expires.desc', 'used.desc', 'used.asc'] as $order) {
            self::assertContains(Nav::to('sbf', 's', 'sort', $order), $this->callbacks(0), "the order {$order} offered");
        }

        $orders = [
            'created.asc' => $ids($first, $second, $third),
            'expires.asc' => $ids($second, $first, $third),
            'expires.desc' => $ids($third, $first, $second),
            'used.desc' => $ids($third, $first, $second),
            'used.asc' => $ids($second, $first, $third),
        ];
        foreach ($orders as $order => $expected) {
            $this->send($this->tap(Nav::to('sbf', 's', 'sort', $order), chat: 7001));
            self::assertContains(Words::CHIP . match ($order) {
                'created.asc' => 'قدیمی‌ترین',
                'expires.asc' => 'زودتر تمام می‌شود',
                'expires.desc' => 'دیرتر تمام می‌شود',
                'used.desc' => 'بیشترین مصرف',
                default => 'کمترین مصرف',
            }, $this->buttonLabels(0), 'the order in force marked');
            $this->send($this->tap(Nav::to('sb'), chat: 7001));
            self::assertSame($expected, $rows(), "listed {$order}");
            self::assertStringContainsString('ترتیب:', $this->said()[0], 'the order said in the header');
        }

        $this->send($this->tap(Nav::to('sbf', 's', 'sort', '_'), chat: 7001));
        $this->send($this->tap(Nav::to('sb'), chat: 7001));
        self::assertSame($ids($third, $second, $first), $rows(), 'the newest first again');
    }

    /** A config pasted after a sentence longer than the old 100-character cut is still found, here as in the panels. */
    public function testAConfigPastedAfterALongSentenceFindsItsService(): void
    {
        $this->owner();
        $this->server->update(['meta' => ['delivery' => 'configs']]);
        $vless = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de.example.com:443?type=tcp&security=reality#DE';
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1', ['subscription_url' => null, 'configs' => [$vless]]);
        $other = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_2', ['subscription_url' => null, 'configs' => ['vless://aaaaaaaa-1234-4abc-8def-0123456789ab@de.example.com:443#DE']]);
        $typed = 'سلام، این کانفیگ از دیروز عصر وصل نمی‌شود و هر چه برنامه را بستم و باز کردم فرقی نکرد، لطفا بررسی کنید چه شده است: ' . $vless;
        self::assertGreaterThan(100, mb_strpos($typed, 'vless://'), 'the config starts past the old cut');

        $this->send($this->tap(Nav::to('sb', 'search'), chat: 7001));
        $this->send($this->message($typed, chat: 7001));
        self::assertContains(Nav::to('sbv', 'show', $service->id, 'from.sb'), $this->callbacks($this->windowCall()), 'the services list');
        self::assertNotContains(Nav::to('sbv', 'show', $other->id, 'from.sb'), $this->callbacks($this->windowCall()));
        self::assertStringContainsString('🔎 «' . Fmt::cut($typed, 40) . '»', $this->said()[0], 'the header repeats only its start');

        $this->send($this->tap(Nav::to(Screens::SEARCH), chat: 7001));
        $this->send($this->message($typed, chat: 7001));
        self::assertContains(Nav::to('sbv', 'show', $service->id, 'from.sr.found'), $this->callbacks($this->windowCall()), 'the search across the shop');
        self::assertStringContainsString('🔎 «' . Fmt::ltr(Fmt::cut($typed, 40)) . '»', implode("\n", $this->said()));
    }

    public function testTheServiceCardOffersItsLinkToCopy(): void
    {
        $this->owner();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));

        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        self::assertSame(['https://fake.test/sub/ali_r_1'], $this->copied(), 'the link, copied at a tap');
        self::assertStringContainsString('▱', $this->said()[0], 'the traffic used, as a bar');
    }

    public function testTheServiceCardShowsItsConfigsAsItsServerDeliversThem(): void
    {
        $this->owner();
        $this->server->update(['meta' => ['delivery' => 'configs']]);
        $configs = ['vless://a@de.example.com:443?type=tcp&security=none#DE-1', 'trojan://b@de.example.com:443'];
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1', ['subscription_url' => null, 'configs' => $configs]);

        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        $card = $this->said()[0];
        self::assertStringContainsString('📄 کانفیگ‌ها</b>', $card);
        self::assertStringContainsString("DE-1\n<code>vless://a@de.example.com:443?type=tcp&amp;security=none#DE-1</code>", $card, 'each copyable, its name over it');
        self::assertStringContainsString('<code>trojan://b@de.example.com:443</code>', $card);
        self::assertStringNotContainsString('لینک اشتراک</b>', $card, 'no link handed over: no link section');
        self::assertSame([], $this->copied(), 'no link to copy');

        // Many long ones: what fits, and how many more.
        $many = array_map(static fn(int $n): string => sprintf('vless://%d@de.example.com:443?path=%s#DE-%d', $n, str_repeat('p', 600), $n), range(1, 10));
        $service->update(['configs' => $many]);
        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        self::assertMatchesRegularExpression('/و [۰-۹]+ کانفیگ دیگر/u', $this->said()[0]);
        self::assertStringNotContainsString("\n…", $this->said()[0], 'the card never cut');

        // Delivering both, with none read yet: the link and the configs' word.
        $this->server->update(['meta' => ['delivery' => 'both']]);
        $service->update(['configs' => null, 'subscription_url' => 'https://fake.test/sub/ali_r_1']);
        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        self::assertStringContainsString('<code>https://fake.test/sub/ali_r_1</code>', $this->said()[0]);
        self::assertStringContainsString('هنوز از پنل خوانده نشده است', $this->said()[0]);
    }

    public function testAConfigThatIsAFileIsNamedAndSentByItsButton(): void
    {
        $this->owner();
        $this->server->update(['meta' => ['delivery' => 'configs']]);
        $text = "[Interface]\nPrivateKey = bm90LWEtcmVhbC1rZXk=\n";
        $file = (string) ConfigFile::line('ali_r_1.conf', $text);
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1', ['subscription_url' => null, 'configs' => ['trojan://b@de.example.com:443#DE', $file]]);

        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        self::assertStringContainsString("📎 فایل \u{2068}ali_r_1.conf\u{2069}", $this->said()[0]);
        self::assertStringNotContainsString('conf://', $this->said()[0]);
        $button = array_values(array_filter($this->callbacks($this->windowCall()), static fn(string $data): bool => str_starts_with($data, Nav::to('sbv', 'cf', $service->id, 1))));
        self::assertCount(1, $button, 'one button, for the file alone');

        $this->send($this->tap($button[0], chat: 7001));
        $sent = array_search('sendDocument', $this->calls(), true);
        self::assertIsInt($sent);
        self::assertSame('ali_r_1.conf', $this->params($sent)['document']);
        self::assertSame($text, $this->telegram()->files($sent)['document']);

        // Another customer's since, or gone from its panel: the old button sends nothing.
        $service->update(['user_id' => $this->customer(['telegram_id' => 7373])->id]);
        $this->send($this->tap($button[0], chat: 7001));
        self::assertNotContains('sendDocument', $this->calls(), 'handed to another customer');
        $service->update(['user_id' => $this->ali->id, 'status' => SubscriptionStatus::Deleted]);
        $this->send($this->tap($button[0], chat: 7001));
        self::assertNotContains('sendDocument', $this->calls(), 'gone');
        $service->update(['status' => SubscriptionStatus::Active]);

        // Changed since the button was drawn: another file is never sent as the one tapped.
        $service->update(['configs' => ['trojan://b@de.example.com:443#DE', (string) ConfigFile::line('ali_r_1.conf', $text . '# new')]]);
        $this->send($this->tap($button[0], chat: 7001));
        self::assertNotContains('sendDocument', $this->calls());
    }

    public function testTheConfigsNamesReadAsTheCustomersAndAGoneServicesOrALongFirstOneAreSaidSo(): void
    {
        $this->owner();
        $this->server->update(['meta' => ['delivery' => 'configs']]);
        $named = 'trojan://b@de.example.com:443#DE%0A' . str_repeat('x', 70);
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1', ['subscription_url' => null, 'configs' => [$named]]);

        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        self::assertStringContainsString(Fmt::e((string) ServiceCard::configName($named)) . "\n<code>", $this->said()[0], 'the name the customer reads over it');
        self::assertStringStartsWith('DE x', (string) ServiceCard::configName($named), 'on one line');

        // One config longer than the card has room for: how many there are, not «و ۱ کانفیگ دیگر».
        $service->update(['configs' => [sprintf('vless://1@de.example.com:443?path=%s#DE-1', str_repeat('p', 2100))]]);
        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        self::assertStringContainsString('۱ کانفیگ دارد که در این صفحه جا نمی‌شود', $this->said()[0]);
        self::assertStringNotContainsString('کانفیگ دیگر', $this->said()[0]);

        // Gone before its configs were ever read: never «با «به‌روزرسانی از پنل» خوانده می‌شود».
        $service->forceFill(['configs' => null, 'status' => SubscriptionStatus::Deleted])->save();
        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        self::assertStringContainsString('پیش از حذف سرویس از پنل خوانده نشده بود', $this->said()[0]);
        self::assertStringNotContainsString('به‌روزرسانی از پنل', $this->said()[0]);
    }

    public function testARunningServiceShowsItsTimeUsedAndAnEndedOneItsEnd(): void
    {
        $this->owner();
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1');
        $service->forceFill(['starts_at' => now()->subDays(15), 'expires_at' => now()->addDays(15), 'duration_hours' => 720, 'download_bytes' => 3 * Traffic::GIGABYTE])->save();

        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        $card = $this->said()[0];
        self::assertStringContainsString('▰▰▰▰▰▱▱▱▱▱ · مدت ۳۰ روز', $card, 'half the term used, as a bar');
        self::assertStringContainsString('۱۵ روز مانده', $card);
        self::assertStringContainsString('<b>۳ گیگابایت</b> از', $card, 'the traffic used');

        $service->forceFill(['status' => SubscriptionStatus::Deleted])->save();
        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7001));
        $card = $this->said()[0];
        self::assertStringContainsString('این لینک دیگر کار نمی‌کند', $card);
        self::assertStringNotContainsString('▰▰▰▰▰▱', $card, 'no term running for a deleted service');
        self::assertSame([], $this->copied(), 'a dead link is not offered to copy');
    }

    public function testAnAgentExtendsFromTheirBotsTrafficAndSeesNoMainShopKinds(): void
    {
        $bot = $this->agentBot(traffic: 100);
        $service = CurrentBot::run($bot, fn(): Subscription => $this->mirrored($this->subscription($this->customer(['telegram_id' => 2001, 'first_name' => 'Reza']), $this->plan(['name' => 'پلن نماینده']), $this->server, 'reza_1')));

        $this->sendTo($bot, $this->tap(Nav::to('sbe', 'show', $service->id), chat: self::AGENT_TELEGRAM_ID));
        self::assertStringContainsString('از حجم ربات این فروشگاه کم می‌شود', $this->said()[0], 'an agent\'s GB come out of their bot');
        self::assertStringContainsString('حجم مانده ربات: <b>۱۰۰ گیگابایت</b>', $this->said()[0], 'what is left of it, on the card');

        $this->sendTo($bot, $this->tap(Nav::to('sbf'), chat: self::AGENT_TELEGRAM_ID));
        self::assertNotContains(Nav::to('sbf', 's', 'kind', 'claimed'), $this->callbacks(0), 'only the main shop takes services by their link');
        $this->sendTo($bot, $this->tap(Nav::to('orf'), chat: self::AGENT_TELEGRAM_ID));
        self::assertNotContains(Nav::to('orf', 's', 'type', 'traffic'), $this->callbacks(0), 'an agent\'s traffic is bought in the main shop');
    }

    public function testAnAdminsOwnServiceOffersItsSyncAndLinkAloneAndAnotherAdminEverything(): void
    {
        $this->target();
        $boss = $this->customer(['telegram_id' => 7100, 'first_name' => 'Boss', 'role' => UserRole::Admin]);
        $this->customer(['telegram_id' => 7200, 'first_name' => 'Reza', 'role' => UserRole::Admin]);
        $service = $this->mirrored($this->subscription($boss, $this->plan, $this->server, 'boss_1'));
        $changes = [
            Nav::to('sbe', 'new', $service->id),
            Nav::to('sbv', 'mv', $service->id),
            Nav::to('sbv', 'tr', $service->id),
            Nav::to('sbv', 'di', $service->id),
            Nav::to('sbv', 'de', $service->id),
        ];

        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7100));
        $buttons = $this->callbacks($this->windowCall());
        self::assertContains(Nav::to('sbv', 'sy', $service->id), $buttons, 'reading it again stays');
        self::assertSame(['https://fake.test/sub/boss_1'], $this->copied(), 'and its link');
        foreach ($changes as $change) {
            self::assertNotContains($change, $buttons, "{$change}: another admin's");
        }
        self::assertStringContainsString('این سرویس خود شماست؛ تغییرش با مدیر دیگری است.', $this->screen());

        $this->send($this->tap(Nav::to('sbv', 'sy', $service->id), chat: 7100));
        self::assertStringContainsString('از پنل به‌روز شد', (string) $this->popup(), 'the button kept is one the server takes');
        self::assertNotNull($service->refresh()->last_synced_at);

        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7200));
        $buttons = $this->callbacks($this->windowCall());
        foreach ($changes as $change) {
            self::assertContains($change, $buttons, "{$change}: another admin's to make");
        }
        self::assertStringNotContainsString('خود شماست', $this->screen());

        // The buttons they are not offered, pressed all the same — each question's yes —: the server's no, nothing moved.
        $sara = $this->customer(['telegram_id' => 5252, 'first_name' => 'Sara']);
        $kept = $service->refresh()->getAttributes();
        $target = Server::query()->where('id', '<>', $this->server->id)->firstOrFail();
        $this->send($this->tap(Nav::to('sbe', 'd', $service->id, 7), chat: 7100));
        foreach ([Nav::to('sbe', 'go', $service->id), Nav::to('sbv', 'mvg', $service->id, $target->id), Nav::to('sbv', 'trg', $service->id, (int) $sara->telegram_id), Nav::to('sbv', 'dig', $service->id), Nav::to('sbv', 'deg', $service->id, 0, '-'), Nav::to('sbv', 'dek', $service->id, 0, '-'), Nav::to('sbv', 'dex', $service->id, 0, '-')] as $press) {
            $this->send($this->tap($press, chat: 7100));
            self::assertSame(ActorRefusedException::OWN_SERVICE, $this->popup(), $press);
            self::assertSame($kept, $service->refresh()->getAttributes(), $press);
        }

        // Switched off by another admin: switching it on again is theirs as well.
        $service->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();
        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7100));
        self::assertNotContains(Nav::to('sbv', 'en', $service->id), $this->callbacks($this->windowCall()));
        self::assertContains(Nav::to('sbv', 'sy', $service->id), $this->callbacks($this->windowCall()));
        self::assertStringContainsString('این سرویس خود شماست؛ تغییرش با مدیر دیگری است.', $this->screen());
        $this->send($this->tap(Nav::to('sbv', 'en', $service->id), chat: 7100));
        self::assertSame(ActorRefusedException::OWN_SERVICE, $this->popup());
        self::assertSame(SubscriptionStatus::Disabled, $service->refresh()->status);
        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7200));
        self::assertContains(Nav::to('sbv', 'en', $service->id), $this->callbacks($this->windowCall()));
    }

    public function testAnAdminsOwnServiceInAnAgentsShopTheyWorkIsTheirsThereToo(): void
    {
        $bot = $this->agentBot();
        $this->customer(['telegram_id' => 7100, 'first_name' => 'Boss', 'role' => UserRole::Admin]);
        $this->customer(['telegram_id' => 7200, 'first_name' => 'Reza', 'role' => UserRole::Admin]);
        $service = CurrentBot::run($bot, fn(): Subscription => $this->mirrored($this->subscription($this->customer(['telegram_id' => 7100, 'first_name' => 'Boss']), $this->plan(['name' => 'پلن نماینده']), $this->server, 'boss_1')));

        $this->send($this->tap(Nav::to('shop', 'pick', $bot->id), chat: 7100));
        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7100));
        $buttons = $this->callbacks($this->windowCall());
        self::assertContains(Nav::to('sbv', 'sy', $service->id), $buttons, 'their service of the agent\'s shop, read');
        self::assertNotContains(Nav::to('sbe', 'new', $service->id), $buttons, 'their account in that shop is theirs');
        self::assertNotContains(Nav::to('sbv', 'tr', $service->id), $buttons);
        self::assertNotContains(Nav::to('sbv', 'de', $service->id), $buttons);
        self::assertStringContainsString('این سرویس خود شماست', $this->screen());

        $this->send($this->tap(Nav::to('shop', 'pick', $bot->id), chat: 7200));
        $this->send($this->tap(Nav::to('sbv', 'show', $service->id), chat: 7200));
        self::assertContains(Nav::to('sbe', 'new', $service->id), $this->callbacks($this->windowCall()), 'another admin in the same shop');
        self::assertContains(Nav::to('sbv', 'tr', $service->id), $this->callbacks($this->windowCall()));
        self::assertContains(Nav::to('sbv', 'de', $service->id), $this->callbacks($this->windowCall()));
        self::assertStringNotContainsString('خود شماست', $this->screen());
    }

    public function testAShopsManyServersArePickedFortyAPage(): void
    {
        $this->owner();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));
        $last = $this->server;
        foreach (range(1, 45) as $n) {
            $last = $this->fakeServer('سرور ' . $n);
            $this->inbound($last, '7');
        }
        $buttons = fn(): int => count(array_merge(...$this->inlineKeyboard($this->windowCall())));

        // The list's filter: the servers' chips forty a page, the rest a tap away; the other groups as they were.
        $this->send($this->tap(Nav::to('sbf'), chat: 7001));
        self::assertContains(Nav::to('sbf', 'sp', 'server', 2), $this->callbacks(0));
        self::assertNotContains(Nav::to('sbf', 's', 'server', $last->id), $this->callbacks(0));
        self::assertContains(Nav::to('sbf', 's', 'kind', 'test'), $this->callbacks(0));
        self::assertLessThanOrEqual(100, $buttons());
        $this->send($this->tap(Nav::to('sbf', 'sp', 'server', 2), chat: 7001));
        self::assertContains(Nav::to('sbf', 's', 'server', $last->id), $this->callbacks(0), 'the next page of servers');
        $this->send($this->tap(Nav::to('sbf', 's', 'server', $last->id), chat: 7001));
        self::assertContains('● سرور 45', $this->buttonLabels(0), 'picked, the page it is on kept');

        // A service moved: the servers it may go to, forty a page.
        $this->send($this->tap(Nav::to('sbv', 'mv', $service->id), chat: 7001));
        self::assertContains(Nav::to('sbv', 'mv', $service->id, 2), $this->callbacks(0));
        self::assertNotContains(Nav::to('sbv', 'mvs', $service->id, $last->id), $this->callbacks(0));
        $this->send($this->tap(Nav::to('sbv', 'mv', $service->id, 2), chat: 7001));
        self::assertContains(Nav::to('sbv', 'mvs', $service->id, $last->id), $this->callbacks(0));

        // Several moved at once (the list no longer narrowed to that server): the same.
        $this->send($this->tap(Nav::to('sb', 'unx'), chat: 7001));
        $this->send($this->tap(Nav::to('sbm'), chat: 7001));
        $this->send($this->tap(Nav::to('sbm', 't', $service->id), chat: 7001));
        $this->send($this->tap(Nav::to('sbm', 'pick'), chat: 7001));
        self::assertContains(Nav::to('sbm', 'pick', 2), $this->callbacks(0));
        self::assertNotContains(Nav::to('sbm', 'to', $last->id), $this->callbacks(0));
        $this->send($this->tap(Nav::to('sbm', 'pick', 2), chat: 7001));
        self::assertContains(Nav::to('sbm', 'to', $last->id), $this->callbacks(0));
    }

    /** What the window says now. */
    private function screen(): string
    {
        return $this->params($this->windowCall())['text'] ?? '';
    }

    /**
     * What the window's buttons copy at a tap.
     *
     * @return list<string>
     */
    private function copied(): array
    {
        return array_values(array_filter(array_map(static fn(array $button): ?string => $button['copy_text']['text'] ?? null, array_merge(...$this->inlineKeyboard($this->windowCall())))));
    }

    /**
     * The services ticked in their order and sent to `$target`, in `$bot` (the main one's by default), up to the question
     * their silent server raises.
     *
     * @param list<Subscription> $services
     */
    private function startMoving(array $services, Server $target, int $chat, ?Bot $bot = null): void
    {
        $bot ??= CurrentBot::get();
        $this->sendTo($bot, $this->tap(Nav::to('sbm'), chat: $chat));
        foreach ($services as $service) {
            $this->sendTo($bot, $this->tap(Nav::to('sbm', 't', $service->id), chat: $chat));
        }
        $this->sendTo($bot, $this->tap(Nav::to('sbm', 'to', $target->id), chat: $chat));
        $this->sendTo($bot, $this->tap($this->marked(Nav::to('sbm', 'go', $target->id)), chat: $chat));
        self::assertStringContainsString('منتقل شوند؟', $this->said()[0], 'whether to go on without the server that does not answer');
    }

    /** A second server services may move to. */
    private function target(): Server
    {
        $target = $this->fakeServer('هلند');
        $this->inbound($target, '7');

        return $target;
    }

    /** One of the shop's admins, 7100, managing from the bot. */
    private function staff(): void
    {
        $this->customer(['telegram_id' => 7100, 'first_name' => 'Boss', 'role' => UserRole::Admin]);
    }
}
