<?php

declare(strict_types=1);

namespace App\Modules\Providers\Services;

use App\Core\Database\OpenedRow;
use App\Core\Database\Sorting;
use App\Core\Drivers\Descriptor;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Choice;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\Fields\Toggle;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\FieldType;
use App\Core\Forms\Form;
use App\Modules\Bots\CurrentBot;
use App\Modules\Providers\Contracts\EndsInTime;
use App\Modules\Providers\Contracts\KeepsBesideItsForm;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Contracts\ShapedPerServer;
use App\Modules\Providers\Contracts\SoldOnceTried;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PackageTerms;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\PanelFailedException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ServerInUseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Forms\Capacity;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Subscriptions\Models\GrantPart;
use App\Modules\Subscriptions\Models\GrantShare;
use App\Modules\Subscriptions\Models\ServerMigration;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Telegram\Emoji\PremiumEmojiField;
use App\Modules\Telegram\Keyboard\KeyboardLayout;
use App\Modules\Telegram\Texts\PremiumText;
use App\Support\Input;
use App\Support\Persian;
use App\Support\Text as Words;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * Everything the owner does with a server: add and edit it through one form for every connector — the server's own
 * fields around its connector's connection form (form()), checked as one with every refusal at once, kept in its
 * columns and `meta` (columns()) —, probe it (saved or not), keep its inbound copy fresh, and present it without its
 * secrets. What a check finds is recorded on the server (ServerHealth).
 */
final class ServerService
{
    public const NAME_MAX = 100;

    /** The owner's notes on a server: a few lines. */
    private const NOTES_MAX = 1000;

    /** Where a field is kept when the server has no column of its name: `meta.<name>`. */
    private const META = 'meta.';

    /** A form naming no connector this installation has. */
    private const NO_DRIVER = 'کانکتور انتخاب‌شده وجود ندارد.';

    /** A saved server's form for another connector than its own. */
    private const DRIVER_FIXED = 'کانکتور سرور عوض نمی‌شود؛ برای پنلی از نوع دیگر، سرور تازه‌ای اضافه کنید.';

    /**
     * A second inbound for sale on a panel whose client lives in one only (Capabilities::$oneInbound: Rebecca's
     * services, WGDashboard's tunnels, IBSng's groups — all «اینباند» on the server's page).
     */
    public const ONE_INBOUND = 'پنل این سرور هر سرویس را فقط روی یک اینباند می‌سازد؛ برای فروش این اینباند، اول علامت «فروش» اینباند دیگر این سرور را بردارید.';

    /** Why a server is not deleted while a service's move to it has not landed (%s: the service's client name). */
    public const MOVING_HERE = 'انتقال سرویس %s به این سرور هنوز تمام نشده است و شاید کلاینت مشتری فقط روی همین سرور باشد. چند دقیقه دیگر دوباره امتحان کنید؛ اگر این سرور دیگر جواب نمی‌دهد، اول سرویس را با «انتقال بدون حذف از سرور قبلی» به سرور دیگری ببرید.';

    /** …nor while a gift that began on it has services to reach, wherever they went since (%s: how many). */
    public const GIFT_HERE = 'هدیه‌ای که روی این سرور شروع شده هنوز به %s سرویس نرسیده است، حتی اگر آن سرویس‌ها به سرور دیگری رفته باشند. چند دقیقه دیگر دوباره امتحان کنید؛ اگر هدیه را نمی‌خواهید، در «افزودن زمان و حجم» همین صفحه لغوش کنید.';

    /** The longest words of an inbound the shop's copy keeps (server_inbounds), as the panel gives them. */
    private const INBOUND_WORDS = ['tag' => 128, 'remark' => 255, 'protocol' => 32, 'network' => 32, 'security' => 32];

    /** The longest price of a package the copy keeps (`package_price`), as its panel writes it. */
    private const PRICE_WORDS = 64;

    /** A server delivering the username and password on a connector, or a recipe, that gives none. */
    public const NO_CREDENTIALS = 'این اتصال نام کاربری و رمز مشتری را نمی‌دهد؛ «تحویل سرویس» را «لینک اشتراک» یا «کانفیگ» انتخاب کنید.';

    /** The longest a «پنل سفارشی»'s probe takes, its every request together. */
    public const PROBE_SECONDS = 45;

    /** The least a «پنل سفارشی»'s probe is given, however little is left of a server added's time. */
    private const PROBE_LEAST = 10;

    /** A «پنل سفارشی»'s connection test its probe's time cut short: the time of its requests together ran out. */
    public const PROBE_TIME_UP = 'زمان بررسی اتصال تمام شد: درخواست‌های بررسی این پنل روی هم بیش از %s ثانیه طول کشید و پنل در این مدت جواب نداد؛ کند بودن پنل یا راه سرور تا پنل را بررسی کنید.';

