<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Texts;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Bot\BotScreens;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\PlainWording;
use App\Modules\Telegram\Texts\TelegramHtml;

/**
 * One bot text (the panel's dialog of it): what it is for, its kind, its wording as the panel keeps it (Telegram HTML or
 * plain words, a page at a time — tapped, Telegram copies it), how much of its limit it takes, and its variables; then
 * «✏️ ویرایش» — the new wording sent as a message, its formatting and premium emoji kept as the panel keeps them —,
 * «🧾 ویرایش با کد» for a wording that is HTML (sent as code), «👁 پیش‌نمایش» (sent with the variables' samples, as the
 * customer would get it: a popup's as a popup), the shop's default wording, and «↩️ پیش‌فرض» — the default back —, asked
 * first. A wording the panel refuses is said over the question, which still waits.
 *
 * Opened with: the text's key. Actions (the key first): `e`, `h` (ask), `empty` (a part emptied), `pv` (page), `vars`,
 * `pg` (page), `df` (page: the default), `rs` (asks), `rsd`.
 */
final class TextScreen extends BaseScreen
{
    public const ID = 'txv';

    /** Said once the default wording is back: put back, or its own words saved. */
    private const DEFAULT_BACK = '✅ متن پیش‌فرض دوباره به کار می‌رود';

    /** What each kind takes, said where the new wording is asked for. */
    private const HINTS = [
        'message' => Wording::FORMATTED,
        'caption' => "متن زیر عکس کد \u{2068}QR\u{2069} لینک؛ مثل پیام قالب‌بندی می‌شود. تلگرام زیر عکس متن کوتاه‌تری از یک پیام جا می‌دهد؛ اگر متن با مقدارهای واقعی (مثلا یک لینک بلند) از آن بیشتر شود، بدون عکس فرستاده می‌شود.",
        'popup' => 'اعلان کوتاه تلگرام روی دکمه‌ای که مشتری زده است؛ قالب‌بندی ندارد و همان‌طور که نوشته شود نشان داده می‌شود. تلگرام در اعلان ایموجی پرمیوم نشان نمی‌دهد و ایموجی معمولی آن دیده می‌شود؛ جاهایی که همین متن به صورت پیام فرستاده می‌شود، خود ایموجی پرمیوم.',
        'button' => "متن روی دکمه؛ یک خط و بدون قالب‌بندی. یک ایموجی پرمیوم اول متن، آیکون دکمه می‌شود: تلگرام آن را پیش از متن دکمه نشان می‌دهد (فقط وقتی حسابی که ربات را در \u{2068}@BotFather\u{2069} ساخته تلگرام پرمیوم داشته باشد؛ وگرنه ایموجی معمولی آن اول متن دکمه می‌نشیند).",
        'part' => 'این بخش داخل متن دیگری می‌نشیند و مثل پیام قالب‌بندی می‌شود. خط‌های خالی اول متن فعلی (فاصله آن با متن بالایی) نگه داشته می‌شود. اگر متغیر لازمی ندارد، «خالی کردن» را بزنید تا نشان داده نشود.',
    ];

