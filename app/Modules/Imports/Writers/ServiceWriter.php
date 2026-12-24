<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedService;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Services\ServerHealth;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Users\Models\User;
use App\Support\Text;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * The services stage: each service of the other bot found by its client's name on the server its panel maps to, and
 * taken into the shop as the panel has it (ProvisioningService::adopt()) — its link, traffic, end and switch the
 * panel's (one without a link only onto a server delivering configs alone; its configs are read by the customer's first
 * look, not one call per service here); nothing on the panel is changed, not even the client's comment. A server's
 * clients are read once a step (listClients(), or one by one from a panel that cannot list them — and from a «پنل سفارشی»
 * one, whose listing may come back short, each client the listing does not show), its contact recorded on the server; a
 * panel that does not answer is asked again the next few steps (the step stops before its service), then leaves its
 * services for a later import of the same data to pick up. A server that sells fixed packages takes none in (PACKAGE).
 *
 * A service with a plan comes as one sold from it; one without, as a claimed one (`claimed_at`), which a renewal gives a
 * plan; a reminder the other bot sent for its term counted as sent. A client the shop keeps already stays its customer's
 * — linked when that is this customer. One the other bot believed gone from its panel (ImportedService::$maybeGone) and
 * not there is counted as ended, never a problem — remembered so, never looked for again by a later import while the
 * other bot still believes it gone —; on a panel that cannot be read, counted as ended too, for a later import to look for.
 */
final class ServiceWriter
{
    private const KIND = 'services';

    /** How many steps in a row a silent panel is asked again before its services are given up on (panel_unreachable). */
    private const TRIES = 3;

    /** The longest «نام دلخواه» the shop keeps. */
    private const LABEL_MAX = 32;

    /**
     * A service whose panel maps to a server that sells fixed packages (Capabilities::$packages): the shop takes in only
     * what it sold there itself, each paired with a package of a plan.
     */
    public const PACKAGE = 'این سرور پکیجی است؛ سرویس ربات قبلی روی آن آورده نمی‌شود.';

    /**
     * This step's reading of each server's clients, by server id: its clients by name and when it answered, null clients
     * for a panel asked one by one, or the failure that keeps it unanswered for the rest of the step.
     *
     * @var array<int, array{clients: array<string, ClientInfo>|null, observed: Carbon}|ProviderException>
     */
    private array $read = [];

