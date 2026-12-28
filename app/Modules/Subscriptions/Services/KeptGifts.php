<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Database\Ledger;
use App\Modules\Bots\Models\Bot;
use App\Modules\Subscriptions\DTO\GiftFor;
use App\Modules\Subscriptions\DTO\KeptGift;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\TestAccount;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * The gifts of days and traffic on their way to a panel (`kept_gifts`): each kept before the panel is asked and gone once
 * it is known what became of it, so one a process died on, or whose panel never answered, is neither given again nor
 * taken for not given. A paid change is kept on its order (`orders.sending`); a gift has none. A row outlives its
 * service: what it was of is still to be settled. A prize of the wheel or the draw is kept from the transaction that
 * makes its row, whatever it is (Rewards\Services\Rewards::owe()): Toman and a plan too, with no service. A free test
 * about to be made has no order either: its client is kept here too (KeptClients); nor has a queued period being begun
 * (keepPeriod()).
 */
final class KeptGifts
{
    /** The kind of a free test's client (keepTest()), beside GiftFor's. */
    public const TEST = 'test';

    /** The kind of a queued period being begun (keepPeriod()). */
    public const PERIOD = 'period';

    private const TABLE = 'kept_gifts';

    /** The service of a prize that goes to none, and of a test's client not recorded yet: none has this id. */
    private const NO_SERVICE = 0;

    /** `state`: its process is at it — or died —, or nobody can say whether the panel took it. */
    private const SENDING = 'sending';
    private const UNSURE = 'unsure';

    /**
     * A gift nobody could say was given is asked about this long (seconds) after its panel fell silent: a slow one may
     * still be at it.
     */
    private const ASK_AFTER = 300;

    public function __construct(private readonly ConnectionInterface $db) {}

    /** The gift is about to be given to the service: kept until forget(). */
    public function begin(Subscription $service, GiftFor $gift): void
    {
        $this->keep($service->shop(), $service->id, $gift);
    }

    /** begin() for a prize that goes to no service there is — Toman, or a plan's free service — of a customer of `$shop`. */
    public function beginWithout(Bot $shop, GiftFor $gift): void
    {
        $this->keep($shop, self::NO_SERVICE, $gift);
    }

    private function keep(Bot $shop, int $service, GiftFor $gift): void
    {
        $this->rows()->insert([
            'bot_id' => $shop->id,
            'subscription_id' => $service,
            'kind' => $gift->kind,
            'subject_id' => $gift->id,
            'state' => self::SENDING,
            'details' => self::encoded($gift->besides),
            'created_at' => now()->utc(),
        ]);
    }

    /** What begin() (`$service`) or beginWithout() (null) kept of the gift, as it is now; null once it is settled. */
    public function kept(GiftFor $gift, ?Subscription $service): ?KeptGift
    {
        return $this->find($service->id ?? self::NO_SERVICE, $gift->kind, $gift->id);
    }

    /**
     * The client a free test is about to make (KeptClients), with no service yet: kept until forget(), in place of the one
     * kept for it before.
     *
     * @param array<string, mixed> $client
     */
    public function keepTest(TestAccount $test, array $client): void
    {
        $this->rows()->updateOrInsert(['subscription_id' => self::NO_SERVICE, 'kind' => self::TEST, 'subject_id' => $test->id], [
            'bot_id' => $test->shop()->id,
            'state' => self::SENDING,
            'details' => self::encoded($client),
            'created_at' => now()->utc(),
        ]);
    }

    /**
     * The queued period the service is about to begin, or is beginning (ProvisioningService::startNextPeriod()): `$values`
     * say which, and whether its counters were emptied. One a service, in place of the one before it; no gift, and never
     * due(): the next try at the period reads it, and it is forgotten once the period is no longer queued.
     *
     * @param array<string, int|bool> $values
     */
    public function keepPeriod(Subscription $service, array $values): void
    {
        $this->rows()->updateOrInsert(['subscription_id' => $service->id, 'kind' => self::PERIOD, 'subject_id' => $service->id], [
            'bot_id' => $service->shop()->id,
            'state' => self::SENDING,
            'details' => self::encoded($values),
            'created_at' => now()->utc(),
        ]);
    }

