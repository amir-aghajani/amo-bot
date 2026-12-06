<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Tutorials;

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
use App\Modules\Tutorials\Services\GuideMedia;
use App\Support\Persian;

/**
 * One media item of a guide (the panels' media card): its kind, its file — name, size, and where it is to be had: on the
 * host (the mini app and the website show it too), «🤖 فقط در ربات» (why, as far as its size tells), or «⚠️ فایل در
 * دسترس نیست» — or a link's address and button, its caption and its place; a new caption (sent as a message, its
 * formatting kept, or as HTML code; emptied), a link's address and button label (put back as it comes), a place up or
 * down among the guide's, and «🗑 حذف رسانه», asked first — its file goes with it.
 *
 * Actions (the id first): `cap`, `caph`, `url`, `lbl` (ask), `capx`, `lblr`, `up` / `down` (its place from 1 as drawn:
 * moved only from there), `del` (asks), `gone`. The answers: `cap`, `caph`, `url`, `lbl`.
 */
final class MediaScreen extends BaseScreen
{
    public const ID = 'tum';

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
        [$media, $guide] = $found;
        $guideId = (int) ($guide['id'] ?? 0);
        $link = ($media['kind'] ?? null) === 'link';
        switch ($action) {
            case 'cap':
            case 'caph':
                $caption = is_string($media['caption'] ?? null) ? $media['caption'] : null;
                $prompt = TutorialsFmt::htmlPrompt('توضیح رسانه', self::ID, $action, [$id], $action === 'caph', $caption, GuideMedia::CAPTION_MAX, Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id), $link ? 'لینک در ربات فقط یک دکمه است و توضیحش آن‌جا دیده نمی‌شود؛ مینی‌اپ و وب‌سایت توضیح را کنار لینک نشان می‌دهند.' : 'زیر عکس، ویدیو یا فایل دیده می‌شود.');
                if ($action === 'cap') {
                    $prompt->choices(Button::to("🧾 ویرایش با کد \u{2068}HTML\u{2069}", self::ID, 'caph', $id));
                }
                if ($caption !== null) {
                    $prompt->clearable(self::ID, 'capx', $id);
                }

                return $admin->ask($prompt);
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
                        ->current((string) ($media['label'] ?? ''))->example('🎬 ویدیوی نصب')->limits('حداکثر ' . Persian::number(GuideMedia::LABEL_MAX) . ' کاراکتر')
                        ->resettable(self::ID, 'lblr', $id));
                }
                break;
            case 'lblr':
                if ($link) {
                    $admin->api->put("/tutorials/media/{$id}", ['label' => '']);
                    $admin->notice('✅ نام دکمه: ' . GuideMedia::LINK_LABEL);
                }
                break;
            case 'up':
            case 'down':
                // Only from the place its button was drawn at: a second tap (a double tap, an older window) moves nothing
                // again, the row shown where it now is.
                $all = Json::rows($guide, 'media');
                $ids = self::stillAt($args, 1, CatalogFmt::placeOf($all, $id, static fn(array $row): bool => true)) ? CatalogFmt::moved($all, $id, $action === 'up' ? -1 : 1, static fn(array $row): bool => true) : null;
                if ($ids !== null) {
                    $admin->api->post("/tutorials/guides/{$guideId}/media/reorder", ['ids' => $ids]);
                    $admin->notice($action === 'up' ? Words::UP . ' یک جا بالاتر رفت' : Words::DOWN . ' یک جا پایین‌تر رفت');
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
     * @param array<string, mixed> $media
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $platform
     */
    private function view(array $media, array $guide, array $platform): View
    {
        $id = (int) ($media['id'] ?? 0);
        $all = Json::rows($guide, 'media');
        $at = array_search($id, array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $all), true);
        $link = ($media['kind'] ?? null) === 'link';
        $caption = is_string($media['caption'] ?? null) ? $media['caption'] : '';
        $availability = TutorialsFmt::availability($media);

        $view = View::make(TutorialsFmt::kind($media) . ($at === false ? '' : ' ' . Persian::number($at + 1)), ...TutorialsFmt::under(Fmt::bare((string) ($platform['name'] ?? '')), (string) ($guide['title'] ?? '')))
            ->card($link ? [
                'آدرس' => Fmt::code((string) ($media['url'] ?? '')),
                'نام دکمه' => Fmt::e((string) ($media['label'] ?? '')),
                'جایگاه' => $at === false ? null : CatalogFmt::place($at + 1, count($all)),
            ] : [
                'فایل' => Fmt::e((string) ($media['file_name'] ?? '')),
                'حجم' => is_int($media['size'] ?? null) ? Fmt::bytes($media['size']) : null,
                'کجا دیده می‌شود' => Fmt::e($availability ?? '✅ ربات، مینی‌اپ و وب‌سایت'),
                'جایگاه' => $at === false ? null : CatalogFmt::place($at + 1, count($all)),
            ]);
        if ($availability !== null) {
            $view->note(match (true) {
                !Json::on($media, 'in_telegram') => 'این فایل نه روی سرور هست و نه در ربات (مثلا بعد از بازگردانی پشتیبان یا عوض شدن ربات)؛ به مشتری فرستاده نمی‌شود. حذفش کنید و دوباره بگذارید.',
                is_int($media['size'] ?? null) && $media['size'] > BotApi::MAX_DOWNLOAD => 'تلگرام این فایل را به ربات نداد، چون بیش از ۲۰ مگابایت است؛ ربات آن را می‌فرستد ولی مینی‌اپ و وب‌سایت نشانش نمی‌دهند. برای همه جا، فایل را در پنل بارگذاری کنید یا ویدیو را به صورت لینک بگذارید.',
                default => 'کپی این فایل روی سرور نیست (فضای فایل‌های فروشگاه یا سرور پر بود، محتوای فایل با نوعش جور نبود، دانلود از تلگرام انجام نشد، یا بعد از بازگردانی پشتیبان)؛ ربات آن را می‌فرستد ولی مینی‌اپ و وب‌سایت نشانش نمی‌دهند. برای همه جا، فایل را در پنل بارگذاری کنید.',
            });
        }
        if (Json::on($media, 'as_file')) {
            $view->note(Fmt::e(TutorialsFmt::AS_FILE . ': ' . TutorialsFmt::AS_FILE_WHY));
        }
        // The caption is Telegram HTML the panel checked: shown as customers read it.
        $view->section('💬 توضیح')->line($caption === '' ? '<i>ندارد.</i>' : $caption);
        $view->row(Button::to(Words::edit('توضیح'), self::ID, 'cap', $id)->primary());
        if ($link) {
            $view->row(Button::to(Words::edit('آدرس لینک'), self::ID, 'url', $id), Button::to(Words::edit('نام دکمه'), self::ID, 'lbl', $id));
        }
        $view->row(
            $at !== false && $at > 0 ? Button::to(Words::UP . ' بالاتر', self::ID, 'up', $id, $at + 1) : null,
            $at !== false && $at < count($all) - 1 ? Button::to(Words::DOWN . ' پایین‌تر', self::ID, 'down', $id, $at + 1) : null,
        )
            ->row(Button::to(Words::DELETE . ' رسانه', self::ID, 'del', $id)->danger());

        return $view->back(GuideScreen::ID, Nav::SHOW, (int) ($guide['id'] ?? 0));
    }
}
