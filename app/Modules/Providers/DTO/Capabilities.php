<?php

declare(strict_types=1);

namespace App\Modules\Providers\DTO;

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
        /** A client lives in one inbound only (Rebecca's services): a server sells from one at a time. */
        public readonly bool $oneInbound = false,
        /**
         * The panel keeps a term in whole days, rounded up (Hiddify): a deadline
         * comes back up to a day later than sent, a term waiting for the first connection up to a day longer.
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
         * The panel switches a client off and on again (ProviderInterface::setClientEnabled()) and keeps it so, so a
         * «پرداخت به ازای مصرف» plan may be sold on it: its service is switched off while the wallet cannot pay.
         */
        public readonly bool $switches = false,
    ) {}

    /**
     * What the connector's description says of them (Core\Drivers\Descriptor::$traits): `no_links` only for a panel that
     * can serve none, `packages`, `add_days` and `credentials` only for one that can.
     *
     * @return array{inbounds: bool, link_rotation: bool, configs: bool, no_links?: string, packages?: true, add_days?: true, credentials?: true}
     */
    public function traits(): array
    {
        return ['inbounds' => $this->inbounds, 'link_rotation' => $this->linkRotation, 'configs' => $this->configs]
            + ($this->noLinks !== null ? ['no_links' => $this->noLinks] : [])
            + ($this->packages ? ['packages' => true] : [])
            + ($this->addDays ? ['add_days' => true] : [])
            + ($this->credentials ? ['credentials' => true] : []);
    }
}
