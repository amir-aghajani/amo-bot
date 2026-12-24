<?php

declare(strict_types=1);

namespace App\Modules\Agency\Services;

use App\Core\Database\Ledger;
use App\Core\Database\Page;
use App\Core\Database\PageRequest;
use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Agency\Enums\TrafficTransactionType;
use App\Modules\Agency\Exceptions\TrafficShortException;
use App\Modules\Agency\Models\TrafficTransaction;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Backups\Contracts\AgentTraffic;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Messages;
use App\Support\Persian;
use Illuminate\Database\Eloquent\Collection;

/**
 * An agent's prepaid traffic: the one writer of `traffic_transactions` (through Core\Database\Ledger), whose last line
 * is what their bot may still sell. Bought from the main bot (add(), taken back by a refund); drawn by every delivery
 * of their bot, once per order, and given back if it fails or is refunded (draw(), giveBack()) — what is left of it when
 * its service is deleted with part of its price given back (giveBackLeft()); drawn for an extension a shop gives one of
 * their services (extending()) and for a free test account their bot makes (drawTest()); drawn by the traffic their
 * «پرداخت به ازای مصرف» services use as it is charged (meter(), drawRemoved()); set right by the owner (adjust()). What
 * it cannot cover fails with TrafficShortException — but what is out already: the usage charged, and a renewal or extra
 * traffic its panel was found holding. These alone may take the balance below zero, a debt the agent's next traffic covers.
 */
final class TrafficPool implements AgentTraffic
{
    public const LINE_PURCHASE = 'خرید %s · سفارش #%d';
    public const LINE_SALE = 'فروش · سفارش #%d';
    public const LINE_RENEWAL = 'تمدید · سفارش #%d';
    public const LINE_EXTRA = 'حجم اضافه · سفارش #%d';
    public const LINE_GIVEN_BACK = 'بازگشت حجم سفارش ناموفق #%d';
    public const LINE_REFUNDED = 'بازگشت حجم سفارش بازپرداخت‌شده #%d';
    /** The traffic left of an order whose service support deleted, with part of its price given back (giveBackLeft()). */
    public const LINE_LEFT_BACK = 'بازگشت حجم مصرف‌نشده سرویس حذف‌شده · سفارش #%d';
    /** A renewal ahead replaced by a newer one: what its customer had not used of it (OrderService). */
    public const LINE_REPLACED = 'بازگشت حجم مصرف‌نشده تمدید جایگزین‌شده · سفارش #%d';
    public const LINE_TAKEN_BACK = 'برگشت خرید حجم · سفارش #%d';
    /** The service's panel name; the panels put the line's kind («افزایش حجم», «بازگشت حجم») before it. */
    public const LINE_EXTENSION = 'سرویس %s';
    public const LINE_EXTENSION_GIVEN_BACK = 'افزایش ناموفق · سرویس %s';
    /** A free test account the agent's bot made: the service's panel name. */
    public const LINE_TEST = 'اکانت تست · سرویس %s';
    /** An adjustment the shop wrote no note for. */
    public const LINE_ADJUSTED = 'اصلاح از طرف پشتیبانی';
    /**
     * The traffic a «پرداخت به ازای مصرف» service used (meter()): its client name — Latin, set apart as one piece so the
     * Persian line around it keeps its order wherever the line is shown.
     */
    public const LINE_USAGE = "مصرف سرویس \u{2068}%s\u{2069}";
    /** What such services used and it had not given yet as a restore of the shop's backup removed them (drawRemoved()). */
    public const LINE_REMOVED = 'مصرف %s سرویس که با بازگردانی پشتیبان حذف شد';

    public function __construct(
        private readonly Ledger $ledger,
        private readonly Reviewers $reviewers,
    ) {}

    /**
     * What an order of an agent's bot draws: extra traffic's own bytes, else the traffic it puts on its service, as its
     * delivery reads it (ProvisioningService): the order's own with its gifts' (Order::givenPackage(): its plan's, or one
     * built), a renewal of none its service's plan's.
     */
    public static function bytesFor(Order $order): int
    {
        if ($order->type === OrderType::ExtraTraffic) {
            return (int) $order->traffic_bytes;
        }

        return ($order->givenPackage() ?? $order->subscription?->plan?->package())->bytes ?? 0;
    }

