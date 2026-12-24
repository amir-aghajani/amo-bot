<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\FieldRefused;
use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Deposits\Services\Deposits;
use App\Modules\Payments\Deposits\Services\DepositSettings;
use App\Modules\Payments\Drivers\Manual\CardNumber;
use App\Modules\Payments\DTO\CardSum;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletSettings;
use App\Support\Input;
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Text;
use App\Support\Validation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The cards of a card-to-card method (PaymentCard): kept by the method's form as one list (`cards`), and one picked at
 * random for each payment among the enabled ones whose daily cap leaves room for its amount — what came to a card today,
 * on the shop's clock, being its payments made today that are paid, refunded or still open. A payment keeps the card it
 * was shown. A card-to-card top-up is also made a few Toman larger at random (WalletSettings::uniqueMax()), so no two
 * open payments to one card ask the same sum and a receipt is told apart at a glance — never past the method's
 * `max_amount` (extra()); its card is picked with room for the most it may ask.
 *
 * A card may be limited to customer groups (payment_card_groups; none: everyone): a customer in one of its groups is shown
 * one of their groups' cards, and one of the cards for everyone only when none of those has room (all full or off);
 * nobody outside a card's groups is ever shown it — a visitor, the cards for everyone alone. A card's groups are read
 * from its rows there as they are (visible()): one in any group is never a card for everyone. Groups changed later move
 * no open payment.
 *
 * While the shop takes card payments in support's private chat (toSupport()), no card is picked: a payment is shown none
 * (payments.card_id null — "sent to support's chat" wherever it is shown), takes no card's room, and the method is
 * offered whatever its cards' switches and caps. A top-up still asks its few Toman more (listening to the bank SMS, any
 * order: below), a sum no other open payment of the method shown no card asks: support tells the receipts sent to their
 * chat apart by it. Shown a card later, it keeps that sum unless another payment asks it — then it is given a fresh one.
 *
 * While the shop listens to its bank SMS («تایید خودکار واریز», Deposits\Services\DepositSettings), every card payment —
 * a purchase, a renewal, an extra as much as a top-up — asks 1 to VERIFIED_EXTRA_MAX Toman more, a sum no other card
 * payment of the shop may still be paid at asks (whatever its method or card: takenWhileListening()): the SMS's sum then
 * names one payment (Deposits). Should none be left, it asks the amount itself — marked as sharing its sum when another
 * payment asks that too, which no SMS then approves (amountFor()). The few Toman are part of what the customer paid: a
 * top-up credits them, a refund gives them back.
 */
final class PaymentCards
{
    /** The most cards a method keeps. */
    public const MOST = 20;

    /** The most Toman a card payment asks above its order while the shop listens to its bank SMS. */
    public const VERIFIED_EXTRA_MAX = 999;

    private const HOLDER_MAX = 100;
    private const BANK_MAX = 60;

    /** The payments that count against a card's day: the money that came, or may still come, to it. */
    private const TAKEN = [PaymentStatus::Pending, PaymentStatus::AwaitingReview, PaymentStatus::Paid, PaymentStatus::Refunded];

    public function __construct(
        private readonly WalletSettings $wallet,
        private readonly PaymentSettings $settings,
        private readonly DepositSettings $deposits,
    ) {}

    /**
     * Whether a new card payment is shown no card: the shop takes card payments in support's private chat now
     * (PaymentSettings::sendsToSupport()), where support gives the customer one.
     */
    public function toSupport(): bool
    {
        return $this->settings->sendsToSupport();
    }

    /**
     * Whether the method takes a `$type` order of `$amount` now: an enabled card of it `$customer` may be shown (visible())
     * has room for it today (the few Toman amountFor() may add counted, most()) — or `$customer` holds a payment of it
     * shown a card, waiting for its transfer, on an open order of that kind and amount: asking again shows them that
     * payment again, its card switched off or full since or not (PaymentService reuses the order and its payment), and
     * takes no more room. For any amount (null), such a card, or such a payment of any amount. While the shop takes card
     * payments in support's private chat (toSupport()), any: no card is picked.
     */
    public function offers(PaymentMethod $method, OrderType $type, ?string $amount, ?User $customer): bool
    {
        if ($this->toSupport()) {
            return true;
        }
        $amount = $amount === null ? null : Money::normalize($amount);
        if ($customer !== null && self::holds($method, $customer, $type, $amount)) {
            return true;
        }
        $cards = array_merge(...self::visible($method, $customer));

        return $amount === null ? $cards !== [] : self::withRoom($cards, $this->most($method, $type, $amount)) !== [];
    }

