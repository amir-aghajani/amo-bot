<?php

declare(strict_types=1);

namespace App\Modules\Providers\DTO;

use App\Modules\Providers\Enums\Delivery;

/**
 * What a driver's panel can do beyond the contract's minimum, so the shop adapts instead of assuming. A driver claims
 * each one itself: what it does not say it can, the shop does not offer.
 */
final class Capabilities
{
    public function __construct(
        /** Clients sit on inbounds the admin picks; without, a server is sold whole. */
        public readonly bool $inbounds = false,
        /** A client's credentials — and so its link — can be renewed in place («تغییر لینک»). */
        public readonly bool $linkRotation = false,
        /** The panel enforces a client's IP limit (ClientSpec::$ipLimit), so «کاربر اضافه» may be sold. */
        public readonly bool $ipLimit = false,
        /** What the panel takes as a client's name; by default any name. */
        public readonly ClientNameRule $names = new ClientNameRule(),
        /** A client lives in one inbound only (Rebecca's services, WGDashboard's tunnels, IBSng's groups): a server sells from one at a time. */
        public readonly bool $oneInbound = false,
        /**
         * The panel keeps a term in whole days, rounded up (Hiddify, Eylandoo, X-Panel): a deadline comes back up to a day
         * later than sent, a term waiting for the first connection up to a day longer.
         */
        public readonly bool $wholeDays = false,
        /**
         * Only a term waiting for the first connection is kept in whole days, rounded up (S-UI, F-UI, W-UI): it comes
         * back up to a day longer, and once started ends up to a day later; deadlines stay exact. Implied by $wholeDays.
         */
        public readonly bool $wholeDayTerms = false,
        /**
         * The panel can serve no subscription links (ProviderInterface::servesSubscriptions() false): why, and what the
         * owner does then — one sentence, said wherever the shop says so (Services\ServerReadiness::noLinks(), the bot,
         * the panel). Null for a panel that always serves them.
         */
        public readonly ?string $noLinks = null,
        /**
         * The panel gives a client's config links (ProviderInterface::configsOf()), so a server may deliver configs
         * («تحویل سرویس» «کانفیگ»).
         */
        public readonly bool $configs = false,
        /**
         * The panel sells fixed packages (a reseller's plans, Contracts\PackagePanel): its inbounds are those packages
         * (InboundInfo::$package), a plan pairs with one whose terms it equals, a sale makes the client on it and a renewal
         * buys it again — the shop never sets a client's traffic or end there.
         */
        public readonly bool $packages = false,
        /** The panel adds days to a client's term (PackagePanel::addDays()): extra days and grants of days on it. */
        public readonly bool $addDays = false,
        /** The panel gives a client's username and password (ClientInfo::$credentials), so a server may hand them over. */
        public readonly bool $credentials = false,
        /**
         * The panel switches a client off and on again (ProviderInterface::setClientEnabled()) and keeps it so, with what it
         * used. So a «پرداخت به ازای مصرف» plan may be sold on it, its service switched off while the wallet cannot pay, and
         * the services of a server on it may be frozen («توقف سرویس‌ها», Subscriptions\Services\ServerFreezes).
         */
        public readonly bool $switches = false,
        /**
         * What a new server on this panel hands its customers until the owner chooses otherwise («تحویل سرویس»): the
         * subscription link — or, on a panel that has no such link at all (a WireGuard dashboard's files, an accounts
         * panel's logins), its configs or the username and password, so that a server just added can sell.
         */
        public readonly Delivery $delivery = Delivery::Subscription,
        /**
         * The panel holds a client to a traffic limit (ClientSpec::$totalBytes). False for a panel that counts traffic but
         * cuts no one off at any amount (wg-easy): the shop itself switches no ordinary service off, so only services of
         * unlimited traffic are sold on it — a plan, an extra, a gift or a move that would put a limit there is refused
         * before anyone pays.
         */
        public readonly bool $quota = true,
        /**
         * The panel keeps a quota in steps of so many bytes, rounded up (Eylandoo: a hundredth of a MB): a quota comes
         * back less than one step above the one sent. 0 for a panel that keeps it to the byte.
         */
        public readonly int $quotaStep = 0,
        /**
         * The largest device limit the panel holds (ClientSpec::$ipLimit), where its own number for "no limit" stands
         * just above it (Eylandoo: 99, IBSng: 254): a larger limit is no limit there — sent so, and read back as none. 0
         * for a panel that holds any number.
         */
        public readonly int $mostDevices = 0,
    ) {}

    /**
     * A device limit as this panel reads it back: none (0) for one above the most it holds ($mostDevices). Any other
     * limit is itself: a smaller one is never the one sent.
     */
    public function devicesHeld(int $limit): int
    {
        return $this->mostDevices > 0 && $limit > $this->mostDevices ? 0 : $limit;
    }

    /**
     * What the connector's description says of them (Core\Drivers\Descriptor::$traits): `no_links` only for a panel that
     * can serve none, `packages`, `add_days` and `credentials` only for one that can, `no_quota` only for one that holds
     * a client to no traffic limit ($quota).
     *
     * @return array{inbounds: bool, link_rotation: bool, configs: bool, no_links?: string, packages?: true, add_days?: true, credentials?: true, no_quota?: true}
     */
    public function traits(): array
    {
        return ['inbounds' => $this->inbounds, 'link_rotation' => $this->linkRotation, 'configs' => $this->configs]
            + ($this->noLinks !== null ? ['no_links' => $this->noLinks] : [])
            + ($this->packages ? ['packages' => true] : [])
            + ($this->addDays ? ['add_days' => true] : [])
            + ($this->credentials ? ['credentials' => true] : [])
            + ($this->quota ? [] : ['no_quota' => true]);
    }
}
