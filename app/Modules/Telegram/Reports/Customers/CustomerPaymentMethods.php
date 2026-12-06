<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Reports\Customers;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Auth\Actor;
use App\Modules\Auth\StaffGrant;
use App\Modules\Bots\Models\Bot;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\MethodState;
use App\Modules\Payments\Exceptions\OwnersRuleException;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentMethodRules;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Telegram\Admin\Sections\Sales\Sales;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Update\GroupHandler;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Models\User;
use App\Support\Persian;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;

/**
 * «💳 روش‌های پرداخت» on a customer's card in the report group (CustomerCards: the checks, the look, the questions) —
 * where support spots a fake receipt: how old the account is, and each of the shop's methods but the built-ins (the
 * wallet, the outside row) with whether it is offered to them now and why — on, off, an account younger than it asks,
 * blocked, allowed (MethodAccess) — and the customer's own rule's note, a button each. A method's button opens its view:
 * the rule, why and who set it, and «✅ مجاز» (on its allow list: offered even while it is off or the account young),
 * «🚫 مسدود» (on its block list: never offered, and no receipt of theirs approved by itself — asked first: «✍️ با
 * توضیح» asks why under the card, «🚫 بدون توضیح» blocks at once) and «↩️ پیش‌فرض» (off both lists); leaving the block
 * list is asked first too («✔️ بله»: a fraud case let back in), as the panel asks. Each is set as the customer's page
 * sets it (PaymentMethodRules::setForCustomer(), under the admin's name, logged there), and the view redrawn. Buttons
 * drawn before the rule changed (another admin, another copy of the card) never undo it unseen: «✅ مجاز» and «↩️ پیش‌فرض»
 * carry the rule they were drawn from — sent as `expected_rule`, so the rules refuse it too — and only show the method as
 * it now stands when it differs; «🚫 بدون توضیح» on a method already blocked keeps its note. For admins holding the payments grant (in the
 * report group, every bot admin); never their own account, an agent's, the agent's own in their bot nor a Telegram
 * account linked as the owner (only the owner rules theirs): those read only (lock()).
 */
final class CustomerPaymentMethods implements GroupHandler, AnswersPrompts
{
    /** What the section's buttons' callback data starts with: `up:<action>:<customer id>[:<method id>[:<drawn>[:y]]]`. */
    public const PREFIX = 'up:';

    /** The section opened from the card's front. */
    public const OPEN = 'o';

    /** A method's view: `up:m:<customer id>:<method id>`. */
    private const METHOD = 'm';
    /** The method allowed, or taken off both lists: `up:a:…:<drawn>`, `up:r:…:<drawn>` (DRAWN). */
    private const ALLOW = 'a';
    private const RESET = 'r';
    /** The customer's rule on the method the buttons were drawn from, as «✅ مجاز» and «↩️ پیش‌فرض» carry it: none, allowed, blocked. */
    private const DRAWN = ['n' => null, 'a' => 'allow', 'b' => 'block'];
    /** After DRAWN: the block's lifting asked and answered «✔️ بله». */
    private const SURE = 'y';
    /** The block asked; then asked why (and the question's kind, which the reply comes back with), or made without a note. */
    private const BLOCK = 'b';
    private const BLOCK_NOTE = 'bn';
    private const BLOCK_SET = 'bs';

    /** The section's title in the card's header. */
    private const TITLE = 'روش‌های پرداخت';

    /** The most of a note the list shows; of a method's name on its button. */
    private const NOTE_SHOWN = 40;
    private const LABEL_SHOWN = 40;

    private const NOT_GRANTED = 'روش‌های پرداخت مشتری‌ها به شما سپرده نشده است.';
    private const GONE = 'این روش پرداخت دیگر پیدا نشد.';
    private const NONE = 'این فروشگاه جز کیف پول روش پرداختی ندارد.';
    private const ABOUT = 'ℹ️ هر روش را بزنید تا برای او مجاز، مسدود یا مثل بقیه شود.';
    private const RULES = 'ℹ️ مجاز: روش را حتی وقتی خاموش است یا حسابش جوان‌تر از حداقل عمر حساب است می‌بیند. مسدود: روش هرگز به او نشان داده نمی‌شود، پرداخت با آن رد می‌شود و رسیدش خودکار تایید نمی‌شود. پیش‌فرض: مثل بقیه مشتری‌ها.';
    private const ASK_BLOCK = '❓ <b>«%s» برای او مسدود شود؟</b> از این پس به او نشان داده نمی‌شود، پرداخت با آن برایش رد می‌شود و رسیدهایش خودکار تایید نمی‌شوند. چرا؟ اگر دلیلی دارید (مثلا «رسید جعلی»)، با توضیح مسدود کنید تا کنار مسدودی ثبت شود.';
    private const QUESTION = '🚫 چرا «%s» برای او مسدود می‌شود؟ دلیل را در پاسخ همین پیام بنویسید (تا %s حرف)، مثلا: رسید جعلی';
    private const PLACEHOLDER = 'دلیل مسدودی';

