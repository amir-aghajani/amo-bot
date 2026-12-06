<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Tutorials;

use App\Core\Exceptions\ValidationException;
use App\Core\Http\LongRunning;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Catalog\CatalogFmt;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\Tutorials;
use App\Modules\Tutorials\Services\TutorialSender;
use App\Modules\Tutorials\Support\ImportUrl;
use App\Modules\Tutorials\Support\Limits;
use App\Support\Persian;
use App\Support\Validation;

/**
 * One guide of «📚 آموزش‌ها» (the panels' guide editor): whether customers see it and ⭐ «پیشنهادی», its device, how long
 * its steps are, its install links, «اتصال سریع», media, premium emoji and place, the start of its steps; its media in
 * order — each its kind, caption or name, and «🤖 فقط در ربات» / «⚠️ فایل در دسترس نیست» —, each a button to its page
 * (MediaScreen); and what the panel does to it: its steps (a page of their own, «📄 متن آموزش»: sent as a message, its
 * formatting kept, or as HTML code; emptied), a new title (a premium emoji at its start kept as the title's) and its
 * premium emoji, ⭐ and «فعال» switched as their buttons say, a move to another device, a place up or down among its
 * device's, its install links (added a label then an address; each taken off asked first), «اتصال سریع» (the known apps'
 * addresses at a tap, one typed, or none), and «🗑 حذف آموزش», asked first. «➕ افزودن رسانه» waits for a photo, a video,
 * a GIF or a file — kept by its Telegram file id and downloaded while Telegram hands it over (GuideMedia::
 * keepFromTelegram(); a script or a page refused, as the panel refuses it; one kept in the bot alone said why), in the
 * bot of the shop on screen alone — or a link (its button's label asked next; a file sent then taken as the next one,
 * the label kept), again and again until «✔️ تمام»: an album's pictures each come as an update of their own. «👁
 * پیش‌نمایش» sends the guide to this chat as customers get it (TutorialSender; how many of its files did not go said),
 * its «⬅️ بازگشت» this page again.
 *
 * Actions (the id first): `bd` (page), `e`, `h`, `t`, `emo`, `lka`, `ipt`, `md` (ask), `bx`, `emx`, `tog` (1|0), `ft`
 * (1|0), `mv`, `mvt` (platform), `up` / `down` (its place from 1 as drawn: moved only from there), `lk`, `lkx` (n, hash:
 * asks), `lkd` (n, hash), `imp`, `ip` (preset), `pv`, `pvd` (the window the preview was asked from), `del` (asks), `gone`. The answers: `e`, `h`, `t`, `emo`, `lka`, `lku`,
 * `ipt`, `md`, `ml` (media id: a link's label).
 */
final class GuideScreen extends BaseScreen
{
    public const ID = 'tug';

    /** Seconds an update runs on past a file's download (BotApi::uploadTimeout() of its size): the rest of it. */
    private const AFTER_DOWNLOAD = 60;

    /** The most of the steps one page of «📄 متن آموزش» shows, escaped. */
    private const BODY_PAGE = 1500;

    /** The messages a guide's media cannot be: no file the bot sends again. */
    private const NOT_MEDIA = ['sticker', 'voice', 'audio', 'video_note', 'location', 'venue', 'contact', 'poll', 'dice'];

    /** What «➕ افزودن رسانه» asks for. */
    private const ASK_MEDIA = 'یک عکس، ویدیو، GIF یا فایل بفرستید، یا یک لینک';

    public function __construct(
        private readonly GuideMedia $media,
        private readonly TutorialSender $sender,
    ) {}

