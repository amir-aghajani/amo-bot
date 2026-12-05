<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Panel\Imports;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Sections\Panel\Access;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;

/**
 * «پیش از شروع بدانید» and «آنچه منتقل نمی‌شود» of an import's review, each a list of its own — a full MirzaBot's
 * warnings alone run past a message —, a page at a time: whole items packed into pages by their length, so none is cut.
 *
 * Actions: `w` (page: the warnings), `l` (page: what stays behind).
 */
final class ImportNotesScreen extends BaseScreen
{
    public const ID = 'ppin';

    /** The most of a page's list, in characters of its HTML: the title, its path, the words over it and a notice still within a message. */
    private const LIST_MOST = 3400;

    public function allows(AdminSeat $seat): bool
    {
        return Access::main($seat);
    }

    public function show(Admin $admin, array $args): View
    {
        return $this->act($admin, 'w', $args);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $import = ImportPanelsScreen::reviewed($admin);
        if ($import === null) {
            return $admin->open(ImportsScreen::ID);
        }
        $survey = Json::part($import, 'survey');
        if ($action === 'l') {
            $left = Words::left($survey);
            $view = View::make(Words::LEFT, ...ImportsScreen::under())->line(Words::LEFT_ABOUT)->line();

            return $this->list($view, array_map(static fn(array $each): string => '• ' . Fmt::e((string) ($each['what'] ?? '')) . ': ' . Fmt::number((int) ($each['count'] ?? 0)), $left), self::page($args), 'l', false);
        }
        $warnings = Words::warnings($survey);
        $view = View::make(Words::WARNINGS, ...ImportsScreen::under())->total(count($warnings), 'نکته');

        return $this->list($view, array_map(static fn(string $warning): string => '• ' . Fmt::e($warning), $warnings), self::page($args), 'w', true);
    }

    /**
     * Page `$page` of `$items` (HTML lines) — a blank line between them when `$spaced` —, the pages' row to `$action`'s,
     * and the way back to the review.
     *
     * @param list<string> $items
     */
    private function list(View $view, array $items, int $page, string $action, bool $spaced): View
    {
        $pages = self::pages($items, $spaced ? 2 : 1);
        $page = min($page, count($pages));
        if ($items === []) {
            $view->line('موردی نیست.');
        }
        foreach ($pages[$page - 1] as $item) {
            if ($spaced) {
                $view->line();
            }
            $view->line($item);
        }

        return $view->pager($page, count($pages), self::ID, $action)
            ->back(ImportsScreen::ID);
    }

    /**
     * Items laid in pages of LIST_MOST characters, each whole — `$gap` the line breaks each takes beside it —; one longer
     * than a page has a page of its own.
     *
     * @param list<string> $items
     * @return non-empty-list<list<string>>
     */
    private static function pages(array $items, int $gap): array
    {
        $pages = [];
        $page = [];
        $length = 0;
        foreach ($items as $item) {
            $size = mb_strlen($item) + $gap;
            if ($page !== [] && $length + $size > self::LIST_MOST) {
                $pages[] = $page;
                [$page, $length] = [[], 0];
            }
            $page[] = $item;
            $length += $size;
        }
        $pages[] = $page;

        return $pages;
    }
}
