<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Catalog;

use App\Modules\Catalog\Support\Amounts;
use App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts\GiftOfferForm;
use App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts\GiftOffersScreen;
use App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts\Gifts;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Persian;

/**
 * One plan (from the panel's plans list — it has no route for one): why the bot does not show it first, then its summary
 * card — state and where it is sold (purchases, renewals or both), category and place, quota, the three prices (a plan
 * priced in another currency: each as written, in Latin, and the Toman it sells at now; its fixed prices), sales,
 * extras, its button and badge — a usage plan («پرداخت به ازای مصرف») its kind, its creation fee and price per GB in
 * place of the quota, where it is sold and the extras —, its description,
 * the servers it is sold on with why one cannot sell now, and the gifts that come with it («هدیه همراه خرید», gifts();
 * never with a usage plan), a new one started for it or their list a tap away; then what the panel's row menu does:
 * «✏️ ویرایش» (PlanEditScreen, the main action), the switch (on or off as its button says), «📄 ساخت کپی» (opened in
 * its form at once, switched off — once a page: the button tapped again before the page shows anew opens the copy it
 * made, `copied` in the chat's state), a place up or down among its category's plans, and «🗑 حذف پلن» — asked first, or
 * refused up front once an order or a service points at it.
 *
 * Actions: `tog` (id, 1|0: the switch set), `dup` (id), `up` / `down` (id, its place from 1 among its category's as
 * drawn: moved only from there), `del` (id: asks), `gone` (id: deletes).
 */
final class PlanScreen extends BaseScreen
{
    public const ID = 'plv';

    /** The characters «هدیه‌های این پلن» may take of the message, beside the plan's own. */
    private const GIFTS_ROOM = 1500;

    public function show(Admin $admin, array $args): View
    {
        $plans = PlansScreen::plans($admin);
        $plan = CatalogFmt::find($plans, self::id($args));
        if ($plan === null) {
            if (self::id($args) > 0) {
                $admin->notice('این پلن دیگر نیست.');
            }

            return $admin->open(PlansScreen::ID);
        }

        return $this->view($admin, $plan, $plans);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        switch ($action) {
            case 'tog':
                if (!in_array($args[1] ?? null, ['1', '0'], true)) {
                    break;
                }
                $on = $args[1] === '1';
                $admin->api->patch("/plans/{$id}", ['is_active' => $on]);
                $admin->notice($on ? '✅ فعال شد' : Words::INACTIVE . ' شد');
                break;
            case 'dup':
                $made = $admin->state(self::ID)['copied'] ?? null;
                if (is_array($made) && (int) ($made['from'] ?? 0) === $id) {
                    // The button again before the plan's page showed anew (a double tap): the copy made, not another.
                    $copy = (int) ($made['copy'] ?? 0);

                    return (int) ($admin->state(PlanEditScreen::ID)['id'] ?? 0) === $copy && PlanEditScreen::draft($admin) !== null
                        ? $admin->open(PlanEditScreen::ID)
                        : $admin->open(PlanEditScreen::ID, 'edit', [$copy]);
                }
                $copy = (array) ($admin->api->post("/plans/{$id}/duplicate")['plan'] ?? []);
                $admin->remember(self::ID, ['copied' => ['from' => $id, 'copy' => (int) ($copy['id'] ?? 0)]]);
                $admin->notice('📄 کپی پلن ساخته شد (غیرفعال)');

                return $admin->open(PlanEditScreen::ID, 'edit', [(int) ($copy['id'] ?? 0)]);
            case 'up':
            case 'down':
                $plans = PlansScreen::plans($admin);
                $plan = CatalogFmt::find($plans, $id);
                $category = self::category($plan ?? []);
                $same = static fn(array $row): bool => self::category($row) === $category;
                // Only from the place its button was drawn at: a second tap (a double tap, an older window) moves nothing
                // again, the plan shown where it now is.
                $place = $plan === null ? null : CatalogFmt::placeOf($plans, $id, $same);
                $ids = self::stillAt($args, 1, $place) ? CatalogFmt::moved($plans, $id, $action, $same) : null;
                if ($ids !== null) {
                    $admin->api->post('/plans/reorder', ['ids' => $ids]);
                    $admin->notice(self::movedWords($action));
                }
                break;
            case 'del':
                $plan = CatalogFmt::find(PlansScreen::plans($admin), $id);
                if ($plan === null) {
                    break;
                }
                $kept = self::inUse($plan);
                if ($kept !== null) {
                    return View::make(Words::DELETE . ' پلن', ...CatalogFmt::under(Fmt::bare(PlansScreen::TITLE), (string) $plan['name']))
                        ->line('⚠️ ' . Fmt::e($kept))
                        ->row((bool) ($plan['is_active'] ?? false) ? Button::to(Words::DEACTIVATE, self::ID, 'tog', $id, 0)->danger() : null)
                        ->back(self::ID, Nav::SHOW, $id);
                }

                return $admin->confirm(
                    'این پلن حذف شود؟',
                    Button::to(Words::yes('حذف شود', CatalogFmt::emoji(Words::DELETE)), self::ID, 'gone', $id),
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id),
                    Fmt::e('«' . $plan['name'] . '» حذف می‌شود. این کار برگشت‌پذیر نیست.') . "\n" . Fmt::e('هنوز سفارش یا اشتراکی با این پلن ثبت نشده است؛ سرورهایش فقط از پلن جدا می‌شوند.'),
                    danger: true,
                );
            case 'gone':
                $admin->api->delete("/plans/{$id}");
                $admin->notice('🗑 پلن حذف شد');

                return $admin->open(PlansScreen::ID);
        }

