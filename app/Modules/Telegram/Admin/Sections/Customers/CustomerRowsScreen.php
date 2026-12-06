<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Customers;

use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\ListScreen;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;

/**
 * One of a customer's lists on their page — services, payments, orders, tickets —: the shop's list narrowed to them
 * (`user=`), as the panel's cards read it and its «همه …» link opens it, newest first, how many over the rows, each row a
 * button opening the screen the list's own section has for it — whose «⬅️ بازگشت» then comes back here (open(),
 * opened(), back()), not to the shop's whole list —, what its rows' marks mean folded under them (legend()). Opened with
 * the customer's id (none: the one it was last on; another customer's: from its first page, unfiltered); «⬅️ بازگشت»
 * goes to their page.
 *
 * A row's screen (an order's, a payment's, a service's, a ticket's) keeps where it was opened from the same way for any
 * button that says so (FROM): the shop's whole list — a fresh open there, so its way back is the list again, whatever a
 * customer's list said before —, or another screen opened at one argument (an order's payment: `from.orv.12`;
 * origin()), never two rows sending back to each other.
 */
abstract class CustomerRowsScreen extends ListScreen
{
    /**
     * What a button opening a row's screen carries after the row's id: where it is opened from — a list (`from.uslp`),
     * or a screen with the one argument it is opened at again (`from.orv.12`, `from.sr.found`).
     */
    public const FROM = 'from.';

    /** Where a row's screen keeps where it was opened from, in its own state: {id: the row, list: a screen, at: its argument}. */
    private const KEPT = '_list';

    /** What may follow FROM: a screen's id, and the argument it is opened at. */
    private const ORIGIN = '/^([A-Za-z][A-Za-z0-9_-]*)(?:\.([A-Za-z0-9_-]+))?$/D';

    /** The customer whose rows are drawn now. */
    private int $customer = 0;

    /** Their name on the path, as their page last read it. */
    private string $name = '';

    public function show(Admin $admin, array $args): View
    {
        $id = self::id($args);
        if ($id > 0 && $id !== ($admin->state($this->screen())['user'] ?? null)) {
            $admin->remember($this->screen(), ['user' => $id, 'page' => 1, 'f' => []]);
        }
        $user = $admin->state($this->screen())['user'] ?? 0;
        $this->customer = is_int($user) ? $user : 0;
        if ($this->customer === 0) {
            return $admin->open(UsersScreen::ID);
        }
        if (Customer::current($admin) !== $this->customer) {
            $admin->remember(CustomerScreen::ID, ['id' => $this->customer, 'name' => null]);
        }
        $this->name = Customer::known($admin, $this->customer);

        return parent::show($admin, []);
    }

    protected function path(): array
    {
        return Customer::under($this->name);
    }

    protected function parent(): string
    {
        return CustomerScreen::ID;
    }

    protected function fixed(): array
    {
        return ['user' => $this->customer];
    }

    protected function searchable(): bool
    {
        return false;
    }

    /** What the rows' marks mean, folded under them (plain text); '' for none. */
    protected function legend(): string
    {
        return '';
    }

    protected function extra(View $view, Admin $admin): void
    {
        if ($this->legend() !== '') {
            $view->help(Fmt::e($this->legend()));
        }
    }

    /**
     * Take a row's screen's show() arguments: opened from somewhere that says so (its mark after the row's id, FROM), that
     * is kept as where row `$id` goes back to — a fresh open from the shop's list keeping the list, whatever a customer's
     * list was kept before. The row screen's own buttons carry no mark, and keep it. A mark naming a row whose own way
     * back is this one (an older window's button, drawn before that row was opened from here) is not kept: the two would
     * send back to each other.
     *
     * @param list<string> $args
     */
    public static function opened(Admin $admin, string $screen, int $id, array $args): void
    {
        foreach (array_slice($args, 1) as $arg) {
            if (str_starts_with($arg, self::FROM) && preg_match(self::ORIGIN, substr($arg, strlen(self::FROM)), $match) === 1) {
                $at = ($match[2] ?? '') === '' ? null : $match[2];
                if ($at === null || !ctype_digit($at) || self::back($admin, $match[1], (int) $at, '') !== [$screen, [(string) $id]]) {
                    $admin->remember($screen, [self::KEPT => ['id' => $id, 'list' => $match[1], 'at' => $at]]);
                }

                return;
            }
        }
    }

    /**
     * Where «⬅️ بازگشت» on `$screen` goes from row `$id`: where it was opened from (opened()) — a screen the seat may open
     * and the argument it is opened at —, else `$parent`.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function back(Admin $admin, string $screen, int $id, string $parent): array
    {
        $kept = $admin->state($screen)[self::KEPT] ?? null;
        if (!is_array($kept) || ($kept['id'] ?? null) !== $id || !is_string($kept['list'] ?? null) || preg_match(self::ORIGIN, $kept['list']) !== 1 || !$admin->opens($kept['list'])) {
            return [$parent, []];
        }

        return [$kept['list'], is_string($kept['at'] ?? null) && preg_match(self::ORIGIN, 'x.' . $kept['at']) === 1 ? [$kept['at']] : []];
    }

    /**
     * What a button opening row `$id` of `$target` from row `$here` of `$screen` carries after the row's id: where it is
     * opened from (FROM `$screen`.`$here`), so its «⬅️ بازگشت» comes back here — none when this row was itself opened from
     * that very row, whose way back is kept as it was: two rows never send back to each other (an order and its payment,
     * each opened from the other).
     *
     * @return list<string>
     */
    public static function origin(Admin $admin, string $screen, int $here, string $target, int $id): array
    {
        return self::back($admin, $screen, $here, '') === [$target, [(string) $id]] ? [] : [self::FROM . $screen . '.' . $here];
    }

    /** Whether row `$id` of `$screen` was opened from `$list` (opened()), its own buttons since keeping that. */
    public static function from(Admin $admin, string $screen, int $id, string $list): bool
    {
        return self::back($admin, $screen, $id, '')[0] === $list;
    }

    /** A row's button: `$screen` opened at row `$id`, its «⬅️ بازگشت» coming back to this list. */
    protected function open(string $label, string $screen, int $id): Button
    {
        return Button::to($label, $screen, Nav::SHOW, $id, self::FROM . $this->screen());
    }
}