    /** @var array<int, list<int>> The servers of each server's panel (Server::ofItsPanel()), by its id, for this step. */
    private array $panels = [];

    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly ProviderRegistry $providers,
        private readonly ServerHealth $health,
        private readonly Links $links,
    ) {}

    /** A new step reads every panel afresh. */
    public function forget(): void
    {
        $this->read = $this->panels = [];
    }

    public function write(Run $run, ImportedService $service): void
    {
        $key = $service->key;
        $reason = match (true) {
            $run->resellersOwn($service->reseller) => ProblemReason::Reseller,
            !$run->choices->on($service->test ? 'tests' : 'services') => ProblemReason::NotChosen,
            trim($service->remoteName) === '' => ProblemReason::Unreadable,
            default => null,
        };
        if ($reason !== null) {
            $run->skipped(self::KIND, $key, $reason);

            return;
        }
        $server = $run->server($service->panelKey);
        if ($server === null) {
            $run->skipped(self::KIND, $key, ProblemReason::PanelSkipped);

            return;
        }
        if ($this->links->brought($run->import, Links::SERVICE, $key) && $this->links->target($run->import, Links::SERVICE, $key) === null) {
            // Looked for before and not there (gone()): gone still, unless the other bot has it live again.
            if ($service->maybeGone) {
                $run->skipped(self::KIND, $key, ProblemReason::Ended);

                return;
            }
            $this->links->drop($run->import, Links::SERVICE, $key);
        }
        if ($run->broughtBefore(Links::SERVICE, self::KIND, $key, Subscription::class)) {
            return;
        }

        $where = Text::isolated($service->remoteName) . ' — ' . $server->name;
        $customer = $this->links->customer($run->import, $service->customerKey);
        $user = $customer === null ? null : User::query()->find($customer);
        if ($user === null) {
            $run->skipped(self::KIND, $key, $run->withoutCustomer($service->customerKey, $service->reseller), $where);

            return;
        }
        if (!$this->providers->has($server->driver)) {
            // One the other bot believed gone is not worth a word: counted as ended, looked for again by a later import.
            $run->skipped(self::KIND, $key, $service->maybeGone ? ProblemReason::Ended : ProblemReason::PanelUnreachable, $where . ': ' . ServerReadiness::NO_CONNECTOR);

            return;
        }
        if ($this->providers->sellsPackages($server)) {
            $run->skipped(self::KIND, $key, ProblemReason::Refused, $where . ': ' . self::PACKAGE);

            return;
        }

        try {
            [$client, $observed] = $this->client($run, $server, $service->remoteName);
        } catch (ProviderException $e) {
            $run->skipped(self::KIND, $key, $service->maybeGone ? ProblemReason::Ended : ProblemReason::PanelUnreachable, $where . ': ' . ProviderErrorPresenter::describe($e));

            return;
        }
        if ($client === null && $service->maybeGone) {
            // Gone, as the other bot believed: nothing to look into, and nothing to read the panel for again.
            $this->gone($run, $key);

            return;
        }
        // A server delivering configs alone hands over no link: a client its panel serves none for comes all the same.
        if ($client === null || ($server->delivery()->link() && $client->subscriptionUrl === null)) {
            $run->skipped(self::KIND, $key, $client === null ? ProblemReason::NotOnPanel : ProblemReason::NoLink, $where);

            return;
        }
        if ($this->kept($run, $server, $client, $user, $key, $where)) {
            return;
        }

        $plan = $service->planKey === null ? null : $this->links->target($run->import, Links::PLAN, $service->planKey);
        // Never put on a plan the wallet pays as used: a service brought in is no metered one, so it comes without a plan.
        $plan = $plan === null ? null : Plan::query()->find($plan);
        $plan = $plan !== null && !$plan->isUsage() ? $plan->id : null;
        $label = trim((string) $service->label);
        $carried = ['is_test' => $service->test, 'label' => $label === '' ? null : Text::fit($label, self::LABEL_MAX)]
            // Sold from a plan, it is no claimed service: renewed from its plan as any other.
            + ($plan === null ? [] : ['plan_id' => $plan, 'claimed_at' => null]);
        // The reminders the other bot sent for the term it is in, as sent: the shop's go once a term too (ServiceReminders).
        $reminded = array_filter(['expiry_reminded_at' => $service->expiryReminded, 'traffic_reminded_at' => $service->trafficReminded]);
        try {
            $this->provisioning->adopt($user, $server, $client, $observed, function (Subscription $adopted) use ($run, $key, $reminded, $observed): void {
                $this->links->add($run->import, Links::SERVICE, $key, $adopted->id);
                if ($reminded !== []) {
                    $adopted->forceFill(array_map(static fn(): Carbon => $observed, $reminded))->save();
                }
            }, $carried);
        } catch (UniqueConstraintViolationException $e) {
            // The shop took the client in the same moment (its customer claimed it by its link, say).
            if (!$this->kept($run, $server, $client, $user, $key, $where)) {
                throw $e;
            }

            return;
        }
        $run->created(self::KIND);
    }

    /**
     * A service the other bot believed gone, not on its panel either: counted as ended, and linked to nothing, so a later
     * import of the same data counts it so again without reading the panel for it.
     */
    private function gone(Run $run, string $key): void
    {
        $this->links->add($run->import, Links::SERVICE, $key, null);
        $run->skipped(self::KIND, $key, ProblemReason::Ended);
    }

    /**
     * Whether the shop keeps the client already — in any shop, on any server of its panel: this customer's service, now linked; anyone else's, left
     * theirs (kept_already).
     *
     * @phpstan-impure It reads the shop as it is now: asked again after a clash, it may answer otherwise.
     */
    private function kept(Run $run, Server $server, ClientInfo $client, User $user, string $key, string $where): bool
    {
        // A collation may take names apart by an emoji or a letter's case alone for one, as the row's unique key then
        // does: only the client of this very name is the customer's own to link; another holds the name for the shop.
        $panel = $this->panels[$server->id] ??= $server->ofItsPanel();
        $namesakes = Subscription::acrossShops()->whereIn('server_id', $panel)->where('remote_name', $client->name)->get();
        $kept = $namesakes->first(static fn(Subscription $service): bool => $service->remote_name === $client->name) ?? $namesakes->first();
        if ($kept === null) {
            return false;
        }
        if ($kept->remote_name === $client->name && (int) $kept->user_id === $user->id && (int) $kept->bot_id === (int) $user->bot_id) {
            $run->linkTo(Links::SERVICE, self::KIND, $key, $kept->id);
        } else {
            $run->skipped(self::KIND, $key, ProblemReason::KeptAlready, $where . ' (#' . $kept->id . ')');
        }

        return true;
    }

    /**
     * The client of that name on the server's panel, and when the panel said so; null when it has none.
     *
     * @return array{ClientInfo|null, Carbon}
     * @throws ProviderException the panel did not answer (this step's first failure, for each service after it)
     * @throws TryAgain it did not, and has steps left to answer in (silent())
     */
    private function client(Run $run, Server $server, string $name): array
    {
        $read = $this->read[$server->id] ??= $this->list($run, $server);
        if ($read instanceof ProviderException) {
            throw $read;
        }
        // The listing's client — unless it leaves the device limit unsaid (Rebecca's) on a panel that keeps one: that one is
        // read on its own, so it comes with the limit it has. A «پنل سفارشی» listing may come back short (a recipe whose
        // list says no total): a client it does not show is read on its own too, never taken for one not on the panel.
        $listed = $read['clients'] === null ? null : $read['clients'][$name] ?? null;
        $short = $listed === null && $server->driver === CustomDriver::KEY;
        if ($read['clients'] !== null && !$short && ($listed === null || $listed->ipLimit !== null || !$this->providers->capabilities($server)->ipLimit)) {
            return [$listed, $read['observed']];
        }

        $observed = now();
        try {
            $client = $this->providers->forServer($server)->findClient($name);
        } catch (ProviderException $e) {
            // The listing answered for the client this step: a read of its device limit that fails leaves it as listed —
            // never a silence, which the next step's listing would clear, the same read failing again for good.
            if ($listed !== null) {
                return [$listed, $read['observed']];
            }
            $this->health->contacted($server, $e);
            if ($e->unavailable()) {
                $this->silent($run, $server, $e);
                $this->read[$server->id] = $e;
            }

            throw $e;
        }
        $this->health->contacted($server, null);
        // It answered: its silences in a row are over, as a listing's answer ends them (list()).
        $run->silent($server->id, answered: true);

        return [$client, $observed];
    }

    /**
     * The server's clients by name, read at once; null clients for a panel that cannot list them; the failure of one
     * that did not answer.
     *
     * @return array{clients: array<string, ClientInfo>|null, observed: Carbon}|ProviderException
     * @throws TryAgain it did not answer, and has steps left to answer in (silent())
     */
    private function list(Run $run, Server $server): array|ProviderException
    {
        $observed = now();
        try {
            $clients = [];
            foreach ($this->providers->forServer($server)->listClients() as $client) {
                $clients[$client->name] = $client;
            }
        } catch (UnsupportedOperationException) {
            return ['clients' => null, 'observed' => $observed];
        } catch (ProviderException $e) {
            $this->health->contacted($server, $e);
            $this->silent($run, $server, $e);

            return $e;
        }
        $this->health->contacted($server, null);
        $run->silent($server->id, answered: true);

        return ['clients' => $clients, 'observed' => $observed];
    }

    /**
     * A panel that did not answer is asked again next step, before its services are given up on: up to TRIES steps in a
     * row (kept in the import's tally, so a step cut short keeps count).
     *
     * @throws TryAgain while it has steps left
     */
    private function silent(Run $run, Server $server, ProviderException $e): void
    {
        if ($run->silences($server->id) < self::TRIES) {
            $run->silent($server->id);

            throw new TryAgain($e->getMessage(), 0, $e);
        }
    }
}