    /**
     * A card for `$customer`'s new payment of a `$type` order of `$amount`: one at random among the method's enabled cards
     * of a group they are in with room for it (the few Toman amountFor() may add counted, most()) — none of those having
     * room, among its cards for everyone with room (visible()); null when none has. Inside the caller's transaction the
     * cards and their groups are locked as they are read, and what they took read as it stands (a locking read): of two
     * payments at once, the second waits for the first and is held to what it took.
     */
    public function pick(PaymentMethod $method, OrderType $type, string $amount, ?User $customer): ?PaymentCard
    {
        [$theirs, $everyone] = self::visible($method, $customer, lock: true);
        $room = self::withRoom([...$theirs, ...$everyone], $this->most($method, $type, $amount), lock: true);
        $ids = array_map(static fn(PaymentCard $card): int => $card->id, $theirs);
        $cards = array_values(array_filter($room, static fn(PaymentCard $card): bool => in_array($card->id, $ids, true)));
        if ($cards === []) {
            $cards = array_values(array_filter($room, static fn(PaymentCard $card): bool => !in_array($card->id, $ids, true)));
        }

        return $cards === [] ? null : $cards[random_int(0, count($cards) - 1)];
    }

    /**
     * What a new payment of the method shown `$card` asks for a `$type` order of `$amount`: the amount itself — or, for a
     * top-up (while the shop listens to its bank SMS, any order), the amount and 1 to extra() Toman more at random, a sum
     * no other open payment to the card asks. Listening, a sum takenWhileListening() leaves free; shown no card
     * (toSupport()), one no other open payment of the method shown none asks. `$keeping`: the payment shown no card that
     * is shown `$card` now — it keeps its sum, unless another payment asks it too. In the caller's transaction, after
     * pick(): those payments are read as they stand — the method's row locked first (every card method's of the shop, in
     * one order, while listening), so of two payments at once the second waits for the first's sum.
     *
     * Should every such sum be asked (listening: about a thousand checkouts at one price within the SMS's three days —
     * abandoned ones count, a late SMS may still name them), it asks the amount itself; and when that one is asked too, it
     * shares its sum (CardSum::$shared): no SMS approves it by itself — the SMS of a payment gone may not approve another —,
     * and the customer is asked for the receipt (DepositSettings::approvesItself()). Never a sum handed out as if it were
     * its own.
     */
    public function amountFor(PaymentMethod $method, ?PaymentCard $card, OrderType $type, string $amount, ?Payment $keeping = null): CardSum
    {
        $most = $this->extra($method, $type, $amount);
        $listening = $this->deposits->enabled();
        if ($most <= 0 && !$listening) {
            return new CardSum(Money::normalize($keeping->amount ?? $amount), $keeping !== null && $keeping->sharesSum());
        }

        if ($listening) {
            PaymentMethod::query()->where('driver', $method->driver)->orderBy('id')->lockForUpdate()->get();
        } elseif ($card === null) {
            PaymentMethod::query()->whereKey($method->id)->lockForUpdate()->first();
        }
        $waiting = [PaymentStatus::Pending->value, PaymentStatus::AwaitingReview->value];
        $open = match (true) {
            $listening => self::takenWhileListening($method->driver),
            $card === null => $method->payments()->whereNull('card_id')->whereIn('status', $waiting),
            default => $card->payments()->whereIn('status', $waiting),
        };
        if ($keeping !== null) {
            $open->whereKeyNot($keeping->id);
        }
        $asked = array_flip($open->lockForUpdate()->pluck('amount')->map(static fn(mixed $sum): string => Money::normalize((string) $sum))->all());
        if ($keeping !== null && !isset($asked[Money::normalize($keeping->amount)])) {
            return new CardSum(Money::normalize($keeping->amount), $keeping->sharesSum());
        }
        $free = $most <= 0 ? [] : array_values(array_filter(range(1, $most), static fn(int $extra): bool => !isset($asked[Money::add($amount, $extra)])));
        if ($free !== []) {
            return new CardSum(Money::add($amount, $free[random_int(0, count($free) - 1)]));
        }
        // None of its own left: the amount itself, shared when another payment asks it too.
        $plain = Money::normalize($amount);

        return new CardSum($plain, shared: isset($asked[$plain]));
    }

