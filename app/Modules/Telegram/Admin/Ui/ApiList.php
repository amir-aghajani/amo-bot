<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui;

use App\Core\Database\Page;
use App\Modules\Telegram\Admin\Door\ApiRefusal;

/** A list route of the panels', read in the bot's own shorter pages: cut from the panel's (Page::PER_PAGE each). */
final class ApiList
{
    /**
     * Page `$page` of `$per` rows of `$path`'s list, under its `$key`, and the panel's meta (`total` among it). A route
     * that answers every row at once has no meta: the page is cut from all of them.
     *
     * @param array<string, scalar> $query
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     * @throws ApiRefusal
     */
    public static function page(Admin $admin, string $path, string $key, int $page, int $per, array $query = []): array
    {
        $start = ($page - 1) * $per;
        $at = intdiv($start, Page::PER_PAGE) + 1;
        $answer = $admin->api->get($path, $query + ['page' => $at]);
        $rows = Json::rows($answer, $key);
        if (!is_array($answer['meta'] ?? null)) {
            return [array_slice($rows, $start, $per), ['total' => count($rows)]];
        }
        $meta = $answer['meta'];
        $offset = $start % Page::PER_PAGE;
        if ($offset + $per > Page::PER_PAGE && $at < (int) ($meta['last_page'] ?? 1)) {
            $rows = [...$rows, ...Json::rows($admin->api->get($path, $query + ['page' => $at + 1]), $key)];
        }

        return [array_slice($rows, $offset, $per), $meta];
    }
}
