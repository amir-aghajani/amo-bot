<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Admin\Sections\Bot\Tutorials\TutorialsFmt;
use App\Modules\Telegram\Admin\Sections\Panel\Search\SettingsIndex;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Session\SessionStore;
use App\Modules\Telegram\Update\ReceivedUpdates;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\DefaultTutorials;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Services\Tutorials;
use App\Modules\Tutorials\Support\Defaults;
use App\Modules\Tutorials\Support\Limits;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Support\FakeTelegram;

/**
 * «📚 آموزش‌ها» in the bot's management, beside «متن‌های ربات»: every seat of a shop manages its own — the owner, the
 * shop's admins, an agent and their bot's admins in theirs —, a customer nothing. The devices: walked in (a name, a kind,
 * a note), renamed with a premium emoji, kind and note changed, switched, moved, deleted asked first, the defaults put
 * back without touching the shop's own. A guide: added, its steps sent as a message or as code, its title, ⭐ and switch,
 * moved to another device and among its own, its install links and «اتصال سریع» presets — refusals said over the
 * question. Its media: a photo, a video, a GIF and a file sent to the bot kept by their file ids (downloaded while
 * Telegram hands them over, past 20 MB the bot's alone), a link with its button's label, each caption, place and delete;
 * the preview sent as customers get it; in another shop's bot, no file and no preview. And the settings search finds it.
 */
final class BotAreaTutorialsTest extends BotTestCase
{
    private const STAFF = 7100;

