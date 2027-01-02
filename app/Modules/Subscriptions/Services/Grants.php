<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Database\KeyedRequest;
use App\Core\Database\KeyedRequests;
use App\Core\Database\Lease;
use App\Core\Database\Ledger;
use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\ValidationException;
use App\Core\Scheduling\Budget;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Services\ServerHealth;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Subscriptions\DTO\Gift;
use App\Modules\Subscriptions\DTO\GiftFor;
use App\Modules\Subscriptions\DTO\KeptGift;
use App\Modules\Subscriptions\DTO\KeptMove;
use App\Modules\Subscriptions\Enums\GrantAudience;
use App\Modules\Subscriptions\Enums\GrantStatus;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\GiftUnsureException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\Grant;
use App\Modules\Subscriptions\Models\GrantPart;
use App\Modules\Subscriptions\Models\GrantShare;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\CustomerGroup;
use App\Support\Input;
use App\Support\Text;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * Days and traffic the owner gives running services — «افزودن زمان و حجم» on a server's page, «هدیه همگانی» on the
 * broadcasts page — with a reason the customers read.
 *
 * Who gets it: the active services that existed when it was issued (every bot's, but for free tests and those the wallet
 * pays as they are used: services()), narrowed by its audience (every server, the agents' bots, one customer group, one
 * server) — each written down then, once (GrantShare), or once it came into the audience (joined()) —, still so when
 * their turn comes, and running by the panel's word (share()). Services still waiting for their first connection only when the owner ticks `include_unstarted`; ended or
 * switched-off services never, nor one its days would end past the last day the shop keeps (LocalTime::LAST_DAY) — each
 * passed by, and counted. On a server that sells fixed packages a service takes no traffic, and days only where its
 * panel adds them (takes()): one that can take nothing of the grant is no part of it.
 *
 * How it runs: one part per server it reaches, each worked through one service at a time by whoever holds the part's
 * lease — the open screen, or Tasks\GrantsTask every minute —, so it finishes however many services there are. A service
 * stays in the part it was written in and is given on whatever server it is on when its turn comes, so one moved
 * meanwhile gets it once, and is counted once. Services on a panel out of reach wait (`waiting_reason`) and hold up no
 * other. Each is claimed before its panel is touched, so none is given twice; one its panel may have taken without
 * saying so, or whose process died, is looked for there later and counted for what it is (settle()). The database allows
 * one running part per server; cancelling stops every part still going, and the services reached keep what they got.
 */