    /**
     * The cards of `$methods` for their rows, each with its groups (in the groups' order; none: everyone), what it took
     * today and its payments counted — read for every method at once: the methods screen lists them all.
     *
     * @param list<PaymentMethod> $methods
     * @return array<int, list<array{id: int, number: string, holder: string, bank: string|null, summary: string, enabled: bool, daily_cap: string|null, groups: list<array{id: int, name: string}>, today: string, payments: int}>> By method id, in their order; a method without cards left out
     */
    public function present(array $methods): array
    {
        if ($methods === []) {
            return [];
        }
        $cards = PaymentCard::query()->whereIn('payment_method_id', array_map(static fn(PaymentMethod $method): int => $method->id, $methods))
            ->with(['groups' => static fn(Relation $groups) => $groups->orderBy('customer_groups.sort')->orderBy('customer_groups.id')])
            ->withCount(self::counted())->orderBy('sort')->orderBy('id')->get()->all();
        $today = self::takenToday(array_map(static fn(PaymentCard $card): int => $card->id, $cards));

        $rows = [];
        foreach ($cards as $card) {
            $rows[$card->payment_method_id][] = [
                'id' => $card->id,
                'number' => $card->number,
                'holder' => $card->holder,
                'bank' => $card->bank,
                'summary' => $card->summary(),
                'enabled' => $card->enabled,
                'daily_cap' => $card->daily_cap,
                'groups' => array_values($card->groups->map(static fn(CustomerGroup $group): array => ['id' => $group->id, 'name' => $group->name])->all()),
                'today' => $today[$card->id] ?? Money::normalize(0),
                'payments' => (int) $card->getAttribute('payments_count'),
            ];
        }

        return $rows;
    }

