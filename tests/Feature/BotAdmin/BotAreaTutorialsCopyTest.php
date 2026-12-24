<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Admin\Sections\Bot\Tutorials\TutorialsFmt;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Session\SessionStore;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\DefaultTutorials;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Services\Tutorials;
use App\Modules\Tutorials\Support\Limits;
use App\Modules\Users\Enums\UserRole;
use App\Support\Persian;
use GuzzleHttp\Psr7\Response;
use Tests\BotTestCase;
use Tests\Support\FakeTelegram;

/**
 * What 0.13.0 gave «📚 آموزش‌ها» in the bot's management: «📑 کپی آموزش» — a device picked, the guide's own first, the
 * copy made at a tap, switched off under the first free title (none left there: a name asked), its page opened, a
 * double tap making one, refused as the panel refuses it once the device is full —; «🔁 جایگزینی فایل» — a file sent the
 * usual way taking a file item's place as a new item, its caption and place kept, the old one and its file gone, an
 * album's later files deleted quietly; never for a link nor in another shop's bot —; «📥 کپی از فروشگاه اصلی» in an
 * agent's shop alone — its own bot, or the owner working it —, asked first, then what it added and left out over the
 * devices, a double tap running it once; and an item whose file could not be checked said as that, not as a file gone.
 */