    private const ALLOWED = '✅ «%s» برای او مجاز شد.';
    private const BLOCKED = '🚫 «%s» برای او مسدود شد.';
    private const RESET_DONE = '↩️ «%s» برای او مثل بقیه مشتری‌ها شد.';
    /** A press on buttons drawn before the rule changed: nothing set, the method as it now stands. */
    private const CHANGED = 'وضعیت این روش برای او بعد از کشیده شدن این دکمه‌ها عوض شده است؛ وضعیت فعلی را ببینید و دوباره انتخاب کنید.';
    private const BLOCKED_ALREADY = '🚫 «%s» همین حالا برای او مسدود است؛ دلیل ثبت‌شده‌اش ماند.';
    /** Leaving the block list asked first: allowed, or off both lists — why it was blocked said (`%s` after the method). */
    private const ASK_ALLOW = '❓ <b>«%s» برای او مجاز شود؟</b>%s از لیست سیاه به لیست سفید این روش می‌رود: روش را حتی وقتی خاموش است یا حسابش جوان‌تر از حداقل عمر حساب است می‌بیند و رسیدهای تازه‌اش دوباره می‌توانند خودکار تایید شوند.';
    private const ASK_RESET = '❓ <b>«%s» از لیست سیاه برداشته شود؟</b>%s اگر روش روشن باشد و حسابش به حداقل عمر حساب رسیده باشد، دوباره آن را می‌بیند و رسیدهای تازه‌اش دوباره می‌توانند خودکار تایید شوند.';
    private const BLOCKED_FOR = ' (چرا مسدود شده بود: «%s»)';
    /** Why a Telegram account linked as the owner reads only (OwnersRuleException's words). */
    private const OWNERS = '🔒 حساب تلگرام مالک فروشگاه است؛ لیست سفید یا سیاه روش‌های پرداختش را فقط خود مالک تغییر می‌دهد.';

    public function __construct(
        private readonly CustomerCards $cards,
        private readonly PaymentMethodRules $rules,
        private readonly OwnerLinks $owners,
    ) {}

    /** Whether `$admin` sees the section: the payments grant, which every bot admin in the report group holds. */
    public static function opens(User $admin): bool
    {
        return Actor::groupAdmin($admin)->holds(StaffGrant::Payments);
    }

    public function handle(Update $update): void
    {
        $press = $this->cards->press($update, self::PREFIX);
        if ($press === null) {
            return;
        }
        $shaped = match ($press->action) {
            self::OPEN => $press->args === [],
            // What the buttons were drawn from may be missing (then taken as changed: set()), never anything else; «✔️ بله» after it.
            self::ALLOW, self::RESET => in_array(count($press->args), [1, 2, 3], true) && $press->int(0) !== null && (!isset($press->args[1]) || array_key_exists($press->args[1], self::DRAWN)) && (!isset($press->args[2]) || $press->args[2] === self::SURE),
            self::METHOD, self::BLOCK, self::BLOCK_NOTE, self::BLOCK_SET => count($press->args) === 1 && $press->int(0) !== null,
            default => false,
        };
        if (!$shaped) {
            $this->cards->answer($press);

            return;
        }
        if (!self::opens($press->admin)) {
            $this->cards->answer($press, self::NOT_GRANTED, alert: true);

            return;
        }
        if ($press->action === self::OPEN) {
            $this->showList($press);

            return;
        }

        $methodId = (int) $press->int(0);
        try {
            match ($press->action) {
                self::ALLOW => $this->set($press, $methodId, MethodRule::Allow->value, $press->args[1] ?? null, isset($press->args[2])),
                self::RESET => $this->set($press, $methodId, null, $press->args[1] ?? null, isset($press->args[2])),
                self::BLOCK_SET => $this->set($press, $methodId, MethodRule::Block->value),
                self::BLOCK => $this->askBlock($press, $methodId),
                self::BLOCK_NOTE => $this->askWhy($press, $methodId),
                default => $this->showMethod($press, $methodId),
            };
        } catch (DomainRuleException $e) {
            // A press the section did not offer (a forged one, or a card older than the account): refused as the rules
            // refuse it, the method as it now stands.
            $this->showMethod($press, $methodId, CustomerCards::words($e), alert: true);
        }
    }

