<?php

declare(strict_types=1);

namespace App\Modules\Imports;

use App\Modules\Bots\CurrentBot;
use App\Modules\Imports\Models\ImportLink;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Users\Models\User;

/**
 * The referral links customers shared in the bot a shop came from, still bringing referrals here. MirzaBot and Faoxima
 * link a referrer as `/start <their Telegram id>` (MirzaBot index.php L275-282, Faoxima Referrals.php L39), which the
 * same bot's token brings to this shop once it takes the old bot's place; this shop's own links carry `ref_<code>`
 * (ReferralService). Only a customer an import brought, by that same Telegram id — the key MirzaBot's line names a
 * customer by —, is one such a link names: this shop never made a link of a bare id, so no other customer is ever
 * reached by one. The link then counts as their own invite code would, under every rule of the referral program.
 */
final class ImportedReferrers
{
    /** A Telegram id as a `/start` payload carries it: digits alone. */
    private const TELEGRAM_ID = '/^[1-9]\d{4,14}$/D';

    public function __construct(private readonly ReferralService $referrals) {}

    /**
     * The invite code of the customer an old bot's referral link names (`/start <Telegram id>`), for a newcomer's arrival
     * (`$arriving`, their Telegram id): the shop's customer an import brought under that id, whose account it still is;
     * null for any other payload, a customer the shop has already, or an id no import brought.
     */
    public function codeOf(?string $payload, int $arriving): ?string
    {
        if ($payload === null || preg_match(self::TELEGRAM_ID, $payload) !== 1 || (int) $payload === $arriving || User::query()->where('telegram_id', $arriving)->exists()) {
            return null;
        }
        $shop = CurrentBot::id();
        // The links' index goes by shop, migrator, kind, then key: with each migrator named, the lookup follows it whole.
        $migrators = ImportLink::query()->where('bot_id', $shop)->distinct()->pluck('migrator')->all();
        $brought = $migrators === [] ? [] : ImportLink::query()->where('bot_id', $shop)->whereIn('migrator', $migrators)->where('kind', Links::CUSTOMER)
            ->where('source_key', $payload)->whereNotNull('target_id')->pluck('target_id')->all();
        $referrer = $brought === [] ? null : User::query()->whereIn('id', $brought)->where('telegram_id', (int) $payload)->first();

        return $referrer === null ? null : $this->referrals->codeFor($referrer);
    }
}
