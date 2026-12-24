<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Tutorials;

use App\Core\Exceptions\ValidationException;
use App\Core\Http\LongRunning;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Bot\BotScreens;
use App\Modules\Telegram\Admin\Sections\Bot\Texts\PremiumEmojisScreen;
use App\Modules\Telegram\Admin\Sections\Bot\Texts\Wording;
use App\Modules\Telegram\Admin\Sections\Catalog\CatalogFmt;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Support\Defaults;
use App\Support\Persian;

/**
 * How the «📚 آموزش‌ها» screens read and say the shop's «آموزش»: the panel's one answer of it (GET /tutorials) — every
 * platform with its guides and their media — and a platform, a guide or a media item found in it by id; the path they
 * are under; a media item's kind and whether its file is to be had («فقط در ربات», «فایل در دسترس نیست», «وضعیت فایل
 * خوانده نشد»); the presets of «اتصال سریع»; the words of a question for Telegram HTML (a guide's steps, a note, a
 * caption); and what is done without the panel's API — a file the admin sends kept by its Telegram file id (the file a
 * message carries: file()), the preview — in the bot of the shop on screen alone (here()): a file id is one bot's.
 */
final class TutorialsFmt
{
    /** The messages a guide's media cannot be: no file the bot sends again. */
    public const NOT_MEDIA = ['sticker', 'voice', 'audio', 'video_note', 'location', 'venue', 'contact', 'poll', 'dice'];

    /** Where a file item's check failed this time (`check_failed`): nothing is known of the file itself. */
    public const UNCHECKED = '⚠️ وضعیت فایل خوانده نشد';

    /** What that means, said beside it (the panel's words: about the check, not the file). */
    public const UNCHECKED_WHY = 'این بار معلوم نشد فایل روی سرور یا در ربات هست یا نه؛ شاید خود فایل مشکلی نداشته باشد، ولی مینی‌اپ و وب‌سایت فعلا نشانش نمی‌دهند. صفحه را دوباره باز کنید؛ اگر باز هم همین بود، فایل را جایگزین کنید.';

    /** Seconds an update runs on past a file's download (BotApi::uploadTimeout() of its size): the rest of it. */
    private const AFTER_DOWNLOAD = 60;

    /** The area's title, as the «🤖 ربات» menu lists it. */
    public const TITLE = Icons::TUTORIALS . ' آموزش‌ها';

    /**
     * What a media item is, with its icon (BroadcastScreen's icons); a GIF named «GIF», as the panel and the mini app
     * name it, kept whole in a right-to-left line.
     *
     * @var array<string, string>
     */
    public const KINDS = ['photo' => '🖼 عکس', 'video' => '🎬 ویدیو', 'animation' => "🎞 \u{2068}GIF\u{2069}", 'document' => '📎 فایل', 'link' => '🔗 لینک'];

    /**
     * «اتصال سریع»'s presets: the apps the mini app has always known, each its button's label and its address — the
     * defaults' own (Tutorials\Support\Defaults) —; `none` takes it off.
     *
     * @var array<string, array{0: string, 1: string|null}>
     */
    public const PRESETS = [
        'v2rayng' => ['v2rayNG', Defaults::IMPORT_URLS['v2rayng']],
        'happ' => ['Happ', Defaults::IMPORT_URLS['happ']],
        'hiddify' => ['Hiddify', Defaults::IMPORT_URLS['hiddify']],
        'streisand' => ['Streisand', Defaults::IMPORT_URLS['streisand']],
        'none' => ['🚫 بدون اتصال سریع', null],
    ];

    /** Beside a picture the bot sends as a file (`as_file`): Telegram takes it as no photo for its size. */
    public const AS_FILE = '📎 در ربات به صورت فایل';

    /** Why, on the picture's page. */
    public const AS_FILE_WHY = 'تلگرام عکسی با این اندازه (خیلی بزرگ یا خیلی کشیده) را به صورت عکس قبول نمی‌کند؛ ربات آن را جدا و به صورت فایل می‌فرستد. مینی‌اپ و وب‌سایت خود عکس را نشان می‌دهند.';

