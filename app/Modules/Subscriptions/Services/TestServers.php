<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Exceptions\SettingsChangedException;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\Number;
use App\Core\Forms\Fields\Toggle;
use App\Core\Forms\Form;
use App\Core\Forms\OpenedSettings;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\DTO\TestTerms;
use App\Support\Traffic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Each server's free test accounts: the owner's form for them (whether the server gives tests, and a test's traffic,
 * hours and "on hold" — counted from the first connection or from the moment it is made), and which servers give a
 * test now: switched on for tests, able to take a client (ServerSelector::wholeServer()), and — in an agent's shop —
 * not kept from it by the owner (Bot::hiddenServerIds()), with a test's traffic left in the agent's pool; none whose test
 * would end past the last day the shop keeps (LocalTime::LAST_DAY), and none that sells fixed packages (a test's terms
 * are the shop's, which such a panel never takes) or whose panel holds no traffic limit (a test always has one).
 */
final class TestServers
{
    /** The most a test's traffic may be, MB (100 GB). */
    public const TRAFFIC_MAX_MB = 102_400;

    /** The longest a test's term may be, hours (30 days). */
    public const HOURS_MAX = 720;

    /** Tests switched on for a server that sells fixed packages (Capabilities::$packages). */
    public const PACKAGE = 'این سرور پکیجی است؛ اکانت تست روی آن ساخته نمی‌شود.';

    /**
     * … and for one whose panel holds no client to a traffic limit (Capabilities::$quota): a test always has one. The
     * panels' copy (lib/quota.ts) is held to it.
     */
    public const NO_QUOTA = 'پنل این سرور حجم را محدود نمی‌کند؛ اکانت تست همیشه حجم محدود دارد، پس روی آن ساخته نمی‌شود.';

    public function __construct(
        private readonly ServerSelector $selector,
        private readonly ProviderRegistry $providers,
    ) {}

    /**
     * The servers a customer may take a test on now, in the servers' order, each with its terms and the inbounds the
     * test gets.
     *
     * @return list<array{server: Server, terms: TestTerms, inbounds: Collection<int, ServerInbound>}>
     */
    public function choices(): array
    {
        return $this->among(Server::shown());
    }

    /**
     * One of choices(), by server id — only that server read; null while it gives no test now.
     *
     * @return array{server: Server, terms: TestTerms, inbounds: Collection<int, ServerInbound>}|null
     */
    public function choice(int $serverId): ?array
    {
        return $this->among(Server::shown()->whereKey($serverId))[0] ?? null;
    }

    /**
     * Save the server's test terms (the owner's form: every refusal at once, under its field); tests are not switched on
     * for a server that sells fixed packages, or whose panel holds no traffic limit (never()). A card of settings on the
     * server's row, no save of the server's own form: its `updated_at` stays, or that form open meanwhile would be
     * refused (OpenedRow).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException|SettingsChangedException
     */
    public function update(Server $server, array $input): Server
    {
        return $server->getConnection()->transaction(function () use ($server, $input): Server {
            $server->setRawAttributes(Server::query()->lockForUpdate()->findOrFail($server->id)->getAttributes(), sync: true);
            OpenedSettings::askForm(self::form(), $input, self::kept($server));
            $values = self::form()->check($input, self::kept($server));
            $never = $values['test_enabled'] === true ? $this->never($server) : null;
            if ($never !== null) {
                throw ValidationException::on('test_enabled', $never);
            }
            Server::withoutTimestamps(static fn() => $server->forceFill([
                'test_enabled' => $values['test_enabled'],
                'test_traffic_bytes' => $values['test_traffic_mb'] * Traffic::MEGABYTE,
                'test_duration_hours' => $values['test_duration_hours'],
                'test_on_hold' => $values['test_on_hold'],
            ])->save());

            return $server;
        });
    }

    /**
     * The server's test terms as the form shows them.
     *
     * @return array{test_enabled: bool, test_traffic_mb: int, test_duration_hours: int, test_on_hold: bool}
     */
    public static function present(Server $server): array
    {
        /** @var array{test_enabled: bool, test_traffic_mb: int, test_duration_hours: int, test_on_hold: bool} */
        return self::form()->present(self::kept($server));
    }

    /**
     * The `$servers` giving a test now, as choices() lists them: read in one go with their room and inbounds. They are
     * of Server::shown(): a server the owner keeps from the shop gives it no test.
     *
     * @param Builder<Server> $servers
     * @return list<array{server: Server, terms: TestTerms, inbounds: Collection<int, ServerInbound>}>
     */
    private function among(Builder $servers): array
    {
        $shop = CurrentBot::get();
        $pool = $shop->isMain() ? null : $shop->trafficBalance();
        $choices = [];
        foreach ($servers->where('test_enabled', true)->withCount(Server::activeServicesCount())->with('inbounds')->orderBy('sort')->orderBy('id')->get() as $server) {
            $terms = TestTerms::of($server);
            // A test that would end past the last day the shop keeps (ServiceTerms::startsInTime()) is given nowhere.
            $gives = ServiceTerms::startsInTime($terms->hours) && ($pool === null || $pool >= $terms->bytes) && $this->never($server) === null;
            $inbounds = $gives ? $this->selector->wholeServer($server) : null;
            if ($inbounds !== null) {
                $choices[] = ['server' => $server, 'terms' => $terms, 'inbounds' => $inbounds];
            }
        }

        return $choices;
    }

    /** Why the server gives no test whatever its state and terms: PACKAGE or NO_QUOTA; null when it may. */
    private function never(Server $server): ?string
    {
        return match (true) {
            $this->providers->sellsPackages($server) => self::PACKAGE,
            !$this->providers->holdsQuota($server) => self::NO_QUOTA,
            default => null,
        };
    }

    private static function form(): Form
    {
        return new Form('test_account', [
            new Toggle('test_enabled', 'test_enabled', default: false),
            new Number('test_traffic_mb', 'test_traffic_mb', default: 500, label: 'حجم اکانت تست', min: 1, max: self::TRAFFIC_MAX_MB, unit: 'مگابایت'),
            new Number('test_duration_hours', 'test_duration_hours', default: 24, label: 'مدت اکانت تست', min: 1, max: self::HOURS_MAX, unit: 'ساعت'),
            new Toggle('test_on_hold', 'test_on_hold', default: true),
        ]);
    }

    /**
     * What the server keeps under each field's key: its columns, the traffic in whole MB.
     *
     * @return \Closure(Field<mixed>): mixed
     */
    private static function kept(Server $server): \Closure
    {
        return static fn(Field $field): mixed => match ($field->key) {
            'test_traffic_mb' => intdiv($server->test_traffic_bytes, Traffic::MEGABYTE),
            default => $server->getAttribute($field->key),
        };
    }
}