    /** Adds traffic the agent bought (its traffic order delivered), in the caller's transaction when there is one. */
    public function add(Bot $bot, int $bytes, ?Order $order = null): void
    {
        $description = $order !== null ? sprintf(self::LINE_PURCHASE, Messages::bytes($bytes), $order->id) : null;

        $this->write($bot, static fn(): array => [TrafficTransactionType::Purchase, $bytes, $order, $description]);
    }

    /** Takes back what a refunded traffic order added, in the caller's transaction; false when it was sold since. */
    public function takeBack(Order $order, Bot $bot): bool
    {
        $bytes = (int) $order->traffic_bytes;

        return $this->write($bot, static fn(int $balance): ?array => $balance < $bytes ? null : [TrafficTransactionType::Refund, -$bytes, $order, sprintf(self::LINE_TAKEN_BACK, $order->id)]) !== null;
    }

    /**
     * Adds (or, negative, removes) `$bytes` with the reason the agent reads, under the actor's name — and under the
     * request's Idempotency-Key `$key` when it sent one: the same adjustment asked again is answered by the line it wrote
     * (`wasRecentlyCreated` false), never made twice. An addition is taken whatever the balance — one below zero (usage
     * charged past it: meter()) rises by it, still below zero or not.
     *
     * @throws ValidationException 422 on `gb` when a removal would take the pool below zero
     * @throws KeyReusedException 422 on `idempotency_key`: the key wrote another line
     */
    public function adjust(Bot $bot, Actor $actor, int $bytes, ?string $description, ?string $key = null): TrafficTransaction
    {
        $description = mb_substr($description ?? self::LINE_ADJUSTED, 0, 255);
        $line = $this->write($bot, static function (int $balance) use ($bytes, $description): array {
            if ($bytes < 0 && $balance + $bytes < 0) {
                throw ValidationException::on('gb', 'حجم باقی‌مانده نماینده از این کمتر است.');
            }

            return [TrafficTransactionType::Adjust, $bytes, null, $description];
        }, $actor->reviewer, $key) ?? throw new \LogicException('An adjustment writes its line.');

        $same = $line->wasRecentlyCreated || ($line->type === TrafficTransactionType::Adjust && $line->bytes === $bytes && $line->description === $description);

        return $same ? $line : throw new KeyReusedException();
    }

    /**
     * Draws the order's traffic from its bot's pool — once: an order whose traffic is already out (a delivery resumed
     * after its process died) draws nothing more. `$alongside`: traffic the same delivery gives back (the renewals a
     * renewal replaces), counted as there. A purchase of a «پرداخت به ازای مصرف» plan draws nothing: its service has no
     * quota, and draws the traffic it uses as it is charged. `$given`: the service has it on its panel already (a change a
     * try before made there), so it is drawn whatever the pool has, below zero if it must be.
     *
     * @throws TrafficShortException when the pool does not have it (Bot::trafficRefusal())
     */
    public function draw(Order $order, Bot $bot, int $alongside = 0, bool $given = false): void
    {
        if ($order->type === OrderType::Purchase && $order->plan?->isUsage() === true) {
            return;
        }
        $bytes = self::bytesFor($order);
        $this->write($bot, static function (int $balance) use ($order, $bytes, $alongside, $given): ?array {
            if (self::netFor($order) < 0) {
                return null;
            }
            $refusal = $given ? null : Bot::trafficRefusal($bytes, $balance + $alongside);
            if ($refusal !== null) {
                throw new TrafficShortException($refusal);
            }

            return match ($order->type) {
                OrderType::Renewal => [TrafficTransactionType::Renewal, -$bytes, $order, sprintf(self::LINE_RENEWAL, $order->id)],
                OrderType::ExtraTraffic => [TrafficTransactionType::Sale, -$bytes, $order, sprintf(self::LINE_EXTRA, $order->id)],
                default => [TrafficTransactionType::Sale, -$bytes, $order, sprintf(self::LINE_SALE, $order->id)],
            };
        });
    }

    /** Whether the order's traffic is out of its agent's pool: its delivery drew it, and nothing gave it back. */
    public static function drew(Order $order): bool
    {
        return self::netFor($order) < 0;
    }

