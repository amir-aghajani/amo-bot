<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts;

use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Services\GiftOffers;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Marketing\Form\FormScreen;
use App\Modules\Telegram\Admin\Sections\Marketing\Form\Step;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Services\WalletSettings;
use App\Support\Money;
use App\Support\Traffic;
use App\Support\Validation;

/**
 * «➕ افزودن هدیه» / «✏️ ویرایش» of one gift of an offer (the panel's gift card): what it gives, then that kind's own
 * fields — a sum or a percent where a kind takes both, the plan of a free service, a code's days and whom it is for —, each
 * kind's apart, so going from one to another loses nothing typed; in a lucky box its weight, with the chance each comes to.
 * Saved into the offer it is of (OfferGifts): a saved one's whole form, sent at once with the others as they are, or the
 * open form's draft.
 *
 * Actions: FormScreen's, but `new` (offer: 0 for the open form's) and `edit` (offer, key).
 */
final class GiftItemForm extends FormScreen
{
    public const ID = 'goif';

    /** Whom a code is for. */
    public const FOR = ['self' => 'خود خریدار', 'friend' => 'یک دوست'];

    /** What a percent is worked out on for an example, as the panel's form does: a plan's gigabytes, a payment. */
    private const EXAMPLE_GB = 50;
    private const EXAMPLE_TOMAN = 100_000;

    /** The fields each kind that takes a sum or a percent keeps them in: [the way, the sum, the percent, its ceiling]. */
    private const WAYS = [
        'traffic' => ['traffic_way', 'traffic', 'traffic_percent', null],
        'wallet' => ['wallet_way', 'wallet', 'wallet_percent', 'wallet_max'],
        'code' => ['code_way', 'code', 'code_percent', 'code_max'],
    ];

    public function act(Admin $admin, string $action, array $args): View
    {
        if ($action !== 'new' && $action !== 'edit') {
            return parent::act($admin, $action, $args);
        }
        $offer = self::id($args);
        $gifts = OfferGifts::at($admin, $offer);
        $key = $action === 'edit' ? $args[1] ?? '' : '';
        $place = $key === '' ? null : $gifts?->place($key);
        if ($gifts === null || ($action === 'edit' && $place === null)) {
            return $admin->open(...OfferGifts::home($offer));
        }

        $others = $gifts->all();
        $gift = $place === null ? null : $others[$place];
        if ($place !== null) {
            unset($others[$place]);
        }
        $draft = ['mode' => $gifts->mode(), 'rest' => Gifts::weights(array_values($others))] + self::fields($gift);

        // Any number but 0 for one that is there already: which gift it is, its offer and key say.
        return $this->begin($admin, $gift === null ? 0 : 1, $draft, $gift === null, ['offer' => $offer, 'key' => $key, 'name' => $gifts->name(), 'since' => $gifts->savedAt()]);
    }