    /**
     * Why the method is blocked for them, typed under the question: the block made with it as its note (refused past
     * PaymentMethodRules::NOTE_MAX: its words, the question kept), the method's view redrawn; a method gone meanwhile
     * closes the question, the card back on the section.
     *
     * @throws DomainRuleException
     */
    public function answered(CardReply $reply): void
    {
        $methodId = $reply->int(0);
        if ($reply->kind !== self::BLOCK || $methodId === null) {
            return;
        }
        $this->mayChange($reply->user, $reply->admin);
        $method = $this->method($methodId);
        if ($method === null) {
            $reply->user->refresh();
            $access = $this->rules->forCustomer($reply->user);
            $this->cards->done($reply, self::GONE, $this->listView($reply->user, $reply->admin, $access), self::listButtons($reply->user, $access['methods']));

            return;
        }
        $this->change($reply->user, $reply->admin, $method, MethodRule::Block->value, $reply->text);
        $row = $this->row($reply->user, $methodId);
        $this->cards->done($reply, sprintf(self::BLOCKED, $method->label), $this->methodView($reply->user, $reply->admin, $row ?? []), $this->methodButtons($reply->user, $reply->admin, $row));
    }

    /**
     * Whether the admin may rule this customer from the report group: CustomerCards::mayChange()'s rule — a seat of the
     * management among what it refuses —, a Telegram account linked as the owner said in its own words: only the owner
     * rules it, not even from the bot's management (PaymentMethodRules refuses it so).
     *
     * @throws DomainRuleException 403
     */
    private function mayChange(User $user, User $admin): void
    {
        if ($user->id !== $admin->id && $this->ownersAccount($user)) {
            throw new OwnersRuleException();
        }
        $this->cards->mayChange($user, $admin);
    }

    /** The section's word for why it offers no change (mayChange()); null when it offers them. */
    private function lock(User $user, User $admin): ?string
    {
        return $user->id !== $admin->id && $this->ownersAccount($user) ? self::OWNERS : $this->cards->lockOf($user, $admin);
    }

    /** Whether `$user` is a Telegram account linked as the owner in the main shop. */
    private function ownersAccount(User $user): bool
    {
        return (int) $user->bot_id === Bot::MAIN && $user->telegram_id !== null && $this->owners->isOwner((int) $user->telegram_id);
    }