    /** What a probe reports when the connection itself failed: nothing beyond the error (and, as ever, its capabilities). */
    private const NOT_PROBED = ['ok' => false, 'status' => null, 'inbounds' => null, 'serves_subscriptions' => null, 'subscription_probed' => false];

    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly ServerHealth $health,
        private readonly ServerReadiness $readiness,
        private readonly LoggerInterface $logger,
    ) {}

    // ---------------------------------------------------------------- the connectors

    /**
     * Every connector a server can be added with, in order, as the add-server picker shows it: its description with the
     * whole server form (form()).
     *
     * @return list<array<string, mixed>>
     */
    public function drivers(): array
    {
        return array_map(static function (PanelDriver $driver): array {
            $about = $driver->describe();

            return (new Descriptor($about->key, $about->label, $about->description, self::form($about->form, $driver->capabilities()->delivery), $about->notes, $about->traits))->toArray();
        }, $this->providers->all());
    }

    // ---------------------------------------------------------------- listing

    /** @return list<array<string, mixed>> Every server with its counts, in the owner's order. */
    public function all(): array
    {
        return array_values(array_map($this->present(...), self::withCounts(Server::query())->oldest('sort')->oldest('id')->get()->all()));
    }

    /** @return array<string, mixed> The server for the screens, its secrets as whether one is kept (its counts read when missing). */
    public function present(Server $server): array
    {
        if (!$server->hasAttribute('inbounds_count')) {
            $server = self::withCounts(Server::query())->findOrFail($server->id);
        }
        $driver = $this->providers->find($server->driver);
        $about = $driver?->describe();
        $tried = $driver instanceof SoldOnceTried ? $driver : null;
        $untried = $tried?->soldUntriedSince($server);
        $unsellable = $this->readiness->saleVerdict($server);
        // Kept on one line (ProviderErrorPresenter::join()), shown on two: the diagnosis, and the panel's or cURL's words.
        $lastError = $server->last_error === null ? null : ProviderErrorPresenter::split($server->last_error);

        return [
            'id' => $server->id,
            'name' => $server->name,
            'driver' => $server->driver,
            'driver_label' => $about->label ?? $server->driver,
            'base_url' => $server->base_url,
            // The form as the server keeps it; none while this installation lacks its connector.
            'form' => $driver === null || $about === null ? null : self::form($about->form, $driver->capabilities()->delivery)->present(self::kept($server)),
            'is_active' => $server->is_active,
            // The owner's three switches beside the form: since when new purchases and renewals are closed (close()), and
            // its services frozen (Subscriptions\Services\ServerFreezes, which says how far that is).
            'sales_closed_at' => $server->sales_closed_at?->toIso8601String(),
            'renewals_closed_at' => $server->renewals_closed_at?->toIso8601String(),
            'frozen_at' => $server->frozen_at?->toIso8601String(),
            'capacity' => $server->capacity,
            'sort' => $server->sort,
            'notes' => $server->notes,
            'last_checked_at' => $server->last_checked_at?->toIso8601String(),
            'last_error' => $lastError['message'] ?? null,
            'last_error_detail' => ($lastError['detail'] ?? '') !== '' ? $lastError['detail'] : null,
            'serves_subscriptions' => $server->serves_subscriptions,
            // What its customers get for a service, and what its panel can do (its own, for a connector shaped per server).
            'delivery' => $server->delivery()->value,
            'capabilities' => $this->providers->capabilities($server)->traits(),
            'unsellable_reason' => $unsellable[1] ?? null,
            'unsellable_code' => ($unsellable[0] ?? null)?->value,
            // No service can be moved to it either; one closed to new purchases takes them.
            'move_refusal' => $this->readiness->problem($server),
            // «پنل سفارشی» (SoldOnceTried): whether a pass of a full test run of what it holds sells it, or else its owner's
            // choice to sell it without one (when it was made).
            'recipe_passed' => $tried?->passed($server) ?? false,
            'sold_untried' => $untried === null ? null : ['at' => $untried],
            'panel_balance' => PanelBalances::of($server),
            'counts' => [
                'inbounds' => (int) $server->getAttribute('inbounds_count'),
                'selectable_inbounds' => (int) $server->getAttribute('selectable_inbounds_count'),
                'active_subscriptions' => (int) $server->getAttribute('active_subscriptions_count'),
                'shop_active_subscriptions' => (int) $server->getAttribute('shop_active_subscriptions_count'),
            ],
            'created_at' => $server->created_at?->toIso8601String(),
            'updated_at' => $server->updated_at?->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> The shop's copy of the server's inbounds, first seen first. */
    public function presentInbounds(Server $server): array
    {
        return array_values(array_map(static fn(ServerInbound $row): array => self::presentInbound(self::infoOf($row)) + [
            'id' => $row->id,
            'is_selectable' => $row->is_selectable,
            'synced_at' => $row->synced_at?->toIso8601String(),
        ], $server->inbounds()->oldest('id')->get()->all()));
    }

    // ---------------------------------------------------------------- writing

    /**
     * Check the whole form of the connector it names — every refusal at once — and store the server, last in the owner's
     * order. It cannot be sold until its first check(). `$by`: who adds it (the name decisions are recorded under).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    public function create(array $input, ?string $by = null): Server
    {
        $driver = $this->driverOf($input, null);
        $form = self::form($driver->describe()->form, $driver->capabilities()->delivery);
        $columns = $this->beside($driver, $input, $this->delivered($driver, self::columns($form, $form->check($input, static fn(): mixed => null))), null, $by);

        return Server::query()->create($columns + ['driver' => $driver->key(), 'sort' => Sorting::next(Server::class)]);
    }

    /**
     * Same check as create(), on the server's own connector (another one is refused); a blank secret keeps the stored one
     * while the address stays on its host. What the shop keeps of the panel beside the form — its credit on a package
     * panel (PanelBalances), which decides whether it sells — stays until the sync reads it again. Saved on the server as
     * its form was opened (OpenedRow), asked before a custom panel's checks too: they take a while.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    public function update(Server $server, array $input, ?string $by = null): Server
    {
        OpenedRow::ask($server, $input);
        $driver = $this->driverOf($input, $server);
        $form = self::form($driver->describe()->form, $driver->capabilities()->delivery);
        $columns = $this->beside($driver, $input, $this->delivered($driver, self::columns($form, $form->check($input, self::kept($server)))), $server, $by);
        // What the form did not read stays: the panel's balance, and «کانفیگ‌های داخل لینک» while another delivery hides it
        // (switched off, it is still off when the server hands the link again) — as the row has them now, under its lock:
        // the sync may have kept a balance (PanelBalances) since the server was loaded, a custom panel's checks ago.
        OpenedRow::save($server, $input, static function () use ($server, $columns): void {
            $columns['meta'] = self::metaOf($columns) + array_intersect_key($server->meta ?? [], [PanelBalances::META => true, 'link_configs' => true]);
            $server->fill($columns)->save();
        });

        return $server;
    }

    /**
     * Close the server's new purchases or its renewals, or open them again; what is not sent stays. A service there runs
     * on, and what was paid for before is delivered. Renewals opened again are written down: the removal of an ended
     * service counts from then, so its customer has the time to renew it (Subscriptions\Services\ServiceCleanup).
     *
     * @param array<string, mixed> $input {sales_closed?, renewals_closed?}
     * @throws ValidationException 422 on the one sent that is no boolean: nothing is closed or opened by it
     */
    public function close(Server $server, array $input): Server
    {
        $now = now();
        if (array_key_exists('sales_closed', $input)) {
            $server->sales_closed_at = Input::switch($input, 'sales_closed') ? $server->sales_closed_at ?? $now : null;
        }
        if (array_key_exists('renewals_closed', $input)) {
            $closed = Input::switch($input, 'renewals_closed');
            if (!$closed && $server->renewals_closed_at !== null) {
                $server->renewals_opened_at = $now;
            }
            $server->renewals_closed_at = $closed ? $server->renewals_closed_at ?? $now : null;
        }
        // No save of the server's form (OpenedRow).
        Server::withoutTimestamps(static fn(): bool => $server->save());

        return $server;
    }

    /**
     * Delete the server; refused while a move of services from or to it is open (queued, running or paused: it would
     * go with it), or while any bot's services are on it (move or delete them first, or switch the server off instead) —
     * or something of a service that is elsewhere would go with it: its new client here, its move not landed yet
     * (ProvisioningService::movingOnto()), or its share of a gift that began here (GrantShare).
     * Its grant parts and the moves of services from or to it go with it here: MySQL allows no cascading foreign key on a
     * column a generated column is computed from (grant_parts.running_server_id, server_migrations.open_source_id).
     *
     * @throws ServerInUseException
     */
    public function delete(Server $server): void
    {
        $move = ServerMigration::open()->whereAny(['source_server_id', 'target_server_id'], $server->id)->with(['source', 'target'])->first();
        if ($move !== null) {
            throw new ServerInUseException($move->source_server_id === $server->id
                ? sprintf('سرویس‌های این سرور در حال انتقال به سرور «%s» است؛ صبر کنید تمام شود یا آن را لغو کنید.', $move->target->name ?? '')
                : sprintf('سرویس‌های سرور «%s» در حال انتقال به این سرور است؛ صبر کنید تمام شود یا آن را لغو کنید.', $move->source->name ?? ''));
        }

        $services = $server->subscriptions()->count();
        if ($services > 0) {
            throw new ServerInUseException(sprintf(
                '%s اشتراک روی این سرور است؛ اول آن‌ها را به سرور دیگری منتقل یا حذف کنید، یا به جای حذف، سرور را غیرفعال کنید.',
                Persian::number($services),
            ));
        }

        $server->getConnection()->transaction(static function () use ($server): void {
            // Locked first: a move about to make its client here, or a gift about to begin, waits, then finds no server — the
            // move before its panel is asked.
            Server::query()->whereKey($server->id)->lockForUpdate()->value('id');
            $moving = ProvisioningService::movingOnto($server);
            if ($moving !== null) {
                throw new ServerInUseException(sprintf(self::MOVING_HERE, Words::isolated($moving->remote_name)));
            }
            $due = GrantShare::query()->whereNull('reached_at')->whereIn('grant_part_id', GrantPart::running()->where('server_id', $server->id)->select('id'))->count();
            if ($due > 0) {
                throw new ServerInUseException(sprintf(self::GIFT_HERE, Persian::number($due)));
            }
            GrantPart::query()->where('server_id', $server->id)->delete();
            // Its moves' history, either way (no cascade: open_source_id); the clients they left on another panel stay
            // listed there, those on its own go with it.
            ServerMigration::query()->whereAny(['source_server_id', 'target_server_id'], $server->id)->delete();
            $server->delete();
        });
    }

    /**
     * Opt an inbound in or out for sale; only one the panel has enabled may be opted in — and, on a panel whose client
     * lives in one inbound only (Capabilities::$oneInbound: Rebecca's services), only while no other of the server's is:
     * a sale from two would fail at delivery, after the customer paid.
     *
     * @throws ValidationException
     */
    public function setSelectable(ServerInbound $inbound, bool $selectable): void
    {
        if ($selectable && !$inbound->enabled) {
            throw new ValidationException(['is_selectable' => ['اینباند غیرفعال است.']], 'این اینباند در پنل غیرفعال است و نمی‌تواند برای فروش انتخاب شود.');
        }
        if ($selectable && !$inbound->is_selectable && $this->sellsAnother($inbound)) {
            throw ValidationException::on('is_selectable', self::ONE_INBOUND);
        }

        $inbound->forceFill(['is_selectable' => $selectable])->save();
    }

    // ---------------------------------------------------------------- probing

    /**
     * Talk to the panel and report what the connector sees; works on a server not stored yet, so credentials are tried
     * before anything is saved. Once the connection is good each further question is asked on its own, so one flaky
     * endpoint loses only its answer: `status` null (or a panel without host statistics), `inbounds` null when they could
     * not be listed, `serves_subscriptions` null (`subscription_probed` false) when that could not be asked. With it,
     * what the server's panel can do (capabilitiesOf()), whatever the connection did. The probe of a panel whose requests
     * can share one time (EndsInTime: «پنل سفارشی») ends within `$seconds` (PROBE_SECONDS at most), its every request
     * together (a package panel's catalogue pages among them): a server added waits on it, after what its save asked of the
     * panel — a connection test its time cut short says so (PROBE_TIME_UP), not the panel's own timeout to raise.
     *
     * @return array{ok: bool, error: string|null, error_detail: string|null, status: array<string, mixed>|null, inbounds: list<array<string, mixed>>|null, serves_subscriptions: bool|null, subscription_probed: bool, capabilities: array{inbounds: bool, link_rotation: bool, configs: bool, no_links?: string, packages?: true, add_days?: true, credentials?: true, no_quota?: true}}
     */
    public function probe(Server $server, int $seconds = self::PROBE_SECONDS): array
    {
        $provider = $this->providers->forServer($server);
        $timed = $provider instanceof EndsInTime ? $provider : null;
        $seconds = max(self::PROBE_LEAST, min(self::PROBE_SECONDS, $seconds));
        $timed?->within($seconds);

        try {
            try {
                $provider->testConnection();
            } catch (ProviderException $e) {
                ['message' => $message, 'detail' => $detail] = $timed?->ranOutOfTime($e) === true
                    ? ['message' => sprintf(self::PROBE_TIME_UP, Persian::digits((string) $seconds)), 'detail' => '']
                    : ProviderErrorPresenter::explain($e);

                return ['error' => $message, 'error_detail' => $detail !== '' ? $detail : null] + self::NOT_PROBED + ['capabilities' => $this->capabilitiesOf($server, null)];
            }

            $status = $this->ask($server, 'status', static fn(): array => self::presentStatus($provider->status()));
            $inbounds = $this->ask($server, 'inbounds', static fn(): array => array_map(self::presentInbound(...), $provider->listInbounds()));
            $servesSubscriptions = $this->ask($server, 'subscription server', static fn(): bool => $provider->servesSubscriptions());
        } finally {
            // The client stays kept for the server (ProviderRegistry): its later requests have their own time again.
            $timed?->within(null);
        }

        return [
            'ok' => true,
            'error' => null,
            'error_detail' => null,
            'status' => $status,
            'inbounds' => $inbounds,
            'serves_subscriptions' => $servesSubscriptions,
            'subscription_probed' => $servesSubscriptions !== null,
            'capabilities' => $this->capabilitiesOf($server, $servesSubscriptions),
        ];
    }

    /**
     * Probe the form's input without saving anything; `id` names the server being edited, whose stored secrets the blank
     * ones stand for (while the address stays on its host).
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, error: string|null, error_detail: string|null, status: array<string, mixed>|null, inbounds: list<array<string, mixed>>|null, serves_subscriptions: bool|null, subscription_probed: bool, capabilities: array{inbounds: bool, link_rotation: bool, configs: bool, no_links?: string, packages?: true, add_days?: true, credentials?: true, no_quota?: true}}
     * @throws ValidationException
     */
    public function probeInput(array $input): array
    {
        return $this->probe($this->draft($input));
    }

    /**
     * The server a form's input describes, not saved: checked as a save checks it — every refusal at once —, `id`
     * naming the server being edited, whose stored secrets the blank ones stand for (while the address stays on its
     * host). `$whole` false checks the connector's connection fields alone, and `$skip` names fields neither checked
     * nor kept: a draft tried before it is complete (CustomTry: the connection without the custom panel's recipe).
     *
     * @param array<string, mixed> $input
     * @param list<string> $skip
     * @throws ValidationException
     */
    public function draft(array $input, bool $whole = true, array $skip = []): Server
    {
        $id = Input::integer($input, 'id');
        $existing = $id !== null ? Server::query()->find($id) : null;
        $driver = $this->driverOf($input, $existing);
        $connection = $driver->describe()->form;
        $form = $whole ? self::form($connection, $driver->capabilities()->delivery) : $connection;
        if ($skip !== []) {
            $form = new Form($form->key, array_values(array_filter($form->fields, static fn(Field $field): bool => !in_array($field->name, $skip, true))));
        }
        $values = $form->check($input, $existing === null ? static fn(): mixed => null : self::kept($existing));

        return new Server(self::columns($form, $values) + ['driver' => $driver->key()]);
    }

    /**
     * Probe a stored server and keep what it found: how the contact went, whether the panel serves subscription links
     * (which decides whether it can be sold; a probe that could not ask leaves the last answer), and its inbounds — only
     * when they were listed, so a failed listing changes nothing. `$seconds`: what is left of the time a server added is
     * given (a «پنل سفارشی»'s probe is cut to it: probe()).
     *
     * @return array{ok: bool, error: string|null, error_detail: string|null, status: array<string, mixed>|null, inbounds: list<array<string, mixed>>|null, serves_subscriptions: bool|null, subscription_probed: bool, capabilities: array{inbounds: bool, link_rotation: bool, configs: bool, no_links?: string, packages?: true, add_days?: true, credentials?: true, no_quota?: true}}
     * @throws ValidationException on `driver`: this installation lacks its connector
     */
    public function check(Server $server, int $seconds = self::PROBE_SECONDS): array
    {
        $this->connectorOf($server);
        $probe = $this->probe($server, $seconds);

        $this->health->record($server, $probe['error'] === null ? null : ProviderErrorPresenter::join($probe['error'], (string) $probe['error_detail']));
        if ($probe['serves_subscriptions'] !== null) {
            // What the panel said, no save of the server's form (OpenedRow).
            Server::withoutTimestamps(static fn() => $server->forceFill(['serves_subscriptions' => $probe['serves_subscriptions']])->save());
        }
        if ($probe['inbounds'] !== null) {
            $this->storeInbounds($server, $probe['inbounds']);
        }

        return $probe;
    }

    /**
     * Read the panel's inbounds into the shop's copy (storeInbounds()).
     *
     * @throws ValidationException on `driver`: this installation lacks its connector
     * @throws PanelFailedException when the panel could not list them (worded for the owner)
     */
    public function syncInbounds(Server $server): void
    {
        $this->connectorOf($server);
        try {
            $inbounds = $this->providers->forServer($server)->listInbounds();
        } catch (ProviderException $e) {
            $this->health->contacted($server, $e);

            throw new PanelFailedException('دریافت اینباندها از پنل ناموفق بود: ' . ProviderErrorPresenter::describe($e), $e);
        }

        $this->health->record($server, null);
        $this->storeInbounds($server, array_map(self::presentInbound(...), $inbounds));
    }

    // ---------------------------------------------------------------- internals

    /**
     * Refuse a server whose connector this installation lacks, before anything is asked or recorded.
     *
     * @throws ValidationException on `driver`
     */
    private function connectorOf(Server $server): void
    {
        if (!$this->providers->has($server->driver)) {
            throw ValidationException::on('driver', ServerReadiness::NO_CONNECTOR);
        }
    }

    /**
     * The connector a form names (`driver`): one this installation has, and a saved server's own (it never changes).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException on `driver`
     */
    private function driverOf(array $input, ?Server $existing): PanelDriver
    {
        $key = Input::text($input, 'driver');
        if ($existing !== null && $key !== $existing->driver) {
            throw ValidationException::on('driver', self::DRIVER_FIXED);
        }

        return $this->providers->find($key) ?? throw ValidationException::on('driver', self::NO_DRIVER);
    }

    /**
     * A server's whole form on a connector: its name and the premium emoji the bot draws for the name's leading emoji, the
     * connector's connection form, then under «تنظیمات پیشرفته» what its customers get for a service («تحویل سرویس»), its
     * capacity, the owner's notes, its switch, and its button among a plan's locations in the bot (colour, and how many
     * share its row). `$delivery`: what a new server of the connector hands over until the owner chooses
     * (Capabilities::$delivery) — the link, or what a panel without links has.
     */
    private static function form(Form $connection, Delivery $delivery = Delivery::Subscription): Form
    {
        return new Form($connection->key, [
            // A premium emoji is chosen beside the name, never typed into it: the shop's other doors show the name plain.
            new Text('name', 'name', '', label: 'نام سرور', max: self::NAME_MAX, required: true, pattern: '/^(?!.*<tg-emoji)/is', mismatch: PremiumText::TAG_IN_NAME, spec: new FieldSpec('نام سرور', hint: 'مشتری این نام را به‌عنوان لوکیشن سرویس می‌بیند.', placeholder: 'مثلا آلمان ۱')),
            new PremiumEmojiField('emoji_id', self::META . 'emoji_id', 'name', spec: new FieldSpec(
                'ایموجی پرمیوم نام',
                hint: 'اختیاری: ربات ایموجی اول نام را به شکل پرمیوم نشان می‌دهد؛ روی دکمه لوکیشن به شکل آیکون. جاهای دیگر همان ایموجی معمولی دیده می‌شود.',
            )),
            ...$connection->fields,
            new Choice('delivery', self::META . 'delivery', $delivery->value, array_keys(Delivery::options()), 'یکی از گزینه‌های «تحویل سرویس» را انتخاب کنید.', required: false, spec: new FieldSpec(
                'تحویل سرویس',
                hint: 'مشتری بعد از خرید چه می‌گیرد: لینک اشتراک (همه کانفیگ‌ها در یک لینک که با تغییرات پنل به‌روز می‌شود)، کانفیگ‌ها (هر کانفیگ جدا، همان‌طور که پنل می‌دهد)، هر دو، یا نام کاربری و رمز ورود (برای پنلی که آن‌ها را می‌دهد؛ تنها یا کنار لینک اشتراک).',
                advanced: true,
                options: Delivery::options(),
            )),
            // Added after servers were saved without it: left out, a form keeps what the server holds (on for a new one).
            new Toggle('link_configs', self::META . 'link_configs', true, required: false, spec: new FieldSpec(
                'کانفیگ‌های داخل لینک',
                hint: 'مشتری کانفیگ‌های داخل لینک اشتراک را هم یکی‌یکی می‌بیند و لینک و کد QR هر کدام را جدا می‌گیرد. فقط برای پنلی که کانفیگ‌ها را می‌دهد.',
                advanced: true,
                when: ['delivery' => [Delivery::Subscription->value, Delivery::SubscriptionCredentials->value]],
            )),
            new Capacity('capacity', 'capacity', spec: new FieldSpec('ظرفیت', hint: 'حداکثر اشتراک فعال روی این سرور؛ خالی = نامحدود.', placeholder: '200', advanced: true)),
            new Text('notes', 'notes', '', label: 'یادداشت', max: self::NOTES_MAX, type: FieldType::Textarea, spec: new FieldSpec('یادداشت', placeholder: 'مثلا محل دیتاسنتر، تاریخ تمدید، …', advanced: true)),
            new Toggle('is_active', 'is_active', true, spec: new FieldSpec('فعال', hint: 'سرورهای غیرفعال برای اشتراک‌های جدید انتخاب نمی‌شوند.', advanced: true)),
            new Choice('button_style', self::META . 'button_style', '', ['', ...KeyboardLayout::STYLES], KeyboardLayout::STYLE_REFUSED, required: false, spec: new FieldSpec(
                'رنگ دکمه در ربات',
                hint: 'دکمه این لوکیشن در صفحه انتخاب سرور هر پلن، در ربات همه فروشگاه‌ها.',
                advanced: true,
                options: ['' => 'پیش‌فرض تلگرام', 'primary' => 'آبی', 'success' => 'سبز', 'danger' => 'قرمز'],
            )),
            new Choice('button_row', self::META . 'button_row', '1', array_map(strval(...), range(1, KeyboardLayout::ROW_MOST)), KeyboardLayout::ROW_REFUSED, required: false, spec: new FieldSpec(
                'جای دکمه در ربات',
                hint: 'دکمه‌های پشت سر هم با یک اندازه کنار هم در یک ردیف می‌نشینند.',
                advanced: true,
                options: ['1' => 'یک ردیف کامل', '2' => 'دو دکمه در ردیف', '3' => 'سه دکمه در ردیف'],
            )),
        ]);
    }

    /**
     * The server's columns from a checked form: each field's value under its key — a column, or a key of `meta` (left
     * out while blank) —, blank as null. Fields the check did not read (the other way in's credentials) are emptied, so a
     * server keeps one way in. The way in itself is no column (PanelCredentials::MODE).
     *
     * @param array<string, mixed> $values Form::check()'s, by key
     * @return array<string, mixed>
     */
    private static function columns(Form $form, array $values): array
    {
        $columns = [];
        $meta = [];
        foreach ($form->fields as $field) {
            if ($field->key === PanelCredentials::MODE) {
                continue;
            }
            $value = $values[$field->key] ?? null;
            $value = $value === '' ? null : $value;
            if (!str_starts_with($field->key, self::META)) {
                $columns[$field->key] = $value;
            } elseif ($value !== null) {
                $meta[substr($field->key, strlen(self::META))] = $value;
            }
        }

        return $columns + ['meta' => $meta];
    }

    /**
     * The `meta` among columns()' answer.
     *
     * @param array<string, mixed> $columns
     * @return array<string, mixed>
     */
    private static function metaOf(array $columns): array
    {
        return is_array($columns['meta'] ?? null) ? $columns['meta'] : [];
    }

    /**
     * `$columns` with what a connector keeps beside its form's fields (KeepsBesideItsForm: «پنل سفارشی»'s pass, or the
     * choice to sell without one) added to their `meta`; for any other connector, as they are. Asked once the form is
     * checked whole, so what it asks the panel — through the provider of the server the form describes — is never asked
     * for a form refused.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $columns columns()'
     * @return array<string, mixed>
     * @throws ValidationException
     */
    private function beside(PanelDriver $driver, array $input, array $columns, ?Server $saved, ?string $by): array
    {
        if (!$driver instanceof KeepsBesideItsForm) {
            return $columns;
        }
        $reach = fn(Server $draft): ProviderInterface => $this->providers->forServer($draft);
        $columns['meta'] = $driver->besideForm($input, $columns, $saved, $reach, $by) + self::metaOf($columns);
        $serves = $driver->servesSubscriptionsBy($columns);
        if ($serves !== null) {
            $columns['serves_subscriptions'] = $serves;
        }

        return $columns;
    }

    /**
     * `$columns` as they are, unless their delivery hands over the username and password («تحویل سرویس»,
     * Delivery::credentials()) on a panel that gives none — as the server they describe would have it: a custom panel
     * gives them by its recipe (Capabilities::$credentials) —, or config links (Delivery::configs()) on a connector
     * that never gives any (VPN-UI's). Refused then: such a server could deliver nothing. A connector whose configs
     * depend on the server (ShapedPerServer: Hiddify's, a custom panel's) is not asked here: the draft does not know yet
     * what its panel will say, and ServerReadiness holds the server back when it gives none.
     *
     * @param array<string, mixed> $columns columns()'
     * @return array<string, mixed>
     * @throws ValidationException on `delivery`
     */
    private function delivered(PanelDriver $driver, array $columns): array
    {
        $delivery = Delivery::of(self::metaOf($columns)['delivery'] ?? null);
        if ($delivery->credentials() && !$this->providers->capabilities(new Server($columns + ['driver' => $driver->key()]))->credentials) {
            throw ValidationException::on('delivery', ServerReadiness::noCredentials($driver->capabilities()));
        }
        if ($delivery->configs() && !$driver instanceof ShapedPerServer && !$driver->capabilities()->configs) {
            throw ValidationException::on('delivery', ServerReadiness::noConfigs($driver->capabilities()));
        }

        return $columns;
    }

    /**
     * What a stored server keeps under its form's keys (columns() in reverse); the way in is read off which credentials
     * it keeps.
     *
     * @return \Closure(Field<mixed>): mixed
     */
    private static function kept(Server $server): \Closure
    {
        return static fn(Field $field): mixed => match (true) {
            $field->key === PanelCredentials::MODE => PanelCredentials::of($server)->mode->value,
            str_starts_with($field->key, self::META) => $server->meta[substr($field->key, strlen(self::META))] ?? null,
            default => $server->getAttribute($field->key),
        };
    }

    /**
     * One question to a panel whose connection is good: its answer, or null when it gave none — logged, unless the panel
     * simply has no such answer (UnsupportedOperationException).
     *
     * @template T
     * @param \Closure(): T $question
     * @return T|null
     */
    private function ask(Server $server, string $what, \Closure $question): mixed
    {
        try {
            return $question();
        } catch (UnsupportedOperationException) {
            return null;
        } catch (ProviderException $e) {
            $this->logger->warning('The panel of {server} could not answer for its {what}: {message}', ['server' => $server->name, 'what' => $what, 'message' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * What a probed server's panel can do, as its settings shape it (ProviderRegistry::capabilities()) — read on a copy
     * holding what the probe just learned of its links (`$servesSubscriptions`; null: what the server holds), as a check
     * keeps it: a Hiddify panel that told where its links start gives configs, though the form's draft never knew. The
     * server itself is left as it is (check() saves it).
     *
     * @return array{inbounds: bool, link_rotation: bool, configs: bool, no_links?: string, packages?: true, add_days?: true, credentials?: true, no_quota?: true}
     */
    private function capabilitiesOf(Server $server, ?bool $servesSubscriptions): array
    {
        $probed = clone $server;
        if ($servesSubscriptions !== null) {
            $probed->forceFill(['serves_subscriptions' => $servesSubscriptions]);
        }

        return $this->providers->capabilities($probed)->traits();
    }

    /**
     * Store the panel's inbounds: new ones added (not for sale until the owner opts them in), known ones refreshed, and
     * one the panel no longer lists switched off — kept with the owner's choice, since services and plans may point at
     * it, and sold again should it come back. Their words are cut to what the copy keeps (INBOUND_WORDS): a panel sets
     * no such limit. A package's terms go to `package_*` (none: null), so a plan paired with one is judged by what the
     * panel sells now (ServerSelector).
     *
     * @param list<array<string, mixed>> $inbounds As presentInbound() makes them
     */
    private function storeInbounds(Server $server, array $inbounds): void
    {
        $now = now();
        foreach ($inbounds as $inbound) {
            foreach (self::INBOUND_WORDS as $column => $max) {
                $inbound[$column] = $inbound[$column] === null ? null : Words::fit((string) $inbound[$column], $max);
            }
            $package = is_array($inbound['package'] ?? null) ? $inbound['package'] : [];
            ServerInbound::query()->updateOrCreate(
                ['server_id' => $server->id, 'remote_key' => $inbound['remote_key']],
                array_diff_key($inbound, ['remote_key' => true, 'package' => true]) + [
                    'package_bytes' => $package['total_bytes'] ?? null,
                    'package_days' => $package['days'] ?? null,
                    'package_ip_limit' => $package['ip_limit'] ?? null,
                    'package_price' => is_string($package['price'] ?? null) ? Words::fit($package['price'], self::PRICE_WORDS) : null,
                    'synced_at' => $now,
                ],
            );
        }

        $server->inbounds()
            ->where('enabled', true)
            ->whereNotIn('remote_key', array_map(static fn(array $inbound): string => $inbound['remote_key'], $inbounds))
            ->update(['enabled' => false, 'synced_at' => $now]);
    }

    /** Whether another inbound of its server is for sale, on a panel whose client lives in one (Capabilities::$oneInbound). */
    private function sellsAnother(ServerInbound $inbound): bool
    {
        $driver = (string) Server::query()->whereKey($inbound->server_id)->value('driver');

        return ($this->providers->find($driver)?->capabilities()->oneInbound ?? false)
            && ServerInbound::query()->where('server_id', $inbound->server_id)->whereKeyNot($inbound->id)->where('is_selectable', true)->exists();
    }

    /**
     * An inbound in the API's one shape, straight from the panel (a probe) or from the shop's copy — with the package it
     * is on a panel that sells them (`package`, null elsewhere).
     *
     * @return array{remote_key: string, tag: string, protocol: string|null, port: int|null, remark: string, enabled: bool, network: string|null, security: string|null, client_count: int, package: array{title: string, total_bytes: int, days: int, ip_limit: int, price: string|null}|null}
     */
    private static function presentInbound(InboundInfo $inbound): array
    {
        return [
            'remote_key' => $inbound->key,
            'tag' => $inbound->tag,
            'protocol' => $inbound->protocol,
            'port' => $inbound->port,
            'remark' => $inbound->remark,
            'enabled' => $inbound->enabled,
            'network' => $inbound->network,
            'security' => $inbound->security,
            'client_count' => $inbound->clientCount,
            'package' => self::presentPackage($inbound->package),
        ];
    }

    /**
     * A package as the API shows it (an inbound's `package`); null for none.
     *
     * @return array{title: string, total_bytes: int, days: int, ip_limit: int, price: string|null}|null
     */
    public static function presentPackage(?PackageTerms $package): ?array
    {
        return $package === null ? null : [
            'title' => $package->title,
            'total_bytes' => $package->totalBytes,
            'days' => $package->days,
            'ip_limit' => $package->ipLimit,
            'price' => $package->price,
        ];
    }

    private static function infoOf(ServerInbound $row): InboundInfo
    {
        return new InboundInfo(
            key: $row->remote_key,
            tag: $row->tag,
            remark: (string) $row->remark,
            enabled: $row->enabled,
            protocol: $row->protocol,
            port: $row->port,
            network: $row->network,
            security: $row->security,
            clientCount: $row->client_count,
            package: $row->packageTerms(),
        );
    }

    /** @return array<string, mixed> */
    private static function presentStatus(PanelStatus $status): array
    {
        return [
            'core_name' => $status->coreName,
            'core_state' => $status->coreState->value,
            'core_version' => $status->coreVersion,
            'core_error' => $status->coreError,
            'cpu_percent' => $status->cpuPercent,
            'memory_used' => $status->memoryUsedBytes,
            'memory_total' => $status->memoryTotalBytes,
            'disk_used' => $status->diskUsedBytes,
            'disk_total' => $status->diskTotalBytes,
            'uptime_seconds' => $status->uptimeSeconds,
            'connections' => $status->connections,
        ];
    }

    /**
     * Read with each server: its inbounds, and its active services — every shop's (what its capacity counts), and the
     * open shop's (what that shop's subscriptions screen lists; CurrentBot still names it while working everywhere()).
     *
     * @param Builder<Server> $query
     * @return Builder<Server>
     */
    private static function withCounts(Builder $query): Builder
    {
        return $query->withCount([
            ...Server::activeServicesCount(),
            'subscriptions as shop_active_subscriptions_count' => static fn(Builder $services) => Subscription::inForce($services)->where($services->qualifyColumn('bot_id'), CurrentBot::id()),
            'inbounds',
            'inbounds as selectable_inbounds_count' => static fn(Builder $q) => $q->where('is_selectable', true)->where('enabled', true),
        ]);
    }
}
