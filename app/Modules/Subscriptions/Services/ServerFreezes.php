<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Database\Lease;
use App\Core\Database\Ledger;
use App\Core\Database\Unreachable;
use App\Core\Exceptions\ValidationException;
use App\Core\Scheduling\Budget;
use App\Modules\Auth\Actor;
use App\Modules\Metering\Services\Meter;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Api\Pacer;
use App\Support\Input;
use App\Support\Text;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * «توقف سرویس‌ها»: every running service of a server frozen, for as long as the owner leaves it so — a server in trouble
 * costs its customers nothing. A freeze is the server's (`servers.frozen_at`), and its services follow: each is marked
 * frozen (SubscriptionStatus::Frozen) the moment the server is, its time and traffic standing still from then on
 * (Subscription::at()), and then switched off on its panel (ProvisioningService::freeze()), one after another as the
 * panel answers. The server takes no new client and no renewal meanwhile (ServerReadiness, Server::renews()); what was
 * paid for before is delivered with the client left off.
 *
 * Started again, each service is given back what it had — its end as far ahead as it was — and switched on
 * (ProvisioningService::thaw()); until its panel takes that it stays frozen, and loses nothing. A service moved to another
 * server runs there at once.
 *
 * Both are work past the request that asked for them: run() does a few seconds of it while the server's page is open,
 * and Tasks\ServerFreezesTask the rest, every minute. Nothing of it needs a hold of its own: each service's change holds
 * the service, and each step is claimed by one conditional UPDATE. A service that was being changed, or sold, as its
 * server was frozen is marked by the next run; so is one that had ended and runs again by a renewal paid for before.
 */
final class ServerFreezes
{
    /** A panel whose clients are not switched off and on with their traffic kept (Capabilities::$switches). */
    public const NO_SWITCH = 'پنل این سرور سرویس را طوری خاموش و روشن نمی‌کند که حساب حجمش درست بماند؛ سرویس‌هایش متوقف نمی‌شوند، ولی خرید و تمدید آن را می‌توانید ببندید.';

    /** A server selling fixed packages: a service's days are its panel's to count. */
    public const PACKAGES = 'این سرور پکیجی است و زمان سرویس‌هایش را خود پنل می‌شمارد؛ سرویس‌هایش متوقف نمی‌شوند، ولی خرید و تمدید آن را می‌توانید ببندید.';

    /** What its customers are told changed, on a server someone let run again meanwhile. */
    private const NOT_FROZEN = 'سرویس‌های این سرور دیگر متوقف نیستند.';

    /** The longest failure kept (`freeze_failure`). */
    private const TEXT_MAX = 500;

    /** Services marked in one statement. */
    private const BATCH = 500;

    /** Minutes a panel that refused to switch a service is not asked again for it. */
    private const RETRY_MINUTES = 10;

    /** The part of a run's time its panels are asked in, before the customers are told. */
    private const SWITCHING = 0.7;

    public function __construct(
        private readonly Connection $db,
        private readonly ProviderRegistry $providers,
        private readonly ProvisioningService $provisioning,
        private readonly Meter $meter,
        private readonly CustomerNotifier $notifier,
        private readonly Pacer $pacer,
        private readonly LoggerInterface $logger,
    ) {}

    /** Why the server's services cannot be frozen, in words; null when they can. */
    public function refusal(Server $server): ?string
    {
        return match (true) {
            !$this->providers->has($server->driver) => ServerReadiness::NO_CONNECTOR,
            $this->providers->sellsPackages($server) => self::PACKAGES,
            !$this->providers->capabilities($server)->switches => self::NO_SWITCH,
            default => null,
        };
    }

    /**
     * Freeze the server's services: every running one is marked now, and switched off by the runs to come (run()). On a
     * server frozen already it changes what its customers are told alone (retell()).
     *
     * @param array<string, mixed> $input {reason?, notify?} — the reason is the customers' to read; told unless `notify` is off
     * @throws ValidationException 422 on `reason` or `notify`, or on `status`: its panel cannot (refusal())
     */
    public function freeze(Server $server, array $input, Actor $actor): void
    {
        if ($server->isFrozen()) {
            $this->retell($server, $input);

            return;
        }
        $told = ['freeze_reason' => Input::note($input, 'reason'), 'freeze_notify' => Input::switch($input, 'notify', true)];
        $refusal = $this->refusal($server);
        if ($refusal !== null) {
            throw ValidationException::on('status', $refusal);
        }
        self::keep($server, ['frozen_at' => now(), 'freeze_failure' => null] + $told);
        // Left from the freeze before, still to run again: they stay as they are, and each is looked at again — its panel may
        // have switched it on, its answer lost.
        self::askAgain($server, ['frozen_off' => false]);
        $this->logger->info('The services of server {id} ({name}) were frozen by {actor}', ['id' => $server->id, 'name' => $server->name, 'actor' => $actor->label()]);
        $this->mark($server);
    }