    /** What keepPeriod() kept for the service; null for none. */
    public function period(Subscription $service): ?KeptGift
    {
        return $this->find($service->id, self::PERIOD, $service->id);
    }

    /** What keepTest() kept for the test `$id`; null for none. */
    public function test(int $id): ?KeptGift
    {
        return $this->find(self::NO_SERVICE, self::TEST, $id);
    }

    /** The gift as it is kept now; null once it is known what became of it. */
    public function find(int $service, string $kind, int $id): ?KeptGift
    {
        return self::read($this->rows()->where('subscription_id', $service)->where('kind', $kind)->where('subject_id', $id)->first());
    }

    /** @return list<KeptGift> Those of the service, oldest first */
    public function of(int $service): array
    {
        return self::all($this->rows()->where('subscription_id', $service));
    }

    /**
     * Those of `$kinds` whose time to be settled has come, oldest first — a shop's, or every shop's: one that turned unsure
     * a while ago, or one begun so long ago that its process died.
     *
     * @param list<string> $kinds
     * @return list<KeptGift>
     */
    public function due(array $kinds, ?int $shop = null): array
    {
        $begun = static fn(string $state, int $before): \Closure => static fn(Builder $query): Builder => $query
            ->where('state', $state)->where('created_at', '<=', now()->utc()->subSeconds($before));

        return self::all($this->rows()
            ->whereIn('kind', $kinds)
            ->when($shop !== null, static fn(Builder $query): Builder => $query->where('bot_id', $shop))
            ->where(static fn(Builder $query): Builder => $query
                ->where($begun(self::UNSURE, self::ASK_AFTER))
                ->orWhere($begun(self::SENDING, ProvisioningService::LONGEST_SILENCE))));
    }

    /**
     * Keep `$values` with the gift, over what it holds by now — `unsure` as its state, its `created_at` then the moment it
     * turned so, which due() counts from —; false when it is gone: settled by another process.
     *
     * @param array<string, mixed> $values
     */
    public function note(KeptGift $gift, array $values): bool
    {
        return $this->db->transaction(function () use ($gift, $values): bool {
            $now = $this->locked($gift);
            if ($now === null) {
                return false;
            }
            $unsure = (bool) ($values['unsure'] ?? $now->unsure);
            unset($values['unsure']);

            return $this->rows()->where('id', $gift->row)->update([
                'state' => $unsure ? self::UNSURE : self::SENDING,
                'details' => self::encoded($values + $now->values),
            ] + ($unsure && !$now->unsure ? ['created_at' => now()->utc()] : [])) === 1;
        }, Ledger::ATTEMPTS);
    }

    /** What became of the gift is known. */
    public function forget(?KeptGift $gift): void
    {
        if ($gift !== null) {
            $this->rows()->where('id', $gift->row)->delete();
        }
    }

    /**
     * forget() for whoever counts the gift, gives back what was spent on it or tells its customer: the gift as it was kept
     * until now, or null when another process settled it, and did that, first. In the transaction that writes what became
     * of it, so of two only one does.
     */
    public function take(KeptGift $gift): ?KeptGift
    {
        $now = $this->locked($gift);
        $this->forget($now);

        return $now;
    }

    /** The gift as it is kept now, nobody else's to settle until the caller's transaction ends; null once it is settled. */
    public function locked(KeptGift $gift): ?KeptGift
    {
        return self::read($this->rows()->where('id', $gift->row)->lockForUpdate()->first());
    }

    private function rows(): Builder
    {
        return $this->db->table(self::TABLE);
    }

    /** @return list<KeptGift> */
    private static function all(Builder $rows): array
    {
        return array_values(array_filter($rows->orderBy('id')->get()->map(self::read(...))->all()));
    }

    private static function read(?\stdClass $row): ?KeptGift
    {
        if ($row === null) {
            return null;
        }
        $details = json_decode((string) $row->details, true);

        return new KeptGift((int) $row->id, (int) $row->bot_id, (int) $row->subscription_id, (string) $row->kind, (int) $row->subject_id, $row->state === self::UNSURE, is_array($details) ? $details : []);
    }

    /** @param array<string, mixed> $values */
    private static function encoded(array $values): string
    {
        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
