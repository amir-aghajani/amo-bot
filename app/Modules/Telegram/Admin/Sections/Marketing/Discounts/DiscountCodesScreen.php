<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\Discounts;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\ListScreen;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Text;

/**
 * «🏷 کدهای تخفیف» (the panel's «کدهای تخفیف»): every code, newest first — each a button with its state's chip, its text,
 * what it takes off and its uses, opening its own screen (DiscountCodeScreen) —, narrowed by its state (chips: active,
 * not started, ended, used up, off) and searched by its text or note: the codes the shop made, or — by the chip — those
 * its orders' gifts made («هدیه همراه خرید»), each with whose it is; «➕ افزودن کد تخفیف» (DiscountCodeForm), the
 * section's settings (DiscountSettingsScreen) and the panel's ⓘ on how discounts stack, folded. The panel's list has no
 * state filter (a code's state is worked out as it is shown): narrowed, the list is read whole — its pages followed, up
 * to WHOLE_MOST of them, any older codes said to be left out — and cut here. The panel has no route for one code either:
 * the page's rows are kept for its buttons, and a code is read afresh (fresh()) for its screen and its edit.
 *
 * Actions: ListScreen's; `info` (an older window's «❔ راهنما»: the list, its help folded in it).
 */
final class DiscountCodesScreen extends ListScreen
{
    public const ID = 'dc';

    public const TITLE = Icons::DISCOUNTS . ' ' . Marketing::DISCOUNTS;

    /** How the shop's discounts stack: the panel's ⓘ on the page. */
    private const PROGRAM = 'کدهایی که مشتری هنگام پرداخت در ربات یا وب‌سایت وارد می‌کند. قیمت هر خرید، تمدید، حجم، زمان یا کاربر اضافه اول با بیشترین تخفیف خودکار مشتری کم می‌شود — فروش ویژه، تخفیف اختصاصی او یا تخفیف سطح وفاداری‌اش؛ هیچ‌وقت دو تا با هم جمع نمی‌شوند — و بعد کد تخفیفی که مشتری وارد کرده روی همان مبلغ اعمال می‌شود. هر سفارش پرداخت‌نشده‌ای که با کد ثبت شود یکی از دفعات استفاده کد را نگه می‌دارد؛ اگر لغو شود یا مهلتش تمام شود، آن سهم آزاد می‌شود. شارژ کیف پول و خرید حجم نمایندگی تخفیف نمی‌گیرند.';

    /** The `gifted` chip of the codes orders' gifts made, as the panel's route takes it. */
    private const GIFTED = '1';

    /** Whose codes the list holds, in the panel's words: the shop's own at first. */
    private const MADE_BY = [self::ANY => Icons::DISCOUNTS . ' خود فروشگاه', self::GIFTED => Icons::PURCHASE_GIFTS . ' ' . Marketing::PURCHASE_GIFTS];

    /** The most of the panel's pages read for a list narrowed to a state (25 codes each). */
    private const WHOLE_MOST = 40;