    /**
     * Change what the customers of a frozen server are told: the reason, as their services show it from now on, and
     * whether they are told at all — those who were not yet. What is not sent stays.
     *
     * @param array<string, mixed> $input {reason?, notify?}
     * @throws ValidationException 422 on `reason` or `notify`, or on `status`: its services run again
     */
    public function retell(Server $server, array $input): void
    {
        if (!$server->isFrozen()) {
            throw ValidationException::on('status', self::NOT_FROZEN);
        }
        self::keep($server, [
            'freeze_reason' => array_key_exists('reason', $input) ? Input::note($input, 'reason') : $server->freeze_reason,
            'freeze_notify' => Input::switch($input, 'notify', $server->freeze_notify),
        ]);
    }

    /** Let the server's services run again, each with what it had: the runs to come switch them on (run()). Nothing for one not frozen. */
    public function unfreeze(Server $server, Actor $actor): void
    {
        if (!$server->isFrozen()) {
            return;
        }
        self::keep($server, ['frozen_at' => null, 'freeze_failure' => null, 'renewals_opened_at' => now()]);
        self::askAgain($server);
        $this->logger->info('The services of server {id} ({name}) run again, by {actor}', ['id' => $server->id, 'name' => $server->name, 'actor' => $actor->label()]);
    }

    /**
     * Carry on with the freezes, and with what comes back from one, until `$until` (a Budget's) — of `$only` alone, for its
     * open page —: services that run on a frozen server marked, each panel asked for its own in turn, then the customers
     * told.
     */
    public function run(float $until, ?Server $only = null): void
    {
        foreach ($only === null ? Server::query()->whereNotNull('frozen_at')->get() : [$only] as $server) {
            if ($server->isFrozen()) {
                $this->mark($server);
            }
        }

        $now = Budget::now();
        $switching = $now + max(0.0, $until - $now) * self::SWITCHING;
        $servers = Server::query()->whereIn('id', self::frozen($only)->distinct()->pluck('server_id'))->orderBy('id')->get();
        foreach ($servers as $i => $server) {
            // Its share of what is left: a panel that is slow keeps no other's services waiting.
            $left = $switching - Budget::now();
            if ($left <= 0) {
                break;
            }
            $this->work($server, Budget::now() + $left / ($servers->count() - $i));
        }
        $this->tell($until, $only);
    }

    /**
     * How the freeze stands, for the server's page: since when, what its customers are told, how many services are frozen
     * and how many of them are off on the panel — once it runs again, those still to be switched on —, and what the work
     * waits for. `working` while the page is to ask for more of it (run()).
     *
     * @return array{frozen_at: string|null, reason: string|null, notify: bool, refusal: string|null, services: int, off: int, working: bool, waiting_reason: string|null, last_failure: string|null}
     */
    public function present(Server $server): array
    {
        $counts = self::frozen($server)->toBase()->selectRaw('COUNT(*) AS services')->selectRaw('SUM(CASE WHEN frozen_off = 1 THEN 1 ELSE 0 END) AS off')->first();
        $services = (int) ($counts->services ?? 0);
        $off = (int) ($counts->off ?? 0);
        $left = $server->isFrozen() ? $services - $off : $services;
        $waiting = match (true) {
            $left === 0 => null,
            !$this->providers->has($server->driver) => ServerReadiness::NO_CONNECTOR,
            $server->isBackingOff() && $server->last_error !== null => ProviderErrorPresenter::split($server->last_error)['message'],
            default => null,
        };

        return [
            'frozen_at' => $server->frozen_at?->toIso8601String(),
            'reason' => $server->freeze_reason,
            'notify' => $server->freeze_notify,
            'refusal' => $this->refusal($server),
            'services' => $services,
            'off' => $off,
            'working' => $waiting === null && self::due($server)->exists(),
            'waiting_reason' => $waiting,
            'last_failure' => $left === 0 ? null : $server->freeze_failure,
        ];
    }