    /** Said where a file would be sent or a preview asked in another shop's bot (here()). */
    public const OWN_BOT = 'فرستادن فایل و دیدن پیش‌نمایش فقط از ربات همین فروشگاه ممکن است: هر فایل در تلگرام مال رباتی است که آن را گرفته است. لینک را از همین‌جا هم می‌توانید بگذارید.';

    /** A file's size and what it means, said where one is asked for: Telegram hands a bot 20 MB at most (BotApi::MAX_DOWNLOAD). */
    public const SIZE_HINT = 'تلگرام فایل تا ۲۰ مگابایت را به ربات می‌دهد تا در مینی‌اپ و وب‌سایت هم دیده شود؛ فایل بزرگ‌تر فقط در ربات فرستاده می‌شود.';

    /** What the name's or the title's question says of a premium emoji at its start (CategoryScreen's). */
    public const PREMIUM_NAME = 'نامی که با ایموجی پرمیوم شروع شود، در ربات پرمیوم دیده می‌شود.';

    /**
     * The path of a screen of the area: «مدیریت › ربات › آموزش‌ها» and the sections `$more` under it.
     *
     * @return list<string>
     */
    public static function under(string ...$more): array
    {
        return [...BotScreens::PATH, Fmt::bare(self::TITLE), ...array_values($more)];
    }

    /**
     * The path of a screen of a platform's — of a guide of its, `$guide` given —: «… › اندروید › v2rayNG».
     *
     * @param array<string, mixed> $platform
     * @param array<string, mixed>|null $guide
     * @return list<string>
     */
    public static function within(array $platform, ?array $guide = null): array
    {
        return self::under(Fmt::bare((string) ($platform['name'] ?? '')), ...($guide === null ? [] : [(string) ($guide['title'] ?? '')]));
    }

    /** «حداکثر ۶۴ کاراکتر»: the most a name, a title or a label takes. */
    public static function most(int $characters): string
    {
        return 'حداکثر ' . Persian::number($characters) . ' کاراکتر';
    }

    /**
     * The shop's «آموزش» as the panel answers it: platforms, limits, usage, kinds.
     *
     * @return array<string, mixed>
     * @throws ApiRefusal
     */
    public static function tree(Admin $admin): array
    {
        return $admin->api->get('/tutorials');
    }

    /**
     * Every platform, in order, each with its guides and their media.
     *
     * @param array<string, mixed> $tree
     * @return list<array<string, mixed>>
     */
    public static function platforms(array $tree): array
    {
        return Json::rows($tree, 'platforms');
    }

    /**
     * Platform `$id`; null for none.
     *
     * @param array<string, mixed> $tree
     * @return array<string, mixed>|null
     */
    public static function platform(array $tree, int $id): ?array
    {
        return CatalogFmt::find(self::platforms($tree), $id);
    }

    /**
     * Guide `$id` and its platform; null for none.
     *
     * @param array<string, mixed> $tree
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
     */
    public static function guide(array $tree, int $id): ?array
    {
        foreach (self::platforms($tree) as $platform) {
            $guide = CatalogFmt::find(Json::rows($platform, 'guides'), $id);
            if ($guide !== null) {
                return [$guide, $platform];
            }
        }

        return null;
    }

    /**
     * Media item `$id`, its guide and its platform; null for none.
     *
     * @param array<string, mixed> $tree
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}|null
     */
    public static function media(array $tree, int $id): ?array
    {
        foreach (self::platforms($tree) as $platform) {
            foreach (Json::rows($platform, 'guides') as $guide) {
                $media = CatalogFmt::find(Json::rows($guide, 'media'), $id);
                if ($media !== null) {
                    return [$media, $guide, $platform];
                }
            }
        }

        return null;
    }

    /**
     * Whether a platform is shown to customers as it stands: switched on, with a guide switched on.
     *
     * @param array<string, mixed> $platform
     */
    public static function seen(array $platform): bool
    {
        return Json::on($platform, 'is_active') && array_filter(Json::rows($platform, 'guides'), static fn(array $guide): bool => Json::on($guide, 'is_active')) !== [];
    }

