<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Panel\Imports;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Sections\Panel\Access;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words as Vocabulary;

/**
 * «آنچه نیامد» of an import's report, a page at a time (GET /imports/{id}/problems), narrowed to a reason — those only
 * counted (the owner's choice, nothing to act on) have no rows —: which thing, its key in the other bot, why, and what
 * finds it. The reason and the page are the chat's for one report at a time: another report's start afresh. A report
 * gone meanwhile opens the imports.
 *
 * Actions: `r` (id, n: reason n, 0 for every one), `pg` (id, page).
 */
final class ImportProblemsScreen extends BaseScreen
{
    public const ID = 'ppiq';

    /** Rows a page here. */
    private const PER_PAGE = 10;

    /** Rows a page of the API's (ImportsController::PROBLEMS_PER_PAGE), as it answers `per_page`. */
    private const API_PER_PAGE = 50;

    public function allows(AdminSeat $seat): bool
    {
        return Access::main($seat);
    }

    public function show(Admin $admin, array $args): View
    {
        $id = self::id($args);
        $import = Words::import($admin, $id);
        if ($import === null) {
            return $admin->open(ImportsScreen::ID);
        }
        $state = $admin->state(self::ID);
        if (($state['import'] ?? null) !== $id) {
            $state = ['import' => $id, 'reason' => '', 'page' => 1];
            $admin->remember(self::ID, $state);
        }
        $reason = is_string($state['reason'] ?? null) ? $state['reason'] : '';
        $page = max(1, (int) ($state['page'] ?? 1));
        [$rows, $total] = self::rows($admin, $id, $reason, $page);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $pages) {
            // A page past the last (a button made by hand): the last.
            $page = $pages;
            $admin->remember(self::ID, ['page' => $page]);
            [$rows, $total] = self::rows($admin, $id, $reason, $page);
        }

        // How many; which page is the pager's middle button's to say.
        $view = View::make('📋 آنچه نیامد', ...ImportsScreen::under())
            ->total($total, 'مورد');
        if ($rows === []) {
            $view->line()->line('موردی نیست.');
        }
        foreach ($rows as $row) {
            $view->line()->line('• <b>' . Fmt::e(Words::thing((string) ($row['kind'] ?? ''))) . '</b> ' . Fmt::ltr((string) ($row['source_key'] ?? '')));
            if ($reason === '') {
                $view->line('<i>' . Fmt::e((string) ($row['label'] ?? '')) . '</i>');
            }
            if (is_string($row['detail'] ?? null) && $row['detail'] !== '') {
                $view->line(Fmt::e(Fmt::cut($row['detail'], 200)));
            }
        }

        $chips = [Button::to(($reason === '' ? Vocabulary::CHIP : '') . 'همه', self::ID, 'r', $id, 0)];
        foreach (Words::listed($import) as $n => $each) {
            $chips[] = Button::to((($each['reason'] ?? '') === $reason ? Vocabulary::CHIP : '') . (string) ($each['label'] ?? '') . ' (' . Fmt::number((int) ($each['count'] ?? 0)) . ')', self::ID, 'r', $id, $n + 1);
        }
        $view->grid(1, ...$chips);
        $view->pager($page, $pages, self::ID, 'pg', $id);

        return $view->back(ImportReportScreen::ID, 'show', $id);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        if ($action === 'r') {
            $n = self::id($args, 1);
            $listed = $n === 0 ? [] : Words::listed(Words::import($admin, $id) ?? []);
            $picked = $n === 0 ? '' : (string) ($listed[$n - 1]['reason'] ?? '');
            $admin->remember(self::ID, ['import' => $id, 'reason' => $picked, 'page' => 1]);
        } elseif ($action === 'pg') {
            // A page of another report's (an older window's) starts that report's list afresh: no reason of this one's.
            $fresh = ($admin->state(self::ID)['import'] ?? null) !== $id;
            $admin->remember(self::ID, ['import' => $id, 'page' => self::page($args, 1), ...($fresh ? ['reason' => ''] : [])]);
        }

        return $this->show($admin, [(string) $id]);
    }

    /**
     * Page `$page` of the problems of reason `$reason` ('' for every one), PER_PAGE a page out of the API's pages, and how
     * many there are in all.
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private static function rows(Admin $admin, int $id, string $reason, int $page): array
    {
        $start = ($page - 1) * self::PER_PAGE;
        $answer = $admin->api->get("/imports/{$id}/problems", ['reason' => $reason, 'page' => intdiv($start, self::API_PER_PAGE) + 1]);
        $perApi = max(1, (int) ($answer['per_page'] ?? self::API_PER_PAGE));
        if ($perApi !== self::API_PER_PAGE) {
            $answer = $admin->api->get("/imports/{$id}/problems", ['reason' => $reason, 'page' => intdiv($start, $perApi) + 1]);
        }

        return [array_slice(Json::rows($answer, 'problems'), $start % $perApi, self::PER_PAGE), (int) ($answer['total'] ?? 0)];
    }
}