final class BotAreaTutorialsCopyTest extends BotTestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00the-picture";
    private const MP4 = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00the-video";

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
    }

    public function testAGuideIsCopiedToItsOwnDeviceOrAnotherAtATap(): void
    {
        $this->owner();
        $android = $this->platform('🤖 اندروید');
        $ios = $this->platform('🍏 آیفون و آیپد');
        $mac = $this->platform('🍎 مک');
        $mac->forceFill(['is_active' => false])->save();
        $guide = $this->guide($android, 'v2rayNG');
        $this->telegramFiles(['AgAD-1' => ['photos/file_1.jpg', self::JPEG]]);
        $photo = $this->service(GuideMedia::class)->keepFromTelegram($guide, MediaKind::Photo, 'AgAD-1', size: strlen(self::JPEG), caption: 'مرحله اول');
        $this->service(GuideMedia::class)->addLink($guide, ['url' => 'https://youtu.be/abc']);
        // Neither on the host nor in any bot: nothing to copy.
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'sort' => 9]);

        $this->tapAs(Nav::to('tug', 'show', $guide->id));
        self::assertContains(Nav::to('tug', 'cp', $guide->id), $this->callbacks(0));
        $this->tapAs(Nav::to('tug', 'cp', $guide->id));
        self::assertStringContainsString('📑 کپی «v2rayNG»', $this->said()[0]);
        $targets = array_values(array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, Nav::to('tug', 'cpt', $guide->id) . ':')));
        self::assertSame(Nav::to('tug', 'cpt', $guide->id, $android->id), $targets[0], 'its own device first');
        self::assertCount(4, $targets, 'every device of the shop');
        $labels = $this->buttonLabels(0);
        self::assertContains('🟢 🤖 اندروید · همین دستگاه', $labels);
        self::assertContains('⏸ 🍎 مک', $labels, 'a device switched off marked as the section marks it');

        // On its own device: under «(کپی)», switched off, its media but the one nothing holds, its page opened.
        $this->tapAs(Nav::to('tug', 'cpt', $guide->id, $android->id));
        $copy = $this->guide($android, 'v2rayNG (کپی)');
        self::assertSame([false, false, $guide->body, $guide->links], [$copy->is_active, $copy->featured, $copy->body, $copy->links]);
        self::assertSame('✅ کپی آموزش ساخته شد؛ خاموش است تا آماده شود. ۱ رسانه کپی نشد؛ فایلش نه روی سرور پیدا شد نه در ربات، یا وضعیتش خوانده نشد.', $this->popup());
        self::assertStringContainsString('<b>📖 v2rayNG (کپی)</b>', $this->said()[0], 'the copy\'s page');
        self::assertContains(Nav::to('tug', 'cp', $copy->id), $this->callbacks($this->windowCall()));
        $media = TutorialMedia::query()->where('guide_id', $copy->id)->oldest('sort')->get();
        self::assertSame([MediaKind::Photo, MediaKind::Link], [$media[0]->kind, $media[1]->kind]);
        self::assertSame('مرحله اول', $media[0]->caption);
        $files = $this->service(TutorialFiles::class);
        self::assertNotSame($files->pathOf($photo), $files->pathOf($media[0]), 'a file of its own');
        self::assertSame(self::JPEG, file_get_contents((string) $files->pathOf($media[0])));

        // The same device again before the list shows anew (a double tap): the copy made, not another.
        $this->tapAs(Nav::to('tug', 'cpt', $guide->id, $android->id));
        self::assertSame(1, TutorialGuide::query()->where('title', 'like', 'v2rayNG (%')->count());
        self::assertStringContainsString('<b>📖 v2rayNG (کپی)</b>', $this->said()[0]);

        // Another device, which has no guide of that title: the title as it is.
        $this->tapAs(Nav::to('tug', 'cp', $guide->id));
        $this->tapAs(Nav::to('tug', 'cpt', $guide->id, $ios->id));
        $there = $this->guide($ios, 'v2rayNG');
        self::assertFalse($there->is_active);
        self::assertSame('v2rayNG', TutorialGuide::query()->where('platform_id', $ios->id)->orderByDesc('sort')->value('title'), 'after the device\'s guides');
        self::assertSame('✅ کپی آموزش ساخته شد؛ خاموش است تا آماده شود. ۱ رسانه کپی نشد؛ فایلش نه روی سرور پیدا شد نه در ربات، یا وضعیتش خوانده نشد.', $this->popup());

        // Again on its own device, the list drawn anew: the next free title.
        $this->tapAs(Nav::to('tug', 'cp', $guide->id));
        $this->tapAs(Nav::to('tug', 'cpt', $guide->id, $android->id));
        self::assertNotNull(TutorialGuide::query()->where('platform_id', $android->id)->where('title', 'v2rayNG (کپی ۲)')->first());
    }

    public function testACopyToAFullDeviceIsRefusedAsThePanelRefusesIt(): void
    {
        $this->owner();
        $android = $this->platform('🤖 اندروید');
        $guide = $this->guide($android, 'Happ');
        foreach (range(TutorialGuide::query()->where('platform_id', $android->id)->count() + 1, Limits::GUIDES) as $n) {
            TutorialGuide::query()->create(['platform_id' => $android->id, 'title' => "App {$n}", 'sort' => $n]);
        }

        $this->tapAs(Nav::to('tug', 'cp', $guide->id));
        $this->tapAs(Nav::to('tug', 'cpt', $guide->id, $android->id));
        self::assertSame(Tutorials::guidesFull(), $this->popup());
        self::assertSame(Limits::GUIDES, TutorialGuide::query()->where('platform_id', $android->id)->count(), 'nothing made');
    }

    public function testACopyWithNoFreeTitleAsksForAName(): void
    {
        $this->owner();
        $android = $this->platform('🤖 اندروید');
        $ios = $this->platform('🍏 آیفون و آیپد');
        $guide = $this->guide($android, 'v2rayNG');
        // Neither on the host nor in any bot, two of them: said as more than one.
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'sort' => 1]);
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Photo, 'sort' => 2]);
        // Every title a copy is given by itself is taken on the iPhone's device.
        foreach (['', ' (کپی)', ...array_map(static fn(int $n): string => ' (کپی ' . Persian::number($n) . ')', range(2, 9))] as $i => $mark) {
            TutorialGuide::query()->create(['platform_id' => $ios->id, 'title' => 'v2rayNG' . $mark, 'sort' => 50 + $i]);
        }
        $guides = TutorialGuide::query()->count();
        $sessions = $this->service(SessionStore::class);

        $this->tapAs(Nav::to('tug', 'cp', $guide->id));
        $this->tapAs(Nav::to('tug', 'cpt', $guide->id, $ios->id));
        self::assertStringContainsString('یک نام برای کپی بفرستید', $this->said()[0], 'a name asked, not a refusal to read and dismiss');
        self::assertStringContainsString('حداکثر ۶۴ کاراکتر', $this->said()[0]);
        self::assertContains(Nav::to('tug', 'show', $guide->id), $this->callbacks(0), '«انصراف» back to the guide');
        self::assertSame(Admin::INPUT, $sessions->load(self::OWNER)->state());
        self::assertSame($guides, TutorialGuide::query()->count(), 'nothing made yet');

        // A name the device has: the question again, saying why.
        $this->sayAs('v2rayNG (کپی ۲)');
        self::assertStringContainsString('یک نام برای کپی بفرستید', $this->said()[0]);
        self::assertStringContainsString(Tutorials::GUIDE_TAKEN, $this->said()[0]);
        self::assertSame(Admin::INPUT, $sessions->load(self::OWNER)->state());
        self::assertSame($guides, TutorialGuide::query()->count());

        $this->sayAs('v2rayNG برای آیفون');
        $copy = $this->guide($ios, 'v2rayNG برای آیفون');
        self::assertFalse($copy->is_active);
        self::assertStringContainsString('✅ کپی آموزش ساخته شد؛ خاموش است تا آماده شود. ۲ رسانه کپی نشد؛ فایلشان نه روی سرور پیدا شد نه در ربات، یا وضعیتشان خوانده نشد.', $this->said()[0]);
        self::assertStringContainsString('<b>📖 v2rayNG برای آیفون</b>', $this->said()[0], 'the copy\'s page');
        self::assertNull($sessions->load(self::OWNER)->state());

        // Asked again, and the device full by the time the name comes: no name would do — the guide, saying why.
        $this->tapAs(Nav::to('tug', 'cp', $guide->id));
        $this->tapAs(Nav::to('tug', 'cpt', $guide->id, $ios->id));
        foreach (range(TutorialGuide::query()->where('platform_id', $ios->id)->count() + 1, Limits::GUIDES) as $n) {
            TutorialGuide::query()->create(['platform_id' => $ios->id, 'title' => "App {$n}", 'sort' => 100 + $n]);
        }
        $this->sayAs('v2rayNG تازه');
        self::assertStringContainsString(Tutorials::guidesFull(), $this->said()[0]);
        self::assertStringContainsString('<b>📖 v2rayNG</b>', $this->said()[0]);
        self::assertNull($sessions->load(self::OWNER)->state());
    }

    public function testAPhotoIsReplacedByAVideoSentToTheBot(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'Hiddify');
        $this->telegramFiles(['AgAD-1' => ['photos/file_1.jpg', self::JPEG], 'BAAD-new' => ['videos/file_2.mp4', self::MP4], 'AgAD-2' => ['photos/file_3.jpg', self::JPEG]]);
        $media = $this->service(GuideMedia::class);
        $link = $media->addLink($guide, ['url' => 'https://youtu.be/abc']);
        $photo = $media->keepFromTelegram($guide, MediaKind::Photo, 'AgAD-1', size: strlen(self::JPEG), caption: '<b>مرحله</b> اول');
        $old = (string) $this->service(TutorialFiles::class)->pathOf($photo);
        self::assertFileExists($old);

        $this->tapAs(Nav::to('tum', 'show', $photo->id));
        self::assertContains(Nav::to('tum', 'rp', $photo->id), $this->callbacks(0));
        $this->tapAs(Nav::to('tum', 'rp', $photo->id));
        self::assertStringContainsString('جایگزینی فایل', $this->said()[0]);
        self::assertStringContainsString('توضیح و جایگاهش همین می‌ماند', $this->said()[0]);
        self::assertSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state());

        // Words are no file: refused over the question, which still waits.
        $this->sayAs('یک ویدیو');
        self::assertStringContainsString('یک عکس، ویدیو، GIF یا فایل بفرستید', $this->said()[0]);
        self::assertSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state());

        $this->send($this->message(null, ['video' => ['file_id' => 'BAAD-new', 'file_name' => 'install.mp4', 'mime_type' => 'video/mp4', 'file_size' => strlen(self::MP4)], 'caption' => 'نادیده'], chat: self::OWNER));
        self::assertNull(TutorialMedia::query()->find($photo->id), 'the old item gone');
        self::assertFileDoesNotExist($old, 'its file with it');
        $new = TutorialMedia::query()->where('guide_id', $guide->id)->where('kind', MediaKind::Video)->sole();
        self::assertNotSame($photo->id, $new->id, 'a new item: its file\'s address is another');
        self::assertSame(['<b>مرحله</b> اول', $photo->sort, 'BAAD-new', (string) FakeTelegram::BOT_ID, 'install.mp4'], [$new->caption, $new->sort, $new->telegram_file_id, $new->telegram_bot, $new->file_name], 'its caption and place kept, the sent file\'s id');
        self::assertSame(self::MP4, file_get_contents((string) $this->service(TutorialFiles::class)->pathOf($new)));
        self::assertStringContainsString('✅ فایل جایگزین شد', $this->said()[0]);
        self::assertStringContainsString('<b>🎬 ویدیو ۲</b>', $this->said()[0], 'the new item\'s page');
        self::assertContains(Nav::to('tum', 'rp', $new->id), $this->callbacks($this->windowCall()));

        // The old page's buttons find it gone.
        $this->tapAs(Nav::to('tum', 'cap', $photo->id));
        self::assertSame('این رسانه دیگر نیست.', $this->popup());

        // An album: its first alone, said.
        $this->tapAs(Nav::to('tum', 'rp', $new->id));
        $this->send($this->message(null, ['photo' => [['file_id' => 'AgAD-2', 'file_size' => strlen(self::JPEG)]], 'media_group_id' => 'album-1'], chat: self::OWNER));
        $latest = TutorialMedia::query()->where('guide_id', $guide->id)->where('kind', MediaKind::Photo)->sole();
        self::assertSame($new->sort, $latest->sort);
        self::assertStringContainsString('از آلبوم فقط فایل اول جایگزین شد', $this->said()[0]);

        // A link has no file: no button, and an old one refused.
        $this->tapAs(Nav::to('tum', 'show', $link->id));
        self::assertNotContains(Nav::to('tum', 'rp', $link->id), $this->callbacks(0));
        $this->tapAs(Nav::to('tum', 'rp', $link->id));
        self::assertSame(GuideMedia::NO_FILE_IN_A_LINK, $this->popup());
        self::assertNotSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state(), 'nothing asked');
    }

    public function testTheRestOfAnAlbumSentAtTheReplaceIsDeletedQuietly(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'Hiddify');
        $this->telegramFiles(['AgAD-1' => ['photos/file_1.jpg', self::JPEG], 'AgAD-2' => ['photos/file_2.jpg', self::JPEG], 'AgAD-3' => ['photos/file_3.jpg', self::JPEG], 'BAAD-4' => ['videos/file_4.mp4', self::MP4]]);
        $photo = $this->service(GuideMedia::class)->keepFromTelegram($guide, MediaKind::Photo, 'AgAD-1', size: strlen(self::JPEG));
        $sessions = $this->service(SessionStore::class);
        $album = static fn(int $message, array $file): array => $file + ['media_group_id' => '13958426180123', 'message_id' => $message];

        $this->tapAs(Nav::to('tum', 'rp', $photo->id));
        $this->send($this->message(null, $album(501, ['photo' => [['file_id' => 'AgAD-2', 'file_size' => strlen(self::JPEG)]]]), chat: self::OWNER));
        $new = TutorialMedia::query()->where('guide_id', $guide->id)->sole();
        self::assertSame('AgAD-2', $new->telegram_file_id, 'the album\'s first in its place');
        self::assertStringContainsString('از آلبوم فقط فایل اول جایگزین شد', $this->said()[0]);
        self::assertStringContainsString('<b>🖼 عکس ۱</b>', $this->said()[0], 'the new item\'s page');
        // Its later items each come as an update of their own, maybe sent before this one was done: still taken here.
        self::assertSame(Admin::INPUT, $sessions->load(self::OWNER)->state());

        // The rest of it: deleted from the chat, nothing drawn — no «متوجه نشدم», no window over the new item's page.
        foreach ([502 => ['photo' => [['file_id' => 'AgAD-3', 'file_size' => strlen(self::JPEG)]]], 503 => ['video' => ['file_id' => 'BAAD-4', 'file_size' => strlen(self::MP4)]]] as $message => $file) {
            $this->send($this->message(null, $album($message, $file), chat: self::OWNER));
            self::assertSame(['deleteMessage'], $this->calls(), "item {$message} of the album");
            self::assertSame((string) $message, $this->params(0)['message_id']);
        }
        self::assertSame([$new->id], TutorialMedia::query()->where('guide_id', $guide->id)->pluck('id')->all(), 'the new item as it was');
        self::assertSame('AgAD-2', TutorialMedia::query()->findOrFail($new->id)->telegram_file_id);

        // Anything else ends it: the new item's page, as after any answer, and the chat waits for nothing.
        $this->sayAs('سلام');
        self::assertStringContainsString('<b>🖼 عکس ۱</b>', $this->said()[0]);
        self::assertNull($sessions->load(self::OWNER)->state());
    }

    public function testAnItemGoneWhileItsFileIsReplacedShowsItsPageNotTheQuestion(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'Happ');
        $this->telegramFiles(['AgAD-1' => ['photos/file_1.jpg', self::JPEG], 'AgAD-2' => ['photos/file_2.jpg', self::JPEG]]);
        $photo = $this->service(GuideMedia::class)->keepFromTelegram($guide, MediaKind::Photo, 'AgAD-1', size: strlen(self::JPEG));
        $this->tapAs(Nav::to('tum', 'rp', $photo->id));

        // Deleted in the panel the moment the bot first reads it: the service then finds it gone (`status`).
        $deleted = false;
        $this->whileListening('eloquent.retrieved: ' . TutorialMedia::class, static function (TutorialMedia $read) use (&$deleted): void {
            if (!$deleted) {
                $deleted = true;
                TutorialMedia::query()->whereKey($read->id)->delete();
            }
        }, fn() => $this->send($this->message(null, ['photo' => [['file_id' => 'AgAD-2', 'file_size' => strlen(self::JPEG)]]], chat: self::OWNER)));

        self::assertTrue($deleted);
        self::assertStringContainsString('این رسانه دیگر نیست.', $this->said()[0]);
        self::assertStringNotContainsString('جایگزینی فایل', $this->said()[0], 'not the question again');
        self::assertNull($this->service(SessionStore::class)->load(self::OWNER)->state(), 'waiting for nothing');
        self::assertSame(0, TutorialMedia::query()->where('guide_id', $guide->id)->count());
    }

    public function testAFileIsNotReplacedInAnAgentsShopWorkedFromTheMainBot(): void
    {
        $this->owner(UserRole::Admin);
        $bot = $this->agentBot();
        CurrentBot::run($bot, fn(): array => $this->service(DefaultTutorials::class)->seed());
        $kept = CurrentBot::run($bot, static fn(): TutorialMedia => TutorialMedia::query()->create([
            'guide_id' => TutorialGuide::query()->where('title', 'Streisand')->firstOrFail()->id,
            'kind' => MediaKind::Photo,
            'telegram_file_id' => 'AgAD-agent',
            'telegram_bot' => (string) strstr(FakeTelegram::AGENT_TOKEN, ':', true),
            'sort' => 1,
        ]));
        $sessions = $this->service(SessionStore::class);

        $this->tapAs(Nav::to('shop', 'pick', $bot->id));
        $this->tapAs(Nav::to('tum', 'rp', $kept->id));
        self::assertSame(TutorialsFmt::OWN_BOT, $this->popup(), 'refused where adding a file is');
        self::assertNotSame(Admin::INPUT, $sessions->load(self::OWNER)->state(), 'nothing asked');
        self::assertSame('AgAD-agent', CurrentBot::run($bot, static fn(): ?string => TutorialMedia::query()->find($kept->id)?->telegram_file_id), 'the item as it was');

        // Asked in the main shop, the agent's shop then on screen under the question still waiting: the file is refused as
        // it comes, the item left as it was.
        $this->tapAs(Nav::to('shop', 'pick', CurrentBot::id()));
        $main = TutorialMedia::query()->create(['guide_id' => $this->guide($this->platform('🤖 اندروید'), 'v2rayNG')->id, 'kind' => MediaKind::Photo, 'telegram_file_id' => 'AgAD-main', 'telegram_bot' => (string) FakeTelegram::BOT_ID, 'sort' => 1]);
        $this->tapAs(Nav::to('tum', 'rp', $main->id));
        self::assertSame(Admin::INPUT, $sessions->load(self::OWNER)->state());
        $session = $sessions->load(self::OWNER);
        $session->put(Admin::FACT, ['shop' => $bot->id] + (array) $session->get(Admin::FACT, []));
        $session->save();
        $this->send($this->message(null, ['photo' => [['file_id' => 'AgAD-new', 'file_size' => strlen(self::JPEG)]]], chat: self::OWNER));
        self::assertStringContainsString(TutorialsFmt::OWN_BOT, $this->said()[0], 'said over the question');
        self::assertSame(Admin::INPUT, $sessions->load(self::OWNER)->state(), 'which still waits');
        self::assertSame('AgAD-main', TutorialMedia::query()->find($main->id)?->telegram_file_id, 'the item as it was');
    }

    public function testCopyFromTheMainShopIsOfferedInAnAgentsShopNotTheMainOneAskedFirstThenCounted(): void
    {
        $this->owner(UserRole::Admin);
        $bot = $this->agentBot();
        [$devices, $guides] = $this->mainShopsMedia();

        // Not in the main shop: the screen itself says no, whatever the panel's routes say — an old or made-up button asks
        // nothing, sends nothing.
        $this->tapAs(Nav::to('tu'));
        self::assertNotContains(Nav::to('tu', 'cm'), $this->callbacks(0));
        $this->tapAs(Nav::to('tu', 'cm'));
        self::assertStringNotContainsString('اضافه شوند؟', $this->said()[0], 'nothing asked');
        $this->tapAs(Nav::to('tu', 'cmd'));
        self::assertNull($this->popup(), 'no request refused');

        // The owner on the agent's shop: offered, asked first.
        $this->tapAs(Nav::to('shop', 'pick', $bot->id));
        $this->tapAs(Nav::to('tu'));
        self::assertContains(Nav::to('tu', 'cm'), $this->callbacks(0));
        self::assertStringContainsString('📥 کپی از فروشگاه اصلی', $this->said()[0], 'said beside the defaults while the shop has none');
        $this->tapAs(Nav::to('tu', 'cm'));
        self::assertStringContainsString('آموزش‌های فروشگاه اصلی اضافه شوند؟', $this->said()[0]);
        self::assertStringContainsString('۳۰۰ مگابایت', $this->said()[0]);
        self::assertStringContainsString('فقط در ربات اصلی', $this->said()[0]);
        self::assertStringContainsString('چیزی پاک یا عوض نمی‌شود', $this->said()[0]);
        self::assertSame(0, CurrentBot::run($bot, static fn(): int => TutorialPlatform::query()->count()), 'nothing before the yes');
        self::assertContains(Nav::to('tu', 'cmd'), $this->callbacks(0));

        $this->tapAs(Nav::to('tu', 'cmd'));
        $counted = '✅ ' . Persian::number($devices) . ' دستگاه، ' . Persian::number($guides) . ' آموزش و ۲ رسانه اضافه شد؛ ۱ فایل که فقط در ربات اصلی بود کپی نشد';
        self::assertStringStartsWith('<b>' . $counted . '</b>', $this->said()[0], 'over the devices drawn anew, to read after the tap\'s answer is gone');
        self::assertSame($devices, CurrentBot::run($bot, static fn(): int => TutorialPlatform::query()->count()));
        self::assertMatchesRegularExpression('/💾 فایل‌های آموزش: [۰-۹٫]+ (?:کیلو|مگا)?بایت از ۳۰۰ مگابایت/u', $this->said()[0], 'the screen again, its file counted');

        // The yes again before it is asked anew (a double tap): what it did, not done again.
        $this->tapAs(Nav::to('tu', 'cmd'));
        self::assertStringStartsWith('<b>' . $counted . '</b>', $this->said()[0]);
        self::assertStringNotContainsString('چیزی اضافه نشد', $this->said()[0]);

        // Asked anew: done again — nothing left to add.
        $this->tapAs(Nav::to('tu', 'cm'));
        $this->tapAs(Nav::to('tu', 'cmd'));
        self::assertStringContainsString('چیزی اضافه نشد', $this->said()[0]);
        self::assertSame($devices, CurrentBot::run($bot, static fn(): int => TutorialPlatform::query()->count()));
    }

    public function testTheAgentCopiesFromTheMainShopInTheirOwnBot(): void
    {
        $bot = $this->agentBot();
        [$devices, $guides] = $this->mainShopsMedia();

        $this->sendTo($bot, $this->tap(Nav::to('tu'), chat: self::AGENT_TELEGRAM_ID));
        self::assertContains(Nav::to('tu', 'cm'), $this->callbacks(0));
        self::assertStringContainsString('📥 کپی از فروشگاه اصلی', $this->said()[0], 'said beside the defaults while the shop has none');
        $this->sendTo($bot, $this->tap(Nav::to('tu', 'cm'), chat: self::AGENT_TELEGRAM_ID));
        self::assertStringContainsString('آموزش‌های فروشگاه اصلی اضافه شوند؟', $this->said()[0]);
        self::assertContains(Nav::to('tu', 'cmd'), $this->callbacks(0));
        self::assertSame(0, CurrentBot::run($bot, static fn(): int => TutorialPlatform::query()->count()), 'nothing before the yes');

        $this->sendTo($bot, $this->tap(Nav::to('tu', 'cmd'), chat: self::AGENT_TELEGRAM_ID));
        $counted = '✅ ' . Persian::number($devices) . ' دستگاه، ' . Persian::number($guides) . ' آموزش و ۲ رسانه اضافه شد؛ ۱ فایل که فقط در ربات اصلی بود کپی نشد';
        self::assertStringStartsWith('<b>' . $counted . '</b>', $this->said()[0], 'over their devices drawn anew');
        self::assertMatchesRegularExpression('/💾 فایل‌های آموزش: [۰-۹٫]+ (?:کیلو|مگا)?بایت از ۳۰۰ مگابایت/u', $this->said()[0], 'their file counted in their quota');
        self::assertSame($devices, CurrentBot::run($bot, static fn(): int => TutorialPlatform::query()->count()), 'in their shop');
        $photo = CurrentBot::run($bot, static fn(): TutorialMedia => TutorialMedia::query()->where('kind', MediaKind::Photo)->sole());
        self::assertSame([null, true], [$photo->telegram_file_id, str_starts_with((string) $photo->path, $bot->id . '/')], 'a file of their own, never the main bot\'s file id');
    }

    public function testAnItemWhoseCheckFailedIsSaidSoNotAsAFileGone(): void
    {
        $this->owner();
        $guide = $this->guide($this->platform('🤖 اندروید'), 'Happ');
        $odd = TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'sort' => 1]);
        $other = TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'caption' => 'مرحله دوم', 'sort' => 2]);
        // A kind this version does not know: its check throws (Tutorials::presentMedia()).
        TutorialMedia::query()->whereKey([$odd->id, $other->id])->update(['kind' => 'hologram']);

        $this->tapAs(Nav::to('tug', 'show', $guide->id));
        self::assertStringContainsString('<b>' . TutorialsFmt::UNCHECKED . '</b>', $this->said()[0]);
        self::assertStringContainsString(TutorialsFmt::UNCHECKED_WHY, $this->said()[0]);
        self::assertStringNotContainsString('⚠️ فایل در دسترس نیست', $this->said()[0]);

        $this->tapAs(Nav::to('tum', 'show', $odd->id));
        self::assertStringContainsString('کجا دیده می‌شود: <b>' . TutorialsFmt::UNCHECKED . '</b>', $this->said()[0]);
        self::assertStringContainsString(TutorialsFmt::UNCHECKED_WHY, $this->said()[0]);
        self::assertStringNotContainsString('نه روی سرور هست و نه در ربات', $this->said()[0]);
        self::assertContains(Nav::to('tum', 'del', $odd->id), $this->callbacks(0));

        // Its page still lets it go.
        $this->tapAs(Nav::to('tum', 'del', $odd->id));
        $this->tapAs(Nav::to('tum', 'gone', $odd->id));
        self::assertNull(TutorialMedia::query()->find($odd->id));
        self::assertStringContainsString('<b>📖 Happ</b>', $this->said()[0], 'its guide\'s page after');

        // Or replaced, as its page says to.
        $this->telegramFiles(['AgAD-9' => ['photos/file_9.jpg', self::JPEG]]);
        $this->tapAs(Nav::to('tum', 'rp', $other->id));
        $this->send($this->message(null, ['photo' => [['file_id' => 'AgAD-9', 'file_size' => strlen(self::JPEG)]]], chat: self::OWNER));
        self::assertNull(TutorialMedia::query()->find($other->id));
        $new = TutorialMedia::query()->where('guide_id', $guide->id)->sole();
        self::assertSame([MediaKind::Photo, 'مرحله دوم'], [$new->kind, $new->caption]);
        self::assertStringContainsString('✅ فایل جایگزین شد', $this->said()[0]);
        self::assertStringContainsString('کجا دیده می‌شود: <b>✅ ربات، مینی‌اپ و وب‌سایت</b>', $this->said()[0]);
    }

    public function testTheFilesLineSaysWhenTheirSizeCouldNotBeRead(): void
    {
        $quota = Limits::AGENT_QUOTA;

        self::assertSame('💾 فایل‌های آموزش: حجمشان این بار خوانده نشد؛ سقف آن‌ها ۳۰۰ مگابایت است', TutorialsFmt::usage(['usage' => ['bytes' => null, 'quota' => $quota]]), 'an agent\'s shop: its quota still said');
        self::assertNull(TutorialsFmt::usage(['usage' => ['bytes' => null, 'quota' => null]]), 'the main shop: no line');
        self::assertStringStartsWith('💾 فایل‌های آموزش: ', (string) TutorialsFmt::usage(['usage' => ['bytes' => 0, 'quota' => $quota]]), 'none yet: counted, not unread');
        self::assertStringNotContainsString('خوانده نشد', (string) TutorialsFmt::usage(['usage' => ['bytes' => 0, 'quota' => $quota]]));
    }

    /**
     * The main shop's «🤖 اندروید» › v2rayNG given a photo on the host, a link and a video only the main bot holds: how
     * many devices and guides customers see there.
     *
     * @return array{int, int}
     */
    private function mainShopsMedia(): array
    {
        $guide = $this->guide($this->platform('🤖 اندروید'), 'v2rayNG');
        $this->telegramFiles(['AgAD-1' => ['photos/file_1.jpg', self::JPEG]]);
        $this->service(GuideMedia::class)->keepFromTelegram($guide, MediaKind::Photo, 'AgAD-1', size: strlen(self::JPEG));
        $this->service(GuideMedia::class)->addLink($guide, ['url' => 'https://youtu.be/abc']);
        // The main bot's alone: its file id is no other bot's.
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'BAAD-main', 'telegram_bot' => (string) FakeTelegram::BOT_ID, 'size' => 30 * 1024 * 1024, 'sort' => 9]);

        return [
            TutorialPlatform::query()->where('is_active', true)->count(),
            TutorialGuide::query()->where('is_active', true)->whereIn('platform_id', TutorialPlatform::query()->where('is_active', true)->select('id'))->count(),
        ];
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
