<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\ProviderRegistry;

/**
 * Whether an API description looks like one of a panel one of the shop's own connectors speaks: by paths of that panel's
 * own (its system and settings routes beside its user routes, not the user routes many panels share), each taken at the
 * end of a path so a base path in front does not matter — every one of a connector's signs held; its title only breaks a
 * tie between connectors whose signs all hold (a fork and the panel it came from), never names one alone. Recognition
 * alone — the owner is told the panel seems to have its own connector —; a recipe is built and checked the same
 * whatever it says. Only a connector this installation has is named, with its Descriptor's label.
 */
final class KnownPanels
{
    /**
     * Each connector's signs, forks before the panel they came from: a title pattern that breaks a tie (null: none of its
     * own), and paths every one of which the description has, as Operation::shape() writes them (`{}` any parameter). IBSng
     * has none: its API is XML-RPC at one address, which no such description tells of.
     *
     * @var list<array{string, string|null, list<string>}>
     */
    private const SIGNS = [
        ['rebecca', '/\brebecca\b/i', ['/api/v2/services', '/api/user/{}/revoke_sub', '/api/users/onlines']],
        ['pasarguard', '/\bpasar\s*guard/i', ['/api/admin/token', '/api/groups', '/api/user/by-username/{}']],
        ['zagros', '/\bzagros\b/i', ['/api/admin/token', '/api/user/{}/revoke_sub', '/api/zagros/access-catalog', '/api/zagros/cores']],
        ['marzneshin', '/\bmarzneshin/i', ['/api/admins/token', '/api/users/{}/set-owner', '/api/users/{}/revoke_sub', '/api/services/{}/inbounds']],
        ['marzban', '/\bmarzban/i', ['/api/admin/token', '/api/core', '/api/inbounds', '/api/system', '/api/user/{}']],
        ['remnawave', '/\bremnawave\b/i', ['/api/users/by-short-uuid/{}', '/api/internal-squads']],
        ['guard', null, ['/api/admins/current', '/api/admins/token', '/api/services', '/api/subscriptions/revoke', '/api/subscriptions/{}/links']],
        ['nxpanel', '/\bnx[\s-]?panel\b/i', ['/panel/info', '/templates', '/users/bulk/{}', '/users/{}/links']],
        ['vpn-ui', '/\bvpn-ui\b/i', ['/panel/api/clients/assignable', '/panel/api/inbounds/addclient', '/panel/api/inbounds/{}/delclientbyemail/{}']],
        ['3x-ui', '/\b3x-?ui\b/i', ['/panel/api/inbounds/list', '/panel/api/clients/add']],
        ['hiddify', '/\bhiddify\b/i', ['/api/v2/admin/user', '/api/v2/panel/info']],
        ['w-ui', '/\bw-ui\b/i', ['/api/clients/{}/rotate-keys', '/api/clients/{}/subscription/rotate', '/api/operator/servers']],
        ['f-ui', '/\bf-ui\b/i', ['/apiv2/save', '/apiv2/clients', '/apiv2/inbounds', '/api/fuiiran']],
        ['s-ui', '/\bs-ui\b/i', ['/apiv2/save', '/apiv2/clients', '/apiv2/inbounds']],
        ['hmpanel', '/\bhm\s?panel\b|\bhmray\b/i', ['/v1/clients/lookup', '/v1/clients/search', '/subscriptions/{}/nodes']],
        ['eylandoo', '/\beylan(?:doo|\s?panel)\b/i', ['/api/v1/users/list_all', '/api/v1/users/{}/all_ovpn_links', '/api/v1/users/{}/reset_traffic']],
        ['wgdashboard', '/\bwg-?dashboard\b/i', ['/api/addpeers/{}', '/api/getwireguardconfigurations', '/api/restrictpeers/{}']],
        ['wg-easy', '/\bwg-easy\b/i', ['/api/admin/interface', '/api/client/{}/configuration', '/api/client/{}/enable']],
        ['x-panel', '/\bx-?panel\b/i', ['/api/adduser', '/api/edituser', '/api/retraffic', '/api/{}/listuser', '/api/{}/user/{}']],
    ];

    public function __construct(private readonly ProviderRegistry $registry) {}

    /**
     * The connector `$description` seems to be of — its key and label —, or null for a panel none of them speaks.
     *
     * @return array{key: string, label: string}|null
     */
    public function recognize(ApiDescription $description): ?array
    {
        $paths = array_values(array_unique(array_map(static fn(Operation $operation): string => Operation::shape($operation->path), $description->operations)));
        $held = [];
        foreach (self::SIGNS as [$key, $title, $signs]) {
            $driver = $this->registry->find($key);
            if ($driver !== null && self::holds($paths, $signs)) {
                $held[] = ['key' => $key, 'label' => $driver->describe()->label, 'named' => $title !== null && preg_match($title, $description->title) === 1];
            }
        }
        $named = array_values(array_filter($held, static fn(array $one): bool => $one['named']));
        $chosen = $named[0] ?? $held[0] ?? null;

        return $chosen === null ? null : ['key' => $chosen['key'], 'label' => $chosen['label']];
    }

    /**
     * Whether `$paths` has each of `$signs`, at the end of one of them.
     *
     * @param list<string> $paths
     * @param list<string> $signs
     */
    private static function holds(array $paths, array $signs): bool
    {
        foreach ($signs as $sign) {
            if (array_filter($paths, static fn(string $path): bool => str_ends_with($path, $sign)) === []) {
                return false;
            }
        }

        return true;
    }
}