    /** Narrowed to a state, the list read whole and cut here; else the panel's pages, as any list. */
    protected function fetch(Admin $admin, array $state, int $page): array
    {
        $chip = $this->filterValue($state, 'state');
        if (!isset(Marketing::states()[$chip])) {
            return parent::fetch($admin, ['f' => array_diff_key(Json::part($state, 'f'), ['state' => true])] + $state, $page);
        }
        [$every, $capped] = self::every($admin, (string) ($state['search'] ?? ''), $this->filterValue($state, 'gifted') === self::GIFTED);
        $rows = array_values(array_filter($every, static fn(array $row): bool => ($row['state'] ?? null) === $chip));

        return [array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE), ['total' => count($rows), 'newest' => $capped ? count($every) : null]];
    }

    /** Past WHOLE_MOST pages the oldest codes are not read: the count is of the newest ones, said so. */
    protected function summary(array $meta): array
    {
        return is_int($meta['newest'] ?? null) ? ['<i>فقط ' . Fmt::number($meta['newest']) . ' کد تازه‌تر بررسی شد؛ قدیمی‌ترها را با جستجو پیدا کنید.</i>'] : [];
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(): string
    {
        return self::TITLE;
    }

    protected function path(): array
    {
        return Marketing::PATH;
    }

    protected function endpoint(): string
    {
        return '/discount-codes';
    }

    protected function key(): string
    {
        return 'codes';
    }

    protected function filters(): array
    {
        return ['gifted' => self::MADE_BY, 'state' => [self::ANY => 'همه', ...Marketing::states()]];
    }

    protected function searchHint(): string
    {
        return 'کد یا یادداشت آن';
    }

    protected function noun(): string
    {
        return 'کد';
    }

    protected function empty(): string
    {
        $state = $this->here?->state(self::ID) ?? [];
        if (isset(Marketing::states()[$this->filterValue($state, 'state')])) {
            return Words::NOTHING_FOUND;
        }
        if (($state['search'] ?? '') === '' && $this->filterValue($state, 'gifted') === self::GIFTED) {
            return 'هنوز کدی هدیه داده نشده است. کدهایی که همراه یک سفارش به مشتری هدیه داده شوند، با نام صاحبشان اینجا می‌آیند.';
        }

        return ($state['search'] ?? '') !== ''
            ? Words::NOTHING_FOUND
            : 'هنوز کد تخفیفی نساخته‌اید. کدی بسازید — درصدی، مبلغ ثابت یا رایگان — و به مشتری‌ها بدهید؛ در ربات و وب‌سایت هنگام پرداخت وارد می‌شود.';
    }

    protected function keepsRows(): bool
    {
        return true;
    }

    protected function parent(): string
    {
        return Marketing::MENU;
    }

    protected function item(array $row): Button
    {
        $worth = ($row['type'] ?? null) === 'percent' ? Fmt::percent((int) ($row['value'] ?? 0)) : self::worth($row);

        // A gifted code is one customer's, good for one order: whose it is says more than its count.
        $owner = self::owner($row);

        return Button::to(Fmt::cut(Marketing::mark($row['state'] ?? null) . ' ' . Text::isolated((string) ($row['code'] ?? '')) . ' · ' . $worth . ' · ' . ($owner === null ? self::uses($row) . ' بار' : (string) ($owner['name'] ?? 'بی‌نام')), 48), DiscountCodeScreen::ID, 'show', (int) ($row['id'] ?? 0));
    }

    protected function extra(View $view, Admin $admin): void
    {
        $view->row(Button::to(Words::add('کد تخفیف'), DiscountCodeForm::ID, 'new')->success(), Button::to(Words::SETTINGS, DiscountSettingsScreen::ID))
            ->help(Fmt::e(self::PROGRAM));
    }

    /**
     * What a code takes off, in a few words (the panel's codeWorth): «۲۰٪ تا ۵۰٬۰۰۰ تومان», «۱۵٬۰۰۰ تومان», «رایگان».
     *
     * @param array<string, mixed> $code
     */
    public static function worth(array $code): string
    {
        $value = is_numeric($code['value'] ?? null) ? (string) $code['value'] : '0';

        return match ($code['type'] ?? null) {
            'percent' => Fmt::percent((int) $value) . (is_numeric($code['max_discount'] ?? null) ? ' تا ' . Fmt::money((string) $code['max_discount']) : ''),
            'fixed' => Fmt::money($value),
            default => 'رایگان',
        };
    }

    /**
     * Whose a gifted code is: the customer it was given to for their own next order, or the one who hands it to a friend;
     * null for a code of the shop's own.
     *
     * @param array<string, mixed> $code
     * @return array<string, mixed>|null
     */
    public static function owner(array $code): ?array
    {
        $owner = $code['user'] ?? $code['giver'] ?? null;

        return is_array($owner) ? $owner : null;
    }

    /**
     * How often a code was used: «۳», or «۳ از ۱۰» against its cap.
     *
     * @param array<string, mixed> $code
     */
    public static function uses(array $code): string
    {
        $uses = Fmt::number((int) ($code['uses'] ?? 0));

        return is_int($code['max_uses'] ?? null) ? $uses . ' از ' . Fmt::number($code['max_uses']) : $uses;
    }

    /**
     * A code as the panel has it now, kept for the list's page too; null once it is gone. The panel has no route for one
     * code: its number in the list's search (`#12`) finds it alone, the shop's own or a gifted one. A button that names
     * none (id 0) finds none, the list unread.
     *
     * @return array<string, mixed>|null
     * @throws ApiRefusal
     */
    public static function fresh(Admin $admin, int $id): ?array
    {
        $row = $id <= 0 ? null : Marketing::find(Json::rows($admin->api->get('/discount-codes', ['search' => '#' . $id]), 'codes'), $id);

        return $row === null ? null : self::keep($admin, $row);
    }

    /**
     * A code as the panel answered it, kept for the list's page too.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function keep(Admin $admin, array $row): array
    {
        return self::keepRow($admin, self::ID, $row);
    }

    /**
     * Every code the search finds (every code, for none) of the shop's own, or of the gifted ones, newest first: the
     * panel's pages followed, WHOLE_MOST at most — and whether there were more than those (the oldest left unread).
     *
     * @return array{0: list<array<string, mixed>>, 1: bool}
     * @throws ApiRefusal
     */
    private static function every(Admin $admin, string $search, bool $gifted): array
    {
        $query = [...($search === '' ? [] : ['search' => $search]), ...($gifted ? ['gifted' => 1] : [])];
        $rows = [];
        for ($page = 1; $page <= self::WHOLE_MOST; $page++) {
            $answer = $admin->api->get('/discount-codes', $query + ['page' => $page]);
            $rows = [...$rows, ...Json::rows($answer, 'codes')];
            if (!is_array($answer['meta'] ?? null) || $page >= (int) ($answer['meta']['last_page'] ?? 1)) {
                return [$rows, false];
            }
        }

        return [$rows, true];
    }
}