    /** Gives back what a failed — or `$refunded` — delivery drew (once; nothing when it drew nothing). */
    public function giveBack(Order $order, Bot $bot, bool $refunded = false): void
    {
        $this->write($bot, static function () use ($order, $refunded): ?array {
            $net = self::netFor($order);

            return $net < 0 ? [TrafficTransactionType::Refund, -$net, $order, sprintf($refunded ? self::LINE_REFUNDED : self::LINE_GIVEN_BACK, $order->id)] : null;
        });
    }

    /**
     * Gives back `$bytes` of what a delivered order drew — the traffic left of it when support deleted its service with
     * part of its price given back (Subscriptions\Services\RefundQuotes::give(), in that transaction; never while its
     * client stays on its panel, using it), or a renewal replaced (`$line` LINE_REPLACED) —, at most what it still has out
     * of the pool: nothing for one that drew nothing, or whose traffic came back already.
     */
    public function giveBackLeft(Order $order, Bot $bot, int $bytes, string $line = self::LINE_LEFT_BACK): void
    {
        $this->write($bot, static function () use ($order, $bytes, $line): ?array {
            $back = min($bytes, -self::netFor($order));

            return $back > 0 ? [TrafficTransactionType::Refund, $back, $order, sprintf($line, $order->id)] : null;
        });
    }

    /**
     * Runs `$work` — giving one of the bot's services `$bytes` more — with that traffic drawn from the pool first and
     * given back if the work throws.
     *
     * @template T
     * @param \Closure(): T $work
     * @param-immediately-invoked-callable $work
     * @return T
     * @throws TrafficShortException when the pool does not have it — before `$work` runs
     */
    public function extending(Subscription $subscription, Actor $actor, int $bytes, \Closure $work): mixed
    {
        $this->drawExtension($subscription, $actor, $bytes);

        try {
            return $work();
        } catch (\Throwable $e) {
            $this->giveBackExtension($subscription->shop(), $bytes, $subscription->remote_name, $actor);

            throw $e;
        }
    }

    /**
     * Draws the `$bytes` one of the bot's services is about to be given more — in the caller's transaction when it keeps
     * with it what they were drawn for (a prize: Rewards\Services\Rewards).
     *
     * @throws TrafficShortException when the pool does not have it
     */
    public function drawExtension(Subscription $subscription, Actor $actor, int $bytes): void
    {
        $this->write($subscription->shop(), static function (int $balance) use ($subscription, $bytes): array {
            if ($balance < $bytes) {
                throw new TrafficShortException(sprintf(TrafficShortException::EXTENSION, Messages::bytes($bytes), Messages::bytes(max(0, $balance))));
            }

            return [TrafficTransactionType::Extension, -$bytes, null, sprintf(self::LINE_EXTENSION, $subscription->remote_name)];
        }, $actor->reviewer);
    }

    /** Gives back the `$bytes` drawn (drawExtension()) for the bot's service `$name`, which turned out not to have got them. */
    public function giveBackExtension(Bot $bot, int $bytes, string $name, Actor $actor): void
    {
        $this->write($bot, static fn(): array => [TrafficTransactionType::Refund, $bytes, null, sprintf(self::LINE_EXTENSION_GIVEN_BACK, $name)], $actor->reviewer);
    }

    /**
     * Draws a free test account's traffic for the service `$name` the bot just made — in the transaction that records the
     * test, so a test that falls through draws nothing.
     *
     * @throws TrafficShortException when the pool does not have it
     */
    public function drawTest(Bot $bot, int $bytes, string $name): void
    {
        $this->write($bot, static function (int $balance) use ($bytes, $name): array {
            if ($balance < $bytes) {
                throw new TrafficShortException(sprintf(TrafficShortException::TEST, Messages::bytes($bytes), Messages::bytes(max(0, $balance))));
            }

            return [TrafficTransactionType::Sale, -$bytes, null, sprintf(self::LINE_TEST, $name)];
        });
    }

