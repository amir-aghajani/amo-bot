<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts;

use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * One offer of gifts (the panel's row): its state, when it holds and on which plans, its window, how many orders took it
 * and its caps; what of it reaches nobody or costs more than it looks (the server's warnings); its gifts, each a button to
 * its own screen (GiftItemScreen), «➕ افزودن هدیه» (GiftItemForm); «✏️ ویرایش» (GiftOfferForm), its switch, the gifts it
 * gave (GivenGiftsScreen) and «🗑 حذف»: asked first, with how many orders keep theirs.
 *
 * Actions: `on` (id), `off` (id), `del` (id: asks), `gone` (id: deletes).
 */
final class GiftOfferScreen extends BaseScreen
{
    public const ID = 'gov';

    public function show(Admin $admin, array $args): View
    {
        $row = Gifts::offer($admin, self::id($args));

        return $row === null ? $admin->open(GiftOffersScreen::ID) : $this->view($row);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        switch ($action) {
            case 'on':
            case 'off':
                $row = Json::part($admin->api->patch(Gifts::ENDPOINT . "/{$id}", ['enabled' => $action === 'on']), 'offer');
                $admin->notice($action === 'on' ? '✅ هدیه فعال شد' : '⏸ هدیه غیرفعال شد');

                return $this->view($row);
            case 'del':
                $row = Gifts::offer($admin, $id);
                if ($row === null) {
                    return $admin->open(GiftOffersScreen::ID);
                }
                $uses = (int) ($row['uses'] ?? 0);

                return Marketing::deletion(
                    $admin,
                    self::ID,
                    $id,
                    '«' . (string) ($row['name'] ?? '') . '» حذف شود؟',
                    'با سفارش‌های تازه نمی‌آید.'
                    . ($uses > 0 ? ' ' . Fmt::number($uses) . ' سفارشی که این هدیه را گرفته‌اند یا قرار است بگیرند، آن را همان‌طور نگه می‌دارند.' : '')
                    . ' برای کنار گذاشتن موقت، کافی است آن را غیرفعال کنید.',
                );
            case 'gone':
                $admin->api->delete(Gifts::ENDPOINT . "/{$id}");
                $admin->notice('🗑 هدیه حذف شد');

                return $admin->open(GiftOffersScreen::ID);
        }

        return $this->show($admin, $args);
    }

    /** @param array<string, mixed> $row */
    private function view(array $row): View
    {
        $id = (int) ($row['id'] ?? 0);
        $enabled = Json::on($row, 'enabled');
        $each = $row['per_user'] ?? null;
        $mode = GiftMode::tryFrom((string) ($row['mode'] ?? ''));

        $view = View::make(Icons::PURCHASE_GIFTS . ' ' . (string) ($row['name'] ?? ''), ...Marketing::in(Marketing::PURCHASE_GIFTS))
            ->card([
                'وضعیت' => Fmt::e(Marketing::state($row['state'] ?? null)),
                'چه وقت' => Fmt::e(Gifts::when($row)),
                'پلن‌ها' => Fmt::e(Marketing::reach($row['plans'] ?? null, $row['categories'] ?? null) ?? 'همه پلن‌ها'),
                'بازه' => Fmt::e(Marketing::window($row['starts_at'] ?? null, $row['ends_at'] ?? null)),
                'استفاده' => Gifts::uses($row) . (is_int($each) ? ' · هر مشتری تا ' . Fmt::number($each) : ''),
            ]);
        foreach (is_array($row['warnings'] ?? null) ? $row['warnings'] : [] as $warning) {
            if (is_string($warning)) {
                $view->line('⚠️ ' . Fmt::e($warning));
            }
        }
        $gifts = array_map(static fn(array $gift): array => $gift + ['key' => 'i' . (int) ($gift['id'] ?? 0)], Json::rows($row, 'items'));
        $view->section($mode?->label() ?? 'هدیه‌ها');
        if (count($gifts) > 1 && $mode !== null) {
            $view->line('<i>' . Fmt::e(Gifts::ABOUT[$mode->value]) . '</i>');
        }
        GiftOfferForm::buttons($view, $id, $row['mode'] ?? null, $gifts);

        return $view->row($enabled ? null : Button::to(Words::ACTIVATE, self::ID, 'on', $id)->success(), Button::to(Words::EDIT, GiftOfferForm::ID, 'edit', $id)->primary())
            ->row($enabled ? Button::to(Words::DEACTIVATE, self::ID, 'off', $id)->danger() : null, Button::to(Words::DELETE, self::ID, 'del', $id)->danger())
            ->row(Button::to(GivenGiftsScreen::TITLE, GivenGiftsScreen::ID, 'o', $id))
            ->back(GiftOffersScreen::ID);
    }
}