    /**
     * A platform's button on the list: its chip — ⚠️ for one switched on that customers do not see —, name and guides.
     *
     * @param array<string, mixed> $platform
     */
    public static function platformButton(array $platform): Button
    {
        $active = Json::on($platform, 'is_active');

        return Button::to(
            CatalogFmt::dot($active, $active && !self::seen($platform)) . ' ' . Fmt::cut((string) ($platform['name'] ?? ''), 28) . ' · ' . Fmt::number(count(Json::rows($platform, 'guides'))) . ' آموزش',
            PlatformScreen::ID,
            Nav::SHOW,
            (int) ($platform['id'] ?? 0),
        );
    }

    /**
     * A guide's button on its platform's page: its chip, ⭐ when featured, its title and media.
     *
     * @param array<string, mixed> $guide
     */
    public static function guideButton(array $guide): Button
    {
        $media = count(Json::rows($guide, 'media'));

        return Button::to(
            CatalogFmt::dot(Json::on($guide, 'is_active')) . ' ' . (Json::on($guide, 'featured') ? '⭐ ' : '') . Fmt::cut((string) ($guide['title'] ?? ''), 28) . ($media > 0 ? ' · ' . Fmt::number($media) . ' رسانه' : ''),
            GuideScreen::ID,
            Nav::SHOW,
            (int) ($guide['id'] ?? 0),
        );
    }

    /**
     * A media item's kind, its icon first: «🖼 عکس».
     *
     * @param array<string, mixed> $media
     */
    public static function kind(array $media): string
    {
        $kind = (string) ($media['kind'] ?? '');

        return self::KINDS[$kind] ?? $kind;
    }

    /**
     * Where a file item is to be had, when not everywhere: «🤖 فقط در ربات» (Telegram holds it, the host not: the mini
     * app and the website cannot show it), «⚠️ فایل در دسترس نیست» (neither: it is left out), «⚠️ وضعیت فایل خوانده
     * نشد» (its check failed this time: neither is known); null for a link or a file on the host.
     *
     * @param array<string, mixed> $media
     */
    public static function availability(array $media): ?string
    {
        return match (true) {
            ($media['kind'] ?? null) === 'link' => null,
            Json::on($media, 'check_failed') => self::UNCHECKED,
            Json::on($media, 'has_file') => null,
            Json::on($media, 'in_telegram') => '🤖 فقط در ربات',
            default => '⚠️ فایل در دسترس نیست',
        };
    }

    /**
     * A media item in a few words: its kind, then its caption or file name — or a link's button —, cut.
     *
     * @param array<string, mixed> $media
     */
    public static function mediaWords(array $media, int $most): string
    {
        $caption = trim(TelegramHtml::visible((string) ($media['caption'] ?? '')));
        $words = match (true) {
            $caption !== '' => $caption,
            ($media['kind'] ?? null) === 'link' => (string) ($media['label'] ?? ''),
            default => (string) ($media['file_name'] ?? ''),
        };

        return self::kind($media) . ($words === '' ? '' : ' · ' . Fmt::cut($words, $most));
    }