    public function show(Admin $admin, array $args): View
    {
        [$text, $group] = $this->find($admin, $args[0] ?? '');

        return $text === null ? $admin->open(TextsScreen::ID) : $this->view($admin, $text, $group, 1);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $key = $args[0] ?? '';
        [$text, $group] = $this->find($admin, $key);
        if ($text === null) {
            return $admin->open(TextsScreen::ID);
        }
        $html = Json::on($text, 'html');
        switch ($action) {
            case 'e':
                return $this->ask($admin, $text, 'e');
            case 'h':
                return $html ? $this->ask($admin, $text, 'h') : $this->view($admin, $text, $group, 1);
            case 'empty':
                return ($text['kind'] ?? null) === 'part' ? $this->save($admin, $text, $group, '') : $this->view($admin, $text, $group, 1);
            case 'pv':
                $this->preview($admin, $text);

                return $this->view($admin, $text, $group, self::page($args, 1));
            case 'vars':
                return $this->variables($text);
            case 'pg':
                return $this->view($admin, $text, $group, self::page($args, 1));
            case 'df':
                return $this->fallback($text, self::page($args, 1));
            case 'rs':
                return $admin->confirm(
                    'متن پیش‌فرض برگردد؟',
                    Button::to(Words::yes('متن پیش‌فرض برگردد', '↩️'), self::ID, 'rsd', $key)->about((string) ($text['value'] ?? '')),
                    Button::to(Words::CANCEL, self::ID, 'show', $key),
                    '«' . Fmt::e((string) ($text['title'] ?? '')) . '» دوباره با متن پیش‌فرض فروشگاه فرستاده می‌شود. متن فعلی شما کنار گذاشته می‌شود و برنمی‌گردد.',
                    danger: true,
                );
            case 'rsd':
                // Another wording saved since is not the one asked to be put aside: it would not come back.
                if (!$admin->stillAbout($args, (string) ($text['value'] ?? ''))) {
                    return $this->view($admin, $text, $group, 1);
                }
                $text = Json::part($admin->api->post("/bot/texts/{$key}/reset"), 'text');
                $admin->notice(self::DEFAULT_BACK);

                return $this->view($admin, $text, $group, 1);
        }

        return $this->view($admin, $text, $group, 1);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        [$text, $group] = $this->find($admin, $args[0] ?? '');
        if ($text === null) {
            return $admin->open(TextsScreen::ID);
        }
        $value = $action === 'h' ? $answer->text() : Wording::of($answer->message(), Json::on($text, 'html'));
        if (($text['kind'] ?? null) === 'part') {
            // Telegram takes a message's leading line breaks off, typed code's too: the part keeps its own, its spacing —
            // an emptied one, which has none left, the default's.
            $kept = (string) ($text['value'] ?? '');
            $spaced = $kept !== '' ? $kept : (string) ($text['default'] ?? '');
            $value = substr($spaced, 0, strspn($spaced, "\n")) . $value;
        }

        return $this->save($admin, $text, $group, $value);
    }

    /**
     * Save `$value` as the text's wording — the panel's check answers it — and show the text as the panel then has it.
     *
     * @param array<string, mixed> $text
     * @throws ApiRefusal
     */
    private function save(Admin $admin, array $text, string $group, string $value): View
    {
        $saved = Json::part($admin->api->put('/bot/texts/' . (string) ($text['key'] ?? ''), ['value' => $value]), 'text');
        $admin->notice(Json::on($saved, 'customized') ? '✅ متن ذخیره شد؛ ربات از این به بعد همین را می‌فرستد' : self::DEFAULT_BACK);

        return $this->view($admin, $saved, $group, 1);
    }

    /**
     * The text's screen, its wording at `$page`.
     *
     * @param array<string, mixed> $text
     */
    private function view(Admin $admin, array $text, string $group, int $page): View
    {
        $key = (string) ($text['key'] ?? '');
        $kind = (string) ($text['kind'] ?? 'message');
        $value = (string) ($text['value'] ?? '');
        $html = Json::on($text, 'html');
        $variables = Json::rows($text, 'variables');
        $pages = Wording::pages($value);
        $page = min(count($pages), $page);
        // Counted as the save counts it (BotTexts::problem()).
        $length = $html ? TelegramHtml::visibleLength($value) : Limits::length(PlainWording::shown($value));
        $limit = (int) ($text['limit'] ?? 0);

        $view = View::make(Icons::TEXTS . ' ' . (string) ($text['title'] ?? $key), ...[...BotScreens::PATH, Fmt::bare(TextsScreen::TITLE), $group])
            ->line('<i>' . self::tokens((string) ($text['description'] ?? '')) . '</i>')
            ->card([
                'نوع' => Fmt::e(TextsScreen::KINDS[$kind] ?? $kind),
                'وضعیت' => Json::on($text, 'customized') ? '✏️ تغییریافته' : '📄 متن پیش‌فرض',
                'طول' => ($length > $limit ? '⚠️ ' : '') . Fmt::number($length) . ' از ' . Fmt::number($limit) . ' کاراکتر' . ($html ? '، بدون تگ‌ها' : ''),
                'متغیرها' => $variables === [] ? 'ندارد' : implode('، ', array_map(self::variable(...), $variables)),
            ]);
        foreach ($variables as $variable) {
            if (Json::on($variable, 'required') && !str_contains($value, '%' . (string) ($variable['name'] ?? '') . '%')) {
                $view->line('⚠️ ' . self::variable($variable) . ' باید در متن باشد.');
            }
        }
        $view->section('📄 متن فعلی' . (count($pages) > 1 ? ' (' . Words::page($page, count($pages)) . ')' : ''))
            ->line($value === '' ? '<i>(خالی)</i>' : '<pre>' . Fmt::e($pages[$page - 1]) . '</pre>');
        $view->row(Button::to(Words::EDIT, self::ID, 'e', $key)->primary(), $html ? Button::to(Wording::AS_CODE, self::ID, 'h', $key) : null)
            ->row(Button::to('👁 پیش‌نمایش', self::ID, 'pv', $key, $page), Button::to('🔣 متغیرها' . Fmt::badge(count($variables)), self::ID, 'vars', $key))
            ->row(Button::to('📄 دیدن متن پیش‌فرض', self::ID, 'df', $key), Json::on($text, 'customized') ? Button::to(Words::RESET, self::ID, 'rs', $key) : null)
            ->pager($page, count($pages), self::ID, 'pg', $key);
        $search = (string) ($admin->state(TextsScreen::ID)['search'] ?? '');
        $groupState = $admin->state(TextGroupScreen::ID);

        return $search !== '' || ($text['group'] ?? null) === null
            ? $view->back(TextsScreen::ID)
            : $view->back(TextGroupScreen::ID, 'show', (string) $text['group'], ($groupState['group'] ?? null) === $text['group'] ? (int) ($groupState['page'] ?? 1) : 1);
    }

