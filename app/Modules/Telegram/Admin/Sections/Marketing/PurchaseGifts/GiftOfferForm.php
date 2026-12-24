<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts;

use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Services\GiftOffers;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Catalog\PlanScreen;
use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Sections\Marketing\Form\FormScreen;
use App\Modules\Telegram\Admin\Sections\Marketing\Form\Step;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Moment;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * «➕ ساخت هدیه» / «✏️ ویرایش» (the panel's OfferForm), in its order: the name, how its gifts go and the gifts — rows of the
 * draft, each on a screen of its own (GiftItemScreen, GiftItemForm) that comes back here —, the plans, when it holds, its
 * window, then its caps and switch from the review, where what a customer will read of it stands under the card. A new one
 * may start as one of the panel's ready starts, or for one plan (its screen's «🎁 هدیه تازه برای این پلن»). One save: POST
 * /purchase-gifts, or the offer's PUT; what is refused of a gift is said under «هدیه‌ها», by that gift.
 *
 * Actions: FormScreen's; `start` (n: a ready start, at its review), `plan` (id: a new one for that plan).
 */
final class GiftOfferForm extends FormScreen
{
    public const ID = 'gof';

    /** «هدیه‌ها»'s step, where a gift's screens come back to. */
    public const GIFTS = 'items';

    /** Why an offer with no gift is not left: the panel's words. */
    private const NO_GIFT = 'دست‌کم یک هدیه اضافه کنید.';

    /** When it holds, as one choice: a first purchase is never a renewal. */
    private const WHEN = ['purchase' => 'با خرید سرویس', 'first' => 'فقط خرید اول مشتری', 'renewal' => 'با تمدید سرویس', 'both' => 'با خرید و تمدید سرویس'];

    /** The place of «تمدید زودهنگام» among STARTS, whose days are the shop's own (starts()). */
    private const EARLY = 2;

    /** The days early it asks where a renewal opens at any time, and the most it asks anywhere. */
    private const EARLY_DAYS = 3;

    /** The panel's ready starts (giftStarts()): the title, what it does — `%s` the days early —, and the draft's fields it sets. */
    private const STARTS = [
        [
            '۱۰٪ حجم بیشتر روی همه پلن‌ها',
            'هر خرید و تمدیدی ۱۰٪ حجم پلنش را اضافه می‌گیرد.',
            ['name' => '۱۰٪ حجم هدیه', 'on' => 'both', 'items' => [['kind' => 'traffic', 'amount' => '10', 'percent' => true]]],
        ],
        [
            'هدیه خرید اول',
            'مشتری تازه با اولین خریدش ۳ روز زمان و ۵ گیگابایت حجم اضافه می‌گیرد.',
            ['name' => 'هدیه خرید اول', 'on' => 'first', 'items' => [['kind' => 'days', 'amount' => '3'], ['kind' => 'traffic', 'amount' => '5']]],
        ],
        self::EARLY => [
            'تمدید زودهنگام',
            'هر که دست‌کم %s روز پیش از پایان سرویسش تمدید کند، ۳ روز زمان اضافه می‌گیرد.',
            ['name' => 'هدیه تمدید زودهنگام', 'on' => 'renewal', 'early_days' => self::EARLY_DAYS, 'items' => [['kind' => 'days', 'amount' => '3']]],
        ],
        [
            'جعبه شانس',
            'هر خرید یکی از سه هدیه را به قرعه می‌گیرد؛ شانس هر کدام با وزنش است.',
            ['name' => 'جعبه شانس', 'mode' => 'random', 'items' => [['kind' => 'days', 'amount' => '3', 'weight' => 5], ['kind' => 'traffic', 'amount' => '5', 'weight' => 4], ['kind' => 'wallet', 'amount' => '20000', 'weight' => 1]]],
        ],
    ];

    /**
     * The ready starts of the seat's shop, each under its place: an early renewal asked for a day less than its renewals
     * open at (opens()), and none where that leaves no day.
     *
     * @return array<int, array{0: string, 1: string, 2: array<string, mixed>}>
     * @throws ApiRefusal
     */
    public static function starts(Admin $admin): array
    {
        $starts = self::STARTS;
        $opens = self::opens($admin);
        $days = $opens === 0 ? self::EARLY_DAYS : min(self::EARLY_DAYS, $opens - 1);
        if ($days < 1) {
            unset($starts[self::EARLY]);

            return $starts;
        }
        $starts[self::EARLY][1] = sprintf($starts[self::EARLY][1], Fmt::number($days));
        $starts[self::EARLY][2]['early_days'] = $days;

        return $starts;
    }

