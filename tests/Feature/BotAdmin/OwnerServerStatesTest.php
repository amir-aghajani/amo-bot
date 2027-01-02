<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServerFreezes;
use App\Modules\Telegram\Admin\Ui\Nav;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;

/**
 * «🚦 فروش و توقف» on a server in the bot: its purchases and its renewals closed and opened at a tap, its services frozen
 * by a short form and let run again by a yes, all through the panel's own routes.
 */
final class OwnerServerStatesTest extends BotTestCase
{
    private Server $server;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
        $this->fakePanel();
        $this->server = $this->sellingServer('آلمان');
        $this->service = $this->mirrored($this->subscription($this->customer(), $this->plan([], $this->server), $this->server, 'ali_1', ['expires_at' => now()->addDays(10)]));
    }

    public function testPurchasesAndRenewalsAreClosedAndOpenedAtATap(): void
    {
        $this->tapAs(Nav::to('svv', 'show', $this->server->id));
        self::assertContains(Nav::to('svc', 'show', $this->server->id), $this->offered(), 'from the server\'s page');
        $this->tapAs(Nav::to('svc', 'show', $this->server->id));
        self::assertStringContainsString('خرید تازه: <b>🟢 باز</b>', $this->lastSaid());

        $this->tapAs(Nav::to('svc', 'sale', $this->server->id, 1));
        self::assertNotNull($this->server->refresh()->sales_closed_at);
        self::assertStringContainsString('⛔️ بسته', $this->lastSaid());
        $this->tapAs(Nav::to('svc', 'sale', $this->server->id, 1));
        self::assertNotNull($this->server->refresh()->sales_closed_at, 'an old window\'s button sets, never flips');
        self::assertContains(Nav::to('svc', 'sale', $this->server->id, 0), $this->offered());

        $this->tapAs(Nav::to('svc', 'renew', $this->server->id, 1));
        self::assertNotNull($this->server->refresh()->renewals_closed_at);
        $this->tapAs(Nav::to('svc', 'renew', $this->server->id, 0));
        $this->tapAs(Nav::to('svc', 'sale', $this->server->id, 0));
        self::assertSame([null, null], [$this->server->refresh()->sales_closed_at, $this->server->renewals_closed_at]);
        self::assertSame('2026-12-01 12:00:00', $this->server->renewals_opened_at?->toDateTimeString());
    }

    public function testTheServicesAreFrozenWithAReasonAndLetRunAgain(): void
    {
        $this->tapAs(Nav::to('svcf', 'new', $this->server->id));
        self::assertStringContainsString('۱ سرویس فعال', $this->lastSaid());
        $this->tapAs(Nav::to('svcf', 'e', 'reason'));
        $this->sayAs('قطعی دیتاسنتر');
        $this->tapAs(Nav::to('svcf', 'save'));

        $this->server->refresh();
        self::assertSame(['قطعی دیتاسنتر', true], [$this->server->freeze_reason, $this->server->freeze_notify]);
        self::assertSame([SubscriptionStatus::Frozen, true], [$this->service->refresh()->status, $this->service->frozen_off], 'and the first batch is worked at once');
        self::assertStringContainsString('❄️ متوقف', $this->lastSaid());
        self::assertStringContainsString('هر ۱ سرویس متوقف', $this->lastSaid());

        // A button of the window before: nothing is frozen twice.
        $this->tapAs(Nav::to('svcf', 'new', $this->server->id));
        self::assertContains(Nav::to('svc', 'thaw', $this->server->id), $this->offered());

        $this->tapAs(Nav::to('svc', 'thaw', $this->server->id));
        $yes = $this->marked(Nav::to('svc', 'thawed', $this->server->id));
        $this->tapAs($yes);
        self::assertSame([null, SubscriptionStatus::Active], [$this->server->refresh()->frozen_at, $this->service->refresh()->status]);

        // Frozen again since: the yes was about the freeze before.
        Carbon::setTestNow(now()->addHour());
        $this->service(ServerFreezes::class)->freeze($this->server, [], $this->panelActor());
        $this->tapAs($yes);
        self::assertNotNull($this->server->refresh()->frozen_at);
    }

    public function testTheReasonAndTheWordAreChangedWhileTheServicesAreFrozenAndNotAfter(): void
    {
        $this->service(ServerFreezes::class)->freeze($this->server, ['reason' => 'قطعی', 'notify' => true], $this->panelActor());
        $edit = Nav::to('svcf', 'edit', $this->server->id);
        $this->tapAs(Nav::to('svc', 'show', $this->server->id));
        self::assertContains($edit, $this->offered());

        $this->tapAs($edit);
        self::assertStringContainsString('دلیل: <b>قطعی</b>', $this->lastSaid(), 'as it was written');
        $this->tapAs(Nav::to('svcf', 'e', 'reason'));
        $this->sayAs('دیتاسنتر <b>آلمان</b> & فنلاند');
        $this->tapAs(Nav::to('svcf', 't', 'notify', 0));
        $this->tapAs(Nav::to('svcf', 'save'));
        self::assertSame(['دیتاسنتر <b>آلمان</b> & فنلاند', false], [$this->server->refresh()->freeze_reason, $this->server->freeze_notify]);
        self::assertStringContainsString('دلیل: <b>دیتاسنتر &lt;b&gt;آلمان&lt;/b&gt; &amp; فنلاند</b>', $this->lastSaid(), 'a tag typed is words');

        // Let run again while the form is open.
        $this->tapAs($edit);
        $this->service(ServerFreezes::class)->unfreeze($this->server, $this->panelActor());
        $this->tapAs(Nav::to('svcf', 'e', 'reason'));
        $this->sayAs('دیگر');
        $this->tapAs(Nav::to('svcf', 'save'));
        self::assertSame('سرویس‌های این سرور دیگر متوقف نیستند.', $this->popup());
        self::assertNotSame('دیگر', $this->server->refresh()->freeze_reason);
    }

    public function testAReasonTooLongFreezesNothing(): void
    {
        $this->tapAs(Nav::to('svcf', 'new', $this->server->id));
        $this->tapAs(Nav::to('svcf', 'e', 'reason'));
        $this->sayAs(str_repeat('ق', 301));
        $this->tapAs(Nav::to('svcf', 'save'));
        self::assertStringContainsString('حداکثر 300 کاراکتر', (string) $this->popup());
        self::assertSame([null, SubscriptionStatus::Active], [$this->server->refresh()->frozen_at, $this->service->refresh()->status]);

        $this->tapAs(Nav::to('svcf', 'e', 'reason'));
        $this->sayAs(str_repeat('ق', 300));
        $this->tapAs(Nav::to('svcf', 'save'));
        self::assertNotNull($this->server->refresh()->frozen_at);
    }

    public function testAServerDeletedMeanwhileIsSaidToBeGone(): void
    {
        $gone = $this->fakeServer('فنلاند');
        $this->tapAs(Nav::to('svcf', 'new', $gone->id));
        $gone->delete();
        foreach ([['svcf', 'save'], ['svcf', 'edit', $gone->id], ['svc', 'show', $gone->id], ['svc', 'sale', $gone->id, 1], ['svc', 'renew', $gone->id, 1], ['svc', 'run', $gone->id], ['svc', 'thaw', $gone->id]] as $button) {
            $this->tapAs(Nav::to(...$button));
            self::assertSame('مورد درخواستی پیدا نشد؛ ممکن است حذف شده باشد.', $this->popup(), implode(' ', $button));
        }
    }

    public function testPurchasesAndRenewalsAreSaidClosedUntilTheServicesRun(): void
    {
        $this->server->forceFill(['renewals_closed_at' => now()])->save();
        $this->service(ServerFreezes::class)->freeze($this->server, ['notify' => false], $this->panelActor());

        $this->tapAs(Nav::to('svc', 'show', $this->server->id));
        self::assertStringContainsString('خرید تازه: <b>⛔️ بسته تا راه افتادن سرویس‌ها</b>', $this->lastSaid());
        self::assertStringContainsString('تمدید: <b>⛔️ بسته · از ', $this->lastSaid(), 'closed by hand, until it is opened by hand');
        self::assertStringNotContainsString('🟢 باز', $this->lastSaid());
    }

    public function testTheServersListMarksWhatIsHeldButAFailedServerFirst(): void
    {
        $mark = function (): string {
            $this->tapAs(Nav::to('sv'));
            $lines = array_filter($this->buttonLabels($this->buttonsCall()), static fn(string $label): bool => str_contains($label, 'آلمان'));

            return explode(' ', array_values($lines)[0] ?? self::fail('not listed'))[0];
        };
        $this->server->forceFill(['last_checked_at' => now(), 'last_error' => null])->save();
        self::assertSame('🟢', $mark());
        $this->server->forceFill(['sales_closed_at' => now()])->save();
        self::assertSame('⛔️', $mark());
        $this->service(ServerFreezes::class)->freeze($this->server, ['notify' => false], $this->panelActor());
        self::assertSame('❄️', $mark());
        $this->server->refresh()->forceFill(['last_error' => 'پنل جواب نداد'])->save();
        self::assertSame('🔴', $mark());
        self::assertStringContainsString('❄️ سرویس‌ها متوقف', $this->lastSaid(), 'and what is held in words');
    }

    public function testAPanelThatCannotIsSaidAndOfferedNoFreeze(): void
    {
        FakeProvider::$capabilities = new Capabilities(inbounds: true, switches: false);
        $this->tapAs(Nav::to('svc', 'show', $this->server->id));
        self::assertStringContainsString(ServerFreezes::NO_SWITCH, $this->lastSaid());
        self::assertNotContains(Nav::to('svcf', 'new', $this->server->id), $this->offered());
        self::assertContains(Nav::to('svc', 'sale', $this->server->id, 1), $this->offered());
    }
}