    /**
     * One of the shop's methods that take lists; null for one gone.
     *
     * @throws DomainRuleException a built-in, which takes none
     */
    private function method(int $id): ?PaymentMethod
    {
        try {
            return $this->rules->method($id);
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    /**
     * The customer's rule on the method set — `allow`, `block` or null (off both lists), with `$note` —, under the
     * admin's name; with `$seen` (a DRAWN key), only while they are where the buttons showed them (`expected_rule`).
     *
     * @throws DomainRuleException
     */
    private function change(User $user, User $admin, PaymentMethod $method, ?string $rule, ?string $note = null, ?string $seen = null): void
    {
        $this->rules->setForCustomer($user, $method, Actor::groupAdmin($admin), ['rule' => $rule, ...($note === null ? [] : ['note' => $note]), ...($seen === null ? [] : [PaymentMethodRules::EXPECTED => self::DRAWN[$seen]])]);
    }

    /**
     * The customer's rule on the method set as pressed. «✅ مجاز» and «↩️ پیش‌فرض» carry the rule their buttons were
     * drawn from (`$drawn`, a DRAWN key): when it is not the rule now — changed by another admin or on another copy of
     * the card, or not carried — nothing is set and the method shows as it now stands, to be chosen again (a block never
     * undone unseen); drawn from a block, they ask first (askLift()) and set it once answered (`$sure`). «🚫 بدون توضیح»
     * on a method already blocked for them sets nothing: the note it was blocked with stays.
     *
     * @throws DomainRuleException
     */
    private function set(CardPress $press, int $methodId, ?string $rule, ?string $drawn = null, bool $sure = false): void
    {
        $this->mayChange($press->user, $press->admin);
        $method = $this->method($methodId);
        if ($method === null) {
            $this->showList($press, self::GONE, alert: true);

            return;
        }
        $now = $this->row($press->user, $methodId)['rule'] ?? null;
        if ($rule === MethodRule::Block->value && $now === MethodRule::Block->value) {
            $this->showMethod($press, $methodId, sprintf(self::BLOCKED_ALREADY, $method->label));

            return;
        }
        if ($rule !== MethodRule::Block->value && ($drawn === null || !array_key_exists($drawn, self::DRAWN) || self::DRAWN[$drawn] !== $now)) {
            $this->showMethod($press, $methodId, self::CHANGED, alert: true);

            return;
        }
        if ($now === MethodRule::Block->value && !$sure) {
            $this->askLift($press, $methodId, $rule);

            return;
        }
        $this->change($press->user, $press->admin, $method, $rule, seen: $rule === MethodRule::Block->value ? null : $drawn);
        $word = match ($rule) {
            MethodRule::Allow->value => self::ALLOWED,
            MethodRule::Block->value => self::BLOCKED,
            default => self::RESET_DONE,
        };
        $this->showMethod($press, $methodId, sprintf($word, $method->label));
    }

    /**
     * «🚫 مسدود» asked first: the method's view with the question, «✍️ با توضیح» (asks why), «🚫 بدون توضیح» (blocks
     * at once) and «⬅️ انصراف».
     *
     * @throws DomainRuleException
     */
    private function askBlock(CardPress $press, int $methodId): void
    {
        $this->mayChange($press->user, $press->admin);
        $row = $this->row($press->user, $methodId);
        if ($row === null) {
            $this->showList($press, self::GONE, alert: true);

            return;
        }
        $id = $press->user->id;
        $rows = InlineKeyboard::make()
            ->row(
                CustomerCards::button('✍️ با توضیح', CustomerCards::data(self::PREFIX, self::BLOCK_NOTE, $id, $methodId)),
                CustomerCards::button('🚫 بدون توضیح', CustomerCards::data(self::PREFIX, self::BLOCK_SET, $id, $methodId), 'danger'),
            )
            ->row(CustomerCards::button('⬅️ انصراف', CustomerCards::data(self::PREFIX, self::METHOD, $id, $methodId)))
            ->build()['inline_keyboard'];

        $this->cards->show($press, $this->methodView($press->user, $press->admin, $row) . "\n\n" . sprintf(self::ASK_BLOCK, self::e(self::label($row))), $rows);
    }

    /**
     * «✅ مجاز» or «↩️ پیش‌فرض» (`$rule`: `allow` or null) on a method blocked for them, asked first: the method's view
     * with what lifting the block lets them do again and why it was blocked, «⬅️ انصراف» and «✔️ بله» (the same press,
     * answered).
     */
    private function askLift(CardPress $press, int $methodId, ?string $rule): void
    {
        $row = $this->row($press->user, $methodId);
        if ($row === null) {
            $this->showList($press, self::GONE, alert: true);

            return;
        }
        $id = $press->user->id;
        $allow = $rule === MethodRule::Allow->value;
        $why = is_string($row['note'] ?? null) && $row['note'] !== '' ? sprintf(self::BLOCKED_FOR, self::e($row['note'])) : '';
        $rows = InlineKeyboard::make()
            ->row(
                CustomerCards::button('⬅️ انصراف', CustomerCards::data(self::PREFIX, self::METHOD, $id, $methodId)),
                CustomerCards::button('✔️ بله', CustomerCards::data(self::PREFIX, $allow ? self::ALLOW : self::RESET, $id, $methodId, 'b', self::SURE), $allow ? 'success' : null),
            )
            ->build()['inline_keyboard'];

        $this->cards->show($press, $this->methodView($press->user, $press->admin, $row) . "\n\n" . sprintf($allow ? self::ASK_ALLOW : self::ASK_RESET, self::e(self::label($row)), $why), $rows);
    }

    /**
     * «✍️ با توضیح»: why, asked under the card (the reply blocks with it: answered()); the card keeps «🚫 بدون توضیح».
     *
     * @throws DomainRuleException
     */
    private function askWhy(CardPress $press, int $methodId): void
    {
        $this->mayChange($press->user, $press->admin);
        $row = $this->row($press->user, $methodId);
        if ($row === null) {
            $this->showList($press, self::GONE, alert: true);

            return;
        }
        $this->cards->ask($press, self::PREFIX, self::BLOCK, [$methodId], sprintf(self::QUESTION, self::label($row), Persian::digits(PaymentMethodRules::NOTE_MAX)), self::PLACEHOLDER);
    }

    /** The section rewritten: the account's age and every method's state for them; the press answered with `$word`. */
    private function showList(CardPress $press, ?string $word = null, bool $alert = false): void
    {
        $press->user->refresh();
        $access = $this->rules->forCustomer($press->user);
        $this->cards->show($press, $this->listView($press->user, $press->admin, $access), self::listButtons($press->user, $access['methods']), $word, $alert);
    }

    /** One method's view rewritten; the list instead for a method no longer the shop's. */
    private function showMethod(CardPress $press, int $methodId, ?string $word = null, bool $alert = false): void
    {
        $press->user->refresh();
        $row = $this->row($press->user, $methodId);
        if ($row === null) {
            $this->showList($press, $word ?? self::GONE, alert: true);

            return;
        }
        $this->cards->show($press, $this->methodView($press->user, $press->admin, $row), $this->methodButtons($press->user, $press->admin, $row), $word, $alert);
    }

    /**
     * The method `$methodId` as the customer's page has it (PaymentMethodRules::forCustomer()), with their account's age
     * beside it (`account_days`, null when unknown); null for none that takes lists.
     *
     * @return array<string, mixed>|null
     */
    private function row(User $user, int $methodId): ?array
    {
        $access = $this->rules->forCustomer($user);
        foreach ($access['methods'] as $method) {
            if (($method['id'] ?? null) === $methodId) {
                return $method + ['account_days' => $access['account_days']];
            }
        }

        return null;
    }

    /**
     * The section's words: the account's age (when known), a line a method — its state for them and the rule's note —,
     * what a method's button does; why it is locked.
     *
     * @param array{account_days: int|null, methods: list<array<string, mixed>>} $access
     */
    private function listView(User $user, User $admin, array $access): string
    {
        $age = self::age($access['account_days']);
        $lines = [CustomerCards::header($user, self::TITLE), ...($age === null ? [] : [$age])];
        foreach ($access['methods'] as $method) {
            $note = is_string($method['note'] ?? null) && $method['note'] !== '' ? ' · «' . self::e(mb_substr($method['note'], 0, self::NOTE_SHOWN)) . (mb_strlen($method['note']) > self::NOTE_SHOWN ? '…' : '') . '»' : '';
            $lines[] = '▫️ ' . self::e(self::label($method)) . ': ' . self::state($method, $access['account_days']) . $note;
        }
        $locked = $this->lock($user, $admin);
        if ($access['methods'] === []) {
            $lines[] = self::NONE;
        } elseif ($locked === null) {
            $lines[] = self::ABOUT;
        }

        return implode("\n", $locked === null ? $lines : [...$lines, '', $locked]);
    }

    /**
     * A button a method — its state's mark and name — to its view, then «⬅️ بازگشت» to the card's front.
     *
     * @param list<array<string, mixed>> $methods
     * @return list<list<array<string, mixed>>>
     */
    private static function listButtons(User $user, array $methods): array
    {
        $keyboard = InlineKeyboard::make();
        foreach ($methods as $method) {
            $keyboard->row(CustomerCards::button(
                self::mark($method) . ' ' . mb_substr(self::label($method), 0, self::LABEL_SHOWN),
                CustomerCards::data(self::PREFIX, self::METHOD, $user->id, (int) ($method['id'] ?? 0)),
            ));
        }

        return $keyboard->row(CustomerCards::back($user->id))->build()['inline_keyboard'];
    }

    /**
     * A method's words: its name, its state for them, the rule's note and when and by whom it was set, the account age it
     * asks beside theirs (when known), what each button does; why it is locked.
     *
     * @param array<string, mixed> $method
     */
    private function methodView(User $user, User $admin, array $method): string
    {
        $days = is_int($method['account_days'] ?? null) ? $method['account_days'] : null;
        $lines = [
            CustomerCards::header($user, self::TITLE),
            '💳 <b>' . self::e(self::label($method)) . '</b>',
            '🚦 وضعیت برای او: ' . self::state($method, $days),
        ];
        if (is_string($method['note'] ?? null) && $method['note'] !== '') {
            $lines[] = '📝 دلیل: ' . self::e($method['note']);
        }
        if (($method['rule'] ?? null) !== null) {
            // Who, as a decision's reviewer reads (Sales::reviewer(): a name, a handle isolated, «کاربر #۱۲»).
            $by = is_string($method['created_by'] ?? null) && $method['created_by'] !== '' ? $method['created_by'] : 'پشتیبانی';
            $at = is_string($method['ruled_at'] ?? null) ? Persian::date(Carbon::parse($method['ruled_at']), true) . ' · ' : '';
            $lines[] = '✍️ ثبت: ' . $at . Sales::reviewer($by, null);
        }
        $asks = (int) ($method['min_account_days'] ?? 0);
        $ask = $asks > 0 ? 'این روش: حساب‌های بالای ' . Persian::number($asks) . ' روز' : null;
        $age = implode(' · ', array_filter([self::age($days), $ask]));
        if ($age !== '') {
            $lines[] = $age;
        }
        $locked = $this->lock($user, $admin);
        if ($locked === null) {
            $lines[] = self::RULES;
        }

        return implode("\n", $locked === null ? $lines : [...$lines, '', $locked]);
    }

    /**
     * The rules the method's state for them does not have yet — «✅ مجاز», «🚫 مسدود» (asked first), «↩️ پیش‌فرض»; the
     * first and last carrying the rule they are drawn from (DRAWN), asked first when that is a block —, then «⬅️ بازگشت» to the section; only the way back
     * when it is locked or the method gone.
     *
     * @param array<string, mixed>|null $method
     * @return list<list<array<string, mixed>>>
     */
    private function methodButtons(User $user, User $admin, ?array $method): array
    {
        $keyboard = InlineKeyboard::make();
        if ($method !== null && $this->lock($user, $admin) === null) {
            $id = (int) ($method['id'] ?? 0);
            $rule = $method['rule'] ?? null;
            $drawn = (string) array_search($rule, self::DRAWN, true);
            $actions = array_values(array_filter([
                $rule !== MethodRule::Allow->value ? CustomerCards::button('✅ مجاز', CustomerCards::data(self::PREFIX, self::ALLOW, $user->id, $id, $drawn), 'success') : null,
                $rule !== MethodRule::Block->value ? CustomerCards::button('🚫 مسدود', CustomerCards::data(self::PREFIX, self::BLOCK, $user->id, $id), 'danger') : null,
                $rule !== null ? CustomerCards::button('↩️ پیش‌فرض', CustomerCards::data(self::PREFIX, self::RESET, $user->id, $id, $drawn)) : null,
            ]));
            $keyboard->grid($actions, 3);
        }

        return $keyboard->row(CustomerCards::button('⬅️ بازگشت', CustomerCards::data(self::PREFIX, self::OPEN, $user->id)))->build()['inline_keyboard'];
    }

    /**
     * A method's state for them in words: «🟢 روشن», «⏸ خاموش», «⏳ حساب جوان‌تر از ۳۰ روز», «🚫 مسدود», «✅ مجاز» — the
     * last saying what the allow list lets them past (the switch off, their account younger; an age unknown is old
     * enough).
     *
     * @param array<string, mixed> $method
     */
    private static function state(array $method, ?int $accountDays): string
    {
        $asks = (int) ($method['min_account_days'] ?? 0);

        return match (MethodState::tryFrom((string) ($method['state'] ?? ''))) {
            MethodState::On => '🟢 روشن',
            MethodState::Off => '⏸ خاموش',
            MethodState::Young => '⏳ حساب جوان‌تر از ' . Persian::number($asks) . ' روز',
            MethodState::Blocked => '🚫 مسدود',
            MethodState::Allowed => '✅ مجاز' . match (true) {
                ($method['enabled'] ?? false) !== true => ' · با این‌که روش خاموش است',
                $accountDays !== null && $asks > $accountDays => ' · با این‌که حسابش جوان‌تر از ' . Persian::number($asks) . ' روز است',
                default => '',
            },
            default => '—',
        };
    }

    /**
     * A method's mark on its button, as its state: 🟢, ⏸, ⏳, 🚫, ✅.
     *
     * @param array<string, mixed> $method
     */
    private static function mark(array $method): string
    {
        return match (MethodState::tryFrom((string) ($method['state'] ?? ''))) {
            MethodState::On => '🟢',
            MethodState::Off => '⏸',
            MethodState::Young => '⏳',
            MethodState::Blocked => '🚫',
            MethodState::Allowed => '✅',
            default => '▫️',
        };
    }

    /** «📅 عمر حساب: ۴۵ روز»; null when it is not known (MethodAccess::accountDays()): no age said. */
    private static function age(?int $days): ?string
    {
        return $days === null ? null : '📅 عمر حساب: ' . ($days > 0 ? Persian::number($days) . ' روز' : 'کمتر از یک روز');
    }

    /** @param array<string, mixed> $method */
    private static function label(array $method): string
    {
        return trim((string) ($method['label'] ?? ''));
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text);
    }
}
