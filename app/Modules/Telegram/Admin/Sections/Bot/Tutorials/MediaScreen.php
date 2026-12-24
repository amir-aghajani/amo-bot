<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Tutorials;

use App\Core\Exceptions\ValidationException;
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
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Support\Persian;

/**
 * One media item of a guide (the panels' media card): its kind, its file — name, size, and where it is to be had: on the
 * host (the mini app and the website show it too), «🤖 فقط در ربات» (why, as far as its size tells), «⚠️ فایل در
 * دسترس نیست», or «⚠️ وضعیت فایل خوانده نشد» (its check failed this time) — or a link's address and button, its caption
 * and its place; a new caption (sent as a message, its formatting kept, or as HTML code; emptied), a link's address and
 * button label (put back as it comes), a place up or down among the guide's, and «🗑 حذف رسانه», asked first — its file
 * goes with it. A file's «🔁 جایگزینی فایل» waits for a photo, a video, a GIF or a file sent as «➕ افزودن رسانه» takes
 * one (GuideMedia::replaceFromTelegram(): an album's first alone, the rest deleted from the chat as they come, its
 * caption not read; one kept in the bot alone said why), in the bot of the shop on screen alone: a new item in the old
 * one's place, its caption and place kept, whose page opens — the old one's buttons then find it gone.
 *
 * Actions (the id first): `cap`, `caph`, `url`, `lbl`, `rp` (ask), `capx`, `lblr`, `up` / `down` (its place from 1 as
 * drawn: moved only from there), `del` (asks), `gone`. The answers: `cap`, `caph`, `url`, `lbl`, `rp`, `rpa` (the new
 * item's id, the album: its later files).
 */
final class MediaScreen extends BaseScreen
{
    public const ID = 'tum';

    /** «🔁 جایگزینی فایل»'s button. */
    public const REPLACE = '🔁 جایگزینی فایل';

    public function __construct(
        private readonly GuideMedia $media,
    ) {}

