<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\PanelBalances;
use App\Modules\Subscriptions\Services\ServiceCredentials;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Admin\Sections\Owner\Servers\ServerMigrationsScreen;
use App\Modules\Telegram\Admin\Sections\Owner\Servers\ServerWords;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;

/**
 * The in-bot management of a server that sells fixed packages and of the username and password a server hands over: the
 * server's page counts and lists its packages (each with its terms and the panel's price, switched for sale) and says
 * the shop's credit there, offering no test accounts nor moves — its grants days alone, where its panel adds them —;
 * a plan's entry on it picks one package, which sets the plan's terms, the API's refusal of a plan whose terms another
 * package server does not share said on the summary; nothing moves onto it, nor is built on it, nor gets traffic on top.
 * «تحویل سرویس» offers the username and password only where the panel gives them; the service's screen shows them to
 * copy.
 */
final class OwnerPackageServersTest extends BotTestCase
{
    private Server $terms;
    private Server $packages;
    private ServerInbound $gold;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
        $this->terms = $this->sellingServer('آلمان');
        $this->service(ProviderRegistry::class)->register(new FakePackageDriver());
        $this->packages = $this->fakeServer('فروشنده', ['driver' => FakePackageDriver::KEY]);
        $this->gold = $this->package($this->packages, 'gold', 'Gold', 30, ['package_price' => '12.5 USD']);
    }

    protected function tearDown(): void
    {
        $this->service(ProviderRegistry::class)->unregister(FakePackageDriver::KEY);

        parent::tearDown();
    }

    public function testAPackageServersPageListsItsPackagesAndTheShopsCredit(): void
    {
        $this->packages->update(['meta' => [PanelBalances::META => ['available' => '125.50', 'blocked' => false, 'read_at' => now()->toIso8601String()]]]);
        $this->package($this->packages, 'old', 'Old', 10, ['enabled' => false]);

        $this->tapAs(Nav::to('sv'));
        self::assertContains('🟡 فروشنده · ۰ سرویس · ۱/۲ پکیج', $this->buttonLabels(0), 'its row counts packages, not inbounds');

        $this->tapAs(Nav::to('svv', 'show', $this->packages->id));
        $page = $this->said()[0];
        self::assertStringContainsString('پکیج‌های فروش: <b>۱ از ۲</b>', $page);
        self::assertStringContainsString("اعتبار پنل: <b>\u{2068}125.50\u{2069} · خوانده‌شده", $page, 'in the panel\'s own words, not Toman');
        self::assertStringContainsString('پنل این سرور پکیج‌های ثابت می‌فروشد', $page);
        $labels = $this->buttonLabels(0);
        self::assertContains(ServerWords::PACKAGES, $labels);
        self::assertContains('🔄 خواندن پکیج‌ها از پنل', $labels);
        self::assertNotContains(Icons::TESTS . ' اکانت تست', $labels, 'no free tests on it');
        self::assertNotContains(ServerMigrationsScreen::TITLE, $labels, 'nothing moved onto or off it');
        self::assertNotContains(Nav::to('svg', 'show', $this->packages->id), $this->callbacks(0), 'its panel adds no days: nothing to give');

        $this->tapAs(Nav::to('svi', 'show', $this->packages->id));
        $list = $this->said()[0];
        self::assertStringContainsString('<b>' . ServerWords::PACKAGES . '</b>', $list);
        self::assertStringContainsString('🟢 <b>' . Fmt::name('Gold') . "</b> · ۳۰ گیگابایت · ۳۰ روز · ۱ کاربر · قیمت در پنل: \u{2068}12.5 USD\u{2069}", $list);
        self::assertStringContainsString('<b>' . Fmt::name('Old') . '</b> · ۱۰ گیگابایت · ۳۰ روز · ۱ کاربر — دیگر روی پنل فروخته نمی‌شود.', $list);
        self::assertSame([Nav::to('svi', 'sell', $this->gold->id, 0, $this->packages->id)], array_values(array_filter($this->callbacks(0), static fn(string $data): bool => str_contains($data, ':sell:'))), 'a switch for the one still sold');

        $this->tapAs(Nav::to('svi', 'sell', $this->gold->id, 0, $this->packages->id));
        self::assertFalse($this->gold->refresh()->is_selectable, 'off sale, through the panel\'s route');
    }

    public function testABlockedAccountIsSaidOnceOverTheCard(): void
    {
        $this->packages->update(['meta' => [PanelBalances::META => ['available' => '0', 'blocked' => true, 'read_at' => now()->toIso8601String()]]]);

        $this->tapAs(Nav::to('svv', 'show', $this->packages->id));
        $page = $this->said()[0];

        self::assertStringContainsString('⚠️ فعلا چیزی روی این سرور فروخته یا به آن منتقل نمی‌شود: حساب فروشگاه در پنل مسدود است', $page);
        self::assertSame(1, substr_count($page, 'مسدود'), 'not again on the credit line');
    }

    public function testItsGrantsAreDaysAloneWhereItsPanelAddsThem(): void
    {
        $this->service(ProviderRegistry::class)->unregister(FakePackageDriver::KEY);
        $this->service(ProviderRegistry::class)->register(new FakePackageDriver(addDays: true));

        $this->tapAs(Nav::to('svv', 'show', $this->packages->id));
        self::assertContains(Nav::to('svg', 'show', $this->packages->id), $this->callbacks(0));

        $this->tapAs(Nav::to('svgn', 'new', $this->packages->id));
        self::assertStringContainsString('تعداد روز', $this->said()[0]);
        $this->sayAs('۲');
        self::assertStringContainsString('دلیل', implode("\n", $this->said()), 'the reason next: no traffic asked');
        $this->sayAs('جبران قطعی');
        $card = implode("\n", [...$this->said(), ...$this->buttonLabels($this->buttonsCall())]);
        self::assertStringContainsString('این سرور پکیجی است؛ فقط روز به سرویس‌هایش اضافه می‌شود.', $card);
        self::assertStringNotContainsString('حجم:', $card, 'no traffic on the card');
        self::assertStringNotContainsString('✏️ حجم', $card);
    }

    public function testWithoutAddingDaysItsGrantsPageSaysWhyNothingIsGiven(): void
    {
        $this->tapAs(Nav::to('svg', 'show', $this->packages->id));

        self::assertStringContainsString('⛔️ ' . SubscriptionActions::PACKAGE_EXTEND, $this->said()[0]);
        self::assertNotContains(Nav::to('svgn', 'new', $this->packages->id), $this->callbacks(0));
    }

    public function testAPlansPackageIsPickedAndSetsItsTerms(): void
    {
        $plan = $this->plan(['traffic_gb' => 20, 'duration_hours' => 24 * 10, 'ip_limit' => 3], $this->terms);
        $this->package($this->packages, 'silver', 'Silver', 50, ['is_selectable' => false]);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('pls', 'add'));
        self::assertContains('🟢 فروشنده · ۱ پکیج', $this->buttonLabels(0), 'its packages for sale counted');
        $this->tapAs(Nav::to('pls', 'pick', $this->packages->id));
        $picker = $this->said()[0];
        self::assertStringContainsString('یکی از پکیج‌های این سرور را انتخاب کنید', $picker);
        self::assertStringContainsString('Silver · ۵۰ گیگابایت · ۳۰ روز · ۱ کاربر — در صفحه سرور برای فروش علامت نخورده است.', $picker);
        self::assertNotContains(Nav::to('pls', 'all', $this->packages->id), $this->callbacks(0), 'never the whole server');
        self::assertContains(Nav::to('pls', 'pk', $this->gold->id), $this->callbacks(0));

        $this->tapAs(Nav::to('pls', 'pk', $this->gold->id));
        self::assertSame('✅ پکیج «Gold» انتخاب شد؛ حجم، مدت و تعداد کاربر پلن همان پکیج شد: ۳۰ گیگابایت · ۳۰ روز · ۱ کاربر', $this->popup());
        self::assertStringContainsString('• فروشنده · پکیج «Gold» · ۳۰ گیگابایت · ۳۰ روز · ۱ کاربر', $this->said()[0]);

        // An older whole-server button on it shows its packages instead.
        $this->tapAs(Nav::to('pls', 'all', $this->packages->id));
        self::assertStringContainsString('یکی از پکیج‌های این سرور را انتخاب کنید', $this->said()[0]);

        // The terms server's entry takes any terms; the package's are the plan's now.
        $this->tapAs(Nav::to('ple', 'save'));
        $plan->refresh();
        self::assertSame([30.0, 720, 1], [(float) $plan->traffic_gb, $plan->duration_hours, $plan->ip_limit]);
        self::assertSame([$this->gold->id], $plan->servers()->where('server_id', $this->packages->id)->sole()->inbounds()->pluck('server_inbounds.id')->all());

        $this->tapAs(Nav::to('plv', 'show', $plan->id));
        self::assertStringContainsString('• فروشنده · پکیج «Gold»', $this->said()[0], "the plan's page names its package");
    }

    public function testAPackageOfMegabytesSetsThePlansTrafficInHundredthsOfAGigabyte(): void
    {
        $small = $this->package($this->packages, 'mini', 'Mini', 1, ['package_bytes' => 500 * Traffic::MEGABYTE]);
        $plan = $this->plan([], $this->terms);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('pls', 'add'));
        $this->tapAs(Nav::to('pls', 'pk', $small->id));
        self::assertStringContainsString('همان پکیج شد: ۵۰۰ مگابایت · ۳۰ روز · ۱ کاربر', (string) $this->popup());
        self::assertStringNotContainsString('⚠️', $this->said()[0], 'the plan equals it, as the API compares them');

        $this->tapAs(Nav::to('ple', 'save'));
        self::assertSame(0.49, (float) $plan->refresh()->traffic_gb, '500 MB as a plan keeps it');
        self::assertSame([$small->id], $plan->servers()->where('server_id', $this->packages->id)->sole()->inbounds()->pluck('server_inbounds.id')->all(), 'saved: the API took it');
    }

    public function testAnotherPackageServersPackageOfOtherTermsIsTheApisRefusalOnTheSummary(): void
    {
        $other = $this->fakeServer('فروشنده ۲', ['driver' => FakePackageDriver::KEY]);
        $big = $this->package($other, 'big', 'Big', 50);
        $plan = $this->plan([], $this->terms);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('pls', 'add'));
        $this->tapAs(Nav::to('pls', 'pk', $this->gold->id));
        $this->tapAs(Nav::to('pls', 'pk', $big->id));
        self::assertStringContainsString('⚠️ ' . sprintf(ServerSelector::PACKAGE_MISMATCH, 'Gold', 'فروشنده'), $this->said()[0], 'the first one no longer the plan\'s, before the save');

        $this->tapAs(Nav::to('ple', 'save'));
        self::assertStringContainsString('ذخیره نشد', (string) $this->popup());
        self::assertStringContainsString(Fmt::e(sprintf(ServerSelector::PACKAGE_MISMATCH, 'Gold', 'فروشنده')), $this->said()[0], 'the API\'s own words');
        self::assertSame(1, $plan->servers()->count(), 'nothing saved');
    }

    public function testNothingMovesOntoItNorIsBuiltOnItNorGetsTrafficOnTop(): void
    {
        $ali = $this->customer();
        $service = $this->subscription($ali, $this->plan([], $this->terms), $this->terms, 'ali_1');

        $this->tapAs(Nav::to('sbv', 'mv', $service->id));
        self::assertStringContainsString('⛔️ فروشنده: ' . SubscriptionActions::PACKAGE_MOVE_TO, $this->said()[0]);
        self::assertNotContains(Nav::to('sbv', 'mvs', $service->id, $this->packages->id), $this->callbacks(0));

        $this->tapAs(Nav::to('svmn', 'new', $this->terms->id));
        $this->tapAs(Nav::to('svmn', 'target'));
        self::assertStringContainsString('⛔️ فروشنده — ' . SubscriptionActions::PACKAGE_MOVE_TO, implode("\n", $this->said()), 'nor a whole server\'s services');

        $this->tapAs(Nav::to('css', 'e', 8));
        $labels = implode("\n", $this->buttonLabels(0));
        self::assertStringContainsString('آلمان', $labels);
        self::assertStringNotContainsString('فروشنده', $labels, 'nothing is built on it');

        $this->service(ProviderRegistry::class)->unregister(FakePackageDriver::KEY);
        $this->service(ProviderRegistry::class)->register(new FakePackageDriver(addDays: true));
        $held = $this->subscription($ali, $this->plan([], $this->terms), $this->packages, 'ali_2');
        $this->tapAs(Nav::to('sbe', 'new', $held->id));
        self::assertStringContainsString('حجم: <b>' . SubscriptionActions::PACKAGE_TRAFFIC . '</b>', $this->said()[0]);
        self::assertNotContains(Nav::to('sbe', 'gt', $held->id), $this->callbacks(0), 'days alone');
        self::assertContains(Nav::to('sbe', 'dt', $held->id), $this->callbacks(0));
    }

    public function testTheReportGroupsCardOffersItsServicesDaysAlone(): void
    {
        $threads = $this->reportGroup();
        $this->admin(['telegram_id' => self::GROUP_ADMIN, 'username' => 'boss']);
        $this->service(ProviderRegistry::class)->unregister(FakePackageDriver::KEY);
        $this->service(ProviderRegistry::class)->register(new FakePackageDriver(addDays: true));
        $ali = $this->customer();
        $held = $this->subscription($ali, $this->plan([], $this->terms), $this->packages, 'ali_1');

        $this->send($this->groupTap("us:x:{$ali->id}:{$held->id}", 5252, $threads['users']));

        $labels = $this->buttonLabels(0);
        self::assertContains('➕ ۷ روز', $labels);
        self::assertNotContains('➕ ۱۰ گیگ', $labels, 'its panel adds no traffic');
    }

    public function testTheFormOffersTheUsernameAndPasswordOnlyWhereThePanelGivesThem(): void
    {
        $server = $this->fakeServer('هلند');

        self::assertNotContains('نام کاربری و رمز', $this->deliveries($server), 'a panel that gives none');

        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true, configs: true, credentials: true);
        self::assertContains('نام کاربری و رمز', $this->deliveries($server));
        self::assertContains('لینک اشتراک و نام کاربری و رمز', $this->deliveries($server));
    }

    public function testTheServiceScreenShowsTheUsernameAndPasswordToCopy(): void
    {
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true, credentials: true);
        $this->terms->update(['meta' => ['delivery' => 'subscription_credentials']]);
        $service = $this->subscription($this->customer(), $this->plan([], $this->terms), $this->terms, 'ali_1');
        ServiceCredentials::keep($service, new Credentials('vpn_ali', 'k7<m&2>p'));

        $this->tapAs(Nav::to('sbv', 'show', $service->id));

        $page = $this->said()[0];
        self::assertStringContainsString('🔐 نام کاربری و رمز', $page);
        self::assertStringContainsString('نام کاربری: <code>vpn_ali</code>', $page);
        self::assertStringContainsString('رمز: <code>k7&lt;m&amp;2&gt;p</code>', $page);
        $copied = array_column(array_filter(array_merge(...$this->inlineKeyboard(0)), static fn(array $button): bool => isset($button['copy_text'])), 'copy_text', 'text');
        self::assertSame(['text' => 'vpn_ali'], $copied['📋 کپی نام کاربری'] ?? null);
        self::assertSame(['text' => 'k7<m&2>p'], $copied['📋 کپی رمز'] ?? null);
    }

    /**
     * A package on `$server` as its sync keeps it: `$gb` GB for 30 days, one device, for sale.
     *
     * @param array<string, mixed> $overrides
     */
    private function package(Server $server, string $key, string $title, int $gb, array $overrides = []): ServerInbound
    {
        return $this->inbound($server, $key, $overrides + [
            'remark' => $title,
            'protocol' => null,
            'port' => null,
            'package_bytes' => $gb * Traffic::GIGABYTE,
            'package_days' => 30,
            'package_ip_limit' => 1,
        ]);
    }

    /** @return list<string> What «تحویل سرویس» offers on the server's connection form. */
    private function deliveries(Server $server): array
    {
        $this->tapAs(Nav::to('svf', 'edit', $server->id));
        $this->tapAs(Nav::to('svf', 'adv', 1));
        $field = array_values(array_filter(array_merge(...$this->inlineKeyboard($this->buttonsCall())), static fn(array $button): bool => str_contains((string) $button['text'], 'تحویل سرویس')))[0]['callback_data'] ?? self::fail('no «تحویل سرویس»');
        $this->tapAs((string) $field);

        return $this->buttonLabels($this->buttonsCall());
    }
}