    private const AGENT_ADMIN = 7300;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00the-picture";
    private const MP4 = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00the-video";
    private const APK = "PK\x03\x04 the-apk";

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
    }

    public function testEverySeatOfAShopManagesItsOwnAndACustomerNothing(): void
    {
        $this->owner();
        $android = $this->platform('🤖 اندروید');

        $this->tapAs(Nav::to('hb'));
        self::assertContains(Nav::to('tu'), $this->callbacks(0), 'beside the bot texts, on «🤖 ربات»');
        $this->tapAs(Nav::to('tu'));
        self::assertStringContainsString('<b>📚 آموزش‌ها</b>', $this->said()[0]);
        self::assertStringContainsString('۴ دستگاه · ۴ فعال', $this->said()[0], 'the defaults of a fresh install');
        self::assertStringNotContainsString('💾', $this->said()[0], 'the main shop has no quota, nor any file yet');
        self::assertContains(Nav::to('tup', 'show', $android->id), $this->callbacks(0));
        self::assertContains(Nav::to('tup', 'new'), $this->callbacks(0));
        self::assertContains(Nav::to('tu', 'df'), $this->callbacks(0));

        // A shop's admin, as the owner.
        $this->customer(['telegram_id' => self::STAFF, 'role' => UserRole::Admin]);
        $this->send($this->tap(Nav::to('tup', 'show', $android->id), chat: self::STAFF));
        self::assertStringContainsString('🤖 اندروید', $this->said()[0]);
        self::assertContains(Nav::to('tug', 'show', $this->guide($android, 'v2rayNG')->id), $this->callbacks(0));

        // An agent in their own bot: their shop's, empty, with its quota; then their bot's admin.
        $bot = $this->agentBot();
        $this->sendTo($bot, $this->tap(Nav::to('tu'), chat: self::AGENT_TELEGRAM_ID));
        self::assertStringContainsString('هنوز دستگاهی تعریف نشده است', $this->said()[0]);
        self::assertStringContainsString('💾 فایل‌های آموزش: ۰ مگابایت از ۳۰۰ مگابایت', $this->said()[0], 'what an agent\'s files take of its quota');
        CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => self::AGENT_ADMIN, 'role' => UserRole::Admin]));
        CurrentBot::run($bot, fn(): array => $this->service(DefaultTutorials::class)->seed());
        $theirs = CurrentBot::run($bot, static fn(): TutorialPlatform => TutorialPlatform::query()->where('name', '🍎 مک')->sole());
        $this->sendTo($bot, $this->tap(Nav::to('tup', 'tog', $theirs->id, 0), chat: self::AGENT_ADMIN));
        self::assertFalse(CurrentBot::run($bot, static fn(): bool => $theirs->refresh()->is_active), 'switched in their own shop');
        self::assertTrue(TutorialPlatform::query()->where('name', '🍎 مک')->sole()->is_active, 'the main shop\'s untouched');

        // A customer: no management at all.
        $this->customer();
        $this->send($this->tap(Nav::to('tup', 'gone', $android->id)));
        self::assertStringNotContainsString('دستگاه', implode("\n", $this->said()));
        self::assertNotNull(TutorialPlatform::query()->find($android->id), 'nothing deleted');
    }

    public function testADeviceIsWalkedInRenamedSwitchedMovedAndDeletedAskedFirst(): void
    {
        $this->owner();

        $this->tapAs(Nav::to('tup', 'new'));
        self::assertStringContainsString('نام دستگاه', $this->said()[0]);
        self::assertStringContainsString('گام ۱ از ۳', $this->said()[0]);
        $this->sayAs('🤖 اندروید');
        self::assertStringContainsString(Tutorials::PLATFORM_TAKEN, $this->said()[0], 'a taken name refused at its own step');
        self::assertSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state(), 'the question still waits');

        $this->sayAs('📺 تلویزیون');
        self::assertStringContainsString('نوع دستگاه', $this->said()[0]);
        self::assertStringContainsString('گام ۲ از ۳', $this->said()[0]);
        self::assertContains(Nav::to('tup', 'nk', 'tv'), $this->callbacks(0));
        $this->tapAs(Nav::to('tup', 'nk', 'tv'));
        self::assertStringContainsString('گام ۳ از ۳', $this->said()[0]);
        self::assertContains(Nav::to('tup', 'nsk'), $this->offered(), 'the note may be skipped');
        self::assertContains(Nav::to('tup', 'nkb'), $this->offered(), 'and the step before');
        $this->send($this->message('برای تلویزیون اندروید', ['entities' => [['type' => 'bold', 'offset' => 0, 'length' => 4]]], chat: self::OWNER));

        $tv = TutorialPlatform::query()->where('name', '📺 تلویزیون')->sole();
        self::assertSame([PlatformKind::Tv, '<b>برای</b> تلویزیون اندروید', true], [$tv->kind, $tv->note, $tv->is_active], 'one POST: its kind and its note, its formatting kept');
        self::assertSame('📺 تلویزیون', TutorialPlatform::query()->orderByDesc('sort')->value('name'), 'after the shop\'s others');
        self::assertStringContainsString('دستگاه اضافه شد', $this->said()[0]);
        self::assertStringContainsString('⚠️ این دستگاه آموزش فعالی ندارد', $this->said()[0], 'customers do not see it yet');
        self::assertContains(Nav::to('tup', 'tog', $tv->id, 0), $this->offered(), 'the switch carries what it sets');

        $this->tapAs(Nav::to('tup', 'name', $tv->id));
        self::assertStringContainsString('مقدار فعلی: <code>📺 تلویزیون</code>', $this->said()[0]);
        $this->send($this->message('⭐ تلویزیون', ['entities' => [['type' => 'custom_emoji', 'offset' => 0, 'length' => 1, 'custom_emoji_id' => '5368324170671202286']]], chat: self::OWNER));
        self::assertSame(['⭐ تلویزیون', '5368324170671202286'], [$tv->refresh()->name, $tv->emoji_id], 'the premium emoji typed is the name\'s');
        $this->tapAs(Nav::to('tup', 'emx', $tv->id));
        self::assertNull($tv->refresh()->emoji_id);
        self::assertSame('⭐ تلویزیون', $tv->name, 'its plain emoji stays');

        $this->tapAs(Nav::to('tup', 'kind', $tv->id));
        self::assertContains(Nav::to('tup', 'kd', $tv->id, 'linux'), $this->callbacks(0));
        self::assertStringContainsString('✅ تلویزیون', implode(' ', $this->buttonLabels(0)), 'the kind in force marked');
        $this->tapAs(Nav::to('tup', 'kd', $tv->id, 'linux'));
        self::assertSame(PlatformKind::Linux, $tv->refresh()->kind);

        $this->tapAs(Nav::to('tup', 'note', $tv->id));
        self::assertContains(Nav::to('tup', 'ntx', $tv->id), $this->offered(), 'a note may be emptied');
        $this->tapAs(Nav::to('tup', 'noteh', $tv->id));
        self::assertStringContainsString('<code>&lt;b&gt;برای&lt;/b&gt; تلویزیون اندروید</code>', $this->said()[0], 'the code now, to copy');
        $this->sayAs('<b>open');
        self::assertNotSame('<b>open', $tv->refresh()->note, 'HTML Telegram would not read refused');
        self::assertStringContainsString('⚠️', $this->said()[0]);
        $this->tapAs(Nav::to('tup', 'ntx', $tv->id));
        self::assertNull($tv->refresh()->note);

        $this->tapAs(Nav::to('tup', 'tog', $tv->id, 0));
        self::assertFalse($tv->refresh()->is_active);
        self::assertSame('⏸ غیرفعال شد', $this->popup());
        $this->tapAs(Nav::to('tup', 'tog', $tv->id, 0));
        self::assertFalse($tv->refresh()->is_active, 'a second tap sets it the same: never flipped back');

        $this->tapAs(Nav::to('tup', 'up', $tv->id, 5));
        self::assertSame(['🤖 اندروید', '🍏 آیفون و آیپد', '💻 ویندوز', '⭐ تلویزیون', '🍎 مک'], TutorialPlatform::query()->oldest('sort')->oldest('id')->pluck('name')->all());
        self::assertContains(Nav::to('tup', 'up', $tv->id, 4), $this->offered(), 'drawn where it now is');
        // The same 🔼 again (a double tap, the old window): from a place it is no longer at, nothing moves.
        $this->tapAs(Nav::to('tup', 'up', $tv->id, 5));
        self::assertSame(['🤖 اندروید', '🍏 آیفون و آیپد', '💻 ویندوز', '⭐ تلویزیون', '🍎 مک'], TutorialPlatform::query()->oldest('sort')->oldest('id')->pluck('name')->all());

        $android = $this->platform('🤖 اندروید');
        $this->tapAs(Nav::to('tup', 'del', $android->id));
        self::assertStringContainsString('این دستگاه حذف شود؟', $this->said()[0]);
        self::assertStringContainsString('۳ آموزش آن هم حذف می‌شوند', $this->said()[0], 'what goes with it');
        $yes = $this->marked(Nav::to('tup', 'gone', $android->id));
        $this->tapAs($yes);
        self::assertNull(TutorialPlatform::query()->find($android->id));
        self::assertSame(0, TutorialGuide::query()->where('platform_id', $android->id)->count(), 'its guides with it');
        self::assertStringContainsString('دستگاه حذف شد', (string) $this->popup());
        $left = TutorialPlatform::query()->count();
        Carbon::setTestNow(now()->addSeconds(ReceivedUpdates::FLOOD_SECONDS + 1));
        $this->tapAs($yes);
        self::assertSame('این دستگاه دیگر نیست.', $this->popup(), 'a second «yes»: gone already');
        self::assertSame($left, TutorialPlatform::query()->count(), 'and no other with it');
    }

    public function testTheDefaultsComeBackWithoutTouchingTheShopsOwn(): void
    {
        $this->owner();
        $mac = $this->platform('🍎 مک');
        $android = $this->platform('🤖 اندروید');
        $v2rayng = $this->guide($android, 'v2rayNG');
        $v2rayng->forceFill(['body' => 'متن خود فروشگاه', 'is_active' => false])->save();
        $this->service(Tutorials::class)->deletePlatform($mac);
        $this->service(Tutorials::class)->deleteGuide($this->guide($android, 'Happ'));

        $this->tapAs(Nav::to('tu', 'df'));
        self::assertStringContainsString('پیش‌فرض‌ها برگردند؟', $this->said()[0]);
        self::assertStringContainsString('چیزی پاک یا عوض نمی‌شود', $this->said()[0]);
        $this->tapAs(Nav::to('tu', 'dfd'));
        self::assertSame('✅ ۱ دستگاه و ۴ آموزش اضافه شد', $this->popup());
        self::assertSame(4, TutorialPlatform::query()->count());
        self::assertSame(['متن خود فروشگاه', false], [$v2rayng->refresh()->body, $v2rayng->is_active], 'what the shop has stays as it is');

        $this->tapAs(Nav::to('tu', 'dfd'));
        self::assertStringContainsString('چیزی اضافه نشد', (string) $this->popup());

        // An agent's shop starts with none here: all of them.
        $bot = $this->agentBot();
        $this->sendTo($bot, $this->tap(Nav::to('tu', 'dfd'), chat: self::AGENT_TELEGRAM_ID));
        self::assertSame('✅ ۴ دستگاه و ۱۲ آموزش اضافه شد', $this->popup());
        self::assertSame(4, CurrentBot::run($bot, static fn(): int => TutorialPlatform::query()->count()));
    }

    public function testAGuideIsAddedWordedSwitchedMovedAndDeleted(): void
    {
        $this->owner();
        $android = $this->platform('🤖 اندروید');
        $ios = $this->platform('🍏 آیفون و آیپد');

        $this->tapAs(Nav::to('tup', 'gnew', $android->id));
        self::assertStringContainsString('عنوان آموزش', $this->said()[0]);
        $this->sayAs('NekoBox');
        $guide = $this->guide($android, 'NekoBox');
        self::assertTrue($guide->is_active);
        self::assertStringContainsString('آموزش اضافه شد', $this->said()[0]);
        self::assertStringContainsString('<b>📖 NekoBox</b>', $this->said()[0], 'its page');

        $this->tapAs(Nav::to('tug', 'e', $guide->id));
        self::assertContains(Nav::to('tug', 'h', $guide->id), $this->offered(), 'or as HTML code');
        $this->send($this->message("۱. برنامه را نصب کنید.\n۲. وصل شوید.", ['entities' => [['type' => 'bold', 'offset' => 0, 'length' => 2]]], chat: self::OWNER));
        self::assertSame("<b>۱.</b> برنامه را نصب کنید.\n۲. وصل شوید.", $guide->refresh()->body, 'as Telegram HTML, its formatting kept');
        self::assertStringContainsString('<pre>&lt;b&gt;۱.&lt;/b&gt;', $this->said()[0], 'the steps as the panel keeps them, to copy');

        $this->tapAs(Nav::to('tug', 'h', $guide->id));
        $this->sayAs('<b>open');
        self::assertSame("<b>۱.</b> برنامه را نصب کنید.\n۲. وصل شوید.", $guide->refresh()->body, 'HTML Telegram would not read refused');
        self::assertSame(Admin::INPUT_ANY, $this->service(SessionStore::class)->load(self::OWNER)->state(), 'the question still waits');
        $this->sayAs(str_repeat('نصب ', 1250));
        self::assertStringStartsWith('<b>⚠️ ', $this->said()[0], 'past the most a guide takes: refused whole, never cut');
        self::assertSame("<b>۱.</b> برنامه را نصب کنید.\n۲. وصل شوید.", $guide->refresh()->body);
        $this->sayAs('<i>نصب</i> و اتصال');
        self::assertSame('<i>نصب</i> و اتصال', $guide->refresh()->body);

        $this->tapAs(Nav::to('tug', 't', $guide->id));
        $this->sayAs('v2rayNG');
        self::assertStringContainsString(Tutorials::GUIDE_TAKEN, $this->said()[0], 'a title the device has, refused');
        $this->sayAs('NekoBox Pro');
        self::assertSame('NekoBox Pro', $guide->refresh()->title);

        $this->tapAs(Nav::to('tug', 'ft', $guide->id, 1));
        self::assertTrue($guide->refresh()->featured);
        self::assertSame('⭐ پیشنهادی شد', $this->popup());
        $this->tapAs(Nav::to('tug', 'tog', $guide->id, 0));
        self::assertFalse($guide->refresh()->is_active);
        self::assertContains(Nav::to('tug', 'tog', $guide->id, 1), $this->offered());

        $this->tapAs(Nav::to('tug', 'up', $guide->id, 4));
        self::assertSame(['v2rayNG', 'Happ', 'NekoBox Pro', 'Hiddify'], TutorialGuide::query()->where('platform_id', $android->id)->oldest('sort')->oldest('id')->pluck('title')->all(), 'one place up among its device\'s');
        $this->tapAs(Nav::to('tug', 'up', $guide->id, 4));
        self::assertSame(['v2rayNG', 'Happ', 'NekoBox Pro', 'Hiddify'], TutorialGuide::query()->where('platform_id', $android->id)->oldest('sort')->oldest('id')->pluck('title')->all(), 'the same 🔼 again moves nothing');

        $this->tapAs(Nav::to('tug', 'mv', $guide->id));
        self::assertContains(Nav::to('tug', 'mvt', $guide->id, $ios->id), $this->callbacks(0));
        self::assertNotContains(Nav::to('tug', 'mvt', $guide->id, $android->id), $this->callbacks(0), 'its own device not offered');
        $this->tapAs(Nav::to('tug', 'mvt', $guide->id, $ios->id));
        self::assertSame($ios->id, $guide->refresh()->platform_id);
        self::assertSame('NekoBox Pro', TutorialGuide::query()->where('platform_id', $ios->id)->orderByDesc('sort')->value('title'), 'last of its new device\'s');
        self::assertContains(Nav::to('tup', 'show', $ios->id), $this->offered(), 'back to its new device');

        $this->tapAs(Nav::to('tug', 'del', $guide->id));
        self::assertStringContainsString('این آموزش حذف شود؟', $this->said()[0]);
        $this->tapAs($this->marked(Nav::to('tug', 'gone', $guide->id)));
        self::assertNull(TutorialGuide::query()->find($guide->id));
        self::assertStringContainsString('🍏 آیفون و آیپد', $this->said()[0], 'its device\'s page after');
    }

    public function testInstallLinksAndImportAddressPresets(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'v2rayNG');

        $this->tapAs(Nav::to('tug', 'lk', $guide->id));
        self::assertStringContainsString('Google Play', $this->said()[0]);
        self::assertStringContainsString('<code>https://github.com/2dust/v2rayNG/releases</code>', $this->said()[0]);
        $this->tapAs(Nav::to('tug', 'lka', $guide->id));
        $this->sayAs('F-Droid');
        self::assertStringContainsString('آدرس لینک «F-Droid»', $this->said()[0]);
        $this->sayAs('ftp://f-droid.org/x');
        self::assertStringContainsString('https://', $this->said()[0], 'an address that is no web page refused, the question again');
        $this->sayAs('https://f-droid.org/packages/com.v2ray.ang');
        self::assertSame(['Google Play', 'GitHub', 'F-Droid'], array_column($guide->refresh()->links ?? [], 'label'));
        self::assertStringContainsString('لینک اضافه شد', $this->said()[0]);

        $this->tapAs(Nav::to('tug', 'lkd', $guide->id, 0, 'deadbeef'));
        self::assertCount(3, $guide->refresh()->links ?? [], 'a stale button deletes nothing');
        $this->tapAs($this->marked(Nav::to('tug', 'lkx', $guide->id, 0)));
        self::assertStringContainsString('این لینک حذف شود؟', $this->said()[0]);
        $this->tapAs($this->marked(Nav::to('tug', 'lkd', $guide->id, 0)));
        self::assertSame(['GitHub', 'F-Droid'], array_column($guide->refresh()->links ?? [], 'label'));

        $guide->forceFill(['links' => array_map(static fn(int $n): array => ['label' => "L{$n}", 'url' => "https://example.com/{$n}"], range(1, Limits::LINKS))])->save();
        $this->tapAs(Nav::to('tug', 'lka', $guide->id));
        self::assertStringContainsString('حداکثر ۶ لینک', (string) $this->popup(), 'at the most: said, nothing asked');

        $defaults = array_filter(array_column(array_merge(...array_column(Defaults::platforms(), 'guides')), 'import_url'));
        foreach (TutorialsFmt::PRESETS as [$app, $address]) {
            if ($address !== null) {
                self::assertContains($address, $defaults, "{$app}: the preset is the defaults' own address");
            }
        }
        $this->tapAs(Nav::to('tug', 'imp', $guide->id));
        self::assertStringContainsString('✅ v2rayNG', implode(' ', $this->buttonLabels(0)), 'the preset in force marked');
        $this->tapAs(Nav::to('tug', 'ip', $guide->id, 'happ'));
        self::assertSame('happ://add/{link}', $guide->refresh()->import_url);
        $this->tapAs(Nav::to('tug', 'ip', $guide->id, 'none'));
        self::assertNull($guide->refresh()->import_url);

        $this->tapAs(Nav::to('tug', 'ipt', $guide->id));
        $this->sayAs('javascript:alert({link})');
        self::assertNull($guide->refresh()->import_url, 'a page\'s scheme refused');
        self::assertStringContainsString('آدرس اتصال سریع', $this->said()[0]);
        $this->sayAs('myapp://add?u={link_encoded}');
        self::assertSame('myapp://add?u={link_encoded}', $guide->refresh()->import_url);
        self::assertStringContainsString('اتصال سریع: <b>آدرس دلخواه</b>', $this->said()[0]);
    }

    public function testFilesSentToTheBotAreKeptByTheirFileIdsAndLinksWithTheirLabels(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'Hiddify');
        $this->telegramFiles([
            'AgAD-big' => ['photos/file_1.jpg', self::JPEG],
            'CgAD-gif' => ['animations/file_2.mp4', self::MP4],
            'BQAD-apk' => ['documents/file_3.apk', self::APK],
        ]);

        $this->tapAs(Nav::to('tug', 'md', $guide->id));
        self::assertStringContainsString('یک عکس، ویدیو، GIF یا فایل بفرستید، یا یک لینک', $this->said()[0]);

        // A photo, its largest size, its caption's formatting kept: downloaded, and the question waits for the next.
        $this->send($this->message(null, [
            'photo' => [['file_id' => 'AgAD-small', 'file_size' => 10], ['file_id' => 'AgAD-big', 'file_size' => strlen(self::JPEG)]],
            'caption' => 'مرحله اول',
            'caption_entities' => [['type' => 'bold', 'offset' => 0, 'length' => 5]],
        ], chat: self::OWNER));
        $photo = TutorialMedia::query()->sole();
        self::assertSame([MediaKind::Photo, 'AgAD-big', (string) FakeTelegram::BOT_ID, '<b>مرحله</b> اول'], [$photo->kind, $photo->telegram_file_id, $photo->telegram_bot, $photo->caption]);
        self::assertSame(self::JPEG, file_get_contents((string) $this->service(TutorialFiles::class)->pathOf($photo)), 'on the host too: the mini app shows it');
        self::assertStringContainsString('✅ عکس اضافه شد', $this->said()[0]);
        self::assertSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state(), 'the next one awaited: an album comes a picture at a time');

        // A video past what Telegram hands a bot: its file id alone, nothing asked of Telegram.
        $this->send($this->message(null, ['video' => ['file_id' => 'BAAD-big', 'file_name' => 'install.mp4', 'mime_type' => 'video/mp4', 'file_size' => 30 * 1024 * 1024]], chat: self::OWNER));
        self::assertNotContains('getFile', $this->calls());
        $video = TutorialMedia::query()->where('telegram_file_id', 'BAAD-big')->sole();
        self::assertSame([MediaKind::Video, null, 'install.mp4', 30 * 1024 * 1024], [$video->kind, $video->path, $video->file_name, $video->size]);
        self::assertStringContainsString('بیش از ۲۰ مگابایت', $this->said()[0]);

        // A GIF comes as an animation with a document beside it; an app as a file.
        $this->send($this->message(null, [
            'animation' => ['file_id' => 'CgAD-gif', 'file_name' => 'loop.mp4', 'mime_type' => 'video/mp4', 'file_size' => strlen(self::MP4)],
            'document' => ['file_id' => 'CgAD-gif', 'file_name' => 'loop.mp4', 'mime_type' => 'video/mp4', 'file_size' => strlen(self::MP4)],
        ], chat: self::OWNER));
        self::assertSame(MediaKind::Animation, TutorialMedia::query()->where('telegram_file_id', 'CgAD-gif')->sole()->kind);
        // Named «GIF», as the panel and the mini app name it, whole in its right-to-left line.
        self::assertStringContainsString("✅ \u{2068}GIF\u{2069} اضافه شد", $this->said()[0]);
        self::assertStringNotContainsString('گیف', $this->said()[0]);
        $this->send($this->message(null, ['document' => ['file_id' => 'BQAD-apk', 'file_name' => 'Hiddify.apk', 'mime_type' => 'application/vnd.android.package-archive', 'file_size' => strlen(self::APK)]], chat: self::OWNER));
        $apk = TutorialMedia::query()->where('telegram_file_id', 'BQAD-apk')->sole();
        self::assertSame([MediaKind::Document, 'Hiddify.apk'], [$apk->kind, $apk->file_name]);
        self::assertNotNull($apk->path);

        // What is no file nor a link.
        $this->send($this->message(null, ['sticker' => ['file_id' => 'sticker-1']], chat: self::OWNER));
        self::assertStringContainsString('این نوع پیام رسانه آموزش نمی‌شود', $this->said()[0]);
        $this->sayAs('یک ویدیو');
        self::assertStringContainsString('https://', $this->said()[0]);
        self::assertSame(4, TutorialMedia::query()->count());

        // A link, then its button's label.
        $this->sayAs('https://www.aparat.com/v/abc12');
        $link = TutorialMedia::query()->where('kind', MediaKind::Link)->sole();
        self::assertSame(['https://www.aparat.com/v/abc12', GuideMedia::LINK_LABEL], [$link->url, $link->label]);
        self::assertStringContainsString('نام دکمه لینک', $this->said()[0]);
        $this->sayAs('🎬 ویدیوی نصب');
        self::assertSame('🎬 ویدیوی نصب', $link->refresh()->label);
        self::assertStringContainsString('افزودن رسانه', $this->said()[0], 'back to the question, for the next one');

        // Done: the guide's page lists them, the video «فقط در ربات».
        $this->tapAs(Nav::to('tug', 'show', $guide->id));
        $page = $this->said()[0];
        self::assertStringContainsString('رسانه‌ها: <b>۵ از ۱۰</b>', $page);
        self::assertStringContainsString('🎬 ویدیو · install.mp4 — <b>🤖 فقط در ربات</b>', $page);
        self::assertStringContainsString('🖼 عکس · مرحله اول', $page);
        self::assertContains(Nav::to('tum', 'show', $link->id), $this->callbacks(0));

        // At the most: an album past it keeps the ones that fit, the service's refusal said over the question, which
        // still waits; then said at once.
        foreach (range(6, Limits::MEDIA - 1) as $n) {
            $this->service(GuideMedia::class)->addLink($guide, ['url' => "https://example.com/{$n}"]);
        }
        $this->tapAs(Nav::to('tug', 'md', $guide->id));
        $big = static fn(string $id): array => ['video' => ['file_id' => $id, 'file_name' => "{$id}.mp4", 'mime_type' => 'video/mp4', 'file_size' => 30 * 1024 * 1024], 'media_group_id' => 'album-1'];
        $this->send($this->message(null, $big('BAAD-10'), chat: self::OWNER));
        self::assertStringContainsString('✅ ویدیو اضافه شد', $this->said()[0]);
        $this->send($this->message(null, $big('BAAD-11'), chat: self::OWNER));
        self::assertStringContainsString('هر آموزش حداکثر ۱۰ رسانه دارد', $this->said()[0]);
        self::assertSame(Limits::MEDIA, TutorialMedia::query()->count());
        self::assertSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state(), 'the question still waits');
        $this->tapAs(Nav::to('tug', 'md', $guide->id));
        self::assertStringContainsString('حداکثر ۱۰ رسانه', (string) $this->popup());
    }

    /**
     * What the bot takes at «➕ افزودن رسانه» as the panel takes it — a page refused —, why a file stays in the bot alone
     * said by its cause, a file sent where a link's label is asked taken as the next item (the label kept), and the
     * question saying to send pictures as they are, not as files.
     */
    public function testTheIntakeRefusesAPageSaysWhyAFileStaysInTheBotAndTakesAFileAtTheLabelQuestion(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'Happ');
        $this->telegramFiles(['AgAD-x' => ['photos/file_1.jpg', self::JPEG], 'AgAD-odd' => ['photos/file_2.jpg', '<html>no picture']]);

        $this->tapAs(Nav::to('tug', 'md', $guide->id));
        self::assertStringContainsString('عکس و ویدیو را عادی بفرستید، نه «به صورت فایل»', $this->said()[0]);

        $this->send($this->message(null, ['document' => ['file_id' => 'BQAD-html', 'file_name' => 'page.html', 'mime_type' => 'text/html', 'file_size' => 100]], chat: self::OWNER));
        self::assertStringContainsString('این فایل پذیرفته نمی‌شود', $this->said()[0], 'as the panel refuses it');
        self::assertSame(0, TutorialMedia::query()->count());

        $this->send($this->message(null, ['photo' => [['file_id' => 'AgAD-odd', 'file_size' => 16]]], chat: self::OWNER));
        self::assertStringContainsString('✅ عکس اضافه شد؛ محتوای فایل با نوع آن جور نیست، پس فقط در ربات فرستاده می‌شود', $this->said()[0], 'by its real cause');
        $odd = TutorialMedia::query()->sole();
        $this->send($this->message(null, ['video' => ['file_id' => 'BAAD-big', 'file_name' => 'install.mp4', 'mime_type' => 'video/mp4', 'file_size' => 30 * 1024 * 1024]], chat: self::OWNER));
        self::assertStringContainsString('بیش از ۲۰ مگابایت است و تلگرام آن را به ربات نمی‌دهد', $this->said()[0]);
        $big = TutorialMedia::query()->where('telegram_file_id', 'BAAD-big')->sole();

        // A link, then a photo where its label is asked: the photo is the next item, the link keeps its label.
        $this->tapAs(Nav::to('tug', 'md', $guide->id));
        $this->sayAs('https://www.aparat.com/v/abc12');
        $this->send($this->message(null, ['photo' => [['file_id' => 'AgAD-x', 'file_size' => strlen(self::JPEG)]], 'caption' => 'مرحله دوم'], chat: self::OWNER));
        $link = TutorialMedia::query()->where('kind', MediaKind::Link)->sole();
        $photo = TutorialMedia::query()->where('telegram_file_id', 'AgAD-x')->sole();
        self::assertSame([GuideMedia::LINK_LABEL, 'مرحله دوم'], [$link->label, $photo->caption]);
        self::assertNotNull($photo->path);
        self::assertStringContainsString('افزودن رسانه', $this->said()[0], 'back at the question, for the next one');

        // A sticker there is no label.
        $this->sayAs('https://youtu.be/xyz');
        $this->send($this->message(null, ['sticker' => ['file_id' => 'sticker-1']], chat: self::OWNER));
        self::assertStringContainsString('نام دکمه را به صورت متن بفرستید', $this->said()[0]);
        self::assertSame(GuideMedia::LINK_LABEL, TutorialMedia::query()->where('url', 'https://youtu.be/xyz')->sole()->label);

        // Each item's page says why it stays in the bot, as far as its size tells.
        $this->tapAs(Nav::to('tum', 'show', $big->id));
        self::assertStringContainsString('چون بیش از ۲۰ مگابایت است', $this->said()[0]);
        $this->tapAs(Nav::to('tum', 'show', $odd->id));
        self::assertStringContainsString('کپی این فایل روی سرور نیست', $this->said()[0]);
    }

    public function testTheLimitIsSaidBeforeTheWalkACaptionTakesHtmlAndThePreviewSaysWhatDidNotGo(): void
    {
        $this->owner();
        foreach (range(TutorialPlatform::query()->count() + 1, Limits::PLATFORMS) as $n) {
            TutorialPlatform::query()->create(['name' => "📦 دستگاه {$n}", 'kind' => 'other', 'sort' => $n]);
        }
        $this->tapAs(Nav::to('tup', 'new'));
        self::assertSame(Tutorials::platformsFull(), $this->popup(), 'at the start of the walk, not its end');
        self::assertNotSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state(), 'no name asked');

        $guide = $this->guide($this->platform('🤖 اندروید'), 'v2rayNG');
        $link = $this->service(GuideMedia::class)->addLink($guide, ['url' => 'https://youtu.be/abc']);
        $this->tapAs(Nav::to('tum', 'cap', $link->id));
        self::assertContains(Nav::to('tum', 'caph', $link->id), $this->callbacks($this->windowCall()), 'as notes and steps are');
        $this->tapAs(Nav::to('tum', 'caph', $link->id));
        $this->sayAs('<b>ویدیوی</b> نصب');
        self::assertSame('<b>ویدیوی</b> نصب', $link->refresh()->caption);

        // A file neither the host nor this bot holds: the preview says one did not go.
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'stale', 'telegram_bot' => '999', 'sort' => 9]);
        $this->tapAs(Nav::to('tug', 'pv', $guide->id));
        self::assertStringContainsString('۱ رسانه فرستاده نشد', (string) $this->popup());

        // A Latin name stays whole in a right-to-left line.
        $this->tapAs(Nav::to('tug', 'del', $guide->id));
        self::assertStringContainsString("«\u{2068}v2rayNG\u{2069}»", $this->said()[0]);
        $this->tapAs(Nav::to('tug', 'lk', $guide->id));
        $this->tapAs($this->marked(Nav::to('tug', 'lkx', $guide->id, 0)));
        self::assertStringContainsString("«\u{2068}Google Play\u{2069}»", $this->said()[0]);
    }

    public function testAMediaItemsCaptionLinkPlaceAndDelete(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'Happ');
        $this->telegramFiles(['AgAD-1' => ['photos/file_1.jpg', self::JPEG]]);
        $media = $this->service(GuideMedia::class);
        $photo = $media->keepFromTelegram($guide, MediaKind::Photo, 'AgAD-1', size: strlen(self::JPEG));
        $link = $media->addLink($guide, ['url' => 'https://youtu.be/abc']);
        $gone = TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'stale', 'telegram_bot' => '999', 'sort' => 9]);
        $path = (string) $this->service(TutorialFiles::class)->pathOf($photo);
        self::assertFileExists($path);

        $this->tapAs(Nav::to('tum', 'show', $photo->id));
        self::assertStringContainsString('کجا دیده می‌شود: <b>✅ ربات، مینی‌اپ و وب‌سایت</b>', $this->said()[0]);
        $this->tapAs(Nav::to('tum', 'cap', $photo->id));
        $this->send($this->message('برنامه را باز کنید', ['entities' => [['type' => 'italic', 'offset' => 0, 'length' => 6]]], chat: self::OWNER));
        self::assertSame('<i>برنامه</i> را باز کنید', $photo->refresh()->caption);
        $this->tapAs(Nav::to('tum', 'capx', $photo->id));
        self::assertNull($photo->refresh()->caption);

        $this->tapAs(Nav::to('tum', 'url', $link->id));
        $this->sayAs('not an address');
        self::assertSame('https://youtu.be/abc', $link->refresh()->url, 'refused, said over the question');
        $this->sayAs('https://youtu.be/xyz');
        self::assertSame('https://youtu.be/xyz', $link->refresh()->url);
        $this->tapAs(Nav::to('tum', 'lbl', $link->id));
        $this->sayAs('📺 یوتیوب');
        self::assertSame('📺 یوتیوب', $link->refresh()->label);
        $this->tapAs(Nav::to('tum', 'lblr', $link->id));
        self::assertSame(GuideMedia::LINK_LABEL, $link->refresh()->label, 'put back as it comes');

        $this->tapAs(Nav::to('tum', 'down', $photo->id, 1));
        self::assertSame([$link->id, $photo->id, $gone->id], TutorialMedia::query()->oldest('sort')->oldest('id')->pluck('id')->all());
        $this->tapAs(Nav::to('tum', 'down', $photo->id, 1));
        self::assertSame([$link->id, $photo->id, $gone->id], TutorialMedia::query()->oldest('sort')->oldest('id')->pluck('id')->all(), 'the same 🔽 again moves nothing');

        $this->tapAs(Nav::to('tug', 'show', $guide->id));
        self::assertStringContainsString('⚠️ فایل در دسترس نیست', $this->said()[0], 'neither on the host nor this bot\'s');

        $this->tapAs(Nav::to('tum', 'del', $photo->id));
        self::assertStringContainsString('فایلش هم از سرور پاک می‌شود', $this->said()[0]);
        $this->tapAs(Nav::to('tum', 'gone', $photo->id));
        self::assertNull(TutorialMedia::query()->find($photo->id));
        self::assertFileDoesNotExist($path, 'its file with it');
        self::assertContains(Nav::to('tum', 'show', $link->id), $this->callbacks($this->windowCall()), 'its guide\'s page after');
    }

    public function testThePreviewSendsTheGuideAsCustomersGetIt(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'v2rayNG');
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Photo, 'telegram_file_id' => 'AgAD-kept', 'telegram_bot' => (string) FakeTelegram::BOT_ID, 'sort' => 1]);
        $this->service(GuideMedia::class)->addLink($guide, ['url' => 'https://www.aparat.com/v/abc', 'label' => '🎬 ویدیو']);

        $this->tapAs(Nav::to('tug', 'pv', $guide->id));
        $photo = array_search('sendPhoto', $this->calls(), true);
        self::assertIsInt($photo);
        self::assertSame('AgAD-kept', $this->params($photo)['photo'], 'by its file id: this bot\'s');
        $text = array_search('sendMessage', $this->calls(), true);
        self::assertIsInt($text);
        self::assertGreaterThan($photo, $text, 'its media first, then its words');
        self::assertStringStartsWith('<b>v2rayNG</b>', $this->params($text)['text']);
        $buttons = array_merge(...$this->inlineKeyboard($text));
        self::assertSame(['Google Play', 'GitHub', '🎬 ویدیو'], array_values(array_filter(array_map(static fn(array $button): ?string => isset($button['url']) ? $button['text'] : null, $buttons))), 'its install links and its link, as buttons');
        self::assertContains(Nav::to('tug', 'show', $guide->id), array_column($buttons, 'callback_data'), 'and the way back to this page');
        self::assertStringContainsString('پیش‌نمایش', (string) $this->popup());

        $this->send($this->tap(Nav::to('tug', 'show', $guide->id), chat: self::OWNER, message: ['message_id' => 300]));
        self::assertContains('deleteMessage', $this->calls(), 'the window it was asked from goes');
        self::assertContains('editMessageText', $this->calls(), 'the preview\'s words become the window');
    }

    /**
     * Addresses kept as they are written — a Persian digit in a link's path is the link's own, as the panel keeps it —, and
     * a preview Telegram refuses said in the admin's words, never Telegram's English.
     */
    public function testAddressesAreKeptAsWrittenAndARefusedPreviewIsSaidInWords(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'v2rayNG');

        $this->tapAs(Nav::to('tug', 'lka', $guide->id));
        $this->sayAs('آپارات');
        $this->sayAs('https://www.aparat.com/v/۱۲۳');
        self::assertContains('https://www.aparat.com/v/۱۲۳', array_column($guide->refresh()->links ?? [], 'url'));

        $this->tapAs(Nav::to('tug', 'ipt', $guide->id));
        $this->sayAs('myapp://add/۲?u={link_encoded}');
        self::assertSame('myapp://add/۲?u={link_encoded}', $guide->refresh()->import_url);

        $this->tapAs(Nav::to('tug', 'md', $guide->id));
        $this->sayAs('https://www.aparat.com/v/abc۴۵');
        $link = TutorialMedia::query()->where('kind', MediaKind::Link)->sole();
        self::assertSame('https://www.aparat.com/v/abc۴۵', $link->url);
        $this->tapAs(Nav::to('tum', 'url', $link->id));
        $this->sayAs('https://youtu.be/۶۷x');
        self::assertSame('https://youtu.be/۶۷x', $link->refresh()->url);

        $this->telegram()->on('sendMessage', static fn(): Response => FakeTelegram::error(403, 'Forbidden: bot was blocked by the user'));
        $this->tapAs(Nav::to('tug', 'pv', $guide->id));
        self::assertSame('پیش‌نمایش فرستاده نشد: ربات نمی‌تواند به این گفتگو پیام بفرستد.', $this->popup());

        $this->telegram()->on('sendMessage', static fn(): Response => FakeTelegram::flood(12));
        $this->tapAs(Nav::to('tug', 'pv', $guide->id));
        self::assertSame('پیش‌نمایش فرستاده نشد: تلگرام فعلا پیام بیشتری نمی‌پذیرد؛ ۱۲ ثانیه بعد دوباره امتحان کنید.', $this->popup());
    }

    public function testAPictureTooLongForTelegramsPhotosIsSaidToGoAsAFile(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'Happ');
        // One side more than 20 times the other: Telegram takes it as no photo.
        $tall = imagecreatetruecolor(1, 30);
        self::assertNotFalse($tall);
        ob_start();
        imagepng($tall);
        $png = (string) ob_get_clean();
        $this->telegramFiles(['AgAD-tall' => ['photos/tall.png', $png], 'AgAD-1' => ['photos/file_1.jpg', self::JPEG]]);
        $media = $this->service(GuideMedia::class);
        $photo = $media->keepFromTelegram($guide, MediaKind::Photo, 'AgAD-1', size: strlen(self::JPEG));
        $scroll = $media->keepFromTelegram($guide, MediaKind::Photo, 'AgAD-tall', size: strlen($png));

        $this->tapAs(Nav::to('tug', 'show', $guide->id));
        self::assertSame(1, substr_count($this->said()[0], TutorialsFmt::AS_FILE), 'beside that picture alone');
        $this->tapAs(Nav::to('tum', 'show', $scroll->id));
        self::assertStringContainsString(TutorialsFmt::AS_FILE_WHY, $this->said()[0]);
        $this->tapAs(Nav::to('tum', 'show', $photo->id));
        self::assertStringNotContainsString(TutorialsFmt::AS_FILE_WHY, $this->said()[0]);
    }

    public function testInAnotherShopsBotNoFileIsTakenNorAPreviewSentButALinkIs(): void
    {
        $this->owner(UserRole::Admin);
        $bot = $this->agentBot();
        CurrentBot::run($bot, fn(): array => $this->service(DefaultTutorials::class)->seed());
        $guide = CurrentBot::run($bot, static fn(): TutorialGuide => TutorialGuide::query()->where('title', 'Streisand')->firstOrFail());

        $this->tapAs(Nav::to('shop', 'pick', $bot->id));
        $this->tapAs(Nav::to('tug', 'show', $guide->id));
        self::assertStringContainsString('از ربات همین فروشگاه', $this->said()[0]);
        $this->tapAs(Nav::to('tug', 'pv', $guide->id));
        self::assertStringContainsString('از ربات همین فروشگاه', (string) $this->popup());
        self::assertNotContains('sendMessage', $this->calls());

        $this->tapAs(Nav::to('tug', 'md', $guide->id));
        $this->send($this->message(null, ['photo' => [['file_id' => 'AgAD-main', 'file_size' => 10]]], chat: self::OWNER));
        self::assertStringContainsString('از ربات همین فروشگاه', $this->said()[0]);
        self::assertSame(0, CurrentBot::run($bot, static fn(): int => TutorialMedia::query()->count()), 'a file id of this bot is never kept for another\'s');
        $this->sayAs('https://youtu.be/abc');
        self::assertSame(['link', $bot->id], CurrentBot::run($bot, static fn(): array => [TutorialMedia::query()->sole()->kind->value, TutorialMedia::query()->sole()->bot_id]), 'a link is the shop\'s, through the panel');
    }

    public function testAnAgentsBotAdminKeepsAFileInTheirOwnShopByTheirBotsFileId(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => self::AGENT_ADMIN, 'role' => UserRole::Admin]));
        CurrentBot::run($bot, fn(): array => $this->service(DefaultTutorials::class)->seed());
        $guide = CurrentBot::run($bot, static fn(): TutorialGuide => TutorialGuide::query()->where('title', 'v2rayN')->firstOrFail());
        $this->telegramFiles(['AgAD-agent' => ['photos/file_9.jpg', self::JPEG]]);

        $this->sendTo($bot, $this->tap(Nav::to('tug', 'md', $guide->id), chat: self::AGENT_ADMIN));
        $this->sendTo($bot, $this->message(null, ['photo' => [['file_id' => 'AgAD-agent', 'file_size' => strlen(self::JPEG)]]], chat: self::AGENT_ADMIN));

        $media = CurrentBot::run($bot, static fn(): TutorialMedia => TutorialMedia::query()->sole());
        self::assertSame([$bot->id, (string) strstr(FakeTelegram::AGENT_TOKEN, ':', true)], [$media->bot_id, $media->telegram_bot], 'their shop\'s, by their bot\'s file id');
        self::assertNotNull($media->path);
        self::assertSame(0, TutorialMedia::query()->count(), 'none in the main shop');

        $this->sendTo($bot, $this->tap(Nav::to('tu'), chat: self::AGENT_ADMIN));
        self::assertMatchesRegularExpression('/💾 فایل‌های آموزش: [۰-۹٫]+ مگابایت از ۳۰۰ مگابایت/u', $this->said()[0], 'what their file takes of the quota');
    }

    public function testAnAgentsButtonNamingTheMainShopsTutorialsChangesNothing(): void
    {
        $android = $this->platform('🤖 اندروید');
        $guide = $this->guide($android, 'v2rayNG');
        $link = $this->service(GuideMedia::class)->addLink($guide, ['url' => 'https://youtu.be/abc']);
        $before = [TutorialPlatform::query()->count(), TutorialGuide::query()->count(), TutorialMedia::query()->count()];
        $bot = $this->agentBot();
        CurrentBot::run($bot, fn(): array => $this->service(DefaultTutorials::class)->seed());
        $theirs = CurrentBot::run($bot, static fn(): TutorialPlatform => TutorialPlatform::query()->oldest('id')->firstOrFail());

        foreach ([
            Nav::to('tup', 'tog', $android->id, 0), Nav::to('tup', 'gone', $android->id), Nav::to('tup', 'gnew', $android->id),
            Nav::to('tug', 'tog', $guide->id, 0), Nav::to('tug', 'gone', $guide->id), Nav::to('tug', 'cpt', $guide->id, $theirs->id), Nav::to('tug', 'mvt', $guide->id, $theirs->id),
            Nav::to('tum', 'capx', $link->id), Nav::to('tum', 'gone', $link->id),
        ] as $forged) {
            $this->sendTo($bot, $this->tap($forged, chat: self::AGENT_TELEGRAM_ID));
            self::assertStringNotContainsString('v2rayNG</b>', $this->said()[0] ?? '', "{$forged}: not theirs to read");
            self::assertNotSame(Admin::INPUT, CurrentBot::run($bot, fn(): ?string => $this->service(SessionStore::class)->load(self::AGENT_TELEGRAM_ID)->state()), "{$forged}: nothing asked");
        }

        self::assertSame($before, [TutorialPlatform::query()->count(), TutorialGuide::query()->count(), TutorialMedia::query()->count()], 'nothing deleted');
        self::assertSame([true, true, $android->id], [$android->refresh()->is_active, $guide->refresh()->is_active, $guide->platform_id], 'switched or moved');
        self::assertSame(12, CurrentBot::run($bot, static fn(): int => TutorialGuide::query()->count()), 'nor copied to their shop');
    }

    public function testTheSettingsSearchFindsTheArea(): void
    {
        foreach (['آموزش', 'آموزش‌ها', 'راهنما', 'ویدیو آموزشی', 'tutorial', 'guide', 'کلاینت', 'اندروید'] as $word) {
            $found = array_map(static fn($entry): string => $entry->screen, SettingsIndex::find($word, static fn(): bool => true));
            self::assertContains('tu', $found, "«{$word}» finds «📚 آموزش‌ها»");
        }
        self::assertSame('tu', SettingsIndex::find('آموزش', static fn(): bool => true)[0]->screen ?? null, 'first for its own word');

        $this->owner();
        $this->tapAs(Nav::to('ss'));
        $this->sayAs('آموزش');
        self::assertContains(Nav::to('tu'), $this->callbacks($this->windowCall()), 'a result opens the area');
        self::assertSame(TutorialsFmt::TITLE, '📚 آموزش‌ها');
    }

    private function platform(string $name): TutorialPlatform
    {
        return TutorialPlatform::query()->where('name', $name)->sole();
    }

    private function guide(TutorialPlatform $platform, string $title): TutorialGuide
    {
        return TutorialGuide::query()->where('platform_id', $platform->id)->where('title', $title)->sole();
    }

    /**
     * Telegram hands the bot these files: by file id, the path getFile answers and the bytes behind it.
     *
     * @param array<string, array{0: string, 1: string}> $files
     */
    private function telegramFiles(array $files): void
    {
        $telegram = $this->telegram();
        $telegram->on('getFile', static fn(array $params): array => isset($files[$params['file_id']])
            ? ['file_id' => $params['file_id'], 'file_path' => $files[$params['file_id']][0], 'file_size' => strlen($files[$params['file_id']][1])]
            : ['file_id' => $params['file_id']]);
        foreach ($files as [$path, $bytes]) {
            $telegram->on(basename($path), static fn(): Response => new Response(200, [], $bytes));
        }
    }
}