    /**
     * Draws the `$bytes` a «پرداخت به ازای مصرف» service of the bot (`$name`, its panel name) used (Metering\Services\
     * Meter::settle(), in its transaction, on the charge that records them): never refused — they are used already —, so
     * the balance may go below zero, a debt the agent's next traffic covers. No order's: an order's draws (netFor()) never
     * count it.
     */
    public function meter(Bot $bot, int $bytes, string $name): TrafficTransaction
    {
        if ($bytes <= 0) {
            throw new \InvalidArgumentException('Usage draws a positive number of bytes.');
        }

        return $this->write($bot, static fn(): array => [TrafficTransactionType::Usage, -$bytes, null, sprintf(self::LINE_USAGE, $name)])
            ?? throw new \LogicException('Usage writes its line.');
    }

    /** meter() of the usage services a restore of the shop's backup leaves out, in one line of its own (Backups\ShopMeters). */
    public function drawRemoved(int $shop, int $bytes, int $services): void
    {
        $this->write(Bot::query()->findOrFail($shop), static fn(): array => [TrafficTransactionType::Usage, -$bytes, null, sprintf(self::LINE_REMOVED, Persian::number($services))]);
    }

    /** The pool's lines, newest first, each reviewer as its reader may see it (Reviewers). */
    public function ledger(Bot $bot, PageRequest $list): Page
    {
        return Page::fetchTogether(TrafficTransaction::query()->where('bot_id', $bot->id)->orderByDesc('id'), $list, fn(Collection $lines): array => $this->presentLines($bot, $lines));
    }

    /**
     * A page of the bot's lines, with the name of the admin who wrote each by hand (Reviewers::names()) read once for them
     * all in the bot's own shop, whoever reads it: an admin of its website gives its services more from the pool — the
     * owner's login and the agent's bot have no name —, and the owner reads it from the main shop's agency page.
     *
     * @param Collection<int, TrafficTransaction> $lines
     * @return list<array<string, mixed>>
     */
    private function presentLines(Bot $bot, Collection $lines): array
    {
        $names = CurrentBot::run($bot, fn(): array => $this->reviewers->names($lines->pluck('reviewer')));

        return array_values($lines->map(fn(TrafficTransaction $line): array => [
            'id' => $line->id,
            'type' => $line->type->value,
            'bytes' => $line->bytes,
            'balance_after' => $line->balance_after,
            'description' => $line->description,
            'order_id' => $line->order_id,
            'reviewer' => $this->reviewers->present($line->reviewer),
            'reviewer_name' => $names[$line->reviewer ?? ''] ?? null,
            'created_at' => $line->created_at?->toIso8601String(),
        ])->all());
    }

    /** The sum of an order's delivery lines: below zero while its traffic is out of the pool. */
    private static function netFor(Order $order): int
    {
        return (int) TrafficTransaction::query()
            ->where('order_id', $order->id)
            ->whereIn('type', [TrafficTransactionType::Sale->value, TrafficTransactionType::Renewal->value, TrafficTransactionType::Refund->value])
            ->sum('bytes');
    }

    /**
     * Appends the bot's next line, which `$line` builds from the current balance ([type, bytes, order, description], or
     * null for none), under the ledger's lock — kept with the request's `$key`, whose line written before is the answer
     * instead, read under the same lock (the same request again, or two at once), with nothing written.
     *
     * @param \Closure(int): (array{TrafficTransactionType, int, Order|null, string|null}|null) $line
     */
    private function write(Bot $bot, \Closure $line, ?string $reviewer = null, ?string $key = null): ?TrafficTransaction
    {
        return $this->ledger->append($bot, 'traffic_transactions', 'bot_id', static function (string $last) use ($bot, $line, $reviewer, $key): ?TrafficTransaction {
            $earlier = $key === null ? null : TrafficTransaction::query()->where('bot_id', $bot->id)->where('request_key', $key)->lockForUpdate()->first();
            if ($earlier !== null) {
                return $earlier;
            }
            $balance = (int) $last;
            $move = $line($balance);
            if ($move === null) {
                return null;
            }
            [$type, $bytes, $order, $description] = $move;

            return TrafficTransaction::query()->create([
                'bot_id' => $bot->id,
                'type' => $type,
                'bytes' => $bytes,
                'balance_after' => $balance + $bytes,
                'description' => $description !== null ? mb_substr($description, 0, 255) : null,
                'order_id' => $order?->id,
                'reviewer' => $reviewer,
                'request_key' => $key,
            ]);
        });
    }
}
