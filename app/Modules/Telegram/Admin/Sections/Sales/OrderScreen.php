<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Sales;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerRowsScreen;
use App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts\GivenGiftsScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Money;

/**
 * One order (the panel's order dialog, GET /orders/{id}): its card, the gifts it was promised («هدیه همراه خرید») and
 * what became of each, and its payments, its service and the renewals it replaced or was replaced by as buttons, each to
 * its own screen (receipts, refunds and reminders are the payment's: PaymentScreen). What its state allows (`actions`):
 * its delivery tried again, a gift given again, and the order cancelled — asked first.
 *
 * Actions: `rt` (id), `gv` (id, gift: given again), `cx` (id: asks), `cxg` (id: cancels), `cxn` (id: asks the note, then
 * cancels).
 */
final class OrderScreen extends BaseScreen
{
    public const ID = 'orv';

    public function show(Admin $admin, array $args): View
    {
        CustomerRowsScreen::opened($admin, self::ID, self::id($args), $args);

        return $this->view($admin, self::order($admin, self::id($args)));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        switch ($action) {
            case 'rt':
                $order = self::row($admin->api->post("/orders/{$id}/retry"));
                if (($order['status'] ?? '') !== 'fulfilled') {
                    // One that ended the order instead (a renewal another one came ahead of: its money in the wallet) says so.
                    $admin->alert('سفارش ' . Fmt::id($id) . ' ' . (Sales::undelivered($order, again: true) ?? 'تحویل نشد و لغو شد. ' . (Json::text($order, 'notes') ?? '')));
                } else {
                    $admin->notice('✅ سفارش ' . Fmt::id($id) . ' تحویل داده شد');
                }

                return $this->view($admin, $order);
            case 'gv':
                return $this->given($admin, $id, self::id($args, 1));
            case 'cx':
                $order = self::order($admin, $id);
                if (!Json::on(Json::part($order, 'actions'), 'cancel')) {
                    return $this->view($admin, $order);
                }

                return Sales::choose(
                    $admin,
                    'سفارش ' . Fmt::id($id) . ' لغو شود؟',
                    Fmt::e(self::cancelling($order)),
                    true,
                    Button::to(Sales::WITH_NOTE, self::ID, 'cxn', $id)->about(...self::inReview($order)),
                    Button::to(Sales::WITHOUT_NOTE, self::ID, 'cxg', $id)->about(...self::inReview($order)),
                    Button::to(Words::CANCEL, self::ID, 'show', $id),
                );
            case 'cxg':
                return $this->cancelled($admin, $args, null);
            case 'cxn':
                // The mark goes on with the question: the note is sent only while the receipts are those counted.
                return $admin->ask((new Prompt('توضیح برای مشتری', self::ID, 'cxn', $args, 'مشتری این متن را با خبر لغو می‌بیند.'))
                    ->example('سفارش تکراری بود')
                    ->limits(Sales::NOTE_LIMIT));
        }

        return $this->show($admin, $args);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        return $action === 'cxn' ? $this->cancelled($admin, $args, $answer->text()) : $this->show($admin, $args);
    }

    /**
     * @return array<string, mixed>
     */
    private static function order(Admin $admin, int $id): array
    {
        return self::row($admin->api->get("/orders/{$id}"));
    }

    /**
     * The order an answer carries.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function row(array $answer): array
    {
        return Json::part($answer, 'order');
    }

    /**
     * «دوباره بده»: one more try at a gift of the order, said by what it came to — given, or still not and why. A refusal
     * (given meanwhile, nothing to give it with) is said in its own words over the order as it now stands.
     *
     * @throws ApiRefusal
     */
    private function given(Admin $admin, int $id, int $gift): View
    {
        try {
            $order = self::row($admin->api->post("/orders/{$id}/gifts/{$gift}/give"));
        } catch (ApiRefusal $refusal) {
            if ($refusal->status !== 422) {
                throw $refusal;
            }
            $admin->alert($refusal->lines());

            return $this->view($admin, self::order($admin, $id));
        }
        foreach (Json::rows($order, 'gifts') as $row) {
            if (($row['id'] ?? null) !== $gift) {
                continue;
            }
            if (($row['status'] ?? null) === 'given') {
                $admin->notice('✅ ' . GivenGiftsScreen::words($row) . ' داده شد');
            } else {
                $admin->alert("هدیه هنوز داده نشد.\n" . (Json::text($row, 'reason') ?? 'خودکار دوباره تلاش می‌شود؛ کمی بعد دوباره نگاه کنید.'));
            }
        }

        return $this->view($admin, $order);
    }