    /** A new one is added to its offer — at once to a saved one, else to the open form's —: nothing is made of it alone. */
    protected function making(): array
    {
        return ['همه را یک بار ببینید؛ هر کدام را می‌شود عوض کرد، بعد اضافه کنید.', '✔️ افزودن'];
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(int $id, array $draft): string
    {
        return $id === 0 ? Words::add('هدیه') : Words::EDIT . ' هدیه';
    }

    protected function path(): array
    {
        $name = (string) ($this->here?->state(self::ID)['name'] ?? '');

        return [...Marketing::in(Marketing::PURCHASE_GIFTS), ...($name !== '' ? [$name] : [])];
    }

    protected function steps(Admin $admin): array
    {
        $kinds = [];
        foreach (GiftKind::cases() as $kind) {
            $kinds[$kind->value] = $kind->label();
        }
        $only = static fn(GiftKind $kind): array => [$kind->value];
        $most = WalletSettings::TOPUP_MAX;

        return [
            Step::choice('kind', 'چه چیزی', $kinds)->asks('چه چیزی هدیه بدهد؟'),

            Step::count('days', 'تعداد روز', 'روز', 'روی زمان همان دوره می‌آید؛ به پلن بدون پایان داده نمی‌شود.')->asks('چند روز اضافه بدهد؟')->as('amount')
                ->range(1, GiftOffers::DAYS_MAX)->quick('۱', 1)->quick('۳', 3)->quick('۷', 7)->when('kind', $only(GiftKind::Days)),

            Step::choice('traffic_way', 'چطور حساب شود', ['fixed' => 'گیگابایت', 'percent' => 'درصد حجم پلن'])->asks('حجم هدیه چطور حساب شود؟')->as('percent')->when('kind', $only(GiftKind::Traffic)),
            Step::gigabytes('traffic', 'حجم', 'روی حجم همان دوره می‌آید؛ به پلن نامحدود داده نمی‌شود.')->asks('چند گیگابایت اضافه بدهد؟')->example('۵')->as('amount')
                ->range(0, GiftOffers::TRAFFIC_MAX)->when('kind', $only(GiftKind::Traffic))->when('traffic_way', ['fixed']),
            Step::percent('traffic_percent', 'درصد حجم پلن', 'به پلن نامحدود داده نمی‌شود.')->asks('چند درصد حجم پلن را اضافه بدهد؟')->as('amount')
                ->says(static fn(mixed $percent): ?string => is_int($percent) ? Fmt::percent($percent) . ' · برای پلن ' . Fmt::number(self::EXAMPLE_GB) . ' گیگابایتی یعنی ' . Fmt::quota(Traffic::bytesOfGb(round(self::EXAMPLE_GB * $percent / 100, 2))) . ' بیشتر' : null)
                ->range(1, GiftOffers::TRAFFIC_PERCENT_MAX)->quick('۱۰٪', 10)->quick('۲۰٪', 20)->quick('۵۰٪', 50)->when('kind', $only(GiftKind::Traffic))->when('traffic_way', ['percent']),

            Step::count('devices', 'تعداد کاربر', 'کاربر', 'به پلنی که محدودیت کاربر ندارد داده نمی‌شود.')->asks('چند کاربر اضافه بدهد؟')->as('amount')
                ->range(1, GiftOffers::DEVICES_MAX)->quick('۱', 1)->quick('۲', 2)->when('kind', $only(GiftKind::Devices)),

            Step::choice('wallet_way', 'چطور حساب شود', ['fixed' => 'مبلغ ثابت', 'percent' => 'درصد پرداختی'])->asks('شارژ کیف پول چطور حساب شود؟')->as('percent')->when('kind', $only(GiftKind::Wallet)),
            Step::money('wallet', 'مبلغ شارژ', 'بعد از تحویل به کیف پول مشتری می‌رود؛ از مبلغی که پرداخته بیشتر نمی‌شود.')->asks('چه مبلغی به کیف پولش برود؟')->example('۲۰۰۰۰')->as('amount')
                ->range(Reward::WALLET_MIN, $most)->when('kind', $only(GiftKind::Wallet))->when('wallet_way', ['fixed']),
            Step::percent('wallet_percent', 'درصد پرداختی', 'از مبلغی که بعد از تخفیف‌ها پرداخت می‌شود.')->asks('چند درصد مبلغ پرداختی به کیف پولش برگردد؟')->as('amount')
                ->says(static fn(mixed $percent): ?string => is_int($percent) ? Fmt::percent($percent) . ' · از هر ' . Fmt::money(self::EXAMPLE_TOMAN) . ' پرداختی، ' . Fmt::money(Money::percentOf((string) self::EXAMPLE_TOMAN, $percent)) : null)
                ->range(Validation::PERCENT_MIN, Validation::PERCENT_MAX)->quick('۵٪', 5)->quick('۱۰٪', 10)->when('kind', $only(GiftKind::Wallet))->when('wallet_way', ['percent']),
            Step::money('wallet_max', 'سقف مبلغ', 'رد شدن یعنی بدون سقف.')->asks('حداکثر چه مبلغی؟')->example('۵۰۰۰۰')->optional('بدون سقف')->as('max_amount')
                ->range(Reward::WALLET_MIN, $most)->when('kind', $only(GiftKind::Wallet))->when('wallet_way', ['percent']),

            Step::choice('plan_id', 'پلن سرویس هدیه', fn(): array => Marketing::giftPlans($admin, $this->draft($admin)['plan_id'] ?? null), 'سرویسی جدا و رایگان، بعد از تحویل سفارش. پلن غیرفعال را هم می‌توانید انتخاب کنید؛ مثلا یک پلن کوچک که فقط برای هدیه ساخته‌اید.')
                ->asks('سرویس رایگان از کدام پلن؟')->when('kind', $only(GiftKind::Service)),

            Step::choice('code_way', 'چطور حساب شود', ['percent' => 'درصدی', 'fixed' => 'مبلغ ثابت'])->asks('کد چطور تخفیف بدهد؟')->as('percent')->when('kind', $only(GiftKind::Code)),
            Step::percent('code_percent', 'درصد تخفیف', 'از سفارشی که کد روی آن می‌آید کم می‌شود.')->asks('کد چند درصد تخفیف بدهد؟')->as('amount')
                ->range(Validation::PERCENT_MIN, Validation::PERCENT_MAX)->quick('۱۰٪', 10)->quick('۲۰٪', 20)->quick('۳۰٪', 30)->when('kind', $only(GiftKind::Code))->when('code_way', ['percent']),
            Step::money('code_max', 'سقف مبلغ', 'رد شدن یعنی بدون سقف.')->asks('حداکثر چه مبلغی کم شود؟')->example('۵۰۰۰۰')->optional('بدون سقف')->as('max_amount')
                ->range(GiftOffers::CODE_MIN, Money::AMOUNT_MAX)->when('kind', $only(GiftKind::Code))->when('code_way', ['percent']),
            Step::money('code', 'مبلغ تخفیف', 'از سفارشی که کد روی آن می‌آید کم می‌شود.')->asks('کد چه مبلغی کم کند؟')->example('۲۰۰۰۰')->as('amount')
                ->range(GiftOffers::CODE_MIN, Money::AMOUNT_MAX)->when('kind', $only(GiftKind::Code))->when('code_way', ['fixed']),
            Step::count('code_days', 'اعتبار کد', 'روز', 'از روزی که داده می‌شود؛ مشتری تاریخ پایانش را می‌بیند.')->asks('کد چند روز اعتبار داشته باشد؟')
                ->range(1, GiftOffers::CODE_DAYS_MAX)->quick('۷', 7)->quick('۳۰', 30)->quick('۹۰', 90)->when('kind', $only(GiftKind::Code)),
            Step::choice('code_for', 'کد برای چه کسی', self::FOR, "• خود خریدار: فقط خود خریدار، برای سفارش بعدی‌اش.\n• یک دوست: خریدار آن را به دوستی می‌دهد که هنوز خرید نکرده است؛ خودش نمی‌تواند از آن استفاده کند.")
                ->asks('کد برای چه کسی باشد؟')->as('code_for_friend')->when('kind', $only(GiftKind::Code)),

            $this->weight($admin),
        ];
    }

    /** A lucky box's: the weight, with the chance each comes to among the box's other gifts. */
    private function weight(Admin $admin): Step
    {
        $rest = (int) ($this->draft($admin)['rest'] ?? 0);
        $step = Step::count('weight', 'وزن در قرعه', '', 'عددی از ۱ تا ' . Fmt::number(GiftOffers::WEIGHT_MAX) . '؛ هر چه عدد بزرگ‌تر، شانس بیشتر: عدد ۲ دو برابر عدد ۱ شانس دارد.' . ($rest > 0 ? ' وزن بقیه هدیه‌ها روی هم ' . Fmt::number($rest) . ' است.' : ''))
            ->asks('وزن این هدیه در قرعه چقدر باشد؟')->range(1, GiftOffers::WEIGHT_MAX)->when('mode', [GiftMode::Random->value])
            ->says(static fn(mixed $weight): ?string => is_int($weight) ? Fmt::number($weight) . ' · ' . Fmt::e(Gifts::chance($weight, $rest)) : null);
        foreach ([1, 5, 10] as $weight) {
            $step->quick(Fmt::number($weight) . ($rest > 0 ? ' · ' . Gifts::chance($weight, $rest) : ''), $weight);
        }

        return $step;
    }

    protected function blank(Admin $admin): array
    {
        return self::fields(null);
    }

    /**
     * A gift as the form's draft keeps it: each kind's amounts under fields of their own, those of the kinds it is not at
     * their defaults.
     *
     * @param array<string, mixed>|null $gift
     * @return array<string, mixed>
     */
    private static function fields(?array $gift): array
    {
        $fields = [
            'kind' => GiftKind::Days->value,
            'days' => null,
            'traffic_way' => 'fixed', 'traffic' => null, 'traffic_percent' => null,
            'devices' => null,
            'wallet_way' => 'fixed', 'wallet' => null, 'wallet_percent' => null, 'wallet_max' => null,
            'plan_id' => null,
            'code_way' => 'percent', 'code' => null, 'code_percent' => null, 'code_max' => null, 'code_days' => 30, 'code_for' => 'self',
            'weight' => 1,
        ];
        if ($gift === null) {
            return $fields;
        }
        $kind = (string) ($gift['kind'] ?? '');
        $amount = is_numeric($gift['amount'] ?? null) ? (string) $gift['amount'] : null;
        $fields['kind'] = $kind;
        $fields['weight'] = max(1, (int) ($gift['weight'] ?? 1));
        if (isset(self::WAYS[$kind])) {
            [$way, $fixed, $percent, $ceiling] = self::WAYS[$kind];
            $share = (bool) ($gift['percent'] ?? false);
            $fields[$way] = $share ? 'percent' : 'fixed';
            // Gigabytes as they are typed («2.5»); Toman and a percent whole.
            $fields[$share ? $percent : $fixed] = match (true) {
                $amount === null => null,
                !$share && $kind === GiftKind::Traffic->value => Marketing::trim($amount),
                default => (int) $amount,
            };
            if ($ceiling !== null && is_numeric($gift['max_amount'] ?? null)) {
                $fields[$ceiling] = (int) $gift['max_amount'];
            }
        } elseif (array_key_exists($kind, $fields)) {
            $fields[$kind] = $amount === null ? null : (int) $amount;
        }
        if ($kind === GiftKind::Service->value) {
            $fields['plan_id'] = is_int($gift['plan']['id'] ?? null) ? $gift['plan']['id'] : null;
        }
        if ($kind === GiftKind::Code->value) {
            $fields['code_days'] = is_int($gift['code_days'] ?? null) ? $gift['code_days'] : null;
            $fields['code_for'] = (bool) ($gift['code_for_friend'] ?? false) ? 'friend' : 'self';
        }

        return $fields;
    }

    /** Back to the gift, or — of a new one — to the offer it is for (its form's gifts). */
    protected function back(int $id): array
    {
        $state = $this->here?->state(self::ID) ?? [];
        $offer = (int) ($state['offer'] ?? 0);

        return $id === 0 ? OfferGifts::home($offer) : [GiftItemScreen::ID, 'show', [$offer, (string) ($state['key'] ?? '')]];
    }

    /** The gift as the offer keeps it: only what its kind has. */
    protected function body(array $draft): array
    {
        $kind = (string) ($draft['kind'] ?? '');
        [$way, $fixed, $percent, $ceiling] = self::WAYS[$kind] ?? [null, $kind, null, null];
        $share = $way !== null && ($draft[$way] ?? null) === 'percent';
        $amount = $kind === GiftKind::Service->value ? null : $draft[$share ? $percent : $fixed] ?? null;
        $plan = $draft['plan_id'] ?? null;
        $code = $kind === GiftKind::Code->value;

        return [
            'kind' => $kind,
            'amount' => is_scalar($amount) ? (string) $amount : null,
            'percent' => $share,
            'max_amount' => $share && $ceiling !== null ? $draft[$ceiling] ?? null : null,
            'plan' => $kind === GiftKind::Service->value && is_int($plan) ? ['id' => $plan] : null,
            'code_days' => $code ? $draft['code_days'] ?? null : null,
            'code_for_friend' => $code && ($draft['code_for'] ?? null) === 'friend',
            'weight' => $draft['weight'] ?? 1,
        ];
    }

    /**
     * Into the offer it is of, the others as they are: in its place, or — a new one — last.
     *
     * @return array{offer: int}
     */
    protected function store(Admin $admin, int $id, array $body): array
    {
        if ($body['kind'] !== GiftKind::Service->value && $body['amount'] === null) {
            throw ApiRefusal::typed('amount', 'مقدار این هدیه را بنویسید.');
        }
        $state = $admin->state(self::ID);
        $offer = (int) ($state['offer'] ?? 0);
        $gifts = OfferGifts::at($admin, $offer);
        $place = $id === 0 ? null : $gifts?->place((string) ($state['key'] ?? ''));
        if ($gifts === null || ($id > 0 && $place === null)) {
            throw new ApiRefusal(404, OfferGifts::GONE);
        }
        // A free service whose plan was deleted is kept as it was, its other fields changed — as the API takes it
        // (GiftOffers::readPlan()); any other names its plan.
        $was = $place === null ? [] : $gifts->all()[$place];
        $planGone = ($was['kind'] ?? null) === GiftKind::Service->value && !is_array($was['plan'] ?? null);
        if ($body['kind'] === GiftKind::Service->value && $body['plan'] === null && !$planGone) {
            throw ApiRefusal::typed('plan_id', 'پلنی را انتخاب کنید که سرویسش هدیه داده می‌شود.');
        }
        if (is_array($body['plan'])) {
            $plan = Marketing::one($admin, '/plans', 'plans', $body['plan']['id']);
            $body['plan']['name'] = (string) ($plan['name'] ?? '');
        }

        $all = $gifts->all();
        $place ??= count($all);
        $all[$place] = $body + ['id' => $all[$place]['id'] ?? null, 'key' => $all[$place]['key'] ?? $gifts->fresh()];
        $gifts->keep($admin, array_values($all), $place, is_string($state['since'] ?? null) ? $state['since'] : null);

        return ['offer' => $offer];
    }

    protected function done(Admin $admin, array $row, bool $created): View
    {
        $admin->notice($created ? '✅ هدیه اضافه شد' : '✅ هدیه عوض شد');

        return $admin->open(...OfferGifts::home((int) ($row['offer'] ?? 0)));
    }
}
