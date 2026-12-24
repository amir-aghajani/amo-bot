<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Payments;

use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Exceptions\RuleChangedException;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerScreen;
use App\Modules\Telegram\Admin\Sections\Sales\Sales;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * One customer on a payment method's allow list or block list (PaymentMethodUsersScreen's row): who, which list and what
 * it does, why (`note`), and who put them there and when; their page (CustomerScreen), and «🗑 برداشتن از لیست» — asked
 * first: the method's own rules hold for them again (DELETE /payment-methods/{id}/users/{user}) —, never on the seat's
 * own row (nobody rules themselves) nor, but for the owner, on a Telegram account linked as the owner (ownersFor()).
 * Read back by the list's search for their number, as the panel has no route for one row; one no longer on either list
 * goes back to the list. The way off names the list it was drawn on, and only takes them off that one (`?rule=`): moved
 * to the other meanwhile (another admin), or pressed on a window from before it named it, nothing is taken off and their
 * row shows as it now is (a block never lifted unseen).
 *
 * Opened with the method's id and the customer's. Actions: `del` (method, customer, list: asks), `gone` (method,
 * customer, list: taken off).
 */
final class PaymentMethodUserScreen extends BaseScreen
{
    public const ID = 'pmr';

    /** The method and the customer. */
    protected const NAMED = 2;

    public function __construct(private readonly OwnerLinks $owners) {}

    /**
     * Whether `$user` (a row's `user`) is a Telegram account linked as the owner in the main shop and the seat is not the
     * owner: only the owner rules it (the rules' OwnersRuleException), so the screens offer nothing on it.
     *
     * @param array<string, mixed> $user
     */
    public static function ownersFor(Admin $admin, OwnerLinks $owners, array $user): bool
    {
        $telegram = $user['telegram_id'] ?? null;

        return !$admin->seat->principal->isTheOwner() && $admin->seat->shop()->isMain() && is_int($telegram) && $owners->isOwner($telegram);
    }

    /**
     * The customer `$userId`'s row on method `$methodId`'s lists — `user`, `rule`, `note`, `created_by`, `updated_at` —;
     * null when they are on neither.
     *
     * @return array<string, mixed>|null
     * @throws ApiRefusal
     */
    public static function row(Admin $admin, int $methodId, int $userId): ?array
    {
        foreach (Json::rows($admin->api->get("/payment-methods/{$methodId}/users", ['search' => '#' . $userId]), 'users') as $row) {
            if (Customer::int(Json::part($row, 'user'), 'id') === $userId) {
                return $row;
            }
        }

        return null;
    }

    public function show(Admin $admin, array $args): View
    {
        $methodId = self::id($args);
        $userId = self::id($args, 1);
        $method = Methods::find($admin, $methodId);
        if ($method === null || ($method['builtin'] ?? false) === true) {
            return $admin->open(PaymentMethodsScreen::ID);
        }
        $row = $userId > 0 ? self::row($admin, $methodId, $userId) : null;
        if ($row === null) {
            $admin->notice('ℹ️ این مشتری دیگر در لیست‌های این روش نیست');

            return $admin->open(PaymentMethodUsersScreen::ID, Nav::SHOW, [$methodId]);
        }

        return $this->view($admin, $method, $row);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $methodId = self::id($args);
        $userId = self::id($args, 1);
        $method = Methods::find($admin, $methodId);
        $row = $method === null || $userId === 0 ? null : self::row($admin, $methodId, $userId);
        if ($method === null || $row === null) {
            return $this->show($admin, $args);
        }
        $rule = self::rule($row);
        $drawn = $args[2] ?? null;
        if (!$this->changes($admin, $row)) {
            // A button of a window drawn before (the row offers no way off): nothing sent, the row as it is.
            return $this->view($admin, $method, $row);
        }
        if ($drawn !== $rule) {
            // Drawn on the other list (moved meanwhile), or on a window that named none: nothing taken off, the row as it is.
            if (isset(PaymentMethodUsersScreen::TITLES[(string) $drawn])) {
                $admin->alert((new RuleChangedException('rule', MethodRule::from($rule)))->getMessage());
            }

            return $this->view($admin, $method, $row);
        }
        $name = Customer::name(Json::part($row, 'user'));
        $list = Fmt::bare(PaymentMethodUsersScreen::TITLES[$rule]);
        switch ($action) {
            case 'del':
                return $admin->confirm(
                    'از ' . $list . ' برداشته شود؟',
                    Button::to(Words::yes('برداشته شود', '🗑'), self::ID, 'gone', $methodId, $userId, $rule),
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $methodId, $userId),
                    Fmt::e($name . ' از ' . $list . ' «' . (string) ($method['label'] ?? '') . '» برداشته می‌شود و از این به بعد مثل بقیه مشتری‌هاست: ')
                    . Fmt::e($rule === 'allow'
                        ? 'این روش فقط وقتی به او نشان داده می‌شود که روشن باشد و حسابش به «حداقل عمر حساب» رسیده باشد.'
                        : 'دوباره می‌تواند با این روش پرداخت کند و رسیدش مثل بقیه بررسی می‌شود.'),
                    danger: true,
                );
            case 'gone':
                try {
                    $admin->api->delete("/payment-methods/{$methodId}/users/{$userId}?rule={$rule}");
                } catch (ApiRefusal $refusal) {
                    if ($refusal->field('rule') === null && $refusal->status !== 404) {
                        throw $refusal;
                    }
                    // Moved to the other list, or taken off, in the moment since it was read: their row (or the list) as it is.
                    $admin->alert($refusal->lines());

                    return $this->show($admin, [(string) $methodId, (string) $userId]);
                }
                $admin->notice('🗑 ' . $name . ' از ' . $list . ' برداشته شد');

                return $admin->open(PaymentMethodUsersScreen::ID, Nav::SHOW, [$methodId, $rule]);
        }

