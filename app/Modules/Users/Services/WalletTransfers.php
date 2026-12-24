<?php

declare(strict_types=1);

namespace App\Modules\Users\Services;

use App\Core\Database\Ledger;
use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Bots\CurrentBot;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Users\Contracts\UnpaidUsage;
use App\Modules\Users\Exceptions\InsufficientBalanceException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransfer;
use App\Support\Input;
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Text;
use App\Support\Unit;
use App\Support\Validation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Psr\Log\LoggerInterface;

/**
 * «انتقال موجودی»: money a customer sends from their wallet to another customer of their shop, found by their numeric
 * Telegram id — in the bot or on the website, once they confirmed whom and how much, while the shop lets them
 * (WalletTransferSettings). No fee: the recipient gets what the sender gave. One rule for both doors:
 * - the amount is whole Toman within the shop's bounds, at most the sender's own balance — never an agent's credit —,
 *   and with what they sent today on the shop's clock (LocalTime) within the daily cap, when the shop sets one — the
 *   balance once what their «پرداخت به ازای مصرف» services used is charged (UnpaidUsage), before it is weighed or moved;
 * - the recipient is a customer of the same shop (CustomerLookup), not the sender, not banned;
 * - a customer is rate-limited: their lookups with every other (CustomerLookup), TRANSFERS sent per TRANSFER_WINDOW.
 * Refusals are 422s worded for the customer, their amounts in the price style they read (CustomerPriceStyle): the
 * recipient under `telegram_id`, the money under `amount`, the shop offering none under `status`.
 *
 * One transaction moves it: both customers' rows locked in id order (as Core\Database\Ledger::merge() locks two), the
 * daily cap and the balance read under them, the sender's debit and the recipient's credit (WalletService, each line
 * naming the other customer), the transfer's row (what the daily cap sums, and what a panel tells each line's other
 * customer by) and the report group's line (ShopReports::walletTransferred(), «شارژ کیف پول») — tried again on a deadlock
 * (Core\Database\Ledger::ATTEMPTS: two customers' transfers at once lock the same index gaps). After the commit both are
 * told (CustomerNotifier): the recipient, and the sender among their website's notices — in their chat too when they
 * sent it from the website, the bot having answered them in place. A website request's Idempotency-Key is kept with
 * it: the same request again is answered by the transfer it made, never a second.
 */
final class WalletTransfers
{
    /** Transfers a customer may send per TRANSFER_WINDOW seconds. */
    public const TRANSFERS = 10;
    public const TRANSFER_WINDOW = 3600;

    public const OFF = 'انتقال موجودی در این فروشگاه فعال نیست.';
    public const TO_THEMSELVES = 'موجودی را نمی‌توانید به حساب خودتان منتقل کنید.';
    public const BANNED = 'این حساب مسدود است و موجودی به آن منتقل نمی‌شود.';
    public const BELOW = 'کمترین مبلغ انتقال %s است.';
    public const ABOVE = 'بیشترین مبلغ هر انتقال %s است.';
    public const TOO_LITTLE = 'برای انتقال، دست‌کم %s موجودی در کیف پول لازم است.';
    public const SHORT = 'موجودی کیف پول شما (%s) برای این انتقال کافی نیست.';
    /** In place of TOO_LITTLE or SHORT for a wallet below zero: its debt, which a transfer never deepens. */
    public const IN_DEBT = 'کیف پول شما %s بدهی دارد؛ تا بدهی صاف نشود، چیزی منتقل نمی‌شود.';
    /** After TOO_LITTLE, SHORT or IN_DEBT for an agent: their credit pays for what they buy, and is never sent. */
    public const NOT_CREDIT = ' اعتبار نمایندگی منتقل نمی‌شود.';
    public const DAILY = 'سقف انتقال روزانه %s است و امروز تا %s دیگر می‌توانید منتقل کنید.';
    public const DAILY_SPENT = 'سقف انتقال روزانه شما (%s) امروز پر شده است؛ فردا دوباره امتحان کنید.';
    /** The key of another transfer, in the customer's words: a website's developer has the field's name, `idempotency_key`. */
    public const KEY_REUSED = 'این درخواست پیش‌تر با مبلغ یا گیرنده دیگری فرستاده شده بود و این بار چیزی منتقل نشد. اول در کیف پولتان ببینید انتقال قبلی انجام شده یا نه؛ اگر این انتقال را هم می‌خواهید، از نو شروع کنید.';

