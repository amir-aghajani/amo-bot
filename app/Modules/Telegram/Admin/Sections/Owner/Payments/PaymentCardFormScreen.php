<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Payments;

use App\Core\Security\Encrypter;
use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Sections\Owner\Forms\DescribedForm;
use App\Modules\Telegram\Admin\Sections\Owner\Forms\FormScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use Illuminate\Database\Connection;

/**
 * A card of a card method added or edited (a row of the panel's CardsEditor): its number, holder, bank, daily cap and
 * switch — a new one walked, an edit on its card; a card payments were shown keeps its number —, saved with the
 * method's other cards as they are now in one PUT, under the method's lock (Methods::saveCards(), Methods::locked()); an
 * edited card deleted meanwhile is said gone, nothing saved, and one whose method was saved since the form was opened is
 * refused (opened()). A refusal names the card by its place («کارت ۲: …»). While the
 * shop has customer groups a new card has no switch: it is made off and its groups open at once (pickGroups()), so a
 * card meant for a group is never shown to everyone meanwhile (and kept off, as the form said, when every group is
 * deleted before it is made); a shop without groups adds it as before.
 *
 * Actions besides the form's: `new` (method id), `edit` (card id).
 */
final class PaymentCardFormScreen extends FormScreen
{
    public const ID = 'pmcn';

    /** What a new card is told while the shop has groups, over its fields. */
    public const MADE_OFF = 'ℹ️ کارت غیرفعال ساخته می‌شود؛ بعد از ساختن، انتخاب کنید به کدام گروه‌ها نشان داده شود، یا به همه، و فعالش کنید.';