    public function show(Admin $admin, array $args): View
    {
        $found = TutorialsFmt::media(TutorialsFmt::tree($admin), self::id($args));
        if ($found === null) {
            if (self::id($args) > 0) {
                $admin->notice('این رسانه دیگر نیست.');
            }

            return $admin->open(TutorialsScreen::ID);
        }

        return $this->view(...$found);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        $found = TutorialsFmt::media(TutorialsFmt::tree($admin), $id);
        if ($found === null) {
            return $this->show($admin, [(string) $id]);
        }
        [$media, $guide, $platform] = $found;
        $guideId = (int) ($guide['id'] ?? 0);
        $link = ($media['kind'] ?? null) === 'link';
        switch ($action) {
            case 'cap':
            case 'caph':
                $caption = is_string($media['caption'] ?? null) ? $media['caption'] : null;
                $intro = $link
                    ? 'لینک در ربات فقط یک دکمه است و توضیحش آنجا دیده نمی‌شود؛ مینی‌اپ و وب‌سایت توضیح را کنار لینک نشان می‌دهند.'
                    : 'توضیح زیر عکس، ویدیو یا فایل دیده می‌شود.';

                return $admin->ask(TutorialsFmt::htmlPrompt('توضیح رسانه', self::ID, $action, [$id], $action === 'caph', $caption, GuideMedia::CAPTION_MAX, Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id), $intro, asCode: 'caph', empty: 'capx'));
            case 'capx':
                $admin->api->put("/tutorials/media/{$id}", ['caption' => '']);
                $admin->notice('✅ توضیح برداشته شد');
                break;
            case 'url':
                if ($link) {
                    return $admin->ask((new Prompt('آدرس لینک', self::ID, 'url', [$id], 'آدرس کامل؛ با https:// شروع می‌شود. مثلا ویدیوی آموزش در یوتیوب یا آپارات، یا یک پست کانال.', Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id)))
                        ->current((string) ($media['url'] ?? ''))->example('https://www.aparat.com/v/abc12'));
                }
                break;
            case 'lbl':
                if ($link) {
                    return $admin->ask((new Prompt('نام دکمه لینک', self::ID, 'lbl', [$id], 'زیر متن آموزش، دکمه‌ای با این نام لینک را باز می‌کند.', Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id)))
                        ->current((string) ($media['label'] ?? ''))->example('🎬 ویدیوی نصب')->limits(TutorialsFmt::most(GuideMedia::LABEL_MAX))
                        ->resettable(self::ID, 'lblr', $id));
                }
                break;
            case 'lblr':
                if ($link) {
                    $admin->api->put("/tutorials/media/{$id}", ['label' => '']);
                    $admin->notice('✅ نام دکمه: ' . GuideMedia::LINK_LABEL);
                }
                break;
            case 'rp':
                if ($link) {
                    $admin->alert(GuideMedia::NO_FILE_IN_A_LINK);
                    break;
                }
                if (!TutorialsFmt::here($admin)) {
                    $admin->alert(TutorialsFmt::OWN_BOT);
                    break;
                }
                $admin->here(TutorialsFmt::within($platform, $guide));

                return $admin->ask((new Prompt('جایگزینی فایل', self::ID, 'rp', [$id], implode("\n", [
                    'فایل تازه را بفرستید: یک عکس، ویدیو، GIF یا فایل. عکس و ویدیو را عادی بفرستید، نه «به صورت فایل».',
                    'فایل تازه جای همین رسانه می‌نشیند و توضیح و جایگاهش همین می‌ماند؛ متنی که زیر فایل تازه بنویسید خوانده نمی‌شود و فایل فعلی پاک می‌شود. اگر چند فایل را با هم (آلبوم) بفرستید، فقط اولی جایگزین می‌شود.',
                    TutorialsFmt::SIZE_HINT,
                ]), Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id), file: true))
                    ->current(TutorialsFmt::mediaWords($media, 60), false));
            case 'up':
            case 'down':
                // Only from the place its button was drawn at: a second tap (a double tap, an older window) moves nothing
                // again, the row shown where it now is.
                $all = Json::rows($guide, 'media');
                $ids = self::stillAt($args, 1, CatalogFmt::placeOf($all, $id)) ? CatalogFmt::moved($all, $id, $action) : null;
                if ($ids !== null) {
                    $admin->api->post("/tutorials/guides/{$guideId}/media/reorder", ['ids' => $ids]);
                    $admin->notice(self::movedWords($action));
                }
                break;
            case 'del':
                return $admin->confirm(
                    'این رسانه حذف شود؟',
                    Button::to(Words::yes('حذف شود', CatalogFmt::emoji(Words::DELETE)), self::ID, 'gone', $id),
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id),
                    Fmt::e(TutorialsFmt::mediaWords($media, 60) . ' از «' . (string) ($guide['title'] ?? '') . '» حذف می‌شود' . ($link ? '.' : '؛ فایلش هم از سرور پاک می‌شود. این کار برگشت ندارد.')),
                    danger: true,
                );
            case 'gone':
                $admin->api->delete("/tutorials/media/{$id}");
                $admin->notice('🗑 رسانه حذف شد');

                return $admin->open(GuideScreen::ID, Nav::SHOW, [$guideId]);
        }

        return $this->show($admin, [(string) $id]);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $id = self::id($args);
        if ($action === 'rp') {
            return $this->replace($admin, $id, $answer);
        }
        if ($action === 'rpa') {
            $album = $args[1] ?? '';
            if ($album !== '' && ($answer->message()['media_group_id'] ?? null) === $album) {
                // A later file of the album whose first took the item's place: deleted once read, the window left.
                $this->awaitAlbum($admin, $id, $album);

                return View::stay();
            }

            return $this->show($admin, [(string) $id]);
        }
        $body = match ($action) {
            'cap', 'caph' => ['caption' => TutorialsFmt::html($answer, $action === 'caph')],
            'url' => ['url' => $answer->text()],
            'lbl' => ['label' => $answer->text()],
            default => null,
        };
        if ($body !== null) {
            $admin->api->put("/tutorials/media/{$id}", $body);
            $admin->notice(match ($action) {
                'cap', 'caph' => '✅ توضیح ذخیره شد',
                'url' => '✅ آدرس لینک ذخیره شد',
                default => '✅ نام دکمه ذخیره شد',
            });
        }

        return $this->show($admin, [(string) $id]);
    }

    /**
     * What was sent at «🔁 جایگزینی فایل»: the file kept by its Telegram file id (in this bot's shop alone) as a new item
     * in item `$id`'s place, whose page opens; an album's first alone — said, the rest deleted as they come
     * (awaitAlbum()). The item gone meanwhile: its page, which says so, not the question again.
     *
     * @throws ApiRefusal 422: no file, another shop's bot, or what the service refuses (a link, a script or a page)
     */
    private function replace(Admin $admin, int $id, Answer $answer): View
    {
        $message = $answer->message();
        $file = TutorialsFmt::file($message) ?? throw ApiRefusal::typed('file', 'یک عکس، ویدیو، GIF یا فایل بفرستید؛ جای فایل این رسانه فقط یک فایل می‌نشیند.');
        if (!TutorialsFmt::here($admin)) {
            throw ApiRefusal::typed('file', TutorialsFmt::OWN_BOT);
        }
        $old = TutorialMedia::query()->find($id);
        if ($old === null) {
            return $this->show($admin, [(string) $id]);
        }
        try {
            TutorialsFmt::keepGoingFor($file['size']);
            $new = $this->media->replaceFromTelegram($old, $file['kind'], $file['id'], $file['name'], $file['mime'], $file['size'], $botOnly);
        } catch (ValidationException $refused) {
            if (isset($refused->errors()['status'])) {
                return $this->show($admin, [(string) $id]);
            }

            throw TutorialsFmt::refusal($refused);
        }
        $admin->notice('✅ فایل جایگزین شد' . ($botOnly === null ? '' : '؛ ' . $botOnly->reason() . '، پس فقط در ربات فرستاده می‌شود'));
        $album = $message['media_group_id'] ?? null;
        if (is_string($album) && $album !== '') {
            $admin->notice('از آلبوم فقط فایل اول جایگزین شد؛ بقیه را با «➕ افزودن رسانه» در صفحه آموزش بگذارید.');
            $this->awaitAlbum($admin, $new->id, $album);
        }

        return $this->show($admin, [(string) $new->id]);
    }

    /**
     * The rest of album `$album`, whose file took item `$id`'s place: each its own update — some maybe sent before the
     * first was done —, taken by a question left waiting unseen (`rpa`) and deleted once read, so none reaches the
     * menu's «متوجه نشدم» or draws a window over the item's page. A tap, a command, a menu button or any other message
     * ends it.
     */
    private function awaitAlbum(Admin $admin, int $id, string $album): void
    {
        // Asked for its waiting alone: the item's page stays the window, its words are never drawn.
        $admin->ask(new Prompt('بقیه آلبوم', self::ID, 'rpa', [$id, $album], cancel: Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id), file: true));
    }

    /**
     * @param array<string, mixed> $media
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $platform
     */
    private function view(array $media, array $guide, array $platform): View
    {
        $id = (int) ($media['id'] ?? 0);
        $all = Json::rows($guide, 'media');
        $at = CatalogFmt::placeOf($all, $id);
        $place = $at === null ? null : CatalogFmt::place($at, count($all));
        $link = ($media['kind'] ?? null) === 'link';
        $caption = is_string($media['caption'] ?? null) ? $media['caption'] : '';
        $availability = TutorialsFmt::availability($media);

        $view = View::make(TutorialsFmt::kind($media) . ($at === null ? '' : ' ' . Persian::number($at)), ...TutorialsFmt::within($platform, $guide))
            ->card($link ? [
                'آدرس' => Fmt::code((string) ($media['url'] ?? '')),
                'نام دکمه' => Fmt::e((string) ($media['label'] ?? '')),
                'جایگاه' => $place,
            ] : [
                'فایل' => Fmt::e((string) ($media['file_name'] ?? '')),
                'حجم' => is_int($media['size'] ?? null) ? Fmt::bytes($media['size']) : null,
                'کجا دیده می‌شود' => Fmt::e($availability ?? '✅ ربات، مینی‌اپ و وب‌سایت'),
                'جایگاه' => $place,
            ]);
        if ($availability !== null) {
            $view->note(match (true) {
                Json::on($media, 'check_failed') => Fmt::e(TutorialsFmt::UNCHECKED_WHY),
                !Json::on($media, 'in_telegram') => 'این فایل نه روی سرور هست و نه در ربات (مثلا بعد از بازگردانی پشتیبان یا عوض شدن ربات)؛ به مشتری فرستاده نمی‌شود. فایل را با «' . self::REPLACE . '» دوباره بگذارید.',
                is_int($media['size'] ?? null) && $media['size'] > BotApi::MAX_DOWNLOAD => 'تلگرام این فایل را به ربات نداد، چون بیش از ۲۰ مگابایت است؛ ربات آن را می‌فرستد ولی مینی‌اپ و وب‌سایت نشانش نمی‌دهند. اگر می‌خواهید همه جا دیده شود، فایل را در پنل بارگذاری کنید یا ویدیو را به صورت لینک بگذارید.',
                default => 'کپی این فایل روی سرور نیست (فضای فایل‌های فروشگاه یا سرور پر بود، محتوای فایل با نوعش جور نبود، دانلود از تلگرام انجام نشد، یا بعد از بازگردانی پشتیبان)؛ ربات آن را می‌فرستد ولی مینی‌اپ و وب‌سایت نشانش نمی‌دهند. اگر می‌خواهید همه جا دیده شود، فایل را در پنل بارگذاری کنید.',
            });
        }
        if (Json::on($media, 'as_file')) {
            $view->note(Fmt::e(TutorialsFmt::AS_FILE . ': ' . TutorialsFmt::AS_FILE_WHY));
        }
        // The caption is Telegram HTML the panel checked: shown as customers read it.
        $view->section('💬 توضیح')->line($caption === '' ? '<i>ندارد.</i>' : $caption);
        $view->row(Button::to(Words::edit('توضیح'), self::ID, 'cap', $id)->primary(), $link ? null : Button::to(self::REPLACE, self::ID, 'rp', $id));
        if ($link) {
            $view->row(Button::to(Words::edit('آدرس لینک'), self::ID, 'url', $id), Button::to(Words::edit('نام دکمه'), self::ID, 'lbl', $id));
        }
        $view->row(...self::movers($at, count($all), self::ID, $id))
            ->row(Button::to(Words::DELETE . ' رسانه', self::ID, 'del', $id)->danger());

        return $view->back(GuideScreen::ID, Nav::SHOW, (int) ($guide['id'] ?? 0));
    }
}