    /**
     * The method form's `cards` as it would leave them, every refusal under `cards` at once: one to MOST rows, each a
     * card's number (16 digits passing the Luhn check, as CardNumber reads one), its holder, its bank (optional), its
     * switch (on when left out), its daily cap (blank: none) and its customer groups (`group_ids`: the shop's, each once;
     * empty: everyone; left out — null —: a kept card keeps its own, a new one is for everyone) — a kept card by its `id`.
     * No number twice; a card payments were made to keeps its number, and is switched off rather than left out.
     *
     * @param array<string, mixed> $input
     * @return list<array{id: int|null, number: string, holder: string, bank: string|null, enabled: bool, daily_cap: string|null, group_ids: list<int>|null}>
     * @throws ValidationException
     */
    public function read(array $input, ?PaymentMethod $method): array
    {
        $rows = $input['cards'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw ValidationException::on('cards', 'کارت‌های این روش را به صورت فهرست بفرستید.');
        }
        if ($rows === []) {
            throw ValidationException::on('cards', 'دست‌کم یک کارت وارد کنید.');
        }
        if (count($rows) > self::MOST) {
            throw ValidationException::on('cards', 'یک روش حداکثر ' . Persian::number(self::MOST) . ' کارت دارد.');
        }

        $kept = $method === null ? [] : $method->cards()->withCount(self::counted())->get()->keyBy('id')->all();
        $known = self::shopsGroups($rows);
        $number = new CardNumber('number', 'number', label: 'شماره کارت');
        $errors = [];
        $read = [];
        $seen = [];
        $ids = [];
        foreach ($rows as $index => $row) {
            $place = 'کارت ' . Persian::number($index + 1) . ': ';
            if (!is_array($row)) {
                $errors[] = $place . 'اطلاعات این کارت درست نیست.';
                continue;
            }
            $id = array_key_exists('id', $row) && $row['id'] !== null ? Input::integerOf($row['id']) : null;
            $card = $id === null ? null : ($kept[$id] ?? null);
            if (array_key_exists('id', $row) && $row['id'] !== null && $card === null) {
                $errors[] = $place . 'این کارت در این روش نیست؛ صفحه را دوباره باز کنید.';
                continue;
            }
            // One row a card: a kept card listed twice would be saved as whichever came last.
            if ($card !== null && isset($ids[$card->id])) {
                $errors[] = $place . 'این کارت دو بار در فهرست آمده است؛ صفحه را دوباره باز کنید.';
                continue;
            }
            if ($card !== null) {
                $ids[$card->id] = true;
            }

            try {
                $digits = $number->read($row, null);
            } catch (FieldRefused $e) {
                $errors[] = $place . $e->getMessage();
                $digits = null;
            }
            if ($digits !== null && isset($seen[$digits])) {
                $errors[] = $place . 'این شماره کارت دو بار آمده است.';
            } elseif ($digits !== null && $card !== null && $card->number !== $digits && (int) $card->getAttribute('payments_count') > 0) {
                $errors[] = $place . 'با این کارت پرداخت شده و شماره‌اش عوض نمی‌شود؛ کارت تازه‌ای اضافه و این یکی را خاموش کنید.';
            }
            if ($digits !== null) {
                $seen[$digits] = true;
            }

            $holder = Input::text($row, 'holder');
            if (Text::blank($holder)) {
                $errors[] = $place . 'نام صاحب کارت را بنویسید.';
            } elseif (mb_strlen($holder) > self::HOLDER_MAX) {
                $errors[] = $place . Validation::tooLong('نام صاحب کارت', self::HOLDER_MAX);
            }
            $bank = Input::text($row, 'bank');
            if (mb_strlen($bank) > self::BANK_MAX) {
                $errors[] = $place . Validation::tooLong('نام بانک', self::BANK_MAX);
            }
            $switch = $row['enabled'] ?? true;
            if (!Input::isBoolean($switch)) {
                $errors[] = $place . Validation::NOT_A_SWITCH;
            }
            $cap = Input::optionalAmountOf($row['daily_cap'] ?? null, 1, Money::AMOUNT_MAX);
            if ($cap === false) {
                $errors[] = $place . Validation::notWholeToman('سقف روزانه', 'بدون سقف');
            }
            $groups = array_key_exists('group_ids', $row) ? self::groupIds($row['group_ids']) : null;
            if ($groups === false) {
                $errors[] = $place . 'گروه‌های این کارت را به صورت فهرست بفرستید.';
            } elseif ($groups !== null && array_diff($groups, $known) !== []) {
                $errors[] = $place . 'یکی از گروه‌های این کارت پیدا نشد؛ صفحه را دوباره باز کنید.';
            }

            $read[] = [
                'id' => $card?->id,
                'number' => (string) $digits,
                'holder' => $holder,
                'bank' => $bank === '' ? null : $bank,
                'enabled' => Input::truthy($switch),
                'daily_cap' => $cap === false ? null : $cap,
                'group_ids' => $groups === false ? null : $groups,
            ];
        }

        $listed = array_filter(array_column($read, 'id'));
        foreach ($kept as $id => $card) {
            if (!in_array($id, $listed, true) && (int) $card->getAttribute('payments_count') > 0) {
                // The card after a left-to-right mark: after the Persian words its masked number would read backwards.
                $errors[] = sprintf("با کارت \u{200E}%s پرداخت شده و حذف نمی‌شود؛ به جای حذف، خاموشش کنید.", $card->summary());
            }
        }
        if ($errors !== []) {
            throw new ValidationException(['cards' => $errors], $errors[0]);
        }

        return $read;
    }