    public function __construct(Encrypter $crypt, private readonly Connection $db)
    {
        parent::__construct($crypt);
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function form(Admin $admin, array $state): DescribedForm
    {
        return new DescribedForm(array_values(array_filter([
            Json::on($state, 'paid') ? null : DescribedForm::field('number', 'card', 'شماره کارت', '۱۶ رقم، همان‌طور که روی کارت چاپ شده.', required: true),
            DescribedForm::field('holder', 'text', 'نام صاحب کارت', 'همان‌طور که بانک نشان می‌دهد.', required: true),
            DescribedForm::field('bank', 'text', 'بانک', 'مشتری آن را زیر شماره کارت می‌بیند، در ربات و سایت؛ مثلا «ملت».'),
            DescribedForm::field('daily_cap', 'amount', 'سقف روزانه', 'خالی یعنی بدون سقف.'),
            self::grouped($state) ? null : DescribedForm::field('enabled', 'toggle', 'فعال', 'غیرفعال که باشد، به پرداخت تازه‌ای نشان داده نمی‌شود.', default: true, walk: false),
        ])), $this->crypt);
    }

    /**
     * Whether the draft is a new card while the shop has customer groups: it is made off, its groups picked before it is
     * switched on — never a moment shown to everyone —, so it has no switch of its own.
     *
     * @param array<string, mixed> $state
     */
    private static function grouped(array $state): bool
    {
        return self::isNew($state) && Json::on($state, 'grouped');
    }

    protected function title(array $state): string
    {
        return self::isNew($state) ? Words::add('کارت') : Words::EDIT . ' کارت';
    }

    protected function path(array $state): array
    {
        return PaymentWords::under((string) ($state['label'] ?? ''), Fmt::bare(PaymentCardsScreen::TITLE));
    }

    protected function intro(View $view, Admin $admin, array $state): void
    {
        if (Json::on($state, 'paid')) {
            $view->line('شماره کارت: ' . Fmt::code((string) ($state['number'] ?? '')) . ' — با این کارت پرداخت شده؛ شماره‌اش عوض نمی‌شود.');
        }
        if (self::grouped($state)) {
            $view->line(self::MADE_OFF);
        }
    }

    protected function leave(Admin $admin, array $state): View
    {
        return self::isNew($state) ? $admin->open(PaymentCardsScreen::ID, 'show', [(int) ($state['method'] ?? 0)]) : $admin->open(PaymentCardScreen::ID, 'show', [(int) $state['key']]);
    }

    protected function action(Admin $admin, string $action, array $args, array $state, DescribedForm $form): View
    {
        if ($action === 'new') {
            $method = Methods::find($admin, self::id($args));
            if ($method === null) {
                return $admin->open(PaymentMethodsScreen::ID);
            }
            $admin->remember(PaymentCardsScreen::ID, ['method' => (int) $method['id']]);
            $state = ['key' => 0, 'method' => (int) $method['id'], 'label' => (string) ($method['label'] ?? ''), 'grouped' => Customer::groups($admin) !== [], 'stored' => null];

            return $this->begin($admin, $state, $this->form($admin, $state), walk: true);
        }
        if ($action === 'edit') {
            $method = Methods::find($admin, (int) ($admin->state(PaymentCardsScreen::ID)['method'] ?? 0));
            foreach (Json::rows($method ?? [], 'cards') as $card) {
                if ((int) ($card['id'] ?? 0) === self::id($args)) {
                    $state = [
                        'key' => (int) $card['id'],
                        'method' => (int) ($method['id'] ?? 0),
                        'label' => (string) ($method['label'] ?? ''),
                        'paid' => (int) ($card['payments'] ?? 0) > 0,
                        'number' => DescribedForm::grouped((string) ($card['number'] ?? '')),
                        'stored' => [
                            'number' => (string) ($card['number'] ?? ''),
                            'holder' => (string) ($card['holder'] ?? ''),
                            'bank' => (string) ($card['bank'] ?? ''),
                            'daily_cap' => Methods::cap($card),
                            'enabled' => Json::on($card, 'enabled'),
                        ],
                        // Its method's: a card changed is a save of its method.
                        'opened' => (string) ($method['updated_at'] ?? ''),
                    ];

                    return $this->begin($admin, $state, $this->form($admin, $state), walk: false);
                }
            }

            return $admin->open(PaymentCardsScreen::ID);
        }

        return parent::action($admin, $action, $args, $state, $form);
    }

    protected function save(Admin $admin, array $state, DescribedForm $form): View
    {
        $methodId = (int) ($state['method'] ?? 0);
        $typed = $form->payload(self::draftOf($state));
        // The shop's groups read again as it is saved: a new card is made off while there are any (a group made since the
        // form opened too), and its groups opened at once — and when the form said it would be (every group deleted
        // since), as said.
        $grouped = self::grouped($state) || (self::isNew($state) && Customer::groups($admin) !== []);
        if ($grouped) {
            $typed['enabled'] = false;
        }
        // The method's cards as they are now, read and saved under its lock: another admin's change at the same moment
        // stays. An edited card gone since is saved nowhere: null.
        $saved = Methods::locked($this->db, $admin, function () use ($admin, $state, $methodId, $typed): ?array {
            $method = Methods::find($admin, $methodId) ?? [];
            $cards = Methods::cards($method);
            $before = array_column($cards, 'id');
            if (self::isNew($state)) {
                $cards[] = $typed;
            } else {
                $index = array_search((int) $state['key'], $before, true);
                if ($index === false) {
                    return null;
                }
                $cards[$index] = $typed + $cards[$index];
            }

            return ['method' => Methods::saveCards($admin, $this->crypt, self::opened($state) + $method, $cards), 'before' => $before];
        }, $methodId);
        $admin->forget(self::ID);
        if ($saved === null) {
            $admin->notice('⚠️ این کارت دیگر نیست؛ چیزی ذخیره نشد');

            return $admin->open(PaymentCardsScreen::ID, 'show', [$methodId]);
        }
        if ($grouped) {
            return self::pickGroups($admin, $saved['method'], $saved['before']);
        }
        $admin->notice(self::isNew($state) ? '✅ کارت اضافه شد' : '✅ کارت ذخیره شد');

        return self::isNew($state) ? $admin->open(PaymentCardsScreen::ID, 'show', [$methodId]) : $admin->open(PaymentCardScreen::ID, 'show', [(int) $state['key']]);
    }

    /**
     * A card just made off while the shop has groups — by this form or with a new card method
     * (PaymentMethodFormScreen) —: its groups opened at once (PaymentCardGroupsScreen), where it is switched on; the
     * method's cards if it cannot be told.
     *
     * @param array<string, mixed> $method The method as saved
     * @param list<mixed> $before The ids of its cards before it
     */
    public static function pickGroups(Admin $admin, array $method, array $before): View
    {
        $admin->remember(PaymentCardsScreen::ID, ['method' => (int) ($method['id'] ?? 0)]);
        $admin->notice('⏸ کارت غیرفعال اضافه شد؛ گروه‌هایش را انتخاب کنید و بعد فعالش کنید');
        foreach (Json::rows($method, 'cards') as $card) {
            if (!in_array((int) ($card['id'] ?? 0), $before, true)) {
                return $admin->open(PaymentCardGroupsScreen::ID, Nav::SHOW, [(int) $card['id']]);
            }
        }

        return $admin->open(PaymentCardsScreen::ID, Nav::SHOW, [(int) ($method['id'] ?? 0)]);
    }
}