    /**
     * What the order was promised as it was made, and what became of each: its words, its offer (a free service's price
     * with it), its standing with why it was not given, and its code with the last day it works.
     *
     * @param list<array<string, mixed>> $gifts
     */
    private static function gifts(View $view, array $gifts): void
    {
        if ($gifts === []) {
            return;
        }
        $view->section(Icons::PURCHASE_GIFTS . ' ' . (count($gifts) === 1 ? 'هدیه' : 'هدیه‌ها'));
        foreach ($gifts as $gift) {
            $worth = Json::text($gift, 'worth');
            $reason = Json::text($gift, 'reason');
            $code = Json::text($gift, 'code');
            $ends = Json::text($gift, 'code_ends_at');
            $view->line('• <b>' . Fmt::e(GivenGiftsScreen::words($gift)) . '</b> · ' . Fmt::e((string) ($gift['offer_name'] ?? ''))
                . (($gift['kind'] ?? null) === 'service' && $worth !== null && Money::isPositive($worth) ? ' · به ارزش ' . Fmt::money($worth) : ''));
            $view->line(Fmt::e(GivenGiftsScreen::standing($gift) . ($reason === null ? '' : ': ' . $reason))
                . ($code === null ? '' : ' · کد ' . Fmt::code($code) . ($ends === null ? '' : ' تا ' . Fmt::date($ends))));
        }
    }

    /**
     * The order cancelled as asked; with other receipts in review than the question counted — one sent while it was read —,
     * asked again: none is dropped unseen.
     *
     * @param list<string> $args The yes's: the order's id, and its mark of the receipts (inReview())
     */
    private function cancelled(Admin $admin, array $args, ?string $note): View
    {
        $id = self::id($args);
        if (!$admin->stillAbout($args, ...self::inReview(self::order($admin, $id)))) {
            return $this->act($admin, 'cx', [(string) $id]);
        }
        $order = self::row($admin->api->post("/orders/{$id}/cancel", $note === null ? null : ['note' => $note]));
        $admin->notice(Sales::CANCEL . ' سفارش ' . Fmt::id($id) . ' لغو شد');

        return $this->view($admin, $order);
    }

    /**
     * What cancelling the order does, as the panel's confirmation says it: the receipts in review it drops too, counted.
     *
     * @param array<string, mixed> $order
     */
    private static function cancelling(array $order): string
    {
        $inReview = count(self::inReview($order));

        return $inReview === 0
            ? 'سفارش و پرداخت‌های انجام‌نشده‌اش لغو می‌شوند؛ اگر مشتری پرداختی را شروع کرده بود، خبردار می‌شود.'
            : 'سفارش و پرداخت‌های انجام‌نشده‌اش لغو می‌شوند، از جمله ' . Fmt::number($inReview) . ' رسید در انتظار بررسی، و مشتری خبردار می‌شود.';
    }

    /**
     * The order's payments whose receipt waits for review, by id: what its cancel drops beside it.
     *
     * @param array<string, mixed> $order
     * @return list<int>
     */
    private static function inReview(array $order): array
    {
        $ids = array_map(static fn(array $payment): int => (int) ($payment['id'] ?? 0), array_filter(Json::rows($order, 'payments'), static fn(array $payment): bool => ($payment['status'] ?? '') === PaymentsScreen::REVIEW));
        sort($ids);

        return $ids;
    }