    /**
     * Keeps the method's cards as read(): each listed card saved in its place, a new one added, one left out deleted
     * (read() let only a card without payments go); a card's groups set when given (`group_ids` not null). Inside the
     * caller's transaction, the groups given read again under a lock: one deleted meanwhile is refused, never dropped —
     * a card left in none of its groups would be shown to everyone.
     *
     * @param list<array{id: int|null, number: string, holder: string, bank: string|null, enabled: bool, daily_cap: string|null, group_ids: list<int>|null}> $rows
     * @throws ValidationException on `cards`: a group given is gone
     */
    public function keep(PaymentMethod $method, array $rows): void
    {
        $given = array_values(array_unique(array_merge(...array_map(static fn(array $row): array => $row['group_ids'] ?? [], $rows))));
        if ($given !== [] && CustomerGroup::query()->whereIn('id', $given)->sharedLock()->count() !== count($given)) {
            throw ValidationException::on('cards', 'یکی از گروه‌های کارت‌ها پیدا نشد؛ صفحه را دوباره باز کنید.');
        }

        $kept = $method->cards()->get()->keyBy('id');
        foreach ($rows as $index => $row) {
            $values = ['number' => $row['number'], 'holder' => $row['holder'], 'bank' => $row['bank'], 'enabled' => $row['enabled'], 'daily_cap' => $row['daily_cap'], 'sort' => $index + 1];
            $card = $row['id'] === null ? null : $kept->get($row['id']);
            if ($card === null) {
                $card = $method->cards()->create($values);
            } else {
                $card->fill($values)->save();
            }
            if ($row['group_ids'] !== null) {
                $card->groups()->sync($row['group_ids']);
            }
        }

        $listed = array_filter(array_column($rows, 'id'));
        $kept->reject(static fn(PaymentCard $card): bool => in_array($card->id, $listed, true))->each(static fn(PaymentCard $card) => $card->delete());
    }

    /**
     * Whether `$customer` has a payment of the method shown a card and waiting for its transfer, on an open `$type` order
     * of `$amount` (null: any).
     */
    private static function holds(PaymentMethod $method, User $customer, OrderType $type, ?string $amount): bool
    {
        return $method->payments()->whereNotNull('card_id')->where('status', PaymentStatus::Pending->value)
            ->whereHas('order', static fn(Builder $order): Builder => $order->where(['user_id' => $customer->id, 'type' => $type->value, 'status' => OrderStatus::Pending->value])
                ->when($amount !== null, static fn(Builder $sized): Builder => $sized->where('amount', $amount)))
            ->exists();
    }

    /**
     * The method's enabled cards `$customer` may be shown, as two lists: those of a group they are in, and those of no
     * group — for everyone —; never one whose groups they are in none of. With no customer (a visitor), those for everyone
     * alone. A card's groups are its rows in payment_card_groups, whatever became of the group a row names: a card in any
     * group is never one for everyone. With `$lock`, the cards and those rows are locked as they are read.
     *
     * @return array{list<PaymentCard>, list<PaymentCard>}
     */
    private static function visible(PaymentMethod $method, ?User $customer, bool $lock = false): array
    {
        $query = $method->cards()->where('enabled', true);
        $cards = ($lock ? $query->lockForUpdate() : $query)->get()->all();
        if ($cards === []) {
            return [[], []];
        }
        $rows = (new PaymentCard())->groups()->newPivotStatement()
            ->whereIn('payment_card_id', array_map(static fn(PaymentCard $card): int => $card->id, $cards));
        $groups = [];
        foreach (($lock ? $rows->lockForUpdate() : $rows)->get(['payment_card_id', 'customer_group_id']) as $row) {
            $groups[(int) $row->payment_card_id][] = (int) $row->customer_group_id;
        }
        $in = $customer === null || $groups === [] ? [] : array_map(intval(...), $customer->groups()->allRelatedIds()->all());

        $theirs = [];
        $everyone = [];
        foreach ($cards as $card) {
            if (!isset($groups[$card->id])) {
                $everyone[] = $card;
            } elseif (array_intersect($groups[$card->id], $in) !== []) {
                $theirs[] = $card;
            }
        }

        return [$theirs, $everyone];
    }

    /**
     * The shop's customer groups among those the form's rows name, in one read.
     *
     * @param list<mixed> $rows
     * @return list<int>
     */
    private static function shopsGroups(array $rows): array
    {
        $named = [];
        foreach ($rows as $row) {
            foreach (is_array($row) && is_array($row['group_ids'] ?? null) ? $row['group_ids'] : [] as $id) {
                $named[] = Input::integerOf($id) ?? 0;
            }
        }
        $named = array_values(array_unique(array_filter($named, static fn(int $id): bool => $id > 0)));

        return $named === [] ? [] : array_map(intval(...), CustomerGroup::query()->whereIn('id', $named)->pluck('id')->all());
    }

