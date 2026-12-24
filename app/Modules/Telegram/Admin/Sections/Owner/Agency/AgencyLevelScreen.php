<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Agency;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Sections\Catalog\CatalogFmt;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Money;

/**
 * One agency level: its name, its price per GB (what 100 GB costs its agents) and how many agents are on it; «✏️
 * ویرایش» (AgencyLevelFormScreen), moved up or down the bot's order, and «🗑 حذف» — asked first, and only while no agent
 * is on it (the panel's words say what to do otherwise).
 *
 * Actions: `up` / `down` (id, its place from 1 as drawn: moved only from there), `del` (id: asks), `gone` (id: deletes).
 */
final class AgencyLevelScreen extends BaseScreen
{
    public const ID = 'agkv';

    public function allows(AdminSeat $seat): bool
    {
        return $seat->isOwner();
    }

    public function show(Admin $admin, array $args): View
    {
        [$levels, $index] = $this->find($admin, self::id($args));
        if ($index === null) {
            return $admin->open(AgencyLevelsScreen::ID);
        }
        $level = $levels[$index];
        $id = (int) ($level['id'] ?? 0);
        $name = Fmt::name((string) ($level['name'] ?? ''));
        $price = (string) ($level['price_per_gb'] ?? '0');

        return View::make('🏷 ' . $name, ...[...AgencyScreen::path(), 'سطح‌ها'])
            ->card([
                'نام سطح' => Fmt::e($name),
                'قیمت هر گیگابایت' => Fmt::money($price),
                '۱۰۰ گیگابایت' => Fmt::money(Money::times($price, 100)),
                'نماینده‌ها' => Fmt::number((int) ($level['counts']['agents'] ?? 0)),
                'جای آن' => CatalogFmt::place($index + 1, count($levels)),
            ])
            ->row(Button::to(Words::EDIT, AgencyLevelFormScreen::ID, 'edit', $id)->primary())
            ->row(...self::movers($index + 1, count($levels), self::ID, $id))
            ->row(Button::to(Words::DELETE . ' سطح', self::ID, 'del', $id)->danger())
            ->back(AgencyLevelsScreen::ID);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        [$levels, $index] = $this->find($admin, $id);
        if ($index === null) {
            return $admin->open(AgencyLevelsScreen::ID);
        }
        $level = $levels[$index];
        switch ($action) {
            case 'up':
            case 'down':
                $other = $index + ($action === 'up' ? -1 : 1);
                // Only from the place its button was drawn at: a second tap (a double tap, an older window) moves nothing
                // again, the level shown where it now is.
                if (self::stillAt($args, 1, $index + 1) && isset($levels[$other])) {
                    [$levels[$index], $levels[$other]] = [$levels[$other], $levels[$index]];
                    $admin->api->post('/agency/levels/reorder', ['ids' => array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $levels)]);
                    $admin->notice('✅ جابه‌جا شد');
                }
                break;
            case 'del':
                $agents = (int) ($level['counts']['agents'] ?? 0);
                $name = '«' . Fmt::name((string) ($level['name'] ?? '')) . '»';
                if ($agents > 0) {
                    $admin->alert(($agents === 1 ? 'یک نماینده روی ' . $name . ' است؛ اول او را' : Fmt::number($agents) . ' نماینده روی ' . $name . ' هستند؛ اول آن‌ها را') . ' به سطح دیگری ببرید، بعد سطح را حذف کنید.');
                    break;
                }

                return $admin->confirm(
                    $name . ' حذف شود؟',
                    Button::to(Words::yes('حذف شود', '🗑'), self::ID, 'gone', $id),
                    Button::to(Words::CANCEL, self::ID, 'show', $id),
                    'هیچ نماینده‌ای روی این سطح نیست.',
                );
            case 'gone':
                $admin->api->delete("/agency/levels/{$id}");
                $admin->notice('🗑 سطح حذف شد');

                return $admin->open(AgencyLevelsScreen::ID);
        }

        return $this->show($admin, [(string) $id]);
    }

    /**
     * A level in one line (HTML): «طلایی · هر گیگابایت ۳٬۰۰۰ تومان».
     *
     * @param array<string, mixed> $level
     */
    public static function priced(array $level): string
    {
        return Fmt::e(Fmt::name((string) ($level['name'] ?? ''))) . ' · هر گیگابایت ' . Fmt::money((string) ($level['price_per_gb'] ?? '0'));
    }

    /**
     * The levels in order, and where `$id` is among them (null: not there).
     *
     * @return array{0: list<array<string, mixed>>, 1: int|null}
     */
    private function find(Admin $admin, int $id): array
    {
        $levels = Json::rows($admin->api->get('/agency/levels'), 'levels');
        foreach ($levels as $index => $level) {
            if ((int) ($level['id'] ?? 0) === $id) {
                return [$levels, $index];
            }
        }

        return [$levels, null];
    }
}