    /**
     * Every running service of the frozen server marked frozen from now: its dates are as they stand at this moment. One
     * that is over already stays what it is, and one a change holds, or whose move to another server is under way, waits
     * for the next run.
     */
    private function mark(Server $server): void
    {
        do {
            $now = now();
            $running = static fn(): Builder => Lease::whereFree(Subscription::active(Subscription::acrossShops()))
                ->where('server_id', $server->id)
                ->whereNull('moving')
                ->where(static fn(Builder $ends) => $ends->whereNull('expires_at')->orWhere('expires_at', '>', $now));
            $ids = $running()->orderBy('id')->limit(self::BATCH)->pluck('id')->all();
            $marked = $ids === [] ? 0 : $this->db->transaction(static fn(): int => $running()->whereKey($ids)
                ->whereIn('server_id', Server::query()->whereKey($server->id)->whereNotNull('frozen_at')->select('id'))
                ->update(['status' => SubscriptionStatus::Frozen->value, 'frozen_at' => $now, 'frozen_off' => false, 'freeze_tried_at' => null]), Ledger::ATTEMPTS);
        } while ($marked > 0 && count($ids) === self::BATCH);
    }

    /**
     * The server's services switched off, or on again, one after another until `$until`: those never asked for first. One
     * its panel refuses waits RETRY_MINUTES, its name and why kept for the owner. So does one it gives no answer about
     * while it answers about the next: a client its panel is stuck on holds up no other. A panel that answers about
     * neither, or is never reached, ends the turn: its services wait for it to answer again (Server::isBackingOff()), the
     * ones just asked for last.
     */
    private function work(Server $server, float $until): void
    {
        if (!$this->providers->has($server->driver) || $server->isBackingOff()) {
            return;
        }
        // The service its panel gave no answer about, and that failure, until it answers about another.
        $silent = null;
        while (Budget::now() < $until) {
            $service = self::due($server)->with('server')->oldest('freeze_tried_at')->oldest('id')->first();
            if ($service === null) {
                self::settled($server);

                break;
            }
            // The owner changed their mind, or its panel stopped answering someone else.
            if ($service->server->isFrozen() !== $server->isFrozen() || ($silent === null && $service->server->isBackingOff())) {
                break;
            }
            if (!self::claim($service)) {
                continue;
            }
            try {
                $server->isFrozen() ? $this->provisioning->freeze($service) : $this->provisioning->thaw($service);
            } catch (ServiceBusyException) {
                // Another change of it is under way: in a minute.
                self::tried($service, self::RETRY_MINUTES - 1);

                continue;
            } catch (ModelNotFoundException) {
                continue; // Deleted meanwhile.
            } catch (ProviderException $e) {
                if ($e->unavailable()) {
                    if ($silent === null && $e->mayHaveBeenDone()) {
                        $silent = [$service, $e];

                        continue;
                    }
                    self::tried($service, self::RETRY_MINUTES);

                    break;
                }
                $this->failed($service, ProviderErrorPresenter::describe($e), $e);
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->failed($service, 'خطای داخلی؛ جزئیات در لاگ برنامه است.', $e);

                continue;
            }
            if ($silent !== null) {
                $this->failed($silent[0], ProviderErrorPresenter::describe($silent[1]), $silent[1]);
                $silent = null;
            }
        }
        if ($silent !== null) {
            self::tried($silent[0], self::RETRY_MINUTES);
        }
    }

    /** Its panel refused the service's switch, or the shop's own code broke at it: kept as the server's last failure, and logged. */
    private function failed(Subscription $service, string $why, \Throwable $e): void
    {
        $this->logger->log($e instanceof ProviderException ? 'warning' : 'error', 'Subscription {id} ({name}) could not be {work} on {server}: {message}', [
            'id' => $service->id,
            'name' => $service->remote_name,
            'work' => $service->server->isFrozen() ? 'frozen' : 'let run again',
            'server' => $service->server->name,
            'message' => $e->getMessage(),
            'exception' => $e,
        ]);
        self::keep($service->server, ['freeze_failure' => Text::fit("سرویس {$service->remote_name}: {$why}", self::TEXT_MAX)]);
    }