    /**
     * The draft open now; null when the form is not.
     *
     * @return array<string, mixed>|null
     */
    public static function drafted(Admin $admin): ?array
    {
        $draft = $admin->state(self::ID)['draft'] ?? null;

        return is_array($draft) ? $draft : null;
    }

    /**
     * The open draft's gifts, as one of them was changed on its own screen: what was refused of them before is said no
     * more.
     *
     * @param list<array<string, mixed>> $gifts
     */
    public static function keep(Admin $admin, array $gifts): void
    {
        $draft = self::drafted($admin);
        if ($draft === null) {
            return;
        }
        $errors = Json::part($admin->state(self::ID), 'errors');
        unset($errors['items']);
        $admin->remember(self::ID, ['draft' => ['items' => $gifts] + $draft, 'errors' => $errors]);
    }

    /** A button to a new offer of plan `$plan` alone. */
    public static function forPlan(int $plan): Button
    {
        return Button::to(Icons::PURCHASE_GIFTS . ' هدیه تازه برای این پلن', self::ID, 'plan', $plan);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        if ($action === 'start') {
            $start = self::starts($admin)[self::id($args)] ?? null;
            if ($start === null) {
                return $admin->open(GiftOffersScreen::ID);
            }
            $fields = $start[2];
            foreach ($fields['items'] as $n => $gift) {
                $fields['items'][$n] = ['key' => 'n' . ($n + 1)] + $gift + self::gift();
            }

            return $this->begin($admin, 0, $fields + Gifts::draft(null), false);
        }
        if ($action === 'plan') {
            $plan = self::id($args);

            return $this->begin($admin, 0, ['plans' => ['p' . $plan]] + Gifts::draft(null), true, ['plan' => $plan]);
        }

        return parent::act($admin, $action, $args);
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(int $id, array $draft): string
    {
        return $id === 0 ? GiftOffersScreen::ADD : Words::EDIT . ' «' . (string) ($draft['name'] ?? '') . '»';
    }

    protected function path(): array
    {
        return Marketing::in(Marketing::PURCHASE_GIFTS);
    }

    protected function steps(Admin $admin): array
    {
        $modes = [];
        foreach (GiftMode::cases() as $mode) {
            $modes[$mode->value] = $mode->label();
        }
        $uses = (int) ($this->draft($admin)['uses'] ?? 0);
        $about = implode("\n", array_map(static fn(string $mode, string $what): string => '• ' . ($modes[$mode] ?? $mode) . ': ' . $what, array_keys(Gifts::ABOUT), Gifts::ABOUT));

        return [
            Step::text('name', 'نام', 'مشتری هدیه‌اش را با این نام می‌بیند.')->asks('اسم این هدیه چه باشد؟')->example('هدیه نوروز'),
            Step::choice('mode', 'چطور داده شود', $modes, $about)->asks('هدیه‌ها چطور داده شوند؟'),
            Step::rows('items', 'هدیه‌ها', Json::rows($this->draft($admin), 'items') === [] ? 'یک یا چند هدیه اضافه کنید، بعد «تایید» را بزنید.' : 'هر کدام را بزنید تا عوض، جابه‌جا یا حذفش کنید.')->asks('چه هدیه‌ای بدهد؟')
                ->says(fn(mixed $gifts): string => $gifts === [] || !is_array($gifts) ? Fmt::NONE : Fmt::e(Fmt::cut(Gifts::giving($this->draft($admin)['mode'] ?? null, array_values(array_filter($gifts, is_array(...)))), 300))),
            Step::multi('plans', 'پلن‌ها', static fn(): array => Marketing::planReach($admin), 'هر ' . Icons::CATEGORIES . ' دسته یعنی همه پلن‌های آن، حتی پلنی که بعدا به آن اضافه شود. «سرویس دلخواه» و حجم، زمان و کاربر اضافه هدیه نمی‌گیرند.')
                ->asks('با کدام دسته‌ها و پلن‌ها بیاید؟')->all('همه پلن‌ها')->refusesNone(Marketing::REACH_NONE)->as('plan_ids', 'category_ids'),
            Step::choice('on', 'چه وقت', self::WHEN, 'اگر چند هدیه به یک سفارش برسد، همه داده می‌شوند.')->asks('چه وقت داده شود؟')->as('on_purchase', 'on_renewal', 'first_purchase_only'),
            Step::count('early_days', 'فقط تمدید زودهنگام', 'روز مانده به پایان', 'دست‌کم چند روز به پایان مانده باشد؛ رد شدن یعنی هر تمدیدی. اگر مشتری تمدیدی در صف دارد و تمدید تازه جای آن را بگیرد، این هدیه را نمی‌گیرد.')
                ->asks('فقط برای تمدید زودهنگام باشد؟')->optional('هر تمدیدی')->range(1, GiftOffers::EARLY_DAYS_MAX)->quick('۳ روز مانده', 3)->quick('۷ روز مانده', 7)->when('on', ['renewal', 'both']),
            Step::moment('starts_at', 'شروع', 0, Moment::hint(0))->asks('از کی شروع شود؟')->optional('از همین حالا'),
            Step::moment('ends_at', 'پایان', 23, Moment::hint(23))->asks('تا کی بماند؟')->optional('بدون پایان')
                ->quick('۷ روز دیگر', Moment::inDays(7))->quick('۳۰ روز دیگر', Moment::inDays(30)),
            Step::count('max_uses', 'حداکثر چند سفارش', 'سفارش', ($uses > 0 ? 'تا حالا ' . Fmt::number($uses) . ' سفارش این هدیه را گرفته است. ' : '') . 'بعد از این تعداد سفارش، هدیه دیگر داده نمی‌شود؛ خالی یعنی بدون سقف.')->asks('روی هم به چند سفارش داده شود؟')->optional('بدون سقف')->range(1, DiscountCodes::USES_MAX)->example('۱۰۰')->later(),
            Step::count('per_user', 'حداکثر چند بار برای هر مشتری', 'بار', 'خالی یعنی هر بار که بخرد.')->asks('هر مشتری چند بار بگیرد؟')->optional('هر بار که بخرد')->range(1, DiscountCodes::USES_MAX)->quick('۱ بار', 1)->later(),
            Step::active('enabled', 'هدیه غیرفعال با هیچ سفارش تازه‌ای نمی‌آید.')->later(),
        ];
    }

    protected function drawRows(View $view, Admin $admin, Step $step, array $draft): void
    {
        $gifts = Json::rows($draft, 'items');
        $mode = $draft['mode'] ?? null;
        $about = Gifts::ABOUT[is_string($mode) ? $mode : ''] ?? null;
        $view->line()->line(Fmt::e((string) $about));
        self::buttons($view, 0, $mode, $gifts);
    }

    /**
     * An offer's gifts, each a line by its place — with its chance in a lucky box — and a button to its own screen, and
     * «➕ افزودن هدیه» while the offer takes one more.
     *
     * @param int $offer The saved offer, or 0 for the open form's draft
     * @param list<array<string, mixed>> $gifts
     */
    public static function buttons(View $view, int $offer, mixed $mode, array $gifts): void
    {
        $buttons = [];
        foreach ($gifts as $place => $gift) {
            $beside = Gifts::beside($mode, $gifts, $place);
            $view->line(Fmt::number($place + 1) . '. ' . Fmt::e(Gifts::words($gift)) . ($beside === '' ? '' : ' · ' . Fmt::e($beside)));
            $buttons[] = Button::to(Fmt::number($place + 1) . '. ' . Gifts::words($gift), GiftItemScreen::ID, 'show', $offer, (string) ($gift['key'] ?? ''));
        }
        foreach ($buttons as $button) {
            $view->row($button);
        }
        if (count($gifts) < GiftOffers::ITEMS_MAX) {
            $view->row(Button::to(Words::add('هدیه'), GiftItemForm::ID, 'new', $offer));
        }
    }

    protected function refusesRows(Step $step, array $draft): ?string
    {
        $gifts = count(Json::rows($draft, 'items'));
        $mode = GiftMode::tryFrom((string) ($draft['mode'] ?? '')) ?? GiftMode::All;

        return match (true) {
            $gifts === 0 => self::NO_GIFT,
            $mode !== GiftMode::All && $gifts < 2 => "برای «{$mode->label()}» دست‌کم ۲ هدیه لازم است.",
            default => null,
        };
    }

    protected function blank(Admin $admin): array
    {
        return Gifts::draft(null);
    }

    protected function row(Admin $admin, int $id): ?array
    {
        return Gifts::offer($admin, $id);
    }

    protected function draftOf(array $row): array
    {
        return Gifts::draft($row);
    }

    /** A new one's way out: the plan's screen it was started from, else the list. */
    protected function back(int $id): array
    {
        $plan = $id === 0 && $this->here !== null ? (int) ($this->here->state(self::ID)['plan'] ?? 0) : 0;

        return match (true) {
            $id > 0 => [GiftOfferScreen::ID, 'show', [$id]],
            $plan > 0 => [PlanScreen::ID, 'show', [$plan]],
            default => [GiftOffersScreen::ID, 'show', []],
        };
    }

    protected function body(array $draft): array
    {
        return Gifts::body($draft);
    }

    /** What a customer reads of it, a renewal earlier than any may be, and «پلن‌ها» with nothing ticked. */
    protected function notes(Admin $admin, int $id, array $draft): array
    {
        $preview = Gifts::preview($draft);
        $notes = $preview === null ? [] : ['مشتری کنار پلن می‌خواند: <b>' . Fmt::e($preview) . '</b>'];
        $never = self::tooEarly($admin, $draft);

        return [...$notes, ...($never === null ? [] : ['⚠️ ' . Fmt::e($never)]), ...Marketing::reachNotes($draft['plans'] ?? null)];
    }

    /**
     * The panel's warning of an early renewal no customer can make: the shop opens a renewal only once fewer than so many
     * days are left («آستانه تمدید»), so one asked to be that many days early, or more, never comes — unless little traffic
     * left opens it too; null when there is nothing to say.
     *
     * @param array<string, mixed> $draft
     * @throws ApiRefusal
     */
    private static function tooEarly(Admin $admin, array $draft): ?string
    {
        $early = $draft['early_days'] ?? null;
        if (!is_int($early) || !in_array($draft['on'] ?? null, ['renewal', 'both'], true)) {
            return null;
        }
        $opens = self::opens($admin);

        return $opens > 0 && $early >= $opens ? 'تمدید در فروشگاه شما از ' . Fmt::number($opens) . ' روز مانده به پایان باز می‌شود؛ با این عدد هدیه به کسی نمی‌رسد.' : null;
    }

    /**
     * How many days before the end a renewal opens («آستانه مجاز تمدید»); 0 while at any time — also where little traffic
     * left opens it earlier.
     *
     * @throws ApiRefusal
     */
    private static function opens(Admin $admin): int
    {
        $settings = Json::part($admin->api->get('/bot/settings'), 'settings');

        return (int) ($settings['renew_window_percent'] ?? 0) === 0 ? (int) ($settings['renew_window_days'] ?? 0) : 0;
    }

    /** A new one is made once, under the key its draft keeps for these very values. */
    protected function store(Admin $admin, int $id, array $body): array
    {
        $draft = $this->draft($admin);
        try {
            $answer = $id === 0
                ? $admin->api->post(Gifts::ENDPOINT, $body, Customer::onceKey($draft, $body))
                : $admin->api->put(Gifts::ENDPOINT . "/{$id}", $body);
        } catch (ApiRefusal $refusal) {
            throw OfferGifts::refused($refusal, Json::rows($draft, 'items'));
        }

        return Json::part($answer, 'offer');
    }

    protected function done(Admin $admin, array $row, bool $created): View
    {
        $admin->notice($created ? '✅ هدیه ساخته شد' : '✅ هدیه ذخیره شد');

        return $admin->open(GiftOfferScreen::ID, 'show', [(int) ($row['id'] ?? 0)]);
    }

    /**
     * A gift's fields that a ready start does not set.
     *
     * @return array<string, mixed>
     */
    private static function gift(): array
    {
        return ['id' => null, 'kind' => GiftKind::Days->value, 'amount' => null, 'percent' => false, 'max_amount' => null, 'plan' => null, 'code_days' => null, 'code_for_friend' => false, 'weight' => 1];
    }
}
