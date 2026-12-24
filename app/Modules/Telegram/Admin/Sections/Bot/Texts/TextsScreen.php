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
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Persian;
use App\Support\Text;

/**
 * «📝 متن‌های ربات» (the owner's and an agent's): every text the bot sends, by where it shows — its groups a short list,
 * two a row where both fit, each its name and how many texts (✏️ where some are reworded), opening its texts paged
 * (TextGroupScreen); under them the panel's tabs «همه» and «تغییریافته» as chips, each with what it counts —; and the
 * panel's search (title, what it is for, its wording, its key; Persian as typed: Arabic ی/ک, the half-space and the
 * direction marks ignored), whose finds are listed here, paged; then the premium emoji: the bot's library of them
 * (PremiumEmojisScreen) and the plain emoji every text draws premium (PremiumTextsScreen). The texts are the panel's one
 * answer (GET /bot/texts).
 *
 * Actions: `f` (all|changed), `search` (asks), `clear`, `page` (n).
 */
final class TextsScreen extends BaseScreen
{
    public const ID = 'tx';

    public const TITLE = Icons::TEXTS . ' متن‌های ربات';

    /** The kinds' names (the panel's KIND_LABELS). */
    public const KINDS = ['message' => 'پیام', 'caption' => 'کپشن عکس', 'popup' => 'اعلان', 'button' => 'دکمه', 'part' => 'بخشی از پیام'];

    /** The most of a search kept, and of one the list's first line repeats. */
    private const SEARCH_MAX = 100;
    private const SEARCH_SHOWN = 40;

    public function show(Admin $admin, array $args): View
    {
        $state = $admin->state(self::ID);
        $changed = ($state['f'] ?? 'all') === 'changed';
        $search = (string) ($state['search'] ?? '');
        $groups = self::groups($admin);
        $found = array_merge(...array_map(static fn(array $group): array => array_values(array_filter($group['texts'], static fn(array $text): bool => self::matches($text, $search))), $groups));
        $customized = count(self::reworded($found));

        $shown = $changed ? self::reworded($found) : $found;
        $view = View::make(self::TITLE, ...BotScreens::PATH)
            ->total(count($shown), 'متن', $changed ? 'فقط تغییریافته' : ($customized > 0 ? Fmt::number($customized) . ' تغییریافته' : ''), $search !== '' ? '🔎 «' . Fmt::cut($search, self::SEARCH_SHOWN) . '»' : '');
        if ($shown === []) {
            $view->line()->line($changed && $search === ''
                ? '<b>هنوز متنی تغییر نکرده است.</b> ربات همه متن‌ها را با متن پیش‌فرض فروشگاه می‌فرستد.'
                : '<b>متنی پیدا نشد.</b> با این جستجو یا فیلتر متنی نیست.');
        } elseif ($search !== '') {
            $this->found($view, $admin, $shown);
        } else {
            // The groups, a short list: each its name and how many texts, ✏️ where some are reworded — two a row where both fit.
            $buttons = [];
            foreach ($groups as $group) {
                $texts = $changed ? self::reworded($group['texts']) : $group['texts'];
                if ($texts === []) {
                    continue;
                }
                $mine = count(self::reworded($texts));
                $buttons[] = Button::to(($mine > 0 ? '✏️ ' : '') . $group['title'] . Fmt::badge(count($texts)), TextGroupScreen::ID, 'show', $group['key']);
            }
            $view->tiles(...$buttons);
        }

        $view->row(
            Button::to((!$changed ? Words::CHIP : '') . 'همه' . Fmt::badge(count($found)), self::ID, 'f', 'all'),
            Button::to(($changed ? Words::CHIP : '') . 'تغییریافته' . Fmt::badge($customized), self::ID, 'f', 'changed'),
        )->row(
            $search === '' ? Button::to(Words::SEARCH, self::ID, 'search') : Button::to(Words::CLEAR_SEARCH, self::ID, 'clear'),
            Button::to(PremiumEmojisScreen::TITLE, PremiumEmojisScreen::ID),
        )->row(Button::to(PremiumTextsScreen::TITLE, PremiumTextsScreen::ID));

        return $view->help("متن هر پیامی را که ربات برای مشتری می‌فرستد اینجا عوض می‌کنید. ربات هنگام ارسال، مقدار واقعی را جای متغیرهایی مثل \u{2068}%name%\u{2069} می‌گذارد. ✏️ کنار یک گروه یعنی متنی از آن تغییر کرده است. جستجو در عنوان، کاربرد، خود متن و کلید هر متن می‌گردد.")
            ->back(BotScreens::MENU);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        switch ($action) {
            case 'f':
                $admin->remember(self::ID, ['f' => ($args[0] ?? '') === 'changed' ? 'changed' : 'all', 'page' => 1]);
                break;
            case 'search':
                return $admin->ask((new Prompt('چه چیزی جستجو شود؟', self::ID, 'search', hint: 'عنوان، بخشی از متن یا کلید آن'))->example('خوش‌آمد'));
            case 'clear':
                $admin->remember(self::ID, ['search' => '', 'page' => 1]);
                break;
            case 'page':
                $admin->remember(self::ID, ['page' => self::page($args)]);
                break;
        }

        return $this->show($admin, []);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        if ($action === 'search') {
            $admin->remember(self::ID, ['search' => mb_substr($answer->text(), 0, self::SEARCH_MAX), 'page' => 1]);
        }

        return $this->show($admin, []);
    }