    /**
     * What the order came to in the currencies its price was written exactly in (`priced`: its plan's own and fixed
     * prices, an extras list's or the builder's currency), after the same share of discounts — what a payment in one of
     * them is asked: «5.00 USD، 4.90 USDT»; null for none (a payment in another currency is its Toman at the rate).
     *
     * @param array<string, mixed> $order
     */
    private static function priced(array $order): ?string
    {
        $amounts = [];
        foreach (Json::part($order, 'priced') as $code => $amount) {
            $currency = Currencies::of((string) $code);
            if (!$currency->isBase() && is_scalar($amount)) {
                $amounts[] = Currencies::amount((string) $amount, $currency);
            }
        }

        return $amounts === [] ? null : implode('، ', $amounts);
    }

    /**
     * A payment of the order as its button says it: its chip, number, method and amount — held or gone to the wallet
     * marked.
     *
     * @param array<string, mixed> $payment
     */
    private static function paymentLabel(array $payment): string
    {
        return Sales::paymentMark($payment) . ' پرداخت ' . Fmt::id((int) ($payment['id'] ?? 0)) . ' · ' . Fmt::money(Json::text($payment, 'amount')) . ' · ' . Fmt::cut((string) ($payment['method'] ?? ''), 18)
            . (Json::on($payment, 'to_wallet') ? ' · ' . Icons::WALLET : '');
    }