        return $this->show($admin, [(string) $id]);
    }

    /**
     * @param array<string, mixed> $plan
     * @param list<array<string, mixed>> $plans
     */
    private function view(Admin $admin, array $plan, array $plans): View
    {
        $id = (int) $plan['id'];
        if (($admin->state(self::ID)['copied'] ?? null) !== null) {
            // The page shown again: its «📄 ساخت کپی» makes another copy.
            $admin->remember(self::ID, ['copied' => null]);
        }
        $active = (bool) ($plan['is_active'] ?? false);
        $category = Json::object($plan, 'category');
        $counts = Json::part($plan, 'counts');
        $badge = CatalogFmt::badges()[(string) ($plan['badge'] ?? '')] ?? null;
        $view = View::make(Icons::PLANS . ' ' . Fmt::name((string) $plan['name']), ...CatalogFmt::under(Fmt::bare(PlansScreen::TITLE)));
        if ((bool) ($plan['hidden_by_owner'] ?? false)) {
            $view->line('🚫 پنهان‌شده توسط پشتیبانی: ' . Fmt::e(is_string($plan['unsellable_reason'] ?? null) ? $plan['unsellable_reason'] : 'پشتیبانی فروشگاه اصلی این پلن را پنهان کرده است.'));
        } elseif ($active && is_string($plan['unsellable_reason'] ?? null)) {
            $view->line('⚠️ در ربات دیده نمی‌شود: ' . Fmt::e($plan['unsellable_reason']));
        }
        if ($category !== null && !(bool) ($category['is_active'] ?? true)) {
            $view->line('⚠️ دسته این پلن غیرفعال است؛ پلن در ربات زیر «سایر پلن‌ها» فروخته می‌شود.');
        }
        $siblings = array_values(array_filter($plans, static fn(array $row): bool => self::category($row) === self::category($plan)));
        $place = CatalogFmt::placeOf($siblings, $id);
        // A usage plan: its kind said, its price its creation fee and its price per GB beside it — no term, traffic,
        // renewals nor extras.
        $usage = CatalogFmt::usage($plan);
        $view->card([
            'وضعیت' => Fmt::active($active),
            'نوع' => $usage ? 'پرداخت به ازای مصرف' : null,
            'فروش در' => $usage ? null : Fmt::e(CatalogFmt::soldOnly($plan) ?? 'خرید و تمدید'),
            'دسته' => $category === null ? 'بدون دسته' : Fmt::e(CatalogFmt::category($category)),
            'جایگاه در دسته' => $place === null ? null : CatalogFmt::place($place, count($siblings)),
            'حجم' => $usage ? null : CatalogFmt::traffic($plan['traffic_gb'] ?? 0),
            'مدت اعتبار' => $usage ? null : Fmt::hours((int) ($plan['duration_hours'] ?? 0)),
            'تعداد کاربر' => CatalogFmt::devices($plan['ip_limit'] ?? 0),
            'ارز قیمت' => Currencies::of($plan['price_currency'] ?? null)->isBase() ? null : Fmt::e(Currencies::of($plan['price_currency'] ?? null)->title()),
            ($usage ? PlanDraft::FEE : 'قیمت') => self::price($plan, 'price'),
            'قیمت هر گیگابایت' => $usage ? self::price($plan, 'gb_price') : null,
            ($usage ? 'هزینه ساخت خرید اول' : 'قیمت خرید اول') => is_scalar($plan['first_purchase_price'] ?? null) ? self::price($plan, 'first_purchase_price') : null,
            ($usage ? 'هزینه ساخت نماینده' : 'قیمت نماینده') => is_scalar($plan['agent_price'] ?? null) ? self::price($plan, 'agent_price') : null,
            'قیمت ثابت ارزی' => self::fixed($plan),
            'فروش' => Fmt::number((int) ($counts['sales'] ?? 0)) . ' بار · ' . Fmt::number((int) ($counts['active_subscriptions'] ?? 0)) . ' اشتراک فعال',
            'خرید اضافه' => $usage ? null : CatalogFmt::extras(is_array($plan['extras'] ?? null)),
            'دکمه در ربات' => Fmt::e((CatalogFmt::STYLES[(string) ($plan['button_style'] ?? '')] ?? CatalogFmt::STYLES['']) . ' · ' . (CatalogFmt::ROWS[(int) ($plan['button_row'] ?? 1)] ?? CatalogFmt::ROWS[1])),
            'برچسب' => $badge === null ? null : Fmt::e($badge),
            'یادداشت پیش‌فاکتور' => is_string($plan['checkout_note'] ?? null) && $plan['checkout_note'] !== '' ? Fmt::e(Fmt::cut($plan['checkout_note'], 120)) : null,
        ]);
        if (is_string($plan['description'] ?? null) && $plan['description'] !== '') {
            $view->line('<i>' . Fmt::e(Fmt::cut($plan['description'], 300)) . '</i>');
        }

        $view->section(Icons::SERVERS . ' سرورها');
        $entries = Json::part($plan, 'servers');
        if ($entries === []) {
            $view->line('⚠️ هنوز سروری ندارد؛ تا سروری نگیرد، فروخته نمی‌شود.');
        }
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_array($entry['server'] ?? null)) {
                continue;
            }
            $name = Fmt::e(Fmt::name((string) ($entry['server']['name'] ?? '')));
            $inbounds = count(Json::part($entry, 'inbounds'));
            $view->line(is_string($entry['unsellable_reason'] ?? null)
                ? '⚠️ ' . $name . ': ' . Fmt::e($entry['unsellable_reason'] . ' تا درست نشود، مشتری این پلن را روی «' . $entry['server']['name'] . '» نمی‌بیند.')
                : '• ' . $name . ' · ' . match (true) {
                    (bool) ($entry['sold_whole'] ?? false) => 'کل سرور',
                    // A package server's entry is its one package: by its title.
                    (bool) ($entry['sells_packages'] ?? false) => 'پکیج «' . Fmt::e((string) (Json::part($entry, 'inbounds')[0]['remark'] ?? '')) . '»',
                    (bool) ($entry['all_inbounds'] ?? false) => 'کل سرور (الان ' . Persian::number($inbounds) . ' اینباند)',
                    default => Persian::number($inbounds) . ' اینباند انتخاب‌شده',
                });
        }

        if (!$usage) {
            self::gifts($view, $plan, Gifts::offers($admin));
        }

        // The main action first, the switch beside it; the gifts, the copy and the places after; the delete last.
        $view->row(
            Button::to(Words::EDIT, PlanEditScreen::ID, 'edit', $id)->primary(),
            $active ? Button::to(Words::DEACTIVATE, self::ID, 'tog', $id, 0)->danger() : Button::to(Words::ACTIVATE, self::ID, 'tog', $id, 1)->success(),
        )
            ->row(...($usage ? [] : [GiftOfferForm::forPlan($id), Button::to('همه هدیه‌ها', GiftOffersScreen::ID)]))
            ->row(Button::to('📄 ساخت کپی', self::ID, 'dup', $id))
            ->row(...self::movers($place, count($siblings), self::ID, $id))
            ->row(Button::to(Words::DELETE . ' پلن', self::ID, 'del', $id)->danger());

        return $view->back(PlansScreen::ID);
    }

    /**
     * «هدیه‌های این پلن», as the panel's form of the plan reads them: each offer that reaches it now or soon — when it
     * holds, what of its gifts the plan is given, and what it has nothing for —, those switched off or over in a number, as
     * are those the message has no room for.
     *
     * @param array<string, mixed> $plan
     * @param list<array<string, mixed>> $offers
     */
    private static function gifts(View $view, array $plan, array $offers): void
    {
        $reaching = array_values(array_filter($offers, static fn(array $offer): bool => Gifts::reaches($offer, $plan)));
        $standing = array_values(array_filter($reaching, static fn(array $offer): bool => in_array($offer['state'] ?? null, ['active', 'scheduled'], true)));
        $view->section(Icons::PURCHASE_GIFTS . ' هدیه‌های این پلن');
        if ($standing === []) {
            $view->line('الان با خرید یا تمدید این پلن هدیه‌ای نمی‌آید.');
        }
        $paragraphs = array_map(static function (array $offer) use ($plan): string {
            $items = Json::rows($offer, 'items');
            $given = array_values(array_filter($items, static fn(array $gift): bool => Gifts::takes($plan, $gift)));
            $withheld = array_values(array_filter($items, static fn(array $gift): bool => !Gifts::takes($plan, $gift)));

            return implode("\n", array_filter([
                '• <b>' . Fmt::e(Fmt::name((string) ($offer['name'] ?? ''))) . '</b> · ' . Fmt::e(($offer['state'] === 'active' ? '' : Marketing::state($offer['state']) . ' · ') . Gifts::when($offer)),
                $given === [] ? null : Fmt::e(Gifts::giving($offer['mode'] ?? null, $given)),
                $withheld === [] ? null : '⚠️ به این پلن داده نمی‌شود: ' . Fmt::e(Gifts::listed(Gifts::named($withheld))),
            ]));
        }, $standing);
        $shown = Gifts::pages(array_map(mb_strlen(...), $paragraphs), self::GIFTS_ROOM)[0];
        foreach ($shown as $place) {
            $view->line($paragraphs[$place]);
        }
        if (count($shown) < count($standing)) {
            $view->line('و ' . Persian::number(count($standing) - count($shown)) . ' هدیه دیگر؛ «همه هدیه‌ها» را ببینید.');
        }
        $over = count($reaching) - count($standing);
        if ($over > 0) {
            $view->line(Persian::number($over) . ' هدیه غیرفعال یا تمام‌شده هم برای این پلن هست.');
        }
    }

    /**
     * One of a plan's prices as its card says it: Toman as ever; a plan priced in another currency as written in it, in
     * Latin, and the Toman it sells at now («5.00 USD · ۵۲۵٬۰۰۰ تومان»), «رایگان» for nothing to pay.
     *
     * @param array<string, mixed> $plan
     */
    private static function price(array $plan, string $field): string
    {
        $toman = is_scalar($plan[$field] ?? null) ? (string) $plan[$field] : null;
        $currency = Currencies::of($plan['price_currency'] ?? null);
        $written = Json::part($plan, 'base_prices')[$field] ?? null;
        if ($currency->isBase() || !is_scalar($written) || $toman === null || Amounts::isNothing($toman)) {
            return CatalogFmt::price($toman);
        }

        return Currencies::amount((string) $written, $currency) . ' · ' . Fmt::money($toman);
    }

    /**
     * A plan's fixed prices in other currencies («قیمت ثابت ارزی»), each as written; null for none.
     *
     * @param array<string, mixed> $plan
     */
    private static function fixed(array $plan): ?string
    {
        $amounts = [];
        foreach (Json::part($plan, 'fixed_prices') as $code => $amount) {
            if (is_scalar($amount)) {
                $amounts[] = Currencies::amount((string) $amount, Currencies::of((string) $code));
            }
        }

        return $amounts === [] ? null : implode('، ', $amounts);
    }

    /** @param array<string, mixed> $plan */
    private static function category(array $plan): int
    {
        return is_array($plan['category'] ?? null) ? (int) ($plan['category']['id'] ?? 0) : 0;
    }

    /**
     * Why the plan is not deleted — the server's rule: an order or a service points at it, and the history stays (the
     * panel's words); null when it may go.
     *
     * @param array<string, mixed> $plan
     */
    private static function inUse(array $plan): ?string
    {
        $counts = Json::part($plan, 'counts');
        $orders = (int) ($counts['orders'] ?? 0);
        $services = (int) ($counts['subscriptions'] ?? 0);
        if ($orders === 0 && $services === 0) {
            return null;
        }
        $history = implode(' و ', array_filter([$orders > 0 ? Persian::number($orders) . ' سفارش' : null, $services > 0 ? Persian::number($services) . ' اشتراک' : null]));

        return "با «{$plan['name']}» {$history} ثبت شده و برای حفظ تاریخچه حذف نمی‌شود؛ اگر نمی‌خواهید مشتری آن را بخرد، آن را غیرفعال کنید.";
    }
}