final class Grants
{
    /** How many grants a card lists. */
    private const HISTORY = 10;
    /** The reach of a grant that reaches no service. */
    private const NOBODY = ['running' => 0, 'unstarted' => 0];
    /** What the text columns hold. */
    private const TEXT_MAX = 500;
    /** A cancel that found nothing running: the grant is done, or was stopped already. */
    private const NOT_RUNNING = 'این مورد دیگر در حال انجام نیست.';
    /** After why a service was not said to be given: its panel may have taken it, and is asked again (settle()). */
    private const MAYBE_GIVEN = 'شاید زمان یا حجم اضافه شده باشد؛ چند دقیقه دیگر پنل دوباره بررسی می‌شود.';
    /** What settle() found: the panel does not have it. */
    private const NOT_GIVEN = 'زمان یا حجم به این سرویس اضافه نشد؛ می‌توانید از صفحه خودش اضافه کنید.';
    /** Why a part waits for a panel other than its own server's: that server, then what is wrong with it. */
    private const ON_SERVER = 'سرور «%s»: %s';
    /** …and for the one a service's move was cut short on its way to: the service, that server, what is wrong with it. */
    private const MOVING_TO = 'انتقال سرویس %s به سرور «%s» نیمه‌کاره مانده و پنل آن سرور جواب نمی‌دهد: %s';

    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly CustomerNotifier $notifier,
        private readonly KeyedRequests $requests,
        private readonly KeptGifts $gifts,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
        private readonly Reviewers $reviewers,
        private readonly ProviderRegistry $providers,
        private readonly ServerHealth $health,
    ) {}

    /**
     * Issue a grant — {days, traffic_gb, reason?, notify?, include_unstarted?, audience: all|agents|server|group,
     * server_id?, group_id?} — with a part on every server where a service could take it. A group is one of the main
     * shop's (the mass gift is the owner's). Under the request's Idempotency-Key `$key`, when it sent one, the same grant
     * asked again — the first finished meanwhile, or still under way — is the one the key made.
     *
     * @param array<string, mixed> $input
     * @throws KeyReusedException 422 on `idempotency_key`: the key was another request's
     * @throws ValidationException on the amounts (also what a server selling fixed packages takes none of, given that one
     *                             server), the reason, `audience`, `server_id`, `group_id`, or on `grant`: a server it
     *                             would reach already has a grant under way, or no service could take it
     */
    public function start(array $input, Actor $actor, ?string $key = null): Grant
    {
        $values = $this->validate($input);
        $audience = GrantAudience::tryFrom(Input::text($input, 'audience')) ?? throw ValidationException::on('audience', 'انتخاب کنید به چه سرویس‌هایی برسد.');
        $server = null;
        if ($audience === GrantAudience::Server) {
            $server = Server::query()->find(Input::integer($input, 'server_id') ?? 0) ?? throw ValidationException::on('server_id', 'سرور را انتخاب کنید.');
        }
        $group = null;
        if ($audience === GrantAudience::Group) {
            $id = Input::integer($input, 'group_id') ?? 0;
            $group = CurrentBot::run(CurrentBot::main(), static fn(): ?CustomerGroup => CustomerGroup::query()->find($id)) ?? throw ValidationException::on('group_id', 'گروه مشتریان را انتخاب کنید.');
        }
        $request = KeyedRequest::of($key, Bot::MAIN, 'grant', $values + ['audience' => $audience->value, 'server' => $server?->id, 'group' => $group?->id]);
        $earlier = $this->requests->answered($request);
        if ($earlier !== null) {
            return Grant::query()->findOrFail((int) $earlier);
        }
        if ($server !== null) {
            $this->fitsOn($server, $values);
            $serverIds = [$server->id];
        } else {
            $reached = self::forAudience(self::services(), $audience, $group?->id)->distinct()->pluck('server_id')->map(intval(...))->all();
            $serverIds = Server::query()->whereKey($reached)->orderBy('id')->get()
                ->filter(fn(Server $on): bool => $this->gives($on, $values))
                ->map(static fn(Server $on): int => $on->id)->values()->all();
        }

        try {
            $grant = null;
            $earlier = $this->requests->record($request, function () use ($values, $audience, $server, $group, $serverIds, $actor, &$grant): int {
                $grant = Grant::query()->create($values + [
                    'audience' => $audience,
                    'customer_group_id' => $group?->id,
                    'upto_subscription_id' => (int) Subscription::acrossShops()->max('id'),
                    'reviewer' => $actor->reviewer,
                ]);
                if (!$this->divide($grant, $serverIds)) {
                    throw ValidationException::on('grant', match (true) {
                        $server !== null => 'روی این سرور سرویس فعالی نیست که این زمان یا حجم به آن برسد.',
                        $group !== null => 'مشتری‌های این گروه سرویس فعالی ندارند که این زمان یا حجم به آن برسد.',
                        default => 'سرویس فعالی نیست که این زمان یا حجم به آن برسد.',
                    });
                }

                $this->logger->info('Grant {id} issued: {days} days and {bytes} bytes on {servers} servers', ['id' => $grant->id, 'days' => $grant->days, 'bytes' => $grant->traffic_bytes, 'servers' => $grant->parts()->count()]);

                return $grant->id;
            });

            return $grant ?? Grant::query()->findOrFail((int) $earlier);
        } catch (UniqueConstraintViolationException) {
            // A part already runs on one of its servers: the database keeps one per server.
            $busy = GrantPart::running()->whereIn('server_id', $serverIds)->with('server')->first();

            throw ValidationException::on('grant', sprintf('روی سرور «%s» افزودن زمان و حجم دیگری در حال انجام است؛ صبر کنید تمام شود یا آن را لغو کنید.', $busy->server->name ?? ''));
        }
    }

    /**
     * Issue a grant to one server's services (its page) — {days, traffic_gb, reason?, notify?, include_unstarted?} — and
     * answer its one part, with its grant.
     *
     * @param array<string, mixed> $input
     * @throws KeyReusedException|ValidationException as start()
     */
    public function startOn(Server $server, array $input, Actor $actor, ?string $key = null): GrantPart
    {
        $grant = $this->start(['audience' => GrantAudience::Server->value, 'server_id' => $server->id] + $input, $actor, $key);

        return $grant->parts()->where('server_id', $server->id)->sole()->setRelation('grant', $grant);
    }

    /** An open screen's turn on the grant (Budget::screen()): its running parts, one server after another. */
    public function run(Grant $grant): void
    {
        $parts = $grant->parts()->where('status', GrantStatus::Running->value)->with('server')->get();
        $this->work($parts->each(static fn(GrantPart $part) => $part->setRelation('grant', $grant)), Budget::screen());
    }

    /**
     * An open screen's turn on one part (its server's page, Budget::screen()), unless it stopped or someone else holds
     * it.
     */
    public function runPart(GrantPart $part): void
    {
        if ($part->isRunning()) {
            $this->process($part, Budget::screen());
        }
    }

    /** Work on every running part, oldest first, until `$until` — the scheduler's turn, for parts no screen is working. */
    public function runAll(float $until): void
    {
        $this->work(GrantPart::running()->with(['grant', 'server'])->oldest('id')->get(), $until);
    }

    /**
     * Work on the part until it is done or `$until` passes, unless someone else holds it: one service at a time, each
     * claimed before its panel is touched; what this turn has to leave (GrantTurn) is the next one's. The lease lasts as
     * long as a service's hold (ProvisioningService::holdSeconds()) and every step renews it; one that ran out on a slower
     * panel, that of a server a service moved to, gives none twice: the service was claimed. True when this call finished
     * the part.
     */
    public function process(GrantPart $part, float $until): bool
    {
        $server = $part->server ?? throw new \LogicException("Grant part #{$part->id} has no server.");
        $lease = $this->db->transaction(static fn(): ?Lease => Lease::take($part, ProvisioningService::holdSeconds($server), static fn(Builder $q) => $q->where('status', GrantStatus::Running->value)), Ledger::ATTEMPTS);
        $left = new GrantTurn();

        return $lease !== null && $lease->work(
            $until,
            next: fn(): ?GrantShare => self::next($part, $left) ?? ($left->leftNothing() && $this->joined($part, $lease) ? self::next($part, $left) : null),
            step: fn(GrantShare $share): bool => $this->give($part, $share, $lease, $left),
            finish: fn(): bool => $left->leftNothing() && $this->finish($part, $lease),
        );
    }

    /**
     * Stop every running part of the grant; the services reached keep what they got.
     *
     * @throws ValidationException 422 on `status`: no part of it was still running
     */
    public function cancel(Grant $grant): void
    {
        if (GrantPart::running()->where('grant_id', $grant->id)->update(self::stopped()) === 0) {
            throw ValidationException::on('status', self::NOT_RUNNING);
        }
        $this->logger->info('Grant {id} cancelled', ['id' => $grant->id]);
    }

    /**
     * Stop the grant on one server (from its page); its other servers go on.
     *
     * @throws ValidationException 422 on `status`: it was no longer running
     */
    public function cancelPart(GrantPart $part): void
    {
        if (GrantPart::running()->whereKey($part->id)->update(self::stopped()) !== 1) {
            throw ValidationException::on('status', self::NOT_RUNNING);
        }
        $this->logger->info('Grant {id} cancelled on server {server}', ['id' => $part->grant_id, 'server' => $part->server_id]);
    }

    /**
     * Whom a new mass grant would reach, by the shop's last copy of its services: everyone, the agents, each server with
     * services, and each of the main shop's customer groups in the admin's order — two grouped reads in all. A server
     * whose services take no grant (closed()) and its services are left out.
     *
     * @return array{all: array{running: int, unstarted: int}, agents: array{running: int, unstarted: int}, servers: list<array{id: int, name: string, running: int, unstarted: int}>, groups: list<array{id: int, name: string, running: int, unstarted: int}>}
     */
    public function audience(): array
    {
        $all = $agents = self::NOBODY;
        $servers = [];
        $closed = $this->closed();
        $agentBots = Bot::activeAgents()->pluck('id')->map(intval(...))->all();
        foreach (self::tally(self::services()->whereNotIn('server_id', $closed)) as ['server' => $server, 'bot' => $bot, 'reach' => $reach]) {
            $all = self::together($all, $reach);
            $agents = in_array($bot, $agentBots, true) ? self::together($agents, $reach) : $agents;
            $servers[$server] = self::together($servers[$server] ?? self::NOBODY, $reach);
        }
        $names = Server::query()->whereIn('id', array_keys($servers))->oldest('id')->pluck('name', 'id');

        return [
            'all' => $all,
            'agents' => $agents,
            'servers' => $names->map(static fn(string $name, int $id): array => ['id' => $id, 'name' => $name] + $servers[$id])->values()->all(),
            'groups' => self::groupReach($closed),
        ];
    }

    /**
     * Whom a grant on the server would reach, by the shop's last copy of its services (every bot's): those running and
     * those still waiting for their first connection — nobody on a server whose services take no grant (takes()). The
     * panel decides when the grant runs: a customer may have connected since.
     *
     * @return array{running: int, unstarted: int}
     */
    public function reach(Server $server): array
    {
        if (!in_array(true, $this->takes($server), true)) {
            return self::NOBODY;
        }
        $reach = self::NOBODY;
        foreach (self::tally(self::services()->where('server_id', $server->id)) as $row) {
            $reach = self::together($reach, $row['reach']);
        }

        return $reach;
    }

    /** @return list<array<string, mixed>> The latest grants, newest first (the broadcasts page). */
    public function history(): array
    {
        $grants = Grant::query()->with(['parts.server', 'customerGroup'])->latest('id')->limit(self::HISTORY)->get();
        $names = $this->reviewers->names($grants->pluck('reviewer'));

        return $grants->map(fn(Grant $grant): array => $this->present($grant, $names))->values()->all();
    }

    /** @return list<array<string, mixed>> The latest grants' parts on the server, newest first (its page). */
    public function historyOn(Server $server): array
    {
        $parts = GrantPart::query()->where('server_id', $server->id)->with('grant')->latest('id')->limit(self::HISTORY)->get();
        $names = $this->reviewers->names($parts->map(static fn(GrantPart $part): ?string => $part->grant->reviewer));

        return $parts->map(fn(GrantPart $part): array => $this->presentPart($part, $names))->values()->all();
    }

    /**
     * A grant with its parts' numbers added up, and each part. Its parts and their servers, and its group, loaded.
     *
     * @param array<string, string>|null $names The names of the admins who issued grants, by reviewer (Reviewers::names()):
     *                                          read with the list (history()), else now
     * @return array<string, mixed>
     */
    public function present(Grant $grant, ?array $names = null): array
    {
        $names ??= $this->reviewers->names([$grant->reviewer]);
        $parts = $grant->parts;
        $sum = static fn(string $tally): int => (int) $parts->sum($tally);
        $server = $grant->audience === GrantAudience::Server ? $parts->first()?->server : null;
        $group = $grant->audience === GrantAudience::Group ? $grant->customerGroup : null;

        return ['id' => $grant->id] + self::terms($grant) + [
            'audience' => $grant->audience->value,
            'server' => $server !== null ? ['id' => $server->id, 'name' => $server->name] : null,
            'group' => $group !== null ? ['id' => $group->id, 'name' => $group->name] : null,
            'status' => $grant->status()->value,
            'total' => $sum('total'),
            'granted' => $sum('granted'),
            'skipped' => $sum('skipped'),
            'failed' => $sum('failed'),
            'moved' => $sum('moved'),
            'parts' => $parts->map(static fn(GrantPart $part): array => [
                'id' => $part->id,
                'server' => ['id' => $part->server_id, 'name' => $part->server->name ?? ''],
            ] + self::progress($part))->values()->all(),
            'reviewer' => $this->reviewers->present($grant->reviewer),
            'reviewer_name' => $names[$grant->reviewer ?? ''] ?? null,
            'created_at' => $grant->created_at?->toIso8601String(),
            'finished_at' => $grant->finishedAt()?->toIso8601String(),
        ];
    }

    /**
     * A part as its server's page shows it: the grant's terms and how far it got there. `mass_grant_id` is set when the
     * grant reaches beyond this server (it is on the broadcasts page too).
     *
     * @param array<string, string>|null $names As for present(): read with the list (historyOn()), else now
     * @return array<string, mixed>
     */
    public function presentPart(GrantPart $part, ?array $names = null): array
    {
        $grant = $part->grant;
        $names ??= $this->reviewers->names([$grant->reviewer]);

        return [
            'id' => $part->id,
            'mass_grant_id' => $grant->audience === GrantAudience::Server ? null : $grant->id,
            'agents_only' => $grant->audience === GrantAudience::Agents,
        ] + self::terms($grant) + self::progress($part) + [
            'reviewer' => $this->reviewers->present($grant->reviewer),
            'reviewer_name' => $names[$grant->reviewer ?? ''] ?? null,
            'created_at' => $grant->created_at?->toIso8601String(),
            'finished_at' => $part->finished_at?->toIso8601String(),
        ];
    }

    /**
     * Write the new grant's services down, each once, in a part for the server it is on — those of `$serverIds` alone.
     * One statement reads them all, so one moving meanwhile is in one part. False when there is none.
     *
     * @param list<int> $serverIds
     */
    private function divide(Grant $grant, array $serverIds): bool
    {
        $services = static fn(): Builder => self::audienceOf($grant)->whereIn('server_id', $serverIds);
        foreach ($services()->distinct()->orderBy('server_id')->pluck('server_id') as $serverId) {
            $grant->parts()->create(['server_id' => (int) $serverId, 'status' => GrantStatus::Running]);
        }
        $parts = $grant->parts()->pluck('id', 'server_id')->all();
        if ($parts === []) {
            return false;
        }

        $its = GrantPart::query()->select('id')->where('grant_id', $grant->id)->whereColumn('grant_parts.server_id', 'subscriptions.server_id');
        $this->db->table('grant_shares')->insertUsing(
            ['grant_id', 'grant_part_id', 'subscription_id'],
            $services()->toBase()->whereIn('server_id', array_keys($parts))->selectRaw('? AS grant_id', [$grant->id])->selectSub($its->toBase(), 'grant_part_id')->addSelect('subscriptions.id'),
        );
        $totals = GrantShare::query()->toBase()->where('grant_id', $grant->id)->groupBy('grant_part_id')->selectRaw('grant_part_id, COUNT(*) AS services')->pluck('services', 'grant_part_id');
        foreach ($totals as $part => $total) {
            GrantPart::query()->whereKey($part)->update(['total' => (int) $total]);
        }

        return true;
    }

    /**
     * Work on each part in turn until `$until`. One that breaks is logged and stops no other.
     *
     * @param iterable<GrantPart> $parts
     */
    private function work(iterable $parts, float $until): void
    {
        foreach ($parts as $part) {
            if (Budget::now() >= $until) {
                return;
            }
            try {
                $this->process($part, $until);
            } catch (\Throwable $e) {
                $this->logger->error('Grant {id} broke on server {server}: {message}', ['id' => $part->grant_id, 'server' => $part->server_id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /**
     * As the part runs out of services: those on its server that came into the grant's audience since it was issued — a
     * customer put in the group, a service switched on again —, written down with it and counted in its total. One read a
     * part, by what no share of the grant names yet. Not for a grant to one server, whose audience is who was on it then:
     * a service on it now and not named was moved there. True when there are any.
     */
    private function joined(GrantPart $part, Lease $lease): bool
    {
        if ($part->grant->audience === GrantAudience::Server) {
            return false;
        }

        return $this->db->transaction(function () use ($part, $lease): bool {
            if (!$lease->renew()) {
                return false;
            }
            $new = $this->db->table('grant_shares')->insertOrIgnoreUsing(
                ['grant_id', 'grant_part_id', 'subscription_id'],
                self::audienceOf($part->grant)->where('server_id', $part->server_id)
                    ->whereNotIn('id', GrantShare::query()->select('subscription_id')->where('grant_id', $part->grant_id))
                    ->toBase()->selectRaw('?, ?', [$part->grant_id, $part->id])->addSelect('id'),
            );
            if ($new > 0) {
                GrantPart::query()->whereKey($part->id)->increment('total', $new);
            }

            return $new > 0;
        }, Ledger::ATTEMPTS);
    }

    /** The part's next service to come to, in the order they were made, but those this turn leaves for a later one. */
    private static function next(GrantPart $part, GrantTurn $left): ?GrantShare
    {
        return GrantShare::toCome($part)
            ->when($left->services !== [], static fn(Builder $shares) => $shares->whereNotIn('subscription_id', $left->services))
            ->when($left->servers !== [], static fn(Builder $shares) => $shares->whereNotIn('subscription_id', Subscription::acrossShops()->select('id')->whereIn('server_id', $left->servers)))
            ->oldest('subscription_id')
            ->first();
    }

    /**
     * The next service's turn, on the server it is on now: its share given (and the customer told, if the grant says so),
     * passed by, or left for a later turn — its panel out of reach, or another change at it. False when this call must
     * stop: the part is no longer this call's (stopped, or taken over after its lease ran out).
     */
    private function give(GrantPart $part, GrantShare $share, Lease $lease, GrantTurn $left): bool
    {
        $subscription = self::audienceOf($part->grant)->with('server')->find($share->subscription_id);
        if ($subscription === null) {
            // Ended, switched off or gone since, by the shop's own copy — or no longer in the audience.
            return $this->passBy($part, $share, $lease, $left, 'skipped');
        }
        // The panels its turn asks: its server's, and first that of a move of it cut short, which is finished before anything.
        foreach (array_filter([self::movingTo($subscription), $subscription->server]) as $server) {
            if (!$server->isBackingOff() && !$this->providers->has($server->driver)) {
                $this->health->record($server, ServerReadiness::NO_CONNECTOR);
            }
            if ($server->isBackingOff()) {
                return $this->outOfReach($part, $subscription, $lease, $left, $server, (string) $server->last_error);
            }
        }
        // Renewed before the read: a worker at it keeps the part.
        if (!$this->db->transaction(static fn(): bool => $lease->renew(), Ledger::ATTEMPTS)) {
            return false;
        }

        try {
            $client = $this->provisioning->inspect($subscription);
        } catch (ProviderException $e) {
            return $e->unavailable()
                ? $this->outOfReach($part, $subscription, $lease, $left, self::silentOne($subscription), ProviderErrorPresenter::describe($e))
                : $this->passBy($part, $share, $lease, $left, 'failed', $this->failure($part, $subscription, $e));
        } catch (\Throwable $e) {
            if ($e instanceof ModelNotFoundException) {
                return $this->passBy($part, $share, $lease, $left, 'skipped');
            }
            // The shop's own failure about this one: named for the owner, and the others go on.
            $this->logger->error('Grant {id} could not read subscription {subscription}: {message}', ['id' => $part->grant_id, 'subscription' => $subscription->id, 'message' => $e->getMessage(), 'exception' => $e]);

            return $this->passBy($part, $share, $lease, $left, 'failed', $this->failure($part, $subscription, null, self::NOT_GIVEN));
        }

        $gives = $client !== null ? $this->share($part->grant, $subscription, $client) : null;
        if ($gives === null) {
            return self::isChanging($subscription, $client) ? $this->busy($subscription, $lease, $left) : $this->passBy($part, $share, $lease, $left, 'skipped');
        }

        // Claimed, and kept as a gift on its way, before the panel is touched: whatever happens next, it is never given
        // twice, and one its process died on is counted by settle().
        [$days, $bytes] = $gives;
        $elsewhere = $subscription->server_id !== $part->server_id;
        $gift = new GiftFor(GiftFor::GRANT, $part->id, static function () use ($part): void {
            GrantPart::query()->whereKey($part->id)->increment('granted');
        }, ['days' => $days, 'bytes' => $bytes]);
        $claimed = $this->db->transaction(function () use ($part, $share, $lease, $left, $elsewhere, $subscription, $gift): bool {
            if (!self::claim($part, $share, $lease, $left, $elsewhere)) {
                return false;
            }
            $this->gifts->begin($subscription, $gift);

            return true;
        }, Ledger::ATTEMPTS);
        if (!$claimed) {
            return false;
        }

        try {
            $counted = $this->provisioning->grant($subscription, $days, $bytes, $gift);
        } catch (GiftUnsureException $e) {
            // The panel may have taken it: counted failed and not retried — the service must not be given twice —, until
            // settle() finds it there or not. Days a package panel may have sold the shop cannot be looked for.
            $why = $this->failure($part, $subscription, $e->looks ? $e->getPrevious() : null, $e->looks ? self::MAYBE_GIVEN : ProvisioningService::PACKAGE_MAYBE_BOUGHT);
            $this->count($part, $subscription, 'failed', $why, $e->looks);

            return true;
        } catch (ServiceBusyException) {
            // Another change of the service is under way: back to it on the next turn.
            $this->backTo($part, $share, $subscription, $elsewhere);

            return $this->busy($subscription, $lease, $left);
        } catch (NotFoundException|ModelNotFoundException|TermTooLongException) {
            // Gone from the panel, or from the shop, since it was read — or moved on since so far that the days would end
            // it past the last day the shop keeps.
            $this->count($part, $subscription, 'skipped');

            return true;
        } catch (ProviderException $e) {
            // Refused: counted, not retried, since asking again would not change it.
            if (!$e->unavailable()) {
                $this->count($part, $subscription, 'failed', $this->failure($part, $subscription, $e));

                return true;
            }

            // The update never reached the panel: back to this service once it answers.
            $this->backTo($part, $share, $subscription, $elsewhere);

            return $this->outOfReach($part, $subscription, $lease, $left, self::silentOne($subscription), ProviderErrorPresenter::describe($e));
        } catch (\Throwable $e) {
            // The shop's own failure, and nothing was sent (ProvisioningService::grant()).
            $this->logger->error('Grant {id} broke at subscription {subscription}: {message}', ['id' => $part->grant_id, 'subscription' => $subscription->id, 'message' => $e->getMessage(), 'exception' => $e]);
            $this->count($part, $subscription, 'failed', $this->failure($part, $subscription, null, self::NOT_GIVEN));

            return true;
        }

        // Settled while this process stalled: counted, and its customer told, by who settled it.
        if ($counted && $part->grant->notify) {
            $this->notifier->serviceGranted($subscription, $days, $bytes, $part->grant->reason);
        }

        return true;
    }

    /**
     * The claimed service was given nothing that is known of: counted, with why it failed, and no longer kept as a gift on
     * its way — or kept (`$unsure`) with that, for settle() to put right. One kept no more was counted already: recorded as
     * given, or settled while this process stalled.
     *
     * @param 'failed'|'skipped' $as
     */
    private function count(GrantPart $part, Subscription $subscription, string $as, ?string $why = null, bool $unsure = false): void
    {
        $this->db->transaction(function () use ($part, $subscription, $as, $why, $unsure): void {
            $row = GrantPart::query()->whereKey($part->id)->lockForUpdate()->first();
            $kept = $this->gifts->find($subscription->id, GiftFor::GRANT, $part->id);
            if ($kept === null) {
                return;
            }
            $row?->newQuery()->whereKey($row->id)->increment($as, 1, $why === null ? [] : ['last_failure' => $why]);
            if ($unsure) {
                $this->gifts->note($kept, ['counted' => (string) $why]);
            } else {
                $this->gifts->forget($kept);
            }
        }, Ledger::ATTEMPTS);
    }

    /**
     * The service's turn has come: written on its share, in the caller's transaction, while the part is this call's.
     * `$elsewhere`: it is on another server than the part's. False when the part, or the service, is another's by now.
     */
    private static function claim(GrantPart $part, GrantShare $share, Lease $lease, GrantTurn $left, bool $elsewhere): bool
    {
        if (!$lease->write(['waiting_reason' => $left->reason]) || GrantShare::toCome($part)->whereKey($share->id)->update(['reached_at' => now()]) !== 1) {
            return false;
        }
        if ($elsewhere) {
            GrantPart::query()->whereKey($part->id)->increment('moved');
        }

        return true;
    }

    /**
     * The service's turn came to nothing before its panel was sent anything: claimed and counted at once. False as
     * claim() is.
     *
     * @param 'failed'|'skipped' $as
     */
    private function passBy(GrantPart $part, GrantShare $share, Lease $lease, GrantTurn $left, string $as, ?string $why = null): bool
    {
        $elsewhere = Subscription::acrossShops()->whereKey($share->subscription_id)->where('server_id', '!=', $part->server_id)->exists();

        return $this->db->transaction(static function () use ($part, $share, $lease, $left, $as, $why, $elsewhere): bool {
            if (!self::claim($part, $share, $lease, $left, $elsewhere)) {
                return false;
            }
            GrantPart::query()->whereKey($part->id)->increment($as, 1, $why === null ? [] : ['last_failure' => $why]);

            return true;
        }, Ledger::ATTEMPTS);
    }

    /**
     * Nothing was sent for the claimed service: its turn is still to come, whoever holds the part by now. In a part
     * another worker saw through meanwhile no turn comes any more: it is counted failed, and named. One settled while this
     * process stalled (its gift kept no more) was counted.
     */
    private function backTo(GrantPart $part, GrantShare $share, Subscription $subscription, bool $elsewhere): void
    {
        $back = $this->db->transaction(function () use ($part, $share, $subscription, $elsewhere): bool {
            $row = GrantPart::query()->whereKey($part->id)->lockForUpdate()->first();
            $kept = $this->gifts->find($subscription->id, GiftFor::GRANT, $part->id);
            if ($row === null || $kept === null) {
                return true;
            }
            if ($row->status === GrantStatus::Done) {
                return false;
            }
            GrantShare::query()->whereKey($share->id)->update(['reached_at' => null]);
            if ($elsewhere) {
                $row->newQuery()->whereKey($row->id)->decrement('moved');
            }
            $this->gifts->forget($kept);

            return true;
        }, Ledger::ATTEMPTS);
        if (!$back) {
            $this->count($part, $subscription, 'failed', $this->failure($part, $subscription, null, self::NOT_GIVEN));
        }
    }

    /** Another change is at the service: left for a later turn. False when the part is no longer this call's. */
    private function busy(Subscription $subscription, Lease $lease, GrantTurn $left): bool
    {
        $left->services[] = $subscription->id;

        return $lease->write(['waiting_reason' => $left->reason]);
    }

    /**
     * A panel the service's turn asks is out of reach (`$down`): every service on that server waits for a later turn — or
     * this one alone, when the panel is that of a server its move was cut short on its way to. The part says why, its own
     * server first. False when the part is no longer this call's.
     */
    private function outOfReach(GrantPart $part, Subscription $subscription, Lease $lease, GrantTurn $left, Server $down, string $reason): bool
    {
        if ($down->id !== $subscription->server_id) {
            $left->services[] = $subscription->id;
            $reason = sprintf(self::MOVING_TO, $subscription->remote_name, $down->name, $reason);
        } else {
            $left->servers[] = $down->id;
            $reason = $down->id === $part->server_id ? $reason : sprintf(self::ON_SERVER, $down->name, $reason);
        }
        if ($part->waiting_reason === null) {
            $this->logger->warning('Grant {id} waits for the panel of server {server}: {reason}', ['id' => $part->grant_id, 'server' => $down->id, 'reason' => $reason]);
        }
        if ($left->reason === null || $down->id === $part->server_id) {
            $left->reason = Text::fit($reason, self::TEXT_MAX);
        }

        return $lease->write(['waiting_reason' => $left->reason]);
    }

    /** The panel that failed the service's turn: the one its move was cut short on its way to while that one is down, else its own server's. */
    private static function silentOne(Subscription $subscription): Server
    {
        $target = self::movingTo($subscription);

        return $target?->last_error !== null ? $target : $subscription->server;
    }

    /** The server a move of the service cut short was to, which every change of it asks first; null for any other service. */
    private static function movingTo(Subscription $subscription): ?Server
    {
        $move = KeptMove::of($subscription->moving);

        return $move === null ? null : Server::query()->find($move->server);
    }

    /**
     * Whether what the panel said of the service (`$client`, null: it has none) may be only a change half way: one holds
     * it at this moment — moving it, its old client gone and the new one not recorded —, or did as it was read.
     */
    private static function isChanging(Subscription $subscription, ?ClientInfo $client): bool
    {
        $now = Subscription::acrossShops()->find($subscription->id);

        return $now !== null && ($now->leased_until?->isFuture() === true || ($client === null && $now->status !== SubscriptionStatus::Deleted));
    }

    /**
     * Settle the services a grant could not say were given, or whose process died with one in hand, until `$until`: each
     * is looked for on its panel (ProvisioningService::fateOf()) and counted for what it is — given, its customer told, or
     * failed and named, never given anew: what kept it from being given may keep the next, and the owner has its name. A
     * panel that does not answer is asked again later.
     */
    public function settle(float $until): void
    {
        foreach ($this->gifts->due([GiftFor::GRANT]) as $kept) {
            if (Budget::now() >= $until) {
                return;
            }
            try {
                $this->settled($kept);
            } catch (ProviderException|ServiceBusyException $e) {
                $this->logger->info('Whether grant part {part} was given to subscription {subscription} is not known yet: {message}', ['part' => $kept->id, 'subscription' => $kept->service, 'message' => $e->getMessage()]);
            } catch (\Throwable $e) {
                $this->logger->error('Grant part {part} could not be settled for subscription {subscription}: {message}', ['part' => $kept->id, 'subscription' => $kept->service, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /** @throws ProviderException|ServiceBusyException */
    private function settled(KeptGift $kept): void
    {
        $part = GrantPart::query()->with('grant')->find($kept->id);
        $subscription = Subscription::acrossShops()->with(['server', 'user', 'plan'])->find($kept->service);
        if ($part === null || $subscription === null) {
            // The server was deleted with its parts, or the service: nobody is left to be given or told.
            $this->db->transaction(function () use ($part, $kept): void {
                $now = $this->gifts->take($kept);
                if ($now !== null && !$now->is('counted')) {
                    $part?->newQuery()->whereKey($part->id)->increment('skipped');
                }
            }, Ledger::ATTEMPTS);

            return;
        }
        if ($subscription->server->isBackingOff()) {
            return;
        }

        $given = $this->provisioning->fateOf($subscription, $kept);
        $why = $given === true ? null : $this->failure($part, $subscription, null, $given === null ? ProvisioningService::PACKAGE_MAYBE_BOUGHT : self::NOT_GIVEN);
        // Whoever takes the kept gift counts it and tells its customer, by what it holds now: its worker, awake again, or
        // another run may have come first.
        $mine = $this->db->transaction(function () use ($part, $kept, $given, $why): bool {
            $row = GrantPart::query()->whereKey($part->id)->lockForUpdate()->firstOrFail();
            $now = $this->gifts->take($kept);
            if ($now === null) {
                return false;
            }
            $counted = $now->text('counted');
            $row->forceFill([
                'granted' => $row->granted + ($given === true ? 1 : 0),
                'failed' => $row->failed + ($given === true ? 0 : 1) - ($counted === '' ? 0 : 1),
                // Said as the latest failure still: put right with it. A later one stays.
                'last_failure' => $counted === '' ? $why ?? $row->last_failure : ($row->last_failure === $counted ? $why : $row->last_failure),
            ])->save();

            return true;
        }, Ledger::ATTEMPTS);
        if ($mine && $given === true && $part->grant->notify) {
            $this->notifier->serviceGranted($subscription->refresh(), $kept->number('days'), $kept->number('bytes'), $part->grant->reason);
        }
    }

    /**
     * What the service takes of the grant, by the panel's word just read: the days when it has a term, the traffic when
     * it has a quota — each where its server takes it (takes()). Null when the grant is not for it: not running (ended,
     * or switched off on the panel itself — but for one frozen with its server, off there by the freeze), still waiting
     * for its first connection without the owner's tick, able to take neither — or its days would end it past the last day
     * the shop keeps (ServiceTerms::daysLeft()).
     *
     * @return array{int, int}|null [days, bytes]
     */
    private function share(Grant $grant, Subscription $subscription, ClientInfo $client): ?array
    {
        $gives = $subscription->isFrozen() || ($subscription->isActive() && $client->enabled);
        if (!$gives || $subscription->isMetered() || ($subscription->awaitsFirstUse() && !$grant->include_unstarted)) {
            return null;
        }
        $takes = $this->takes($subscription->server);
        $days = $takes['days'] && $subscription->hasTerm() ? $grant->days : 0;
        if ($days > 0 && ServiceTerms::daysLeft($subscription) < $days) {
            return null;
        }
        $bytes = $takes['traffic'] && $subscription->traffic_limit_bytes > 0 ? $grant->traffic_bytes : 0;

        return $days === 0 && $bytes === 0 ? null : [$days, $bytes];
    }

    /**
     * What a grant may give the services on the server: anything, but on one that sells fixed packages
     * (Capabilities::$packages) no traffic, and days only where its panel adds them (Capabilities::$addDays); on one whose
     * panel holds no traffic limit (Capabilities::$quota) no traffic.
     *
     * @return array{days: bool, traffic: bool}
     */
    private function takes(Server $server): array
    {
        $panel = $this->providers->capabilities($server);

        return ['days' => !$panel->packages || $panel->addDays, 'traffic' => !$panel->packages && $panel->quota];
    }

    /**
     * Whether the services on the server take something of a grant of these amounts (validate()'s).
     *
     * @param array{days: int, traffic_bytes: int} $values
     */
    private function gives(Server $server, array $values): bool
    {
        $takes = $this->takes($server);

        return ($values['days'] > 0 && $takes['days']) || ($values['traffic_bytes'] > 0 && $takes['traffic']);
    }

    /**
     * Refuse a grant to the one server of what its services take none of (takes()), under each amount's field.
     *
     * @param array{days: int, traffic_bytes: int} $values
     * @throws ValidationException
     */
    private function fitsOn(Server $server, array $values): void
    {
        $takes = $this->takes($server);
        $errors = [];
        if ($values['days'] > 0 && !$takes['days']) {
            $errors['days'][] = SubscriptionActions::PACKAGE_DAYS;
        }
        if ($values['traffic_bytes'] > 0 && !$takes['traffic']) {
            $errors['traffic_gb'][] = $this->providers->sellsPackages($server) ? SubscriptionActions::PACKAGE_TRAFFIC : SubscriptionActions::NO_QUOTA_TRAFFIC;
        }
        ValidationException::ifAny($errors);
    }

    /**
     * The servers whose services take no grant at all (takes()): those selling fixed packages whose panels add no days.
     *
     * @return list<int>
     */
    private function closed(): array
    {
        return Server::query()->get()
            ->reject(fn(Server $server): bool => in_array(true, $this->takes($server), true))
            ->map(static fn(Server $server): int => $server->id)->values()->all();
    }

    /**
     * The services (every bot's) in the grant's audience as it is now that existed when it was issued, on any server.
     * Whether each one is running is the panel's to say when its turn comes (share()).
     *
     * @return Builder<Subscription>
     */
    private static function audienceOf(Grant $grant): Builder
    {
        return self::forAudience(self::services(), $grant->audience, $grant->customer_group_id)->where('id', '<=', $grant->upto_subscription_id);
    }

    /**
     * The services a grant is for, every bot's: the active ones — and those frozen with their server, which get it while
     * they wait — that are no free test (a test is removed once it ends, and days given would make it a service) nor paid
     * by the wallet as they are used (no term nor quota to take it) — counted in no reach either.
     *
     * @return Builder<Subscription>
     */
    private static function services(): Builder
    {
        return Subscription::inForce(Subscription::acrossShops())->where('is_test', false)->where('metered', false);
    }

    /**
     * Each of the main shop's customer groups, in the admin's order, with whom a grant to it would reach: its customers'
     * active services counted in one grouped read, but those on the servers `$closed` (closed()).
     *
     * @param list<int> $closed
     * @return list<array{id: int, name: string, running: int, unstarted: int}>
     */
    private static function groupReach(array $closed): array
    {
        $groups = CurrentBot::run(CurrentBot::main(), static fn() => CustomerGroup::query()->orderBy('sort')->orderBy('id')->get(['id', 'name']));
        if ($groups->isEmpty()) {
            return [];
        }

        $rows = self::services()->whereNotIn('subscriptions.server_id', $closed)->toBase()
            ->join('customer_group_user', 'customer_group_user.user_id', '=', 'subscriptions.user_id')
            ->whereIn('customer_group_user.customer_group_id', $groups->modelKeys())
            ->select('customer_group_user.customer_group_id')
            ->selectRaw('COUNT(*) AS active')
            ->selectRaw(Subscription::runningCount() . ' AS running')
            ->groupBy('customer_group_user.customer_group_id')
            ->get()
            ->keyBy(static fn(object $row): int => (int) $row->customer_group_id);

        return $groups->map(static function (CustomerGroup $group) use ($rows): array {
            $row = $rows->get($group->id);

            return [
                'id' => $group->id,
                'name' => $group->name,
                'running' => (int) ($row->running ?? 0),
                'unstarted' => (int) ($row->active ?? 0) - (int) ($row->running ?? 0),
            ];
        })->values()->all();
    }

    /**
     * Active services counted in one grouped read, by server and bot: how many run, and how many still wait for their
     * first connection.
     *
     * @param Builder<Subscription> $services Active ones
     * @return list<array{server: int, bot: int, reach: array{running: int, unstarted: int}}>
     */
    private static function tally(Builder $services): array
    {
        $rows = $services->toBase()
            ->select(['server_id', 'bot_id'])
            ->selectRaw('COUNT(*) AS active')
            ->selectRaw(Subscription::runningCount() . ' AS running')
            ->groupBy('server_id', 'bot_id')
            ->get();

        return $rows->map(static fn(object $row): array => [
            'server' => (int) $row->server_id,
            'bot' => (int) $row->bot_id,
            'reach' => ['running' => (int) $row->running, 'unstarted' => (int) $row->active - (int) $row->running],
        ])->values()->all();
    }

    /**
     * Two reaches added together.
     *
     * @param array{running: int, unstarted: int} $one
     * @param array{running: int, unstarted: int} $other
     * @return array{running: int, unstarted: int}
     */
    private static function together(array $one, array $other): array
    {
        return ['running' => $one['running'] + $other['running'], 'unstarted' => $one['unstarted'] + $other['unstarted']];
    }

    /**
     * The services in an audience: the agents' (sold by bots whose agent's agency stands — an ended agency's bot is
     * off), a customer group's customers' (as the group is now; a group deleted since — `$group` null — reaches nobody,
     * never everyone), or anyone's.
     *
     * @param Builder<Subscription> $services
     * @return Builder<Subscription>
     */
    private static function forAudience(Builder $services, GrantAudience $audience, ?int $group): Builder
    {
        return match ($audience) {
            GrantAudience::Agents => $services->whereIn($services->qualifyColumn('bot_id'), Bot::activeAgents()->select('id')),
            GrantAudience::Group => $group === null
                ? $services->whereRaw('1 = 0')
                : $services->whereIn($services->qualifyColumn('user_id'), static fn(QueryBuilder $members) => $members->select('user_id')->from('customer_group_user')->where('customer_group_id', $group)),
            default => $services,
        };
    }

    /**
     * The part has been through every one of its services: done — unless one came back to it at this very moment
     * (backTo(), of a worker that had lost it), asked with the part's row held.
     */
    private function finish(GrantPart $part, Lease $lease): bool
    {
        $done = $this->db->transaction(static fn(): bool => $lease->renew() && GrantShare::toCome($part)->doesntExist()
            && $lease->finish(['status' => GrantStatus::Done, 'finished_at' => now(), 'waiting_reason' => null]), Ledger::ATTEMPTS);
        if ($done) {
            $part->refresh();
            $this->logger->info('Grant {id} finished on server {server}: {granted} given, {skipped} passed by, {failed} failed, {moved} of them on another server by then', [
                'id' => $part->grant_id,
                'server' => $part->server_id,
                'granted' => $part->granted,
                'skipped' => $part->skipped,
                'failed' => $part->failed,
                'moved' => $part->moved,
            ]);
        }

        return $done;
    }

    /**
     * What a stop from outside writes: the part ended and its lease freed — whoever held it stops at its next step.
     *
     * @return array<string, mixed>
     */
    private static function stopped(): array
    {
        return ['status' => GrantStatus::Cancelled, 'finished_at' => now(), 'waiting_reason' => null] + Lease::FREE;
    }

    /**
     * A service that was not given, or may not have been, for the owner: its name on the panel, its server when it is not
     * the part's, and why — what failed, with
     * `$more` after it, or `$more` alone — logged too.
     */
    private function failure(GrantPart $part, Subscription $subscription, ?\Throwable $e, string $more = ''): string
    {
        $why = trim(($e instanceof ProviderException ? ProviderErrorPresenter::describe($e) : '') . ' ' . $more);
        $this->logger->warning('Grant {id} could not give to subscription {subscription}: {message}', ['id' => $part->grant_id, 'subscription' => $subscription->id, 'message' => $e?->getMessage() ?? $why]);

        $elsewhere = $subscription->server_id !== $part->server_id ? " روی سرور «{$subscription->server->name}»" : '';

        return Text::fit("سرویس {$subscription->remote_name}{$elsewhere}: {$why}", self::TEXT_MAX);
    }

    /**
     * What a grant gives, as the screens present it.
     *
     * @return array{days: int, traffic_bytes: int, reason: string|null, notify: bool, include_unstarted: bool}
     */
    private static function terms(Grant $grant): array
    {
        return [
            'days' => $grant->days,
            'traffic_bytes' => $grant->traffic_bytes,
            'reason' => $grant->reason,
            'notify' => $grant->notify,
            'include_unstarted' => $grant->include_unstarted,
        ];
    }

    /**
     * How far a part got, as the screens present it.
     *
     * @return array{status: string, total: int, granted: int, skipped: int, failed: int, moved: int, waiting_reason: string|null, last_failure: string|null}
     */
    private static function progress(GrantPart $part): array
    {
        return [
            'status' => $part->status->value,
            'total' => $part->total,
            'granted' => $part->granted,
            'skipped' => $part->skipped,
            'failed' => $part->failed,
            'moved' => $part->moved,
            'waiting_reason' => $part->waiting_reason,
            'last_failure' => $part->last_failure,
        ];
    }

    /**
     * What a grant gives, as the owner typed it — {days, traffic_gb, reason?, notify?, include_unstarted?} — checked.
     *
     * @param array<string, mixed> $input
     * @return array{days: int, traffic_bytes: int, reason: string|null, notify: bool, include_unstarted: bool}
     * @throws ValidationException
     */
    private function validate(array $input): array
    {
        $gift = Gift::fromInput($input, 'reason');

        return [
            'days' => $gift->days,
            'traffic_bytes' => $gift->bytes,
            'reason' => $gift->note,
            'notify' => $gift->notify,
            'include_unstarted' => Input::truthy($input['include_unstarted'] ?? false),
        ];
    }
}