    /**
     * A row's `group_ids` as group ids, each once; false when it is not a list of whole numbers from 1 up.
     *
     * @return list<int>|false
     */
    private static function groupIds(mixed $value): array|false
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        // Whole numbers only: "2abc", a list or 0 is no group's id.
        $ids = array_map(static fn(mixed $id): int => Input::integerOf($id) ?? 0, $value);

        return in_array(0, $ids, true) ? false : array_values(array_unique($ids));
    }

    /**
     * The shop's card payments (of `$driver`) whose sum a new one may not ask while the shop listens to its bank SMS: any
     * a late SMS may still name (Deposits::stillNamed() — the one rule Deposits judges a shared sum by): a late transfer
     * of it must find no other payment to pay.
     *
     * @return Builder<Payment>
     */
    private static function takenWhileListening(string $driver): Builder
    {
        return Deposits::stillNamed(Payment::query()->whereRelation('method', 'driver', $driver));
    }

    /** The most a payment of the method for a `$type` order of `$amount` may ask: with the few Toman amountFor() may add. */
    private function most(PaymentMethod $method, OrderType $type, string $amount): string
    {
        return Money::add($amount, $this->extra($method, $type, $amount));
    }

    /**
     * The most Toman amountFor() may add to a `$type` order of `$amount` paid with the method: a top-up's
     * WalletSettings::uniqueMax() — while the shop listens to its bank SMS, any order's VERIFIED_EXTRA_MAX, or more —,
     * held so the sum stays within the method's `max_amount` (none when the amount is its most already); else nothing.
     */
    private function extra(PaymentMethod $method, OrderType $type, string $amount): int
    {
        $extra = $type === OrderType::WalletTopUp ? $this->wallet->uniqueMax() : 0;
        if ($this->deposits->enabled()) {
            $extra = max($extra, self::VERIFIED_EXTRA_MAX);
        }
        if ($extra > 0 && $method->max_amount !== null) {
            $extra = min($extra, max(0, (int) Money::subtract($method->max_amount, $amount)));
        }

        return $extra;
    }

    /**
     * The cards of `$cards` whose daily cap leaves room for `$amount` today (takenToday(), with `$lock`).
     *
     * @param list<PaymentCard> $cards
     * @return list<PaymentCard>
     */
    private static function withRoom(array $cards, string $amount, bool $lock = false): array
    {
        $capped = array_values(array_filter($cards, static fn(PaymentCard $card): bool => $card->daily_cap !== null));
        $today = self::takenToday(array_map(static fn(PaymentCard $card): int => $card->id, $capped), $lock);

        return array_values(array_filter($cards, static fn(PaymentCard $card): bool => $card->daily_cap === null
            || Money::compare(Money::add($today[$card->id] ?? 0, $amount), $card->daily_cap) <= 0));
    }

    /**
     * withCount()'s `payments` of a card: counted from their index alone (payments.card_id …), with no shop filter — a
     * card's payments are its shop's.
     *
     * @return array{payments: \Closure(Builder<Payment>): Builder<Payment>}
     */
    private static function counted(): array
    {
        return ['payments' => static fn(Builder $payments): Builder => $payments->withoutGlobalScope(CurrentBot::SCOPE)];
    }

    /**
     * What came to each card today on the shop's clock: its payments made since midnight that are paid, refunded or
     * still open — summed from their index alone (payments.card_id …), with no shop filter: a card's payments are its
     * shop's. With `$lock`, a locking read: the rows as they stand, not as the transaction first saw them.
     *
     * @param list<int> $cards
     * @return array<int, string> By card id; a card with none is left out
     */
    private static function takenToday(array $cards, bool $lock = false): array
    {
        if ($cards === []) {
            return [];
        }
        $taken = Payment::query()
            ->withoutGlobalScope(CurrentBot::SCOPE)
            ->whereIn('card_id', $cards)
            ->where('created_at', '>=', LocalTime::midnight())
            ->whereIn('status', array_map(static fn(PaymentStatus $status): string => $status->value, self::TAKEN));

        return ($lock ? $taken->lockForUpdate() : $taken)
            ->groupBy('card_id')
            ->selectRaw('card_id, sum(amount) as taken')
            ->pluck('taken', 'card_id')
            ->map(static fn(mixed $taken): string => Money::normalize((string) $taken))
            ->all();
    }
}
