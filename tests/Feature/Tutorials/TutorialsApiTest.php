<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\Tutorials;
use App\Modules\Tutorials\Support\Limits;
use App\Support\Validation;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;

/**
 * The panels' «آموزش‌ها»: the shop's devices and their guides — listed with the limits and what the files take, added,
 * refused in Persian, changed, moved, switched, ordered each list on its own, deleted —, the defaults added back, an
 * agent's shop its own, and the panel told of each change (the `tutorials` area).
 */
final class TutorialsApiTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testTheScreenListsTheShopsTutorialsWithTheLimitsAndTheKinds(): void
    {
        $screen = $this->decode($this->get('/api/admin/tutorials'));

        self::assertSame(['🤖 اندروید', '🍏 آیفون و آیپد', '💻 ویندوز', '🍎 مک'], array_column($screen['platforms'], 'name'));
        self::assertSame(['v2rayNG', 'Happ', 'Hiddify'], array_column($screen['platforms'][0]['guides'], 'title'));
        self::assertSame(['android', true, null], [$screen['platforms'][0]['kind'], $screen['platforms'][0]['is_active'], $screen['platforms'][0]['note']]);
        $v2rayNg = $screen['platforms'][0]['guides'][0];
        self::assertSame([true, 'v2rayng://install-sub?url={link_encoded}#{name}', [], 'Google Play'], [$v2rayNg['featured'], $v2rayNg['import_url'], $v2rayNg['media'], $v2rayNg['links'][0]['label']]);
        self::assertSame([], $screen['platforms'][0]['guides'][1]['links'], 'none is an empty list');

        self::assertSame([
            'platforms' => 20, 'guides' => 30, 'media' => 10, 'links' => 6,
            'photo_bytes' => 10 * 1024 * 1024, 'video_bytes' => 50 * 1024 * 1024, 'document_bytes' => 50 * 1024 * 1024,
        ], array_diff_key($screen['limits'], ['upload_bytes' => true]));
        self::assertIsInt($screen['limits']['upload_bytes']);
        self::assertSame(['bytes' => 0, 'quota' => null], $screen['usage'], 'the main shop has no quota');
        self::assertSame(['android', 'ios', 'windows', 'macos', 'linux', 'tv', 'other'], array_column($screen['kinds'], 'kind'));
        self::assertSame('تلویزیون', $screen['kinds'][5]['label']);
    }

    public function testAPlatformIsAddedRefusedInPersianChangedSwitchedAndDeletedWithItsGuides(): void
    {
        $added = $this->postJson('/api/admin/tutorials/platforms', ['name' => ' 📺 تلویزیون ', 'kind' => 'tv', 'note' => 'برای <b>اندروید تی‌وی</b>']);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $tv = $this->decode($added)['platform'];
        self::assertSame(['📺 تلویزیون', 'tv', 'برای <b>اندروید تی‌وی</b>', true, 5, []], [$tv['name'], $tv['kind'], $tv['note'], $tv['is_active'], $tv['sort'], $tv['guides']]);

        $this->assertRefusedUnder('name', Tutorials::PLATFORM_TAKEN, $this->postJson('/api/admin/tutorials/platforms', ['name' => '📺 تلویزیون']));
        $this->assertRefusedUnder('name', 'نام دستگاه را وارد کنید؛ مثلا «🤖 اندروید».', $this->postJson('/api/admin/tutorials/platforms', ['name' => ' ']));
        $this->assertRefusedUnder('name', Validation::tooLong('نام دستگاه', 64), $this->postJson('/api/admin/tutorials/platforms', ['name' => str_repeat('ن', 65)]));
        $this->assertRefusedUnder('kind', Tutorials::KIND_REFUSED, $this->postJson('/api/admin/tutorials/platforms', ['name' => 'گوشی', 'kind' => 'phone']));
        $this->assertRefusedUnder('note', Validation::tooLong('یادداشت دستگاه', 1024), $this->postJson('/api/admin/tutorials/platforms', ['name' => 'گوشی', 'note' => str_repeat('ی', 1025)]));
        $unclosed = $this->postJson('/api/admin/tutorials/platforms', ['name' => 'گوشی', 'note' => '<b>باز']);
        self::assertSame(422, $unclosed->getStatusCode());
        self::assertArrayHasKey('note', $this->decode($unclosed)['errors'], 'Telegram HTML as the bot texts take it');
        $this->assertRefusedUnder('name', PremiumText::NO_EMOJI, $this->postJson('/api/admin/tutorials/platforms', ['name' => 'گوشی', 'emoji_id' => '42']));
        self::assertSame(5, TutorialPlatform::query()->count(), 'nothing refused was kept');

        $changed = $this->decode($this->putJson("/api/admin/tutorials/platforms/{$tv['id']}", ['name' => '📺 تی‌وی', 'emoji_id' => '42', 'note' => '']))['platform'];
        self::assertSame(['📺 تی‌وی', '42', 'tv', null], [$changed['name'], $changed['emoji_id'], $changed['kind'], $changed['note']], 'a kind left out stays; a blank note is none');
        $this->assertRefusedUnder('name', Tutorials::PLATFORM_TAKEN, $this->putJson("/api/admin/tutorials/platforms/{$tv['id']}", ['name' => '🍎 مک']));

        self::assertFalse($this->decode($this->patchJson("/api/admin/tutorials/platforms/{$tv['id']}", ['is_active' => false]))['platform']['is_active']);
        $refused = $this->unchecked()->patchJson("/api/admin/tutorials/platforms/{$tv['id']}", ['is_active' => 'maybe']);
        $this->assertRefusedUnder('is_active', Validation::NOT_A_SWITCH, $refused);

        $android = $this->platform('🤖 اندروید');
        self::assertSame(204, $this->deleteJson("/api/admin/tutorials/platforms/{$android->id}")->getStatusCode());
        self::assertSame(0, TutorialGuide::query()->where('platform_id', $android->id)->count(), 'its guides went with it');
        self::assertSame(404, $this->deleteJson("/api/admin/tutorials/platforms/{$android->id}")->getStatusCode());
    }

    public function testARowDeletedWhileItIsSavedIsNeverAnsweredAsSaved(): void
    {
        foreach (['platforms' => TutorialPlatform::class, 'guides' => TutorialGuide::class] as $list => $model) {
            $row = $list === 'platforms' ? $this->platform('🍎 مک') : $this->guide('🤖 اندروید', 'Happ');
            $sent = $list === 'platforms' ? ['name' => 'مک‌بوک'] : ['platform_id' => $row->getAttribute('platform_id'), 'title' => 'Happ Plus'];

            $answer = $this->whileListening("eloquent.updating: {$model}", static fn() => $model::query()->whereKey($row->id)->toBase()->delete(), fn(): ResponseInterface => $this->putJson("/api/admin/tutorials/{$list}/{$row->id}", $sent));

            self::assertSame(404, $answer->getStatusCode(), $list);
        }
    }

    public function testAShopHoldsTwentyPlatforms(): void
    {
        foreach (range(5, Limits::PLATFORMS) as $n) {
            self::assertSame(201, $this->postJson('/api/admin/tutorials/platforms', ['name' => "دستگاه {$n}"])->getStatusCode());
        }

        $this->assertRefusedUnder('status', 'این فروشگاه به سقف ۲۰ دستگاه رسیده است؛ یکی را حذف کنید تا جا باز شود.', $this->postJson('/api/admin/tutorials/platforms', ['name' => 'یکی دیگر']));
    }

    public function testAGuideIsAddedRefusedInPersianChangedAndMovedToAnotherPlatform(): void
    {
        $android = $this->platform('🤖 اندروید');
        $ios = $this->platform('🍏 آیفون و آیپد');
        $added = $this->postJson('/api/admin/tutorials/guides', [
            'platform_id' => $android->id,
            'title' => 'NekoBox',
            'body' => "۱. نصب کنید.\n۲. <b>وصل</b> شوید.",
            'links' => [['label' => ' گیت‌هاب ', 'url' => 'https://github.com/MatsuriDayo/NekoBoxForAndroid/releases']],
            'import_url' => 'sn://subscription?url={link_encoded}&name={name}',
            'featured' => true,
        ]);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $neko = $this->decode($added)['guide'];
        self::assertSame([$android->id, 'NekoBox', [['label' => 'گیت‌هاب', 'url' => 'https://github.com/MatsuriDayo/NekoBoxForAndroid/releases']], true, true, 4, []], [$neko['platform_id'], $neko['title'], $neko['links'], $neko['featured'], $neko['is_active'], $neko['sort'], $neko['media']]);

        $guide = ['platform_id' => $android->id, 'title' => 'دیگری'];
        $this->assertRefusedUnder('title', Tutorials::GUIDE_TAKEN, $this->postJson('/api/admin/tutorials/guides', ['title' => 'v2rayNG'] + $guide));
        self::assertSame(201, $this->postJson('/api/admin/tutorials/guides', ['platform_id' => $ios->id, 'title' => 'NekoBox'])->getStatusCode(), 'a title is unique on its platform only');
        $this->assertRefusedUnder('title', 'عنوان آموزش را وارد کنید؛ معمولا نام برنامه، مثلا v2rayNG.', $this->postJson('/api/admin/tutorials/guides', ['title' => ''] + $guide));
        $this->assertRefusedUnder('platform_id', Tutorials::NO_PLATFORM, $this->postJson('/api/admin/tutorials/guides', ['platform_id' => 999] + $guide));
        $this->assertRefusedUnder('body', Validation::tooLong('متن آموزش', 4096), $this->postJson('/api/admin/tutorials/guides', ['body' => str_repeat('م', 4097)] + $guide));
        $this->assertRefusedUnder('title', PremiumText::NO_EMOJI, $this->postJson('/api/admin/tutorials/guides', ['emoji_id' => '42'] + $guide), message: 'the premium emoji\'s refusal names the title');
        $this->assertRefusedUnder('links', 'هر آموزش حداکثر ۶ لینک نصب دارد.', $this->postJson('/api/admin/tutorials/guides', ['links' => array_fill(0, 7, ['label' => 'x', 'url' => 'https://x.example'])] + $guide));
        $this->assertRefusedUnder('links', 'آدرس لینک ۲ باید یک آدرس کامل باشد که با https:// یا http:// شروع می‌شود.', $this->postJson('/api/admin/tutorials/guides', ['links' => [['label' => 'یک', 'url' => 'https://a.example'], ['label' => 'دو', 'url' => 'ftp://b.example']]] + $guide));
        $this->assertRefusedUnder('links', 'نام لینک ۱ را بنویسید؛ مثلا Google Play.', $this->postJson('/api/admin/tutorials/guides', ['links' => [['label' => ' ', 'url' => 'https://a.example']]] + $guide));
        $this->assertRefusedUnder('links', Validation::tooLong('نام لینک ۱', 32), $this->postJson('/api/admin/tutorials/guides', ['links' => [['label' => str_repeat('ل', 33), 'url' => 'https://a.example']]] + $guide));
        $this->assertRefusedUnder('links', 'لینک‌های نصب باید فهرستی از نام و آدرس باشند.', $this->unchecked()->postJson('/api/admin/tutorials/guides', ['links' => 'https://a.example'] + $guide));
        foreach (['javascript:alert({link})', 'data:text/html,{link}', 'JavaScript:{link}', 'file:///{link}', '{link}'] as $page) {
            $refused = $this->postJson('/api/admin/tutorials/guides', ['import_url' => $page] + $guide);
            self::assertStringContainsString('با نام برنامه شروع می‌شود', $this->decode($refused)['errors']['import_url'][0] ?? '', $page);
        }
        $this->assertRefusedUnder('import_url', 'آدرس اتصال سریع باید {link} یا {link_encoded} را داشته باشد؛ لینک اشتراک جای آن می‌نشیند.', $this->postJson('/api/admin/tutorials/guides', ['import_url' => 'happ://add/{name}'] + $guide));
        $this->assertRefusedUnder('import_url', '{url} در آدرس اتصال سریع معنایی ندارد؛ فقط {link}، {link_encoded} و {name} پر می‌شوند.', $this->postJson('/api/admin/tutorials/guides', ['import_url' => 'happ://add/{url}'] + $guide));
        $this->assertRefusedUnder('import_url', 'آدرس اتصال سریع فاصله یا کاراکتر نامرئی ندارد؛ آن را بدون فاصله بنویسید.', $this->postJson('/api/admin/tutorials/guides', ['import_url' => 'happ://add/ {link}'] + $guide));
        $this->assertRefusedUnder('featured', Validation::NOT_A_SWITCH, $this->unchecked()->postJson('/api/admin/tutorials/guides', ['featured' => 'maybe'] + $guide));

        // Changed: a field left out stays; another platform moves it there, after its guides.
        $changed = $this->decode($this->putJson("/api/admin/tutorials/guides/{$neko['id']}", ['platform_id' => $android->id, 'title' => 'NekoBox', 'import_url' => '']))['guide'];
        self::assertSame([null, "۱. نصب کنید.\n۲. <b>وصل</b> شوید.", true, 4], [$changed['import_url'], $changed['body'], $changed['featured'], $changed['sort']]);
        $this->assertRefusedUnder('title', Tutorials::GUIDE_TAKEN, $this->putJson("/api/admin/tutorials/guides/{$neko['id']}", ['platform_id' => $ios->id, 'title' => 'NekoBox']), message: 'its title is taken there');
        $moved = $this->decode($this->putJson("/api/admin/tutorials/guides/{$neko['id']}", ['platform_id' => $ios->id, 'title' => 'NekoBox Pro', 'links' => []]))['guide'];
        self::assertSame([$ios->id, 5, []], [$moved['platform_id'], $moved['sort'], $moved['links']]);
    }

    public function testAGuidesSwitchesAreEitherOrBothAndBooleansOnly(): void
    {
        $guide = $this->guide('🤖 اندروید', 'Happ');

        self::assertSame([true, true], array_values(array_intersect_key($this->decode($this->patchJson("/api/admin/tutorials/guides/{$guide->id}", ['featured' => true]))['guide'], ['featured' => 1, 'is_active' => 1])));
        self::assertSame([false, false], array_values(array_intersect_key($this->decode($this->patchJson("/api/admin/tutorials/guides/{$guide->id}", ['featured' => false, 'is_active' => false]))['guide'], ['featured' => 1, 'is_active' => 1])));
        $this->assertRefusedUnder('featured', Validation::NOT_A_SWITCH, $this->unchecked()->patchJson("/api/admin/tutorials/guides/{$guide->id}", ['featured' => 'yes please']));
        $this->assertRefusedUnder('is_active', Validation::NOT_A_SWITCH, $this->unchecked()->patchJson("/api/admin/tutorials/guides/{$guide->id}", []));

        self::assertSame(204, $this->deleteJson("/api/admin/tutorials/guides/{$guide->id}")->getStatusCode());
        self::assertNull(TutorialGuide::query()->find($guide->id));
    }

    public function testAPlatformHoldsThirtyGuides(): void
    {
        $android = $this->platform('🤖 اندروید');
        foreach (range(4, Limits::GUIDES) as $n) {
            self::assertSame(201, $this->postJson('/api/admin/tutorials/guides', ['platform_id' => $android->id, 'title' => "برنامه {$n}"])->getStatusCode());
        }

        $this->assertRefusedUnder('status', 'این دستگاه به سقف ۳۰ آموزش رسیده است؛ یکی را حذف کنید تا جا باز شود.', $this->postJson('/api/admin/tutorials/guides', ['platform_id' => $android->id, 'title' => 'یکی دیگر']));
        $this->assertRefusedUnder('status', 'این دستگاه به سقف ۳۰ آموزش رسیده است؛ یکی را حذف کنید تا جا باز شود.', $this->putJson("/api/admin/tutorials/guides/{$this->guide('🍎 مک', 'Happ')->id}", ['platform_id' => $android->id, 'title' => 'Happ مک']), message: 'nor moved onto it');
    }

    public function testEachListIsOrderedOnItsOwn(): void
    {
        $android = $this->platform('🤖 اندروید');
        $ios = $this->platform('🍏 آیفون و آیپد');
        $iosSorts = TutorialGuide::query()->where('platform_id', $ios->id)->orderBy('id')->pluck('sort', 'id')->all();
        $hiddify = $this->guide('🤖 اندروید', 'Hiddify');
        $streisand = $this->guide('🍏 آیفون و آیپد', 'Streisand');

        $platform = $this->decode($this->postJson("/api/admin/tutorials/platforms/{$android->id}/guides/reorder", ['ids' => [$streisand->id, $hiddify->id]]))['platform'];
        self::assertSame(['Hiddify', 'v2rayNG', 'Happ'], array_column($platform['guides'], 'title'), 'another platform\'s guide is passed over');
        self::assertSame([1, 2, 3], array_column($platform['guides'], 'sort'));
        self::assertSame($iosSorts, TutorialGuide::query()->where('platform_id', $ios->id)->orderBy('id')->pluck('sort', 'id')->all(), 'its list is untouched');

        $mac = $this->platform('🍎 مک');
        $screen = $this->decode($this->postJson('/api/admin/tutorials/platforms/reorder', ['ids' => [$mac->id, $ios->id]]));
        self::assertSame(['🍎 مک', '🍏 آیفون و آیپد', '🤖 اندروید', '💻 ویندوز'], array_column($screen['platforms'], 'name'), 'the whole screen comes back');
        self::assertArrayHasKey('usage', $screen);
    }

    public function testTheDefaultsAreAddedBackByNameAndNothingIsChanged(): void
    {
        $this->platform('💻 ویندوز')->delete();
        $this->guide('🤖 اندروید', 'Happ')->delete();
        $this->guide('🤖 اندروید', 'v2rayNG')->update(['body' => 'متن خودم']);

        self::assertSame(['added' => ['platforms' => 1, 'guides' => 4]], $this->decode($this->postJson('/api/admin/tutorials/defaults')));
        self::assertSame('متن خودم', $this->guide('🤖 اندروید', 'v2rayNG')->body);
        self::assertSame(['added' => ['platforms' => 0, 'guides' => 0]], $this->decode($this->postJson('/api/admin/tutorials/defaults')));
    }

    public function testAnAgentKeepsTheirOwnShopsTutorialsWithAQuota(): void
    {
        $bot = $this->agentBot();
        $this->loginAsAgent($bot);

        $screen = $this->decode($this->get('/api/agent/tutorials'));
        self::assertSame([[], ['bytes' => 0, 'quota' => 300 * 1024 * 1024]], [$screen['platforms'], $screen['usage']]);
        self::assertSame(['added' => ['platforms' => 4, 'guides' => 12]], $this->decode($this->postJson('/api/agent/tutorials/defaults')));
        $theirs = $this->decode($this->postJson('/api/agent/tutorials/platforms', ['name' => '📺 تلویزیون', 'kind' => 'tv']))['platform'];

        $main = $this->platform('🤖 اندروید');
        self::assertSame(404, $this->putJson("/api/agent/tutorials/platforms/{$main->id}", ['name' => 'مال من'])->getStatusCode(), 'the main shop\'s are no row of theirs');
        self::assertSame(404, $this->deleteJson("/api/agent/tutorials/guides/{$this->guide('🤖 اندروید', 'Happ')->id}")->getStatusCode());
        self::assertSame(['added' => ['platforms' => 0, 'guides' => 0]], $this->decode($this->postJson('/api/agent/tutorials/defaults')));
        self::assertSame(PlatformKind::Tv, CurrentBot::run($bot, static fn(): ?PlatformKind => TutorialPlatform::query()->find($theirs['id'])?->kind));
        self::assertSame(4, TutorialPlatform::query()->count(), 'the main shop\'s own are as they were');
    }

    public function testThePanelIsToldOfEachChange(): void
    {
        $before = $this->decode($this->get('/api/admin/changes'))['versions']['tutorials'] ?? 0;

        $this->patchJson("/api/admin/tutorials/platforms/{$this->platform('🍎 مک')->id}", ['is_active' => false]);

        self::assertGreaterThan($before, $this->decode($this->get('/api/admin/changes'))['versions']['tutorials'] ?? 0);
    }

    private function platform(string $name): TutorialPlatform
    {
        return TutorialPlatform::query()->where('name', $name)->firstOrFail();
    }

    private function guide(string $platform, string $title): TutorialGuide
    {
        return TutorialGuide::query()->where('platform_id', $this->platform($platform)->id)->where('title', $title)->firstOrFail();
    }
}