    public function show(Admin $admin, array $args): View
    {
        $tree = TutorialsFmt::tree($admin);
        $found = TutorialsFmt::guide($tree, self::id($args));
        if ($found === null) {
            if (self::id($args) > 0) {
                $admin->notice('این آموزش دیگر نیست.');
            }

            return $admin->open(TutorialsScreen::ID);
        }

        return $this->view($admin, ...$found);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        $tree = TutorialsFmt::tree($admin);
        $found = TutorialsFmt::guide($tree, $id);
        if ($found === null) {
            return $this->show($admin, [(string) $id]);
        }
        [$guide, $platform] = $found;
        $title = (string) ($guide['title'] ?? '');
        $platformId = (int) ($platform['id'] ?? 0);
        switch ($action) {
            case 'bd':
                return $this->body($guide, $platform, self::page($args, 1));
            case 'e':
            case 'h':
                $body = is_string($guide['body'] ?? null) ? $guide['body'] : null;
                $prompt = TutorialsFmt::htmlPrompt('متن آموزش «' . $title . '»', self::ID, $action, [$id], $action === 'h', $body, Tutorials::BODY_MAX, Button::to(Words::CANCEL, self::ID, 'bd', $id, 1), 'مراحل نصب و اتصال، شماره‌دار؛ مشتری آن را زیر عنوان آموزش و بعد از رسانه‌ها می‌بیند.');
                if ($action === 'e') {
                    $prompt->choices(Button::to("🧾 ویرایش با کد \u{2068}HTML\u{2069}", self::ID, 'h', $id));
                }
                if ($body !== null) {
                    $prompt->clearable(self::ID, 'bx', $id);
                }

                return $admin->ask($prompt);
            case 'bx':
                $this->save($admin, $guide, ['body' => '']);
                $admin->notice('✅ متن آموزش خالی شد');

                return $this->body($this->fresh($admin, $id)[0] ?? $guide, $platform, 1);
            case 't':
                return $admin->ask((new Prompt('عنوان آموزش', self::ID, 't', [$id], Fmt::e('معمولا نام برنامه؛ مثلا v2rayNG یا Happ. ' . TutorialsFmt::PREMIUM_NAME), Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id)))
                    ->current($title)->example('v2rayNG')->limits('حداکثر ' . Persian::number(Tutorials::TITLE_MAX) . ' کاراکتر'));
            case 'emo':
                return $admin->ask((new Prompt(
                    'ایموجی پرمیوم عنوان',
                    self::ID,
                    'emo',
                    [$id],
                    'یک ایموجی پرمیوم بفرستید: جای ایموجی اول عنوان می‌نشیند و ربات آن را پرمیوم نشان می‌دهد؛ روی دکمه به شکل آیکون. فقط وقتی دیده می‌شود که حسابی که ربات را در ' . Fmt::ltr('@BotFather') . ' ساخته تلگرام پرمیوم داشته باشد.',
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id),
                ))->current(CatalogFmt::hasPremium(is_string($guide['emoji_id'] ?? null)), false));
            case 'emx':
                $this->save($admin, $guide, ['emoji_id' => null]);
                $admin->notice('✅ ایموجی پرمیوم برداشته شد');
                break;
            case 'tog':
            case 'ft':
                if (!in_array($args[1] ?? null, ['1', '0'], true)) {
                    break;
                }
                $on = $args[1] === '1';
                $admin->api->patch("/tutorials/guides/{$id}", [$action === 'ft' ? 'featured' : 'is_active' => $on]);
                $admin->notice(match (true) {
                    $action === 'ft' => $on ? '⭐ پیشنهادی شد' : '✅ از پیشنهادی درآمد',
                    default => $on ? '✅ فعال شد' : Words::INACTIVE . ' شد',
                });
                break;
            case 'mv':
                return $this->platforms($guide, $platform, TutorialsFmt::platforms($tree));
            case 'mvt':
                $to = TutorialsFmt::platform($tree, self::id($args, 1));
                if ($to !== null && (int) $to['id'] !== $platformId) {
                    $this->save($admin, $guide, ['platform_id' => (int) $to['id']]);
                    $admin->notice('🔀 به «' . Fmt::cut((string) ($to['name'] ?? ''), 30) . '» رفت');
                }
                break;
            case 'up':
            case 'down':
                // Only from the place its button was drawn at: a second tap (a double tap, an older window) moves nothing
                // again, the row shown where it now is.
                $guides = Json::rows($platform, 'guides');
                $ids = self::stillAt($args, 1, CatalogFmt::placeOf($guides, $id, static fn(array $row): bool => true)) ? CatalogFmt::moved($guides, $id, $action === 'up' ? -1 : 1, static fn(array $row): bool => true) : null;
                if ($ids !== null) {
                    $admin->api->post("/tutorials/platforms/{$platformId}/guides/reorder", ['ids' => $ids]);
                    $admin->notice($action === 'up' ? Words::UP . ' یک جا بالاتر رفت' : Words::DOWN . ' یک جا پایین‌تر رفت');
                }
                break;
            case 'lk':
                return $this->links($guide, $platform);
            case 'lka':
                if (count(self::linksOf($guide)) >= Limits::LINKS) {
                    $admin->alert('هر آموزش حداکثر ' . Persian::number(Limits::LINKS) . ' لینک نصب دارد؛ یکی را حذف کنید تا جا باز شود.');

                    return $this->links($guide, $platform);
                }

                return $admin->ask((new Prompt('نام لینک', self::ID, 'lka', [$id], 'نام دکمه‌ای که زیر متن آموزش این لینک را باز می‌کند؛ مثلا Google Play، App Store یا GitHub.', Button::to(Words::CANCEL, self::ID, 'lk', $id)))
                    ->example('Google Play')->limits('حداکثر ' . Persian::number(Tutorials::LINK_LABEL_MAX) . ' کاراکتر'));
            case 'lkx':
            case 'lkd':
                $at = self::id($args, 1);
                $links = self::linksOf($guide);
                $link = $links[$at] ?? null;
                if ($link === null || self::hash($link) !== ($args[2] ?? '')) {
                    // A button of an older window: the link it named moved or went.
                    return $this->links($guide, $platform);
                }
                if ($action === 'lkx') {
                    return $admin->confirm(
                        'این لینک حذف شود؟',
                        Button::to(Words::yes('حذف شود', CatalogFmt::emoji(Words::DELETE)), self::ID, 'lkd', $id, $at, self::hash($link)),
                        Button::to(Words::CANCEL, self::ID, 'lk', $id),
                        '«' . Fmt::ltr($link['label']) . '» (' . Fmt::ltr($link['url']) . ') از دکمه‌های این آموزش برداشته می‌شود.',
                    );
                }
                array_splice($links, $at, 1);
                $this->save($admin, $guide, ['links' => $links]);
                $admin->notice('🗑 لینک حذف شد');
                [$guide, $platform] = $this->fresh($admin, $id) ?? [$guide, $platform];

