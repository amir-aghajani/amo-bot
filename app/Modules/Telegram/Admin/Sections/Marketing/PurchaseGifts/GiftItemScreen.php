<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts;

use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * One gift of an offer (the panel's gift card in its editor): what it gives, how, its place and — in a lucky box — its
 * chance; «✏️ ویرایش» (GiftItemForm), «🔼» «🔽» and «🗑 حذف». A saved offer's is changed at once, asked first for the
 * delete; one of the open form's draft in the draft.
 *
 * Actions, each with the offer (0: the open form's) and the gift's key: `up`, `dn` (with its place, from 1), `del` (asks, a
 * saved offer's), `gone` (removes).
 */
final class GiftItemScreen extends BaseScreen
{
    public const ID = 'goi';

    /** The offer and the gift. */
    protected const NAMED = 2;

    public function show(Admin $admin, array $args): View
    {
        $offer = self::id($args);
        $gifts = OfferGifts::at($admin, $offer);
        $place = $gifts?->place($args[1] ?? '');

        return $gifts === null || $place === null ? self::leave($admin, $offer) : $this->view($gifts, $place);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $offer = self::id($args);
        $key = $args[1] ?? '';
        $gifts = OfferGifts::at($admin, $offer);
        $place = $gifts?->place($key);
        if ($gifts === null || $place === null) {
            return self::leave($admin, $offer);
        }
        $all = $gifts->all();
        switch ($action) {
            case 'up':
            case 'dn':
                $to = $place + ($action === 'up' ? -1 : 1);
                if (self::stillAt($args, 2, $place + 1) && isset($all[$to])) {
                    [$all[$place], $all[$to]] = [$all[$to], $all[$place]];
                    $gifts->keep($admin, array_values($all));
                }

                return $this->show($admin, $args);
            case 'del':
                // A draft's gift is nobody's yet: it goes at once.
                return $offer === 0 ? $this->remove($admin, $gifts, $place) : $admin->confirm(
                    'این هدیه از «' . $gifts->name() . '» حذف شود؟',
                    Button::to(Words::yes('حذف شود', '🗑'), self::ID, 'gone', $offer, $key),
                    Button::to(Words::CANCEL, self::ID, 'show', $offer, $key),
                    '<b>' . Fmt::e(Gifts::words($all[$place])) . "</b>\n" . 'با سفارش‌های تازه نمی‌آید؛ سفارشی که آن را گرفته یا قرار است بگیرد، همان‌طور نگهش می‌دارد.',
                    danger: true,
                );
            case 'gone':
                return $this->remove($admin, $gifts, $place);
        }

        return $this->show($admin, $args);
    }

    private function remove(Admin $admin, OfferGifts $gifts, int $place): View
    {
        $all = $gifts->all();
        unset($all[$place]);
        $gifts->keep($admin, array_values($all));
        $admin->notice('🗑 این مورد از هدیه حذف شد');

        return $admin->open(...OfferGifts::home($gifts->offer));
    }

    private function view(OfferGifts $gifts, int $place): View
    {
        $all = $gifts->all();
        $gift = $all[$place];
        $key = (string) ($gift['key'] ?? '');
        $offer = $gifts->offer;
        $kind = GiftKind::tryFrom((string) ($gift['kind'] ?? ''));
        $view = View::make(Icons::PURCHASE_GIFTS . ' ' . Gifts::words($gift), ...Marketing::in(Marketing::PURCHASE_GIFTS), ...($gifts->name() !== '' ? [$gifts->name()] : []))
            ->card(array_filter([
                'نوع' => $kind === null ? null : Fmt::e($kind->label()),
                'اعتبار کد' => $kind === GiftKind::Code ? Fmt::number((int) ($gift['code_days'] ?? 0)) . ' روز از روزی که داده شود' : null,
                'کد برای' => $kind === GiftKind::Code ? Fmt::e(GiftItemForm::FOR[(bool) ($gift['code_for_friend'] ?? false) ? 'friend' : 'self']) : null,
                'ترتیب' => count($all) > 1 ? Fmt::number($place + 1) . ' از ' . Fmt::number(count($all)) . ($gifts->mode() === GiftMode::Choice->value && $place === 0 ? ' · پیش‌فرض' : '') : null,
                'وزن' => $gifts->mode() === GiftMode::Random->value ? Fmt::number((int) ($gift['weight'] ?? 1)) . ' · ' . Fmt::e(Gifts::beside($gifts->mode(), $all, $place)) : null,
            ], is_string(...)));
        if ($kind === GiftKind::Service && !is_array($gift['plan'] ?? null)) {
            $view->line('⚠️ پلنی که این هدیه می‌داد حذف شده است؛ تا پلن دیگری انتخاب نکنید، این هدیه به کسی داده نمی‌شود.');
        }

        [$screen, $action, $back] = OfferGifts::home($offer);

        return $view->row(Button::to(Words::EDIT, GiftItemForm::ID, 'edit', $offer, $key)->primary(), Button::to(Words::DELETE, self::ID, 'del', $offer, $key)->danger())
            ->row($place > 0 ? Button::to(Words::UP, self::ID, 'up', $offer, $key, $place + 1) : null, $place < count($all) - 1 ? Button::to(Words::DOWN, self::ID, 'dn', $offer, $key, $place + 1) : null)
            ->back($screen, $action, ...$back);
    }

    /** For a gift no longer there: the offer's own screen, or the form it was in. */
    private static function leave(Admin $admin, int $offer): View
    {
        $admin->notice(OfferGifts::GONE);

        return $admin->open(...OfferGifts::home($offer));
    }
}