    /** The preset whose address `$template` is; null for none (typed, or no address). */
    public static function preset(?string $template): ?string
    {
        foreach (self::PRESETS as $key => [, $address]) {
            if ($address !== null && $address === $template) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The shop's tutorial files in one line: what they take of an agent's quota, or what they take of the host; null
     * for the main shop with none — or while the host could not measure them (`bytes` null), which an agent's shop is
     * told beside its quota.
     *
     * @param array<string, mixed> $tree
     */
    public static function usage(array $tree): ?string
    {
        $usage = Json::part($tree, 'usage');
        $bytes = is_int($usage['bytes'] ?? null) ? $usage['bytes'] : null;
        $quota = is_int($usage['quota'] ?? null) ? $usage['quota'] : null;
        if ($quota === null) {
            return $bytes > 0 ? '💾 فایل‌های آموزش روی سرور: ' . Fmt::bytes($bytes) : null;
        }
        if ($bytes === null) {
            return '💾 فایل‌های آموزش: حجمشان این بار خوانده نشد؛ سقف آن‌ها ' . Fmt::bytes($quota) . ' است';
        }

        return '💾 فایل‌های آموزش: ' . Fmt::bytes($bytes) . ' از ' . Fmt::bytes($quota) . ($bytes >= $quota ? ' — پر است؛ فایل تازه فقط در ربات می‌ماند' : '');
    }

    /**
     * The file a message carries, as Telegram describes it — its kind, file id, name, type and size —; null for none. A
     * GIF comes as an animation with a document beside it: the animation is read before the document.
     *
     * @param array<string, mixed> $message
     * @return array{kind: MediaKind, id: string, name: string|null, mime: string|null, size: int|null}|null
     */
    public static function file(array $message): ?array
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

    /** The update let run on while a file of `$size` bytes (its message's word) downloads, and the rest of it after. */
    public static function keepGoingFor(?int $size): void
    {
        LongRunning::keepGoing((int) ceil(BotApi::uploadTimeout(min($size ?? BotApi::MAX_DOWNLOAD, BotApi::MAX_DOWNLOAD))) + self::AFTER_DOWNLOAD);
    }

    /**
     * Words of Telegram HTML from what the admin sent: a message as they want customers to see it, its formatting kept
     * (`$code` false; Wording::of()), or its HTML code as typed.
     */
    public static function html(Answer $answer, bool $code): string
    {
        return $code ? $answer->text() : Wording::of($answer->message(), true);
    }

    /**
     * The question for Telegram HTML words (a note, a guide's steps, a caption): as a message — its formatting kept — or
     * as code (`$code`, the code now shown to copy); any words are an answer, a menu button's label too. `$intro` (HTML)
     * goes first: what the words are for, where a walk is. `$asCode` is the action that asks for the same as code, offered
     * beside a message; `$empty` the one that empties the words, offered while there are any — both with `$args`.
     *
     * @param list<int|string> $args
     */
    public static function htmlPrompt(string $question, string $screen, string $action, array $args, bool $code, ?string $value, int $most, Button $cancel, string $intro, ?string $asCode = null, ?string $empty = null): Prompt
    {
        $lines = [$intro, $code ? Wording::CODE : Wording::FORMATTED, ...($code && $value !== null && $value !== '' ? Wording::codeNow($value) : [])];
        $prompt = (new Prompt($question, $screen, $action, $args, implode("\n", $lines), $cancel, anyText: true))
            ->limits(self::most($most) . '، بدون تگ‌ها');
        if (!$code && $asCode !== null) {
            $prompt->choices(Button::to(Wording::AS_CODE, $screen, $asCode, ...$args));
        }
        if ($value !== null && $empty !== null) {
            $prompt->clearable($screen, $empty, ...$args);
        }

        return $prompt;
    }

    /**
     * Whether the shop on screen is the bot's this chat is in: a file sent here is this bot's alone, and the preview goes
     * from this bot to this chat (as the premium emoji are: PremiumEmojisScreen::here()).
     */
    public static function here(Admin $admin): bool
    {
        return PremiumEmojisScreen::here($admin);
    }

    /** A refusal of a service called without the panel's API, said as the panel's refusals are (422, by field). */
    public static function refusal(ValidationException $refused): ApiRefusal
    {
        $errors = [];
        foreach ($refused->errors() as $field => $messages) {
            $errors[(string) $field] = array_values(array_map(strval(...), (array) $messages));
        }

        return new ApiRefusal(422, $refused->getMessage(), $errors);
    }

    /** A guide's steps or a note in a few words, plain: the start of what customers read. */
    public static function excerpt(?string $html, int $most): string
    {
        $text = trim(TelegramHtml::visible((string) $html));

        return mb_strlen($text) > $most ? rtrim(mb_substr($text, 0, $most - 1)) . '…' : $text;
    }

    /**
     * A row's switch: «⏸ غیرفعال کردن» (red) while it is on, «▶️ فعال کردن» (green) while it is off — the button
     * carrying what it sets.
     */
    public static function activeSwitch(bool $active, string $screen, int $id): Button
    {
        return $active ? Button::to(Words::DEACTIVATE, $screen, 'tog', $id, 0)->danger() : Button::to(Words::ACTIVATE, $screen, 'tog', $id, 1)->success();
    }
}