                return $this->links($guide, $platform);
            case 'imp':
                return $this->import($guide, $platform);
            case 'ip':
                $preset = TutorialsFmt::PRESETS[$args[1] ?? ''] ?? null;
                if ($preset !== null) {
                    $this->save($admin, $guide, ['import_url' => $preset[1] ?? '']);
                    $admin->notice($preset[1] === null ? '✅ اتصال سریع برداشته شد' : '✅ اتصال سریع: ' . $preset[0]);
                }
                break;
            case 'ipt':
                $current = is_string($guide['import_url'] ?? null) ? $guide['import_url'] : null;
                $prompt = (new Prompt('آدرس اتصال سریع', self::ID, 'ipt', [$id], self::importHelp(), Button::to(Words::CANCEL, self::ID, 'imp', $id)))
                    ->example('happ://add/{link}')->limits('حداکثر ' . Persian::number(ImportUrl::MAX) . ' کاراکتر، بدون فاصله');
                if ($current !== null) {
                    $prompt->current($current)->clearable(self::ID, 'ip', $id, 'none');
                }

                return $admin->ask($prompt);
            case 'md':
                if (count(Json::rows($guide, 'media')) >= Limits::MEDIA) {
                    $admin->alert('هر آموزش حداکثر ' . Persian::number(Limits::MEDIA) . ' رسانه دارد؛ یکی را پاک کنید تا جا باز شود.');

                    break;
                }

                return $this->askMedia($admin, $guide, $platform);
            case 'pv':
                $this->preview($admin, $id);
                break;
            case 'pvd':
                // The preview's «⬅️ بازگشت» tapped: its message becomes the window, the one the preview was asked from goes.
                $window = self::id($args, 1);
                if ($window > 0 && $window !== $admin->ctx->update->messageId()) {
                    $admin->ctx->deleteMessage($window);
                }
                break;
            case 'del':
                $media = count(Json::rows($guide, 'media'));