    /**
     * The two ledger lines, each naming the other customer (User::shownAs()) after a left-to-right mark (U+200E): one
     * named by handle or number alone would read «sara@», «12#» after the Persian words, wherever the line is shown.
     */
    public const LINE_SENT = "انتقال موجودی به \u{200E}%s";
    public const LINE_RECEIVED = "دریافت موجودی از \u{200E}%s";

    /** The refusal past the limit; TooManyAttemptsException::wait() adds the wait. */
    private const TOO_MANY_TRANSFERS = 'انتقال‌های زیادی انجام داده‌اید';

    /** The most of a ledger line the other customer takes, well under the description's 255 characters. */
    private const PARTY_MAX = 120;

    public function __construct(
        private readonly WalletTransferSettings $settings,
        private readonly WalletService $wallet,
        private readonly UnpaidUsage $usage,
        private readonly CustomerLookup $lookup,
        private readonly CustomerNotifier $notifier,
        private readonly ShopReports $reports,
        private readonly RateLimiter $limiter,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /** Whether the shop lets its customers send money now: the wallet's button and the website's `transfer`. */
    public function offered(): bool
    {
        return $this->settings->enabled();
    }

    /** @return array{string, string} The least and the most one transfer moves, in Toman. */
    public function bounds(): array
    {
        [$min, $max] = $this->settings->bounds();

        return [Money::normalize($min), Money::normalize($max)];
    }

    /** The shop's daily cap, in Toman; null when it sets none. */
    public function dailyCap(): ?string
    {
        $cap = $this->settings->dailyCap();

        return $cap === 0 ? null : Money::normalize($cap);
    }

    /** What the daily cap leaves `$from` to send today, on the shop's clock; null when the shop sets no cap. */
    public function leftToday(User $from): ?string
    {
        $cap = $this->dailyCap();

        return $cap === null ? null : Money::atLeastZero(Money::subtract($cap, $this->sentToday($from)));
    }

    /**
     * The most `$from` may send now: the shop's most, their own balance (never an agent's credit) less what their usage
     * owes, today's cap left. Only a figure, the wallet page's too: the usage is set aside, and charged by transfer().
     */
    public function most(User $from): string
    {
        [, $most] = $this->bounds();
        foreach ([Money::atLeastZero($this->own($from)), $this->leftToday($from)] as $limit) {
            if ($limit !== null && Money::compare($limit, $most) < 0) {
                $most = $limit;
            }
        }

        return $most;
    }

    /**
     * Whether `$from` may send `$amount` now, as far as can be told before it is done: at least the least, at most what
     * most() says.
     */
    public function allows(User $from, int|string $amount): bool
    {
        [$min] = $this->bounds();

        return Money::compare($amount, $min) >= 0 && Money::compare($amount, $this->most($from)) <= 0;
    }

    /** What of `$from`'s balance is theirs to send: less what their usage owes and is not charged yet. */
    private function own(User $from): string
    {
        return Money::subtract($from->balance(), $this->usage->owed($from));
    }

    /**
     * Refuse unless `$from` may send someone the least now — asked before whom to (recipient() asks it before any id is
     * looked up), and again at each amount the bot reads. Nothing is charged: a lookup is a read.
     *
     * @throws ValidationException 422 on `status` while the shop offers none; on `amount` when today's cap or their
     *                             balance leaves them less than the least
     */
    public function check(User $from): void
    {
        $this->refuseOff();
        [$min] = $this->bounds();
        $left = $this->leftToday($from);
        if ($left !== null && Money::compare($left, $min) < 0) {
            throw ValidationException::on('amount', sprintf(self::DAILY_SPENT, self::money((string) $this->dailyCap())));
        }
        $balance = $this->own($from);
        if (Money::compare($balance, $min) < 0) {
            throw ValidationException::on('amount', self::short($balance, sprintf(self::TOO_LITTLE, self::money($min))) . self::notCredit($from));
        }
    }

    /**
     * The customer of `$from`'s shop with Telegram id `$telegramId` (as typed: Persian digits are fine) who may receive
     * their money — what the bot and the website show to confirm —, looked up only while `$from` may send someone the
     * least (check()): a customer with nothing to send learns no customer's name. Counted with their every lookup
     * (CustomerLookup).
     *
     * @throws ValidationException 422 on `status` while the shop offers none, on `amount` while they may send nothing
     *                             (check()), or on `telegram_id`
     * @throws TooManyAttemptsException 429 they looked up CustomerLookup::LOOKUPS in the window
     */
    public function recipient(User $from, mixed $telegramId): User
    {
        $this->check($from);
        $to = $this->lookup->find($from->shop(), $telegramId, $from->id);
        self::receives($from, $to);

        return $to;
    }

    /**
     * The website's door, which confirms nothing first: the request its Idempotency-Key `$key` made before is answered
     * by the transfer it made, whatever changed since — never a second —, one sent with another recipient or amount
     * refused; otherwise recipient(), then transfer(). A refusal looks the key up once more: the same request may have
     * committed its transfer meanwhile, and be what emptied the wallet or filled the day's cap.
     *
     * @throws ValidationException 422 on `status` while the shop offers none, or on `telegram_id`, `amount` or
     *                             `idempotency_key`
     * @throws TooManyAttemptsException 429
     */
    public function transferById(User $from, mixed $telegramId, mixed $amount, string $key): WalletTransfer
    {
        $answered = fn(): ?WalletTransfer => ($earlier = $this->earlier($from, $key)) === null ? null : self::same($earlier, Input::telegramIdOf($telegramId), Input::amountOf($amount, Unit::Toman));
        $made = $answered();
        if ($made !== null) {
            return $made;
        }

        try {
            return $this->transfer($from, $this->recipient($from, $telegramId), $amount, $key);
        } catch (ValidationException|TooManyAttemptsException $refused) {
            return $answered() ?? throw $refused;
        }
    }

    /**
     * Send `$amount` (whole Toman, as typed or as the API writes it) from `$from`'s wallet to `$to`'s by the rules above,
     * in one transaction, once the usage `$from` owes is charged (in its own); then both told. `$key` is the website
     * request's Idempotency-Key — null from the bot, which answered the sender in place. Returns the transfer, its
     * `sender` and `recipient` as they were locked; with a key, the one it made before when another request with it got
     * there first.
     *
     * @throws ValidationException 422 on `status` while the shop offers none, or on `telegram_id`, `amount` or
     *                             `idempotency_key`
     * @throws TooManyAttemptsException 429 the sender sent TRANSFERS in the window
     */
    public function transfer(User $from, User $to, mixed $amount, ?string $key = null): WalletTransfer
    {
        $this->refuseOff();
        self::receives($from, $to);
        $amount = $this->amountOf($amount);
        $this->limiter->enforce([['wallet|transfer|' . $from->id, self::TRANSFERS, self::TRANSFER_WINDOW]], self::TOO_MANY_TRANSFERS);
        $this->usage->charge($from);

        [$transfer, $made] = $this->db->transaction(function () use ($from, $to, $amount, $key): array {
            // In id order: two customers sending each other money at once wait in turn, never on each other.
            $locked = User::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey([$from->id, $to->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $sender = $locked->get($from->id) ?? throw (new ModelNotFoundException())->setModel(User::class, [$from->id]);
            $recipient = $locked->get($to->id) ?? throw ValidationException::on('telegram_id', CustomerLookup::UNKNOWN);
            self::receives($sender, $recipient);

            // Another request with the key got here first, its transfer committed before the lock was ours. The first plain
            // read comes after that lock, so it and the day's sum see all that was committed under it, and lock no gap.
            $earlier = $key === null ? null : $this->earlier($sender, $key);
            if ($earlier !== null) {
                return [self::same($earlier, $recipient->telegram_id, $amount), false];
            }

            $this->refuseOverDailyCap($sender, $amount);
            try {
                $debit = $this->wallet->debit($sender, $amount, self::line(self::LINE_SENT, $recipient));
            } catch (InsufficientBalanceException $e) {
                throw ValidationException::on('amount', self::short($e->balance, sprintf(self::SHORT, self::money($e->balance))) . self::notCredit($sender));
            }
            $credit = $this->wallet->credit($recipient, $amount, self::line(self::LINE_RECEIVED, $sender));

            $transfer = WalletTransfer::query()->forceCreate([
                'bot_id' => $sender->bot_id,
                'sender_id' => $sender->id,
                'recipient_id' => $recipient->id,
                'amount' => $amount,
                'debit_id' => $debit->id,
                'credit_id' => $credit->id,
                'request_key' => $key,
            ]);
            $transfer->setRelation('sender', $sender)->setRelation('recipient', $recipient);
            $this->reports->walletTransferred($transfer);

            return [$transfer, true];
        }, Ledger::ATTEMPTS);
        if (!$made) {
            return $transfer;
        }

        $this->logger->info('User {from} sent {amount} from their wallet to user {to} (wallet transfer #{id})', [
            'from' => $transfer->sender_id,
            'to' => $transfer->recipient_id,
            'amount' => $transfer->amount,
            'id' => $transfer->id,
        ]);
        $this->tell($transfer, $this->notifier->walletReceived(...));
        $this->tell($transfer, fn(WalletTransfer $made) => $this->notifier->walletSent($made, answered: $key === null));

        return $transfer;
    }

    /**
     * Tells one of the two customers of a transfer that is made: a notice that fails is logged, never the request's
     * failure — its money has moved. One whose customer's account was merged into another in that moment (Accounts\
     * Services\AccountMerger took the transfer along) is told to the account that stays.
     *
     * @param \Closure(WalletTransfer): mixed $notice
     */
    private function tell(WalletTransfer $transfer, \Closure $notice): void
    {
        try {
            try {
                $notice($transfer);
            } catch (QueryException|ModelNotFoundException $e) {
                $now = WalletTransfer::query()->withoutGlobalScope(CurrentBot::SCOPE)->with(['sender', 'recipient'])->find($transfer->id);
                if ($now === null || ($now->sender_id === $transfer->sender_id && $now->recipient_id === $transfer->recipient_id)) {
                    throw $e;
                }
                $notice($now);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Wallet transfer #{id} was made, but one of its customers was not told: {message}', ['id' => $transfer->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * The amount as the rules take it: whole Toman within the shop's bounds.
     *
     * @throws ValidationException 422 on `amount`
     */
    private function amountOf(mixed $amount): string
    {
        $whole = Input::amountOf($amount, Unit::Toman);
        if ($whole === null || $whole <= 0) {
            throw ValidationException::on('amount', Validation::notWholeToman('مبلغ'));
        }
        [$min, $max] = $this->bounds();
        if (Money::compare($whole, $min) < 0) {
            throw ValidationException::on('amount', sprintf(self::BELOW, self::money($min)));
        }
        if (Money::compare($whole, $max) > 0) {
            throw ValidationException::on('amount', sprintf(self::ABOVE, self::money($max)));
        }

        return Money::normalize($whole);
    }

    /**
     * Refuse what would take the sender past the daily cap — read under their row's lock, so two transfers at once are
     * summed one after the other.
     *
     * @throws ValidationException 422 on `amount`
     */
    private function refuseOverDailyCap(User $sender, string $amount): void
    {
        $cap = $this->dailyCap();
        if ($cap === null) {
            return;
        }

        $left = Money::subtract($cap, $this->sentToday($sender));
        if (Money::compare($amount, $left) > 0) {
            [$min] = $this->bounds();
            throw ValidationException::on('amount', Money::compare($left, $min) < 0
                ? sprintf(self::DAILY_SPENT, self::money($cap))
                : sprintf(self::DAILY, self::money($cap), self::money($left)));
        }
    }

    /** What `$from` sent since today began on the shop's clock. */
    private function sentToday(User $from): string
    {
        return Money::normalize((string) WalletTransfer::query()
            ->withoutGlobalScope(CurrentBot::SCOPE)
            ->where('sender_id', $from->id)
            ->where('created_at', '>=', LocalTime::midnight())
            ->sum('amount'));
    }

    /** The transfer `$from` made with the website's key `$key`, if any. */
    private function earlier(User $from, string $key): ?WalletTransfer
    {
        return WalletTransfer::query()->withoutGlobalScope(CurrentBot::SCOPE)->with('recipient')->where('sender_id', $from->id)->where('request_key', $key)->first();
    }

    /**
     * The transfer a key made, answering the same request again: to the same Telegram id, the same amount.
     *
     * @throws ValidationException 422 on `idempotency_key`: the key was sent with another recipient or amount
     */
    private static function same(WalletTransfer $earlier, ?int $telegramId, int|string|null $amount): WalletTransfer
    {
        if ($telegramId === null || $telegramId !== $earlier->recipient->telegram_id || $amount === null || Money::compare($amount, $earlier->amount) !== 0) {
            throw ValidationException::on('idempotency_key', self::KEY_REUSED);
        }

        return $earlier;
    }

    /**
     * Refuse a recipient money may not go to: a customer of another shop, the sender, a banned account.
     *
     * @throws ValidationException 422 on `telegram_id`
     */
    private static function receives(User $from, User $to): void
    {
        $refusal = match (true) {
            (int) $to->bot_id !== (int) $from->bot_id => CustomerLookup::UNKNOWN,
            (int) $to->id === (int) $from->id => self::TO_THEMSELVES,
            $to->isBanned() => self::BANNED,
            default => null,
        };
        if ($refusal !== null) {
            throw ValidationException::on('telegram_id', $refusal);
        }
    }

    /** @throws ValidationException 422 while the shop does not let its customers send money */
    private function refuseOff(): void
    {
        if (!$this->offered()) {
            throw ValidationException::on('status', self::OFF);
        }
    }

    /** A ledger line naming the other customer: «انتقال موجودی به Sara Ahmadi (@sara)». */
    private static function line(string $line, User $other): string
    {
        return sprintf($line, Text::fit($other->shownAs(), self::PARTY_MAX));
    }

    /** A wallet of `$balance` that cannot send: `$words` (TOO_LITTLE, SHORT) — IN_DEBT with its debt below zero. */
    private static function short(string $balance, string $words): string
    {
        return Money::compare($balance, 0) < 0 ? sprintf(self::IN_DEBT, self::money(Money::subtract(0, $balance))) : $words;
    }

    /** NOT_CREDIT for an agent with credit, whose refusal would otherwise read as if the credit were short. */
    private static function notCredit(User $user): string
    {
        return Money::isPositive($user->credit()) ? self::NOT_CREDIT : '';
    }

    /** An amount in a refusal, in the style of the customer the work answers (CustomerPriceStyle): full Toman outside one. */
    private static function money(string $toman): string
    {
        return CustomerPriceStyle::orCanonical()->format($toman);
    }
}