    /** @param array<string, mixed> $order */
    private function view(Admin $admin, array $order): View
    {
        $id = (int) ($order['id'] ?? 0);
        $status = (string) ($order['status'] ?? '');
        $user = Json::part($order, 'user');
        $manual = Json::part($order, 'manual');
        $brings = Sales::brings($order);
        $service = Json::part($order, 'subscription');
        $pricing = Sales::pricing($order);
        $renewal = Sales::renewal($order);
        $notes = Json::text($order, 'notes');
        $payments = Json::rows($order, 'payments');
        $package = Json::text($order, 'package_name');
        $replacedBy = is_int($order['replaced_by'] ?? null) ? $order['replaced_by'] : null;
        $giftOf = is_int($order['gift_of'] ?? null) ? $order['gift_of'] : null;
        $replaced = Sales::replacedOrders($order);

        $view = View::make(Icons::ORDERS . ' سفارش ' . Fmt::id($id), ...Sales::under(Sales::ORDERS));
        if ($notes !== null && $status === 'failed') {
            $view->line('⚠️ <b>تحویل انجام نشد:</b> ' . Fmt::e($notes));
        }
        $view->card([
            'وضعیت' => Fmt::e(Sales::word(Sales::orderStatuses(), $status)),
            'نوع' => Fmt::e(Sales::orderType($order['type'] ?? '')),
            Sales::GIFT_OF => $giftOf === null ? null : 'سفارش ' . Fmt::id($giftOf),
            'روش تمدید' => $renewal !== null ? Fmt::e($renewal) : null,
            Sales::REPLACED_BY => $replacedBy !== null ? Sales::replacedBy($replacedBy, $status) : null,
            Sales::REPLACED_ORDERS => $replaced !== [] ? implode('، ', array_map(Fmt::id(...), $replaced)) : null,
            ($brings[0] ?? '') => $brings !== null ? $brings[1] : null,
            'مبلغ' => '<b>' . Fmt::money(Json::text($order, 'amount')) . '</b>' . ($pricing !== null ? ' · ' . Fmt::e($pricing) : ''),
            'قیمت ارزی' => self::priced($order),
            'تخفیف' => Sales::discounts($order),
            'ثبت دستی' => $manual === [] ? null : Sales::reviewer(Json::text($manual, 'by') ?? 'پشتیبانی', Json::text($manual, 'by_name')),
            'یادداشت پشتیبانی' => Json::text($manual, 'note') !== null ? Fmt::e((string) Json::text($manual, 'note')) : null,
            ...Sales::customerFacts($user),
            'پلن' => $package !== null ? Fmt::e(Sales::planMoved(Json::text(Json::part($order, 'plan_was'), 'name'), $package)) : null,
            'سرور' => Json::text(Json::part($order, 'server'), 'name') !== null ? Fmt::e(Fmt::name(Json::text(Json::part($order, 'server'), 'name'))) : null,
            'دلیل لغو' => $notes !== null && $status === 'cancelled' ? Fmt::e($notes) : null,
            'ثبت' => Sales::when($order, 'created_at'),
            'پرداخت' => Sales::when($order, 'paid_at'),
            'تحویل' => Sales::when($order, 'fulfilled_at'),
            'پرداخت‌ها' => $payments === [] ? 'مشتری هنوز روش پرداختی انتخاب نکرده است' : null,
        ]);

        $gifts = Json::rows($order, 'gifts');
        self::gifts($view, $gifts);

        $actions = Json::part($order, 'actions');
        $view->row(Json::on($actions, 'retry') ? Button::to(Sales::RETRY . ' تلاش دوباره برای تحویل', self::ID, 'rt', $id)->primary() : null);
        // Their way back is this order (CustomerRowsScreen::origin()) — a payment's out of the review queue —, but for the
        // payment this order was opened from, whose own way back stays.
        foreach ($payments as $payment) {
            $paymentId = (int) ($payment['id'] ?? 0);
            $view->row(Button::to(self::paymentLabel($payment), PaymentScreen::ID, 'show', $paymentId, ...CustomerRowsScreen::origin($admin, self::ID, $id, PaymentScreen::ID, $paymentId)));
        }
        // The order it came with as a gift: found from its own page too.
        $view->row($giftOf === null ? null : Button::to(Icons::ORDERS . ' سفارش اصلی ' . Fmt::id($giftOf), self::ID, 'show', $giftOf, ...CustomerRowsScreen::origin($admin, self::ID, $id, self::ID, $giftOf)));
        // The renewal that replaced this one, and those it replaced: their way back is this order, as a payment's is.
        $view->tiles(...array_map(static fn(int $other): Button => Button::to(Sales::REPLACED . ' سفارش ' . Fmt::id($other), self::ID, 'show', $other, ...CustomerRowsScreen::origin($admin, self::ID, $id, self::ID, $other)), array_values(array_filter([$replacedBy, ...$replaced]))));
        if ($service !== []) {
            $serviceId = (int) ($service['id'] ?? 0);
            $view->row(Button::to(Sales::mark(Sales::subscriptionStatuses(), $service['status'] ?? '') . ' سرویس ' . (string) ($service['name'] ?? ''), SubscriptionScreen::ID, 'show', $serviceId, ...CustomerRowsScreen::origin($admin, self::ID, $id, SubscriptionScreen::ID, $serviceId)));
        }
        // A gift still to be given, given now; and a free service's own order.
        foreach ($gifts as $gift) {
            $its = is_int($gift['order_id'] ?? null) ? $gift['order_id'] : null;
            $view->row(Json::on($gift, 'retry') ? Button::to(Fmt::cut(Sales::RETRY . ' دوباره بده: ' . GivenGiftsScreen::words($gift), 40), self::ID, 'gv', $id, (int) ($gift['id'] ?? 0)) : null)
                ->row($its === null ? null : Button::to(Icons::PURCHASE_GIFTS . ' سفارش هدیه ' . Fmt::id($its), self::ID, 'show', $its, ...CustomerRowsScreen::origin($admin, self::ID, $id, self::ID, $its)));
        }
        if ($user !== []) {
            $view->row(...Sales::customerButtons($user));
        }
        $view->row(Json::on($actions, 'cancel') ? Button::to(Sales::CANCEL . ' لغو سفارش', self::ID, 'cx', $id)->danger() : null);

        [$back, $at] = CustomerRowsScreen::back($admin, self::ID, $id, OrdersScreen::ID);

        return $view->back($back, Nav::SHOW, ...$at)->refresh(self::ID, 'show', $id);
    }
}