                return $admin->confirm(
                    'این آموزش حذف شود؟',
                    Button::to(Words::yes('حذف شود', CatalogFmt::emoji(Words::DELETE)), self::ID, 'gone', $id),
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id),
                    '«' . Fmt::ltr($title) . '» از «' . Fmt::e((string) ($platform['name'] ?? '')) . '» حذف می‌شود' . Fmt::e(($media > 0 ? '، با ' . Persian::number($media) . ' رسانه و فایل‌هایشان' : '') . '. این کار برگشت ندارد.'),
                    danger: true,
                );
            case 'gone':
                $admin->api->delete("/tutorials/guides/{$id}");
                $admin->notice('🗑 آموزش حذف شد');

                return $admin->open(PlatformScreen::ID, Nav::SHOW, [$platformId]);
        }

        return $this->show($admin, [(string) $id]);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $id = self::id($args);
        $found = TutorialsFmt::guide(TutorialsFmt::tree($admin), $id);
        if ($found === null) {
            return $this->show($admin, [(string) $id]);
        }
        [$guide, $platform] = $found;
        switch ($action) {
            case 'e':
            case 'h':
                $this->save($admin, $guide, ['body' => TutorialsFmt::html($answer, $action === 'h')]);
                $admin->notice('✅ متن آموزش ذخیره شد');

                return $this->body($this->fresh($admin, $id)[0] ?? $guide, $platform, 1);
            case 't':
                $premium = CatalogFmt::premium($answer);
                // Left out, the server keeps its premium emoji while the title still starts with an emoji.
                $this->save($admin, $guide, ['title' => $answer->text()] + ($premium !== null && $premium['leading'] ? ['emoji_id' => $premium['id']] : []));
                $admin->notice('✅ عنوان ذخیره شد');
                break;
            case 'emo':
                $premium = CatalogFmt::premium($answer) ?? throw new ApiRefusal(422, 'یک ایموجی پرمیوم بفرستید؛ ایموجی معمولی پرمیوم نیست.');
                $this->save($admin, $guide, ['title' => trim(CatalogFmt::withLeading((string) ($guide['title'] ?? ''), $premium['emoji'])), 'emoji_id' => $premium['id']]);
                $admin->notice('✅ ایموجی پرمیوم گذاشته شد');
                break;
            case 'lka':
                $label = $answer->text();
                if (mb_strlen($label) > Tutorials::LINK_LABEL_MAX) {
                    throw ApiRefusal::typed('links', Validation::tooLong('نام لینک', Tutorials::LINK_LABEL_MAX));
                }
                $admin->remember(self::ID, ['link' => ['guide' => $id, 'label' => $label]]);

                return $admin->ask((new Prompt('آدرس لینک «' . $label . '»', self::ID, 'lku', [$id], 'آدرس کامل جایی که برنامه دانلود می‌شود؛ با https:// شروع می‌شود.', Button::to(Words::CANCEL, self::ID, 'lk', $id)))
                    ->example('https://play.google.com/store/apps/details?id=com.v2ray.ang'));
            case 'lku':
                $kept = $admin->state(self::ID)['link'] ?? null;
                if (!is_array($kept) || ($kept['guide'] ?? null) !== $id || !is_string($kept['label'] ?? null)) {
                    return $this->links($guide, $platform);
                }
                $this->save($admin, $guide, ['links' => [...self::linksOf($guide), ['label' => $kept['label'], 'url' => $answer->text()]]]);
                $admin->forget(self::ID);
                $admin->notice('✅ لینک اضافه شد');
                [$guide, $platform] = $this->fresh($admin, $id) ?? [$guide, $platform];

                return $this->links($guide, $platform);
            case 'ipt':
                $this->save($admin, $guide, ['import_url' => $answer->text()]);
                $admin->notice('✅ آدرس اتصال سریع ذخیره شد');
                break;
            case 'md':
                return $this->intake($admin, $guide, $platform, $answer);
            case 'ml':
                if (self::file($answer->message()) !== null) {
                    return $this->intake($admin, $guide, $platform, $answer);
                }
                if ($answer->text() === '') {
                    throw ApiRefusal::typed('label', 'نام دکمه را به صورت متن بفرستید، یا عکس و فایل بعدی را.');
                }
                $admin->api->put('/tutorials/media/' . self::id($args, 1), ['label' => $answer->text()]);
                $admin->notice('✅ نام دکمه ذخیره شد');

                return $this->askMedia($admin, ...($this->fresh($admin, $id) ?? [$guide, $platform]));
        }

        return $this->show($admin, [(string) $id]);
    }

    /**
     * What was sent at «➕ افزودن رسانه»: a file kept by its Telegram file id (in this bot's shop alone), or a link — its
     * button's label asked next —; then the question again, for the next one.
     *
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $platform
     * @throws ApiRefusal 422: no file nor a link, another shop's bot, or what the service refuses
     */
    private function intake(Admin $admin, array $guide, array $platform, Answer $answer): View
    {
        $id = (int) ($guide['id'] ?? 0);
        $message = $answer->message();
        $file = self::file($message);
        if ($file !== null) {
            if (!TutorialsFmt::here($admin)) {
                throw ApiRefusal::typed('file', TutorialsFmt::OWN_BOT);
            }
            $model = TutorialGuide::query()->find($id);
            if ($model === null) {
                return $this->show($admin, [(string) $id]);
            }
            $caption = TutorialsFmt::html($answer, false);
            try {
                LongRunning::keepGoing((int) ceil(BotApi::uploadTimeout(min($file['size'] ?? BotApi::MAX_DOWNLOAD, BotApi::MAX_DOWNLOAD))) + self::AFTER_DOWNLOAD);
                $this->media->keepFromTelegram($model, $file['kind'], $file['id'], $file['name'], $file['mime'], $file['size'], $caption === '' ? null : $caption, $botOnly);
            } catch (ValidationException $refused) {
                throw TutorialsFmt::refusal($refused);
            }
            $admin->notice('✅ ' . Fmt::bare(TutorialsFmt::KINDS[$file['kind']->value]) . ' اضافه شد' . ($botOnly === null ? '' : '؛ ' . $botOnly->reason() . '، پس فقط در ربات فرستاده می‌شود'));

            return $this->askMedia($admin, ...($this->fresh($admin, $id) ?? [$guide, $platform]));
        }
        foreach (self::NOT_MEDIA as $kind) {
            if (isset($message[$kind])) {
                throw ApiRefusal::typed('file', 'این نوع پیام رسانه آموزش نمی‌شود؛ عکس، ویدیو، GIF، فایل یا لینک بفرستید.');
            }
        }
        // As written: a digit in a link's path is its own (the panel's API takes it so too).
        $url = $answer->text();
        if (preg_match('~^https?://\S+$~i', $url) !== 1) {
            throw ApiRefusal::typed('url', 'یک عکس، ویدیو، GIF یا فایل بفرستید، یا لینکی کامل که با https:// شروع شود.');
        }
        $media = Json::part($admin->api->post("/tutorials/guides/{$id}/media", ['kind' => 'link', 'url' => $url]), 'media');
        $admin->notice('✅ لینک اضافه شد');

        // A file may be the answer too — the next of an album sent right after the link —: taken as «➕ افزودن رسانه» takes
        // it, the link keeping its label as it comes.
        return $admin->ask((new Prompt('نام دکمه لینک', self::ID, 'ml', [$id, (int) ($media['id'] ?? 0)], 'زیر متن آموزش، دکمه‌ای با این نام لینک را باز می‌کند؛ مثلا «🎬 ویدیوی نصب». عکس یا فایل بعدی را هم می‌شود همین حالا فرستاد؛ نام دکمه همین می‌ماند.', Button::to('✔️ تمام', self::ID, Nav::SHOW, $id), file: true))
            ->current(GuideMedia::LINK_LABEL)->example('🎬 ویدیوی نصب')->limits('حداکثر ' . Persian::number(GuideMedia::LABEL_MAX) . ' کاراکتر')
            ->ways(Button::to('⏭ همین بماند', self::ID, 'md', $id)));
    }

    /**
     * «➕ افزودن رسانه»'s question: what may be sent, how many the guide has; «✔️ تمام» back to its page. A file is taken
     * in this shop's own bot alone (TutorialsFmt::here()); elsewhere, a link.
     *
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $platform
     */
    private function askMedia(Admin $admin, array $guide, array $platform): View
    {
        $id = (int) ($guide['id'] ?? 0);
        $count = count(Json::rows($guide, 'media'));
        $lines = TutorialsFmt::here($admin)
            ? [
                Fmt::e(self::ASK_MEDIA . ' (آدرسی که با https:// شروع شود؛ مثلا ویدیوی آموزش در یوتیوب یا آپارات).'),
                'عکس و ویدیو را عادی بفرستید، نه «به صورت فایل»: عکسی که به صورت فایل فرستاده شود، به مشتری هم فایلی برای دانلود می‌رسد.',
                'متن زیر عکس یا فایل، توضیح آن می‌شود. چند عکس با هم (آلبوم) هم پذیرفته می‌شود و هر کدام جدا اضافه می‌شود.',
                'تلگرام فایل تا ۲۰ مگابایت را به ربات می‌دهد تا در مینی‌اپ و وب‌سایت هم دیده شود؛ فایل بزرگ‌تر فقط در ربات فرستاده می‌شود.',
            ]
            : [Fmt::e('یک لینک بفرستید (آدرسی که با https:// شروع شود). ' . TutorialsFmt::OWN_BOT)];
        $lines[] = '<i>این آموزش ' . Fmt::number($count) . ' از ' . Fmt::number(Limits::MEDIA) . ' رسانه دارد.</i>';
        $admin->here(TutorialsFmt::under(Fmt::bare((string) ($platform['name'] ?? '')), (string) ($guide['title'] ?? '')));

        return $admin->ask((new Prompt('افزودن رسانه', self::ID, 'md', [$id], implode("\n", $lines), Button::to('✔️ تمام', self::ID, Nav::SHOW, $id), file: true))
            ->limits('حداکثر ' . Persian::number(Limits::MEDIA) . ' رسانه در هر آموزش'));
    }

    /**
     * The guide sent to this chat as customers get it — its media, then its words with its link buttons —, its «⬅️
     * بازگشت» this page again in its place; in this shop's own bot alone.
     */
    private function preview(Admin $admin, int $id): void
    {
        if (!TutorialsFmt::here($admin)) {
            $admin->alert(TutorialsFmt::OWN_BOT);

            return;
        }
        $guide = TutorialGuide::query()->with('media')->find($id);
        if ($guide === null) {
            return;
        }
        $keyboard = [...TutorialSender::linkButtons($guide), [Button::to(Words::BACK, self::ID, 'pvd', $id, (int) $admin->ctx->update->messageId())->markup()]];
        try {
            $skipped = $this->sender->sendGuideOnce($admin->ctx, $guide, $keyboard);
        } catch (TelegramApiException $e) {
            $admin->alert(TutorialsFmt::unsent($e));

            return;
        }
        $admin->notice(match (true) {
            // One guide at a time a chat (TutorialSender::sendGuideOnce()): this one, or another, still on its way here.
            $skipped === null => '⏳ آموزشی هنوز به همین گفتگو در حال فرستادن است؛ کمی بعد دوباره بزنید',
            $skipped > 0 => '👁 پیش‌نمایش زیر همین پیام فرستاده شد؛ ' . Persian::number($skipped) . ' رسانه فرستاده نشد (فایلش در دسترس نبود یا تلگرام آن را نپذیرفت)',
            default => '👁 پیش‌نمایش زیر همین پیام فرستاده شد',
        });
    }

    /**
     * Save `$changes` to the guide through the panel's PUT, which takes its device and title each time (the rest left
     * out stays as it is).
     *
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $changes
     * @throws ApiRefusal
     */
    private function save(Admin $admin, array $guide, array $changes): void
    {
        $admin->api->put('/tutorials/guides/' . (int) ($guide['id'] ?? 0), $changes + ['platform_id' => (int) ($guide['platform_id'] ?? 0), 'title' => (string) ($guide['title'] ?? '')]);
    }

    /**
     * Guide `$id` and its platform as the panel has them now (after a change); null for none.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
     */
    private function fresh(Admin $admin, int $id): ?array
    {
        return TutorialsFmt::guide(TutorialsFmt::tree($admin), $id);
    }

    /**
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $platform
     */
    private function view(Admin $admin, array $guide, array $platform): View
    {
        $id = (int) $guide['id'];
        $guides = Json::rows($platform, 'guides');
        $at = array_search($id, array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $guides), true);
        $active = Json::on($guide, 'is_active');
        $featured = Json::on($guide, 'featured');
        $media = Json::rows($guide, 'media');
        $links = self::linksOf($guide);
        $body = (string) ($guide['body'] ?? '');
        $premium = is_string($guide['emoji_id'] ?? null);

        $view = View::make('📖 ' . (string) ($guide['title'] ?? ''), ...TutorialsFmt::under(Fmt::bare((string) ($platform['name'] ?? ''))))
            ->card([
                'وضعیت' => Fmt::active($active),
                'پیشنهادی' => $featured ? '⭐ بله' : 'خیر',
                'دستگاه' => Fmt::e((string) ($platform['name'] ?? '')),
                'متن' => $body === '' ? 'ندارد' : Fmt::number(TelegramHtml::visibleLength($body)) . ' از ' . Fmt::number(Tutorials::BODY_MAX) . ' کاراکتر',
                'لینک‌های نصب' => Fmt::number(count($links)) . ' از ' . Fmt::number(Limits::LINKS),
                'اتصال سریع' => self::importWords($guide),
                'رسانه‌ها' => Fmt::number(count($media)) . ' از ' . Fmt::number(Limits::MEDIA),
                'ایموجی پرمیوم عنوان' => CatalogFmt::hasPremium($premium),
                'جایگاه' => $at === false ? null : CatalogFmt::place($at + 1, count($guides)),
            ]);
        if (!$active) {
            $view->note('آموزش غیرفعال به مشتری نشان داده نمی‌شود.');
        }
        if ($body !== '') {
            $view->line('<i>' . Fmt::e(TutorialsFmt::excerpt($body, 220)) . '</i>');
        }
        $view->section('🖼 رسانه‌ها');
        if ($media === []) {
            $view->line('هنوز رسانه‌ای ندارد. عکس یا ویدیوی مراحل، GIF، فایل برنامه یا لینک یک ویدیو را با «➕ افزودن رسانه» بگذارید؛ مشتری آن‌ها را پیش از متن آموزش می‌گیرد.');
        }
        foreach ($media as $i => $item) {
            $availability = TutorialsFmt::availability($item);
            $view->line(Fmt::digits($i + 1) . '. ' . Fmt::e(TutorialsFmt::mediaWords($item, 40)) . ($availability === null ? '' : ' — <b>' . Fmt::e($availability) . '</b>') . (Json::on($item, 'as_file') ? ' — ' . TutorialsFmt::AS_FILE : ''));
        }
        if (array_filter($media, static fn(array $item): bool => TutorialsFmt::availability($item) !== null) !== []) {
            $view->note('🤖 فقط در ربات: ربات آن را می‌فرستد ولی مینی‌اپ و وب‌سایت نشانش نمی‌دهند، چون روی سرور نیست (بیش از ۲۰ مگابایت بود، فضای فایل‌های فروشگاه یا سرور پر بود، یا دانلود نشد؛ صفحه هر رسانه می‌گوید). ⚠️ فایل در دسترس نیست: نه روی سرور هست و نه در ربات؛ فرستاده نمی‌شود — دوباره بگذاریدش.');
        }
        $view->row(Button::to(Words::add('رسانه'), self::ID, 'md', $id)->success());
        foreach ($media as $i => $item) {
            $availability = TutorialsFmt::availability($item);
            $view->row(Button::to(Persian::digits((string) ($i + 1)) . '. ' . TutorialsFmt::mediaWords($item, 24) . ($availability === null ? '' : ' ' . CatalogFmt::emoji($availability)), MediaScreen::ID, Nav::SHOW, (int) ($item['id'] ?? 0)));
        }
        $view->row(Button::to('📄 متن آموزش', self::ID, 'bd', $id, 1)->primary(), Button::to('👁 پیش‌نمایش', self::ID, 'pv', $id))
            ->row(Button::to(Words::edit('عنوان'), self::ID, 't', $id), $featured ? Button::to('☆ پیشنهادی نباشد', self::ID, 'ft', $id, 0) : Button::to('⭐ پیشنهادی شود', self::ID, 'ft', $id, 1))
            ->row(Button::to('🔗 لینک‌های نصب' . Fmt::badge(count($links)), self::ID, 'lk', $id), Button::to('⚡️ اتصال سریع', self::ID, 'imp', $id))
            ->row(Button::to('🔀 انتقال به دستگاه دیگر', self::ID, 'mv', $id), TutorialsFmt::activeSwitch($active, self::ID, $id))
            ->row(Button::to(Words::edit('ایموجی پرمیوم'), self::ID, 'emo', $id), $premium ? Button::to('🚫 برداشتن ایموجی پرمیوم', self::ID, 'emx', $id) : null)
            ->row(
                $at !== false && $at > 0 ? Button::to(Words::UP . ' بالاتر', self::ID, 'up', $id, $at + 1) : null,
                $at !== false && $at < count($guides) - 1 ? Button::to(Words::DOWN . ' پایین‌تر', self::ID, 'down', $id, $at + 1) : null,
            )
            ->row(Button::to(Words::DELETE . ' آموزش', self::ID, 'del', $id)->danger());
        if (!TutorialsFmt::here($admin)) {
            $view->note(Fmt::e(TutorialsFmt::OWN_BOT));
        }

        return $view->help('مشتری در «📚 آموزش»، بعد از انتخاب دستگاه، این آموزش را این‌طور می‌گیرد: اول رسانه‌ها (عکس‌ها و ویدیوها با هم به صورت آلبوم)، بعد عنوان و متن با دکمه لینک‌های نصب و لینک‌ها. ⭐ کنار نام آموزش پیشنهادی دیده می‌شود. «اتصال سریع» فقط در مینی‌اپ است.')
            ->back(PlatformScreen::ID, Nav::SHOW, (int) ($platform['id'] ?? 0));
    }

    /**
     * «📄 متن آموزش»: the steps as the panel keeps them (Telegram HTML), a page at a time — tapped, Telegram copies it —,
     * how much of its limit they take, and the ways to change them.
     *
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $platform
     */
    private function body(array $guide, array $platform, int $page): View
    {
        $id = (int) ($guide['id'] ?? 0);
        $body = (string) ($guide['body'] ?? '');
        $pages = self::pages($body);
        $page = min(count($pages), $page);
        $length = TelegramHtml::visibleLength($body);
        $view = View::make('📄 متن «' . (string) ($guide['title'] ?? '') . '»', ...TutorialsFmt::under(Fmt::bare((string) ($platform['name'] ?? '')), (string) ($guide['title'] ?? '')))
            ->card(['طول' => ($length > Tutorials::BODY_MAX ? '⚠️ ' : '') . Fmt::number($length) . ' از ' . Fmt::number(Tutorials::BODY_MAX) . ' کاراکتر، بدون تگ‌ها'])
            ->section('📄 متن فعلی' . (count($pages) > 1 ? ' (' . Words::page($page, count($pages)) . ')' : ''))
            ->line($body === '' ? '<i>(خالی)</i>' : '<pre>' . Fmt::e($pages[$page - 1]) . '</pre>')
            ->note('مشتری این متن را زیر عنوان آموزش و بعد از رسانه‌ها می‌بیند؛ «👁 پیش‌نمایش» در صفحه آموزش نشان می‌دهد چطور.');
        $view->row(Button::to(Words::EDIT, self::ID, 'e', $id)->primary(), Button::to("🧾 ویرایش با کد \u{2068}HTML\u{2069}", self::ID, 'h', $id))
            ->pager($page, count($pages), self::ID, 'bd', $id);

        return $view->back(self::ID, Nav::SHOW, $id);
    }

    /**
     * «🔀 انتقال به دستگاه دیگر»: every other platform, each a button that moves the guide there.
     *
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $platform
     * @param list<array<string, mixed>> $platforms
     */
    private function platforms(array $guide, array $platform, array $platforms): View
    {
        $id = (int) ($guide['id'] ?? 0);
        $others = array_values(array_filter($platforms, static fn(array $row): bool => (int) ($row['id'] ?? 0) !== (int) ($platform['id'] ?? 0)));
        $view = View::make('🔀 انتقال «' . (string) ($guide['title'] ?? '') . '»', ...TutorialsFmt::under(Fmt::bare((string) ($platform['name'] ?? ''))))
            ->line($others === [] ? 'دستگاه دیگری نیست؛ اول یک دستگاه دیگر بسازید.' : 'به کدام دستگاه برود؟ آموزش با رسانه‌ها و لینک‌هایش آخر آموزش‌های آن دستگاه می‌نشیند.');
        foreach ($others as $other) {
            $view->row(Button::to(CatalogFmt::dot(Json::on($other, 'is_active')) . ' ' . (string) ($other['name'] ?? ''), self::ID, 'mvt', $id, (int) ($other['id'] ?? 0)));
        }

        return $view->back(self::ID, Nav::SHOW, $id);
    }

    /**
     * «🔗 لینک‌های نصب»: each label and address, a button to take each off (asked first), and «➕ افزودن لینک» while
     * there is room.
     *
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $platform
     */
    private function links(array $guide, array $platform): View
    {
        $id = (int) ($guide['id'] ?? 0);
        $links = self::linksOf($guide);
        $view = View::make('🔗 لینک‌های نصب «' . (string) ($guide['title'] ?? '') . '»', ...TutorialsFmt::under(Fmt::bare((string) ($platform['name'] ?? '')), (string) ($guide['title'] ?? '')))
            ->total(count($links), 'لینک', 'حداکثر ' . Persian::number(Limits::LINKS));
        if ($links === []) {
            $view->line()->line('هنوز لینکی ندارد. هر لینک زیر متن آموزش دکمه‌ای می‌شود به جایی که برنامه دانلود می‌شود: Google Play، App Store، GitHub…');
        }
        foreach ($links as $i => $link) {
            $view->line(Fmt::digits($i + 1) . '. <b>' . Fmt::e($link['label']) . '</b>: ' . Fmt::code($link['url']));
        }
        $view->grid(2, ...array_map(static fn(array $link, int $i): Button => Button::to('🗑 ' . $link['label'], self::ID, 'lkx', $id, $i, self::hash($link)), $links, array_keys($links)));
        if (count($links) < Limits::LINKS) {
            $view->row(Button::to(Words::add('لینک'), self::ID, 'lka', $id)->success());
        }

        return $view->back(self::ID, Nav::SHOW, $id);
    }

    /**
     * «⚡️ اتصال سریع»: what it is, the address now, the known apps' addresses at a tap — the one in force ✅ —, one typed,
     * or none.
     *
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $platform
     */
    private function import(array $guide, array $platform): View
    {
        $id = (int) ($guide['id'] ?? 0);
        $current = is_string($guide['import_url'] ?? null) ? $guide['import_url'] : null;
        $preset = TutorialsFmt::preset($current);
        $view = View::make('⚡️ اتصال سریع «' . (string) ($guide['title'] ?? '') . '»', ...TutorialsFmt::under(Fmt::bare((string) ($platform['name'] ?? '')), (string) ($guide['title'] ?? '')))
            ->line('در مینی‌اپ، دکمه «اتصال سریع» این برنامه را روی دستگاه مشتری باز می‌کند و لینک اشتراک سرویس را به آن می‌دهد. ربات از آن استفاده نمی‌کند.')
            ->card(['آدرس فعلی' => $current === null ? 'ندارد' : Fmt::code($current)])
            ->help(self::importHelp());
        $buttons = [];
        foreach (TutorialsFmt::PRESETS as $key => [$label, $address]) {
            $buttons[] = Button::to(($key === $preset || ($address === null && $current === null) ? Words::PICKED : '') . $label, self::ID, 'ip', $id, $key);
        }
        $view->grid(2, ...$buttons)
            ->row(Button::to('✏️ نوشتن آدرس', self::ID, 'ipt', $id));

        return $view->back(self::ID, Nav::SHOW, $id);
    }

    /** How an import address is written, said where one is typed or chosen (HTML). */
    private static function importHelp(): string
    {
        return 'در آدرس، ' . Fmt::ltr('{link}') . ' جای لینک اشتراک می‌نشیند، ' . Fmt::ltr('{link_encoded}') . ' همان لینک به شکل کدشده و ' . Fmt::ltr('{name}') . ' نام سرویس. آدرس با نام برنامه شروع می‌شود (مثل ' . Fmt::ltr('v2rayng://') . ') و باید ' . Fmt::ltr('{link}') . ' یا ' . Fmt::ltr('{link_encoded}') . ' را داشته باشد.';
    }

    /**
     * «اتصال سریع» as the card says it: the app it is, «آدرس دلخواه», or «ندارد».
     *
     * @param array<string, mixed> $guide
     */
    private static function importWords(array $guide): string
    {
        $current = is_string($guide['import_url'] ?? null) ? $guide['import_url'] : null;
        $preset = TutorialsFmt::preset($current);

        return match (true) {
            $current === null => 'ندارد',
            $preset !== null => Fmt::ltr(TutorialsFmt::PRESETS[$preset][0]),
            default => 'آدرس دلخواه',
        };
    }

    /**
     * The guide's install links, in order.
     *
     * @param array<string, mixed> $guide
     * @return list<array{label: string, url: string}>
     */
    private static function linksOf(array $guide): array
    {
        $links = [];
        foreach (Json::rows($guide, 'links') as $link) {
            $links[] = ['label' => (string) ($link['label'] ?? ''), 'url' => (string) ($link['url'] ?? '')];
        }

        return $links;
    }

    /**
     * A link's mark in a button (its place may move meanwhile): the start of a hash of its label and address.
     *
     * @param array{label: string, url: string} $link
     */
    private static function hash(array $link): string
    {
        return substr(md5($link['label'] . "\n" . $link['url']), 0, 8);
    }

    /**
     * The file a message carries, as Telegram describes it — its kind, file id, name, type and size —; null for none. A
     * GIF comes as an animation with a document beside it: the animation is read before the document.
     *
     * @param array<string, mixed> $message
     * @return array{kind: MediaKind, id: string, name: string|null, mime: string|null, size: int|null}|null
     */
    private static function file(array $message): ?array
    {
        $photos = $message['photo'] ?? null;
        if (is_array($photos) && $photos !== []) {
            $largest = end($photos);

            return is_array($largest) && is_string($largest['file_id'] ?? null)
                ? ['kind' => MediaKind::Photo, 'id' => $largest['file_id'], 'name' => null, 'mime' => null, 'size' => is_int($largest['file_size'] ?? null) ? $largest['file_size'] : null]
                : null;
        }
        foreach (['video' => MediaKind::Video, 'animation' => MediaKind::Animation, 'document' => MediaKind::Document] as $field => $kind) {
            $file = $message[$field] ?? null;
            if (is_array($file) && is_string($file['file_id'] ?? null)) {
                return [
                    'kind' => $kind,
                    'id' => $file['file_id'],
                    'name' => is_string($file['file_name'] ?? null) ? $file['file_name'] : null,
                    'mime' => is_string($file['mime_type'] ?? null) ? $file['mime_type'] : null,
                    'size' => is_int($file['file_size'] ?? null) ? $file['file_size'] : null,
                ];
            }
        }

        return null;
    }

    /**
     * The steps cut into pages a screen shows, at their lines where they can (TextScreen's).
     *
     * @return non-empty-list<string>
     */
    private static function pages(string $value): array
    {
        $pages = [];
        $page = '';
        foreach (explode("\n", $value) as $line) {
            while (mb_strlen(Fmt::e($line)) > self::BODY_PAGE) {
                if ($page !== '') {
                    $pages[] = $page;
                    $page = '';
                }
                $pages[] = mb_substr($line, 0, intdiv(self::BODY_PAGE, 2));
                $line = mb_substr($line, intdiv(self::BODY_PAGE, 2));
            }
            $next = $page === '' ? $line : $page . "\n" . $line;
            if (mb_strlen(Fmt::e($next)) > self::BODY_PAGE) {
                $pages[] = $page;
                $next = $line;
            }
            $page = $next;
        }
        $pages[] = $page;

        return $pages;
    }
}