    /**
     * Every group of texts the panel lists, in its order, each with its texts.
     *
     * @return list<array{key: string, title: string, texts: list<array<string, mixed>>}>
     * @throws ApiRefusal
     */
    public static function groups(Admin $admin): array
    {
        $groups = [];
        foreach ((array) ($admin->api->get('/bot/texts')['groups'] ?? []) as $group) {
            if (is_array($group) && is_string($group['key'] ?? null)) {
                $groups[] = ['key' => $group['key'], 'title' => (string) ($group['title'] ?? $group['key']), 'texts' => Json::rows($group, 'texts')];
            }
        }

        return $groups;
    }

    /**
     * The texts of `$texts` that are reworded: the panel's tab «تغییریافته».
     *
     * @param list<array<string, mixed>> $texts
     * @return list<array<string, mixed>>
     */
    public static function reworded(array $texts): array
    {
        return array_values(array_filter($texts, static fn(array $text): bool => Json::on($text, 'customized')));
    }

    /**
     * A text's button: its title, marked once reworded.
     *
     * @param array<string, mixed> $text
     */
    public static function button(array $text): Button
    {
        return Button::to((Json::on($text, 'customized') ? '✏️ ' : '📄 ') . (string) ($text['title'] ?? ''), TextScreen::ID, 'show', (string) ($text['key'] ?? ''));
    }

    /**
     * The search's finds, a page of them.
     *
     * @param list<array<string, mixed>> $texts
     */
    private function found(View $view, Admin $admin, array $texts): void
    {
        [$shown, $page, $pages] = View::slice($texts, (int) ($admin->state(self::ID)['page'] ?? 1));
        foreach ($shown as $text) {
            $view->row(self::button($text));
        }
        $view->pager($page, $pages, self::ID, 'page');
    }

    /**
     * Whether `$text` is found by `$search`: its title, what it is for, its wording or its key.
     *
     * @param array<string, mixed> $text
     */
    private static function matches(array $text, string $search): bool
    {
        $term = self::normalize(trim($search));
        if ($term === '') {
            return true;
        }

        return str_contains(self::normalize(implode("\n", [(string) ($text['title'] ?? ''), (string) ($text['description'] ?? ''), (string) ($text['value'] ?? ''), (string) ($text['key'] ?? '')])), $term);
    }

    /** Persian as people type it: Arabic ی/ک as Persian; case, the half-space and the direction marks ignored. */
    private static function normalize(string $text): string
    {
        return str_replace("\u{200C}", '', Persian::letters(Text::undirected(mb_strtolower($text))));
    }
}