    /**
     * Ask for the new wording: as a message (`e`) or as its HTML code (`h`, the code now shown to copy — its first page
     * for a long one). Any words are an answer, a menu button's label too.
     *
     * @param array<string, mixed> $text
     */
    private function ask(Admin $admin, array $text, string $how): View
    {
        $key = (string) ($text['key'] ?? '');
        $kind = (string) ($text['kind'] ?? 'message');
        $value = (string) ($text['value'] ?? '');
        $names = array_map(static fn(array $variable): string => self::variable($variable) . (Json::on($variable, 'required') ? ' (لازم)' : ''), Json::rows($text, 'variables'));
        $lines = [
            $how === 'h' ? Wording::CODE : (self::HINTS[$kind] ?? ''),
            $names === [] ? 'این متن متغیری ندارد.' : 'متغیرها: ' . implode('، ', $names),
            ...($how === 'h' && $value !== '' ? Wording::codeNow($value) : []),
        ];
        $prompt = (new Prompt((string) ($text['title'] ?? $key), self::ID, $how, [$key], implode("\n", $lines), anyText: true))
            ->limits('حداکثر ' . Fmt::number((int) ($text['limit'] ?? 0)) . ' کاراکتر');
        if ($kind === 'part' && $value !== '') {
            $prompt->clearable(self::ID, 'empty', $key);
        }

        return $admin->ask($prompt);
    }

    /**
     * The wording as a customer would get it, the variables' samples in: a message under the screen — a popup's as the
     * popup itself.
     *
     * @param array<string, mixed> $text
     */
    private function preview(Admin $admin, array $text): void
    {
        $html = Json::on($text, 'html');
        $samples = array_column(Json::rows($text, 'variables'), null, 'name');
        $filled = (string) preg_replace_callback(BotTexts::VARIABLE, static function (array $token) use ($samples, $html): string {
            $variable = $samples[$token[1]] ?? null;
            if (!is_array($variable)) {
                return $token[0];
            }
            $sample = (string) ($variable['sample'] ?? '');

            return $html && ($variable['html'] ?? false) !== true ? Fmt::e($sample) : $sample;
        }, (string) ($text['value'] ?? ''));
        $kind = $text['kind'] ?? null;
        if (trim($filled) === '') {
            $admin->alert('این متن خالی است و نشان داده نمی‌شود.');

            return;
        }
        if ($kind === 'popup') {
            $admin->alert(PlainWording::shown($filled));

            return;
        }

        try {
            if ($kind === 'button') {
                // Tapped, the button opens the text in its own message, the window from then on (AdminHandler::keep()).
                $back = Nav::to(self::ID, Nav::SHOW, (string) ($text['key'] ?? ''));
                $admin->ctx->reply('👁 پیش‌نمایش دکمه — با زدنش به صفحه متن برمی‌گردید:', ['reply_markup' => ['inline_keyboard' => [[['text' => $filled, 'callback_data' => $back]]]]]);
            } else {
                $admin->ctx->reply($filled, ['link_preview_options' => ['is_disabled' => true]]);
            }
            $admin->notice('👁 پیش‌نمایش زیر همین پیام فرستاده شد');
        } catch (TelegramApiException $e) {
            $admin->alert(Wording::unsent($e));
        }
    }