    /**
     * The customers told, at the pace of bulk sends, until `$until`: that their service is frozen, where the owner has them
     * told — not of a metered one its balance keeps off anyway —, and, those told so, that it runs again, or what keeps it
     * off still; of one that is over, or gone, by then nothing. Each is claimed before it is sent, so nobody is told twice.
     */
    private function tell(float $until, ?Server $only): void
    {
        while (Budget::now() < $until) {
            $service = self::untold($only)->with('server')->orderBy('id')->first() ?? self::backUntold($only)->with('server')->orderBy('id')->first();
            if ($service === null) {
                return;
            }
            $frozen = $service->isFrozen();
            $told = $frozen
                ? self::untold($only)->whereKey($service->id)->toBase()->update(['freeze_told_at' => now()])
                : self::backUntold($only)->whereKey($service->id)->toBase()->update(['freeze_told_at' => null]);
            if ($told !== 1) {
                continue;
            }
            if ($frozen) {
                $this->notifier->serviceFrozen($service, $service->server->freeze_reason);
            } elseif (!$service->isActive()) {
                continue;
            } elseif ($service->isMetered() && !$service->runs()) {
                $this->meter->found($service);
            } else {
                $this->notifier->serviceUnfrozen($service);
            }
            $this->pacer->pace();
        }
    }

    /**
     * Frozen services whose customers are to be told and were not.
     *
     * @return Builder<Subscription>
     */
    private static function untold(?Server $only): Builder
    {
        return self::frozen($only)->whereNull('freeze_told_at')->whereNull('meter_off_at')
            ->whereIn('server_id', Server::query()->whereNotNull('frozen_at')->where('freeze_notify', true)->select('id'));
    }

    /**
     * Services frozen no more whose customers were told that they are.
     *
     * @return Builder<Subscription>
     */
    private static function backUntold(?Server $only): Builder
    {
        return self::of($only)->whereNotNull('freeze_told_at')->where('status', '!=', SubscriptionStatus::Frozen->value);
    }

    /**
     * The server's frozen services its panel is still to be asked for: those on while they are to be off, or all of them
     * once they are to run again.
     *
     * @return Builder<Subscription>
     */
    private static function left(Server $server): Builder
    {
        return self::frozen($server)->when($server->isFrozen(), static fn(Builder $on) => $on->where('frozen_off', false));
    }

    /**
     * Those left() to ask for now: not the ones it refused lately — when that is not ahead of the clock, set back since.
     *
     * @return Builder<Subscription>
     */
    private static function due(Server $server): Builder
    {
        return self::left($server)->where(static fn(Builder $asked) => $asked->whereNull('freeze_tried_at')
            ->orWhere('freeze_tried_at', '<=', now()->subMinutes(self::RETRY_MINUTES))
            ->orWhere('freeze_tried_at', '>', now()->addSeconds(Meter::CLOCK_SLACK)));
    }

    /** @return Builder<Subscription> The frozen services, of `$only` when given, every shop's. */
    private static function frozen(?Server $only): Builder
    {
        return self::of($only)->where('status', SubscriptionStatus::Frozen->value);
    }

    /** @return Builder<Subscription> */
    private static function of(?Server $only): Builder
    {
        return Subscription::acrossShops()->when($only !== null, static fn(Builder $on) => $on->where('server_id', $only?->id));
    }

    /** The service taken to ask its panel for, before it is asked: false when another run took it since it was read. */
    private static function claim(Subscription $service): bool
    {
        $was = $service->freeze_tried_at;

        return Subscription::acrossShops()->whereKey($service->id)
            ->where(static fn(Builder $unasked) => $was === null ? $unasked->whereNull('freeze_tried_at') : $unasked->where('freeze_tried_at', $was))
            ->toBase()->update(['freeze_tried_at' => now()]) === 1;
    }

    /**
     * The service's panel was last asked for it `$minutes` ago, as the next run is to see it: RETRY_MINUTES, and it is due
     * at once, after those never asked for.
     */
    private static function tried(Subscription $service, int $minutes): void
    {
        Subscription::acrossShops()->whereKey($service->id)->toBase()->update(['freeze_tried_at' => now()->subMinutes($minutes)]);
    }

    /**
     * Every frozen service of the server is asked for afresh, `$with` written on each: what its panel refused before was
     * the other way round.
     *
     * @param array<string, mixed> $with
     */
    private static function askAgain(Server $server, array $with = []): void
    {
        self::frozen($server)->toBase()->update(['freeze_tried_at' => null] + $with);
    }

    /** No service of the server waits any more: what failed last was put right. */
    private static function settled(Server $server): void
    {
        if (!self::left($server)->exists()) {
            Server::query()->whereKey($server->id)->whereNotNull('freeze_failure')->toBase()->update(['freeze_failure' => null]);
        }
    }

    /**
     * Write `$values` on the server beside its form: whoever has that open saves it all the same (OpenedRow).
     *
     * @param array<string, mixed> $values
     */
    private static function keep(Server $server, array $values): void
    {
        Server::withoutTimestamps(static fn(): bool => $server->forceFill($values)->save());
    }
}
