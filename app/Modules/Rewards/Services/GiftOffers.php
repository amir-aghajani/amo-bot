<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Core\Database\KeyedRequest;
use App\Core\Database\KeyedRequests;
use App\Core\Database\OpenedRow;
use App\Core\Database\Page;
use App\Core\Database\PageRequest;
use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Discounts\Enums\CodeState;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Discounts\Services\DiscountForm;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Forms\PrizePlan;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Support\GiftUses;
use App\Modules\Users\Services\WalletSettings;
use App\Support\Input;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Text;
use App\Support\Traffic;
use App\Support\Unit;
use App\Support\Validation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The shop's gifts that come with a purchase or a renewal («هدیه همراه خرید») as the panels and the bot's admins keep
 * them: each offer with its gifts in the owner's order, how many orders took it, and what of it reaches nobody or costs
 * more than it looks (GiftWarnings). An order keeps what it was promised: changing or deleting an offer changes none.
 */
final readonly class GiftOffers
{
    public const NAME_MAX = 64;
    /** The most gifts one offer holds. */
    public const ITEMS_MAX = 10;
    public const EARLY_DAYS_MAX = 365;
    public const DAYS_MAX = 365;
    /** GB. */
    public const TRAFFIC_MAX = 10_000;
    /** Of the plan's own traffic. */
    public const TRAFFIC_PERCENT_MAX = 500;
    public const DEVICES_MAX = 100;
    public const CODE_DAYS_MAX = 365;
    /** The least Toman a discount code takes off, and the least a percent's ceiling may be. */
    public const CODE_MIN = 1_000;
    public const WEIGHT_MAX = 1_000;

    private const NO_MOMENT = 'دست‌کم یکی از «خرید» و «تمدید» را انتخاب کنید.';
    private const FIRST_IS_NO_RENEWAL = 'تمدید خرید اول نیست؛ «فقط خرید اول» را با «تمدید» روشن نکنید.';
    private const NO_ITEM = 'دست‌کم یک هدیه اضافه کنید.';
    private const NO_KIND = 'نوع هدیه را انتخاب کنید.';
    private const NOT_ITS_ITEM = 'این مورد دیگر در این هدیه نیست؛ هدیه را ببندید و از نو باز کنید.';

    public function __construct(
        private GiftWarnings $warnings,
        private KeyedRequests $requests,
    ) {}

    /**
     * The shop's offers, newest first: those whose name has the search's words, in the state asked for (`state`, a
     * CodeState). Unpaged, as sales are: a plan's own form reads which of them reach it.
     *
     * @return list<array<string, mixed>>
     */
    public function list(PageRequest $list): array
    {
        $query = GiftOffer::query()->with('items.plan')->orderByDesc('id');
        $list->search($query, static function (Builder $query, string $term): void {
            Page::whereContains($query, 'name', $term);
        });
        $offers = $this->presentAll($query->get());
        $state = $list->enum('state', CodeState::class);

        return $state === null ? $offers : array_values(array_filter($offers, static fn(array $offer): bool => $offer['state'] === $state->value));
    }

    /**
     * Makes an offer. Under the request's Idempotency-Key `$key`, when it sent one, the same offer asked again is the one
     * the key made, as it is now: two of one offer would give every order its gifts twice.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException every refusal at once, a gift's under `items.<its place>.<field>`
     * @throws KeyReusedException 422 on `idempotency_key`: the key was another request's
     * @throws ModelNotFoundException 404: the offer the key made was deleted since
     */
    public function create(array $input, ?string $key = null): GiftOffer
    {
        [$fields, $items] = self::read(new GiftOffer(), $input, new Collection());
        $request = KeyedRequest::of($key, CurrentBot::forNewRow(), 'gift offer', ['offer' => json_encode([$fields, $items], JSON_THROW_ON_ERROR)]);
        $offer = null;
        $earlier = $this->requests->record($request, static function () use ($fields, $items, &$offer): int {
            // A new one each try: after a deadlock's rollback the last is in memory still, as if it were saved.
            $offer = self::write(new GiftOffer(), $fields, $items, new Collection());

            return $offer->id;
        });

        return $offer ?? GiftOffer::query()->findOrFail((int) $earlier);
    }

    /**
     * The offer as the form has it now: its gifts matched by their ids — kept as they are, changed, added, and those left
     * out removed —, so an order's gift and the report still know the gift they came from. Under the offer's lock, on the
     * offer as the form was opened (OpenedRow): two saves never mix their gifts, nor undo one another. What stood already
     * and was not touched is never refused, whatever became of it: a free service whose plan is gone, plans and categories
     * all deleted — the offer's warnings say what reaches nobody.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException on `updated_at` alone, the offer changed since; else every refusal at once, a gift's
     *                             under `items.<its place>.<field>`
     */
    public function update(GiftOffer $offer, array $input): GiftOffer
    {
        return OpenedRow::save($offer, $input, static function () use ($offer, $input): GiftOffer {
            $kept = $offer->items()->get()->keyBy('id');
            [$fields, $items] = self::read($offer, $input, $kept);

            return self::write($offer, $fields, $items, $kept);
        });
    }

    public function setEnabled(GiftOffer $offer, bool $enabled): GiftOffer
    {
        if ($offer->enabled !== $enabled) {
            $offer->update(['enabled' => $enabled]);
        }

        return $offer;
    }

    /**
     * Deletes the offer and its gifts, whether orders took it or not: each keeps what it was promised, in its own words.
     *
     * @return int How many orders took it (GiftUses::counts())
     */
    public function delete(GiftOffer $offer): int
    {
        $uses = GiftUses::counts([$offer->id])[$offer->id] ?? 0;
        $offer->delete();

        return $uses;
    }

    /** @return array<string, mixed> One offer as the panels show it. */
    public function present(GiftOffer $offer): array
    {
        return $this->presentAll(new Collection([$offer->load('items.plan')]))[0];
    }

    /**
     * A gift of an offer in words, as its owner reads it before any order: GiftLine's own words for an amount written out,
     * and a percent as the percent it is — «۱۰٪ حجم اضافه», «شارژ کیف پول به اندازه ۱۰٪ مبلغ پرداختی، تا ۵۰٬۰۰۰
     * تومان» —, since what it comes to is the order's.
     */
    public static function words(GiftItem $item): string
    {
        if ($item->kind === GiftKind::Service && $item->plan === null) {
            return 'سرویس رایگان (پلن آن حذف شده)';
        }
        $percent = Persian::percent((int) $item->amount);

        return match (true) {
            $item->percent && $item->kind === GiftKind::Traffic => "{$percent} حجم اضافه",
            $item->percent && $item->kind === GiftKind::Wallet => "شارژ کیف پول به اندازه {$percent} مبلغ پرداختی" . ($item->max_amount === null ? '' : '، تا ' . Money::format($item->max_amount)),
            default => self::line($item)->words(),
        };
    }

    /** A gift whose amount is written out — or a code, a percent too — as the line an order would keep of it. */
    private static function line(GiftItem $item): GiftLine
    {
        return new GiftLine(
            $item->kind,
            $item->id,
            amount: $item->kind === GiftKind::Traffic || $item->kind === GiftKind::Service ? null : $item->amount,
            bytes: $item->kind === GiftKind::Traffic ? Traffic::bytesOfGb($item->amount ?? 0) : null,
            percent: $item->percent,
            maxAmount: $item->max_amount,
            planId: $item->plan_id,
            planName: $item->plan?->name,
            codeDays: $item->code_days,
            codeForFriend: $item->code_for_friend,
            weight: $item->weight,
        );
    }

    /**
     * Offers as the panels show them, their gifts loaded: the names they name, their uses, and what GiftWarnings needs
     * read once for the whole list.
     *
     * @param Collection<int, GiftOffer> $offers
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $offers): array
    {
        if ($offers->isEmpty()) {
            return [];
        }
        $plans = DiscountForm::names($offers->pluck('plan_ids'), Plan::query());
        $categories = DiscountForm::names($offers->pluck('category_ids'), PlanCategory::query());
        $uses = GiftUses::counts(array_values($offers->map(static fn(GiftOffer $offer): int => $offer->id)->all()));
        $warnings = $this->warnings->of($offers);

        return array_values($offers->map(static fn(GiftOffer $offer): array => [
            'id' => $offer->id,
            'name' => $offer->name,
            'mode' => $offer->mode->value,
            'on_purchase' => $offer->on_purchase,
            'on_renewal' => $offer->on_renewal,
            'early_days' => $offer->early_days,
            'plans' => DiscountForm::named($offer->plan_ids, $plans),
            'categories' => DiscountForm::named($offer->category_ids, $categories),
            'first_purchase_only' => $offer->first_purchase_only,
            'starts_at' => DiscountForm::moment($offer->starts_at),
            'ends_at' => DiscountForm::moment($offer->ends_at),
            'max_uses' => $offer->max_uses,
            'per_user' => $offer->per_user,
            'enabled' => $offer->enabled,
            'state' => self::state($offer, $uses[$offer->id] ?? 0)->value,
            'uses' => $uses[$offer->id] ?? 0,
            'items' => array_values($offer->items->map(self::presentItem(...))->all()),
            'warnings' => $warnings[$offer->id] ?? [],
            'created_at' => $offer->created_at?->toIso8601String(),
            'updated_at' => $offer->updated_at?->toIso8601String(),
        ])->all());
    }

    /** How the offer stands now: its switch and window, or — running, its cap reached — used up. */
    private static function state(GiftOffer $offer, int $uses): CodeState
    {
        $state = $offer->windowState();

        return $state === CodeState::Active && $offer->max_uses !== null && $uses >= $offer->max_uses ? CodeState::UsedUp : $state;
    }

    /** @return array<string, mixed> */
    private static function presentItem(GiftItem $item): array
    {
        return [
            'id' => $item->id,
            'kind' => $item->kind->value,
            'amount' => self::amountText($item),
            'percent' => $item->percent,
            'max_amount' => $item->max_amount,
            'plan' => $item->plan === null ? null : ['id' => $item->plan->id, 'name' => $item->plan->name],
            'code_days' => $item->code_days,
            'code_for_friend' => $item->code_for_friend,
            'weight' => $item->weight,
            'words' => self::words($item),
        ];
    }

    /** The amount as the form reads it back: Toman in full ("20000.00"), any other without its empty decimals ("5", "2.5"). */
    private static function amountText(GiftItem $item): ?string
    {
        if ($item->amount === null) {
            return null;
        }
        $toman = ($item->kind === GiftKind::Wallet || $item->kind === GiftKind::Code) && !$item->percent;

        return $toman ? Money::normalize($item->amount) : rtrim(rtrim($item->amount, '0'), '.');
    }

    /**
     * The whole form as it is read, for the offer as it stands and the gifts it has (`$kept`, by id): the offer's columns,
     * then its gifts (readItems()).
     *
     * @param array<string, mixed> $input
     * @param Collection<int, GiftItem> $kept
     * @return array{array<string, mixed>, list<array{id: int|null, fields: array<string, mixed>}>}
     * @throws ValidationException
     */
    private static function read(GiftOffer $offer, array $input, Collection $kept): array
    {
        $errors = [];
        $fields = self::readOffer($input, $offer, $errors);
        $items = self::readItems($input, $fields['mode'], $kept, $errors);
        ValidationException::ifAny($errors);

        return [$fields, $items];
    }

    /**
     * Writes the offer and its gifts as read() read them, in the caller's transaction.
     *
     * @param array<string, mixed> $fields
     * @param list<array{id: int|null, fields: array<string, mixed>}> $items
     * @param Collection<int, GiftItem> $kept
     */
    private static function write(GiftOffer $offer, array $fields, array $items, Collection $kept): GiftOffer
    {
        // Touched whatever changed: its gifts alone are a save of it too.
        $offer->fill($fields)->touch();
        $left = [];
        foreach ($items as $sort => ['id' => $id, 'fields' => $columns]) {
            $item = $id === null ? new GiftItem(['gift_offer_id' => $offer->id]) : $kept[$id];
            $item->fill($columns + ['sort' => $sort])->save();
            $left[] = $item->id;
        }
        // Only those there are, by id: under MySQL a delete that finds nothing holds up another offer's new gifts.
        $gone = array_values(array_diff($kept->modelKeys(), $left));
        if ($gone !== []) {
            GiftItem::query()->whereKey($gone)->delete();
        }

        return $offer->unsetRelation('items');
    }

    /**
     * The offer's own fields; what does not belong to when it holds (early days without a renewal) is dropped.
     *
     * @param array<string, mixed> $input
     * @param GiftOffer $offer As it stands: a new one, or the one changed
     * @param array<string, list<string>> $errors
     * @return array<string, mixed> With `mode` a GiftMode always: All while the one sent is refused
     */
    private static function readOffer(array $input, GiftOffer $offer, array &$errors): array
    {
        $name = Input::text($input, 'name');
        if (Text::blank($name)) {
            $errors['name'][] = 'نام هدیه را بنویسید؛ مشتری همین نام را می‌بیند.';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'][] = Validation::tooLong('نام', self::NAME_MAX);
        }
        $mode = GiftMode::tryFrom(Input::text($input, 'mode'));
        if ($mode === null) {
            $errors['mode'][] = 'روش دادن هدیه‌ها را انتخاب کنید.';
        }

        $switches = [];
        foreach (['on_purchase', 'on_renewal', 'first_purchase_only', 'enabled'] as $field) {
            if (!Input::isBoolean($input[$field] ?? null)) {
                $errors[$field][] = Validation::NOT_A_SWITCH;
            }
            $switches[$field] = Input::truthy($input[$field] ?? null);
        }
        if (!isset($errors['on_purchase']) && !isset($errors['on_renewal'])) {
            if (!$switches['on_purchase'] && !$switches['on_renewal']) {
                $errors['on_purchase'][] = self::NO_MOMENT;
            }
            if ($switches['first_purchase_only'] && $switches['on_renewal']) {
                $errors['first_purchase_only'][] = self::FIRST_IS_NO_RENEWAL;
            }
        }
        $early = $switches['on_renewal'] ? self::countOrNull($input, 'early_days', self::EARLY_DAYS_MAX, 'تعداد روز مانده را بین 1 تا ' . self::EARLY_DAYS_MAX . ' بنویسید؛ اگر هدیه برای همه تمدیدهاست، «فقط تمدید زودهنگام» را خاموش کنید.', $errors) : null;

        // A list sent empty — of plans or of categories, the other left out or not — is a choice of nothing, never every plan.
        $lists = ['plan_ids' => $input['plan_ids'] ?? null, 'category_ids' => $input['category_ids'] ?? null];
        $nothing = in_array([], $lists, true) && array_filter($lists) === [];
        [$planIds, $categoryIds] = $nothing && self::emptied($offer)
            ? [$offer->plan_ids, $offer->category_ids]
            : DiscountForm::plans($nothing ? ['plan_ids' => [], 'category_ids' => []] : $lists, $errors);
        $window = DiscountForm::window($input, $errors, $offer->ends_at);
        $maxUses = self::countOrNull($input, 'max_uses', DiscountCodes::USES_MAX, '«حداکثر چند سفارش» باید عددی از 1 به بالا باشد؛ خالی یعنی بدون سقف.', $errors);
        $perUser = self::countOrNull($input, 'per_user', DiscountCodes::USES_MAX, '«حداکثر چند بار برای هر مشتری» باید عددی از 1 به بالا باشد؛ خالی یعنی بدون سقف.', $errors);

        return [
            'name' => $name,
            'mode' => $mode ?? GiftMode::All,
            ...$switches,
            'early_days' => $early,
            'plan_ids' => $planIds,
            'category_ids' => $categoryIds,
            ...$window,
            'max_uses' => $maxUses,
            'per_user' => $perUser,
        ];
    }

    /** Whether every plan and category the offer names was deleted since: its form shows none chosen, and that is no choice. */
    private static function emptied(GiftOffer $offer): bool
    {
        return ($offer->plan_ids !== null || $offer->category_ids !== null)
            && !Plan::query()->whereKey($offer->plan_ids ?? [])->exists()
            && !PlanCategory::query()->whereKey($offer->category_ids ?? [])->exists();
    }

    /**
     * The form's gifts in order, each with the id of the gift it changes (null for a new one).
     *
     * @param array<string, mixed> $input
     * @param Collection<int, GiftItem> $kept The offer's gifts now, by id
     * @param array<string, list<string>> $errors
     * @return list<array{id: int|null, fields: array<string, mixed>}>
     */
    private static function readItems(array $input, GiftMode $mode, Collection $kept, array &$errors): array
    {
        $rows = $input['items'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || $rows === []) {
            $errors['items'][] = self::NO_ITEM;

            return [];
        }
        if (count($rows) > self::ITEMS_MAX) {
            $errors['items'][] = 'حداکثر ' . self::ITEMS_MAX . ' هدیه می‌شود اضافه کرد.';

            return [];
        }
        if ($mode !== GiftMode::All && count($rows) < 2) {
            $errors['items'][] = "برای «{$mode->label()}» دست‌کم 2 هدیه لازم است.";
        }

        $items = [];
        $seen = [];
        foreach ($rows as $place => $row) {
            $row = is_array($row) ? $row : [];
            $refused = [];
            $id = null;
            if (($row['id'] ?? null) !== null) {
                $id = Input::integerOf($row['id']);
                if ($id === null || !$kept->has($id) || isset($seen[$id])) {
                    $refused['id'] = self::NOT_ITS_ITEM;
                } else {
                    $seen[$id] = true;
                }
            }
            $items[] = ['id' => $id, 'fields' => self::readItem($row, $mode, $id === null ? null : $kept->get($id), $refused)];
            foreach ($refused as $field => $message) {
                $errors["items.{$place}.{$field}"][] = $message;
            }
        }

        return $items;
    }

    /**
     * One gift's columns. A field that does not belong to its kind — a ceiling without a percent, a plan of anything but a
     * free service, a weight outside a lucky box — is dropped, whatever was sent.
     *
     * @param array<array-key, mixed> $row
     * @param GiftItem|null $was The gift it changes, as it stands
     * @param array<string, string> $refused Its refusals by field
     * @return array<string, mixed>
     */
    private static function readItem(array $row, GiftMode $mode, ?GiftItem $was, array &$refused): array
    {
        $kind = GiftKind::tryFrom(Input::text($row, 'kind'));
        if ($kind === null) {
            $refused['kind'] = self::NO_KIND;

            return [];
        }
        $percent = $kind->takesPercent() && self::switchOf($row, 'percent', $refused);
        $weight = 1;
        if ($mode === GiftMode::Random) {
            $weight = self::wholeWithin($row['weight'] ?? null, self::WEIGHT_MAX);
            if ($weight === null) {
                $refused['weight'] = 'وزن هدیه باید عددی بین 1 تا ' . self::WEIGHT_MAX . ' باشد.';
            }
        }

        return [
            'kind' => $kind,
            'amount' => self::readAmount($row['amount'] ?? null, $kind, $percent, $refused),
            'percent' => $percent,
            'max_amount' => $percent && $kind !== GiftKind::Traffic ? self::readCeiling($row['max_amount'] ?? null, $kind, $refused) : null,
            'plan_id' => $kind === GiftKind::Service ? self::readPlan($row['plan_id'] ?? null, $was, $refused) : null,
            'code_days' => $kind === GiftKind::Code ? self::readCodeDays($row['code_days'] ?? null, $refused) : null,
            'code_for_friend' => $kind === GiftKind::Code && self::switchOf($row, 'code_for_friend', $refused),
            'weight' => $weight ?? 1,
        ];
    }

    /**
     * A gift's amount as it is kept, in its kind's unit; null when refused, and for a free service.
     *
     * @param array<string, string> $refused
     */
    private static function readAmount(mixed $value, GiftKind $kind, bool $percent, array &$refused): ?string
    {
        if ($kind === GiftKind::Service) {
            return null;
        }
        [$amount, $message] = match ($kind) {
            GiftKind::Days => [self::wholeWithin($value, self::DAYS_MAX), 'تعداد روز باید عددی بین 1 تا ' . self::DAYS_MAX . ' باشد.'],
            GiftKind::Devices => [self::wholeWithin($value, self::DEVICES_MAX), 'تعداد کاربر باید عددی بین 1 تا ' . self::DEVICES_MAX . ' باشد.'],
            GiftKind::Traffic => $percent
                ? [self::wholeWithin($value, self::TRAFFIC_PERCENT_MAX), 'درصد حجم باید عددی بین 1 تا ' . self::TRAFFIC_PERCENT_MAX . ' باشد.']
                : [self::gigabytes($value), 'حجم باید عددی بین 0.01 تا ' . self::TRAFFIC_MAX . ' گیگابایت باشد.'],
            GiftKind::Wallet => $percent
                ? [self::wholeWithin($value, Validation::PERCENT_MAX), Validation::percentRange('درصد شارژ')]
                : [self::toman($value, Reward::WALLET_MIN, WalletSettings::TOPUP_MAX), self::between('مبلغ شارژ', Reward::WALLET_MIN, WalletSettings::TOPUP_MAX)],
            GiftKind::Code => $percent
                ? [self::wholeWithin($value, Validation::PERCENT_MAX), Validation::percentRange('درصد تخفیف')]
                : [self::toman($value, self::CODE_MIN, Money::AMOUNT_MAX), self::between('مبلغ تخفیف', self::CODE_MIN, Money::AMOUNT_MAX)],
        };
        if ($amount === null) {
            $refused['amount'] = $message;

            return null;
        }

        return (string) $amount;
    }

    /**
     * The most a percent of what is paid, or a percent code, comes to; null for no ceiling.
     *
     * @param array<string, string> $refused
     */
    private static function readCeiling(mixed $value, GiftKind $kind, array &$refused): ?string
    {
        [$least, $most] = $kind === GiftKind::Wallet ? [Reward::WALLET_MIN, WalletSettings::TOPUP_MAX] : [self::CODE_MIN, Money::AMOUNT_MAX];
        $ceiling = Input::optionalAmountOf($value, $least, $most);
        if ($ceiling === false) {
            $refused['max_amount'] = rtrim(self::between('سقف', $least, $most), '.') . '؛ خالی یعنی بدون سقف.';

            return null;
        }

        return $ceiling;
    }

    /**
     * The plan a free service is of: one that may be given (PrizePlan::refusal()), on sale or not. The plan the gift had
     * already stands, gone or not.
     *
     * @param array<string, string> $refused
     */
    private static function readPlan(mixed $value, ?GiftItem $was, array &$refused): ?int
    {
        $id = Input::integerOf($value);
        if ($was?->kind === GiftKind::Service && ($value === null || $id !== null) && $id === $was->plan_id) {
            return $id;
        }
        if ($id === null || $id < 1) {
            $refused['plan_id'] = 'پلنی را انتخاب کنید که سرویسش هدیه داده می‌شود.';

            return null;
        }
        $message = PrizePlan::refusal($id);
        if ($message !== null) {
            $refused['plan_id'] = $message;

            return null;
        }

        return $id;
    }

    /** @param array<string, string> $refused */
    private static function readCodeDays(mixed $value, array &$refused): ?int
    {
        $days = self::wholeWithin($value, self::CODE_DAYS_MAX);
        if ($days === null) {
            $refused['code_days'] = 'اعتبار کد باید عددی بین 1 تا ' . self::CODE_DAYS_MAX . ' روز باشد.';
        }

        return $days;
    }

    /**
     * A switch that may be left out: off then.
     *
     * @param array<array-key, mixed> $row
     * @param array<string, string> $refused
     */
    private static function switchOf(array $row, string $field, array &$refused): bool
    {
        $value = $row[$field] ?? null;
        if ($value !== null && !Input::isBoolean($value)) {
            $refused[$field] = Validation::NOT_A_SWITCH;
        }

        return Input::truthy($value);
    }

    /**
     * A count from 1 to `$most`, or null when blank or left out.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function countOrNull(array $input, string $field, int $most, string $message, array &$errors): ?int
    {
        $value = $input[$field] ?? null;
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        $count = self::wholeWithin($value, $most);
        if ($count === null) {
            $errors[$field][] = $message;
        }

        return $count;
    }

    /** A whole number from 1 to `$most`; null for anything else. */
    private static function wholeWithin(mixed $value, int $most): ?int
    {
        $whole = Input::wholeOf($value);

        return $whole !== null && $whole >= 1 && $whole <= $most ? $whole : null;
    }

    /** GB with up to two decimals, above 0 and up to TRAFFIC_MAX; null for anything else. */
    private static function gigabytes(mixed $value): ?string
    {
        $gigabytes = Input::decimalOf($value);

        return $gigabytes !== null && (float) $gigabytes > 0 && (float) $gigabytes <= self::TRAFFIC_MAX ? $gigabytes : null;
    }

    /** Whole Toman within the bounds, as Money keeps it; null for anything else. */
    private static function toman(mixed $value, int $least, int $most): ?string
    {
        $amount = Input::amountOf($value, Unit::Toman);

        return $amount !== null && $amount >= $least && $amount <= $most ? Money::normalize($amount) : null;
    }

    private static function between(string $label, int $least, int $most): string
    {
        return sprintf('%s باید بین %s تا %s باشد.', $label, Money::format($least), Money::format($most));
    }
}