    /** @param array<string, mixed> $text */
    private function variables(array $text): View
    {
        $key = (string) ($text['key'] ?? '');
        $view = View::make('🔣 متغیرهای «' . (string) ($text['title'] ?? $key) . '»', ...[...BotScreens::PATH, Fmt::bare(TextsScreen::TITLE)]);
        $variables = Json::rows($text, 'variables');
        if ($variables === []) {
            $view->line('این متن متغیری ندارد.');
        } else {
            $view->line('ربات هنگام ارسال، مقدار واقعی را جای هر متغیر می‌گذارد. متغیر «لازم» باید در متن بماند.')->line();
        }
        foreach ($variables as $variable) {
            // An HTML variable's sample is Telegram HTML, its text escaped already: read as plain text, then escaped once.
            $sample = (string) ($variable['sample'] ?? '');
            $sample = Json::on($variable, 'html') ? TelegramHtml::visible($sample) : $sample;
            $view->line(Fmt::code('%' . (string) ($variable['name'] ?? '') . '%') . (Json::on($variable, 'required') ? ' <b>لازم</b>' : '') . ' — ' . Fmt::e((string) ($variable['description'] ?? '')) . ' <i>(نمونه: ' . Fmt::e($sample) . ')</i>');
        }

        return $view->back(self::ID, 'show', $key);
    }

    /**
     * The shop's default wording, a page at a time.
     *
     * @param array<string, mixed> $text
     */
    private function fallback(array $text, int $page): View
    {
        $key = (string) ($text['key'] ?? '');
        $default = (string) ($text['default'] ?? '');
        $pages = Wording::pages($default);
        $page = min(count($pages), $page);
        $how = '«' . Words::EDIT . '»' . (Json::on($text, 'html') ? ' یا «' . Wording::AS_CODE . '»' : '');
        $view = View::make('📄 متن پیش‌فرض «' . (string) ($text['title'] ?? $key) . '»', ...[...BotScreens::PATH, Fmt::bare(TextsScreen::TITLE)])
            ->line($default === '' ? '<i>(خالی)</i>' : '<pre>' . Fmt::e($pages[$page - 1]) . '</pre>')
            ->note('اگر می‌خواهید متن خودتان را از روی متن پیش‌فرض بنویسید، آن را کپی کنید، تغییر دهید و با ' . $how . ' در صفحه متن بفرستید. برای برگشتن به خود متن پیش‌فرض، آنجا «' . Words::RESET . '» را بزنید.');
        $view->pager($page, count($pages), self::ID, 'df', $key);

        return $view->back(self::ID, 'show', $key);
    }

    /**
     * The text of `$key` as the panel lists it, and its group's title; [null, ''] for none.
     *
     * @return array{0: array<string, mixed>|null, 1: string}
     */
    private function find(Admin $admin, string $key): array
    {
        foreach (TextsScreen::groups($admin) as $group) {
            foreach ($group['texts'] as $text) {
                if (($text['key'] ?? null) === $key) {
                    return [$text, $group['title']];
                }
            }
        }

        return [null, ''];
    }

    /**
     * A variable as a Persian line names it (HTML): `%name%`, kept apart.
     *
     * @param array<string, mixed> $variable
     */
    private static function variable(array $variable): string
    {
        return Fmt::ltr('%' . (string) ($variable['name'] ?? '') . '%');
    }

    /** What a text is for, its `%variables%` kept apart in the Persian line. */
    private static function tokens(string $description): string
    {
        return (string) preg_replace(BotTexts::VARIABLE, "\u{2068}\$0\u{2069}", Fmt::e($description));
    }
}