        return $this->show($admin, $args);
    }

    /**
     * The customer's row: who, the list and what it does, why, who put them there and when; their page and the way off
     * the list, naming it — none on the seat's own row.
     *
     * @param array<string, mixed> $method
     * @param array<string, mixed> $row
     */
    private function view(Admin $admin, array $method, array $row): View
    {
        $methodId = (int) ($method['id'] ?? 0);
        $user = Json::part($row, 'user');
        $userId = Customer::int($user, 'id');
        $rule = self::rule($row);
        $handle = Json::text($user, 'username');
        $telegram = is_int($user['telegram_id'] ?? null) ? $user['telegram_id'] : null;
        $by = Json::text($row, 'created_by');

        return View::make(Icons::CUSTOMER . ' ' . Customer::name($user), ...PaymentWords::under((string) ($method['label'] ?? ''), Fmt::bare(PaymentMethodUsersScreen::TITLES[$rule])))
            ->card([
                'مشتری' => Fmt::e(Customer::name($user)) . ' ' . Fmt::id($userId),
                'نام کاربری' => $handle === null ? null : Fmt::ltr('@' . $handle),
                'شناسه تلگرام' => $telegram === null ? null : Fmt::code((string) $telegram),
                'لیست' => Fmt::e(PaymentMethodUsersScreen::TITLES[$rule]),
                'توضیح' => Fmt::e(Json::text($row, 'note') ?? ''),
                // When, then who as a decision's reviewer reads (a name, a handle isolated, «کاربر #۱۲»).
                'ثبت' => Fmt::date(Json::text($row, 'updated_at'), true) . ' · ' . Sales::reviewer($by ?? 'پشتیبانی', null),
            ])
            ->line(Fmt::e(sprintf(PaymentMethodUsersScreen::ABOUT[$rule], (string) ($method['label'] ?? ''))))
            ->row(Button::to(Icons::CUSTOMER . ' صفحه مشتری', CustomerScreen::ID, Nav::SHOW, $userId))
            ->row($this->changes($admin, $row) ? Button::to('🗑 برداشتن از لیست', self::ID, 'del', $methodId, $userId, $rule)->danger() : null)
            ->back(PaymentMethodUsersScreen::ID, Nav::SHOW, $methodId, $rule);
    }

    /**
     * Whether the seat may take the row's customer off: not their own account, nor one linked as the owner unless the seat
     * is the owner.
     *
     * @param array<string, mixed> $row
     */
    private function changes(Admin $admin, array $row): bool
    {
        $user = Json::part($row, 'user');

        return !Customer::own($admin, Customer::int($user, 'id')) && !self::ownersFor($admin, $this->owners, $user);
    }

    /**
     * The row's list: `allow` or `block`.
     *
     * @param array<string, mixed> $row
     */
    private static function rule(array $row): string
    {
        return ($row['rule'] ?? null) === 'block' ? 'block' : 'allow';
    }
}
