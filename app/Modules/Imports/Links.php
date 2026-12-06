<?php

declare(strict_types=1);

namespace App\Modules\Imports;

use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Models\ImportLink;
use App\Modules\Users\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What the shop's imports of one bot brought (import_links): a thing of the other bot, by its kind and its own key, and
 * the row it became here — found again by any later import of the same bot into the same shop, so nothing is brought
 * twice. A link is never deleted with its import.
 *
 * A key is kept as it is only when it is plain — lower-case Latin letters, digits and a few signs —; anything else as its
 * hash: MySQL's collation of the column takes letters of either case, a space at the end and most emoji for the same, so
 * two things of the other bot (🔥 VIP and 💎 VIP, SALE and sale) would be one link. A key an earlier version kept as it
 * was is still found, compared exactly.
 */
final class Links
{
    public const SERVER = 'server';
    public const GROUP = 'group';
    public const CUSTOMER = 'customer';
    /** A customer put into their group (by the customer's key): once, so a removal by the owner sticks. */
    public const MEMBERSHIP = 'membership';
    public const BALANCE = 'balance';
    public const CATEGORY = 'category';
    /** A category an import made (beside its CATEGORY link): switched on once a plan of it comes in switched on. */
    public const MADE_CATEGORY = 'made_category';
    public const PLAN = 'plan';
    public const SERVICE = 'service';
    public const DISCOUNT_CODE = 'discount_code';
    public const GIFT_CODE = 'gift_code';
    public const CHANNEL = 'channel';
    public const CARD = 'card';
    /** A customer's tests taken in the other bot, counted into the shop's test quota (by the customer's key). */
    public const TEST_USE = 'test_use';
    public const PAYMENT_METHOD = 'payment_method';
    /** The card-to-card method an import made for the cards (by its driver): the import's to configure, never the owner's. */
    public const MADE_METHOD = 'made_method';
    public const METHOD_RULE = 'method_rule';
    public const CASHBACK = 'cashback';
    /** A setting the import set (by its key): set once, so the owner's later change sticks. */
    public const SETTING = 'setting';
    public const TUTORIAL_DEVICE = 'tutorial_device';
    public const TUTORIAL = 'tutorial';
    public const TICKET = 'ticket';
    public const EMOJI = 'emoji';

    /** The longest key a link keeps (its column); a longer one is kept as its hash, the same every time. */
    private const KEY_MAX = 191;

    /** A key kept as it is: what the column's collation tells from every other key. */
    private const PLAIN = '/^[a-z0-9_.:\/@#|+=,~-]*$/D';

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * The shop's customer a customer of the other bot is: the row they became, or — merged since into another account
     * (Accounts\Services\AccountMerger, account_merges) — the account that stayed. Null when never brought, or deleted by
     * the owner since.
     */
    public function customer(Import $import, string $key): ?int
    {
        $id = $this->target($import, self::CUSTOMER, $key);
        $seen = [];
        while ($id !== null && !isset($seen[$id])) {
            if (User::query()->whereKey($id)->exists()) {
                return $id;
            }
            $seen[$id] = true;
            $next = $this->db->table('account_merges')->where('merged_user_id', $id)->latest('id')->value('user_id');
            $id = $next === null ? null : (int) $next;
        }

        return null;
    }

    /** The row the thing became, as linked — alive() when it must still be there; null when it was never brought. */
    public function target(Import $import, string $kind, string $key): ?int
    {
        $target = self::find($import, $kind, $key)?->target_id;

        return $target === null ? null : (int) $target;
    }

    /**
     * The rows several things became, by their keys — those never brought left out.
     *
     * @param list<string> $keys
     * @return array<string, int>
     */
    public function targets(Import $import, string $kind, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $kept = [];
        foreach ($keys as $key) {
            foreach (self::forms($key) as $rank => $form) {
                $kept[$form] ??= [$key, $rank];
            }
        }
        $targets = [];
        $ranks = [];
        foreach (self::query($import, $kind)->whereIn('source_key', array_map(strval(...), array_keys($kept)))->whereNotNull('target_id')->get(['source_key', 'target_id']) as $link) {
            // Looked up exactly: the column's collation may have matched another form.
            [$key, $rank] = $kept[$link->source_key] ?? [null, 0];
            if ($key !== null && (!isset($ranks[$key]) || $rank < $ranks[$key])) {
                $targets[$key] = (int) $link->target_id;
                $ranks[$key] = $rank;
            }
        }

        return $targets;
    }

    /**
     * Whether any import of this bot brought the thing already — whatever became of it since. Brought once, never again:
     * what the owner changed or deleted since is theirs, and a later import (a newer backup, a feature added since) never
     * brings it back.
     */
    public function brought(Import $import, string $kind, string $key): bool
    {
        return self::find($import, $kind, $key) !== null;
    }

    /**
     * The row of `$model` the thing became, while it is still there; null once deleted (or never brought) — the link kept.
     * Looked for in the shop the import writes to (the model's shop scope; CurrentBot is its shop while it runs): an id
     * MySQL hands out again after a restart may be another shop's row since.
     *
     * @param class-string<Model> $model
     */
    public function row(Import $import, string $kind, string $key, string $model): ?int
    {
        $target = $this->target($import, $kind, $key);

        return $target !== null && $model::query()->whereKey($target)->exists() ? $target : null;
    }

    /**
     * The row of `$model` the thing became, while it is still there — or, deleted since, its link dropped and null: made
     * again. Only for what the owner asks this import for again (a panel chosen to be added as a server) or what a thing
     * brought now cannot be without (a new plan's category); everything else is brought() once. In the import's shop, as
     * row() looks.
     *
     * @param class-string<Model> $model
     */
    public function alive(Import $import, string $kind, string $key, string $model): ?int
    {
        $link = self::find($import, $kind, $key);
        if ($link === null) {
            return null;
        }
        if ($link->target_id !== null && $model::query()->whereKey($link->target_id)->exists()) {
            return $link->target_id;
        }
        $link->delete();

        return null;
    }

    /** Whether an import of this bot made `$target` the row of a thing of `$kind` — the import's, not the owner's. */
    public function claims(Import $import, string $kind, int $target): bool
    {
        return self::query($import, $kind)->where('target_id', $target)->exists();
    }

    /** Forget what the thing became: what it was made as is gone again. */
    public function drop(Import $import, string $kind, string $key): void
    {
        while (($link = self::find($import, $kind, $key)) !== null) {
            $link->delete();
        }
    }

    /** Remember that the thing became `$target` here. */
    public function add(Import $import, string $kind, string $key, ?int $target): void
    {
        $kept = self::key($key);
        // A plain key the column's collation takes for another kept as it was by an earlier version ('Germany', now
        // 'germany'): its hash, the unique index never hit.
        if ($kept === $key && self::query($import, $kind)->where('source_key', $kept)->pluck('source_key')->contains(static fn(mixed $other): bool => (string) $other !== $kept)) {
            $kept = self::hashed($key);
        }
        ImportLink::query()->create([
            'bot_id' => $import->bot_id,
            'migrator' => $import->migrator,
            'kind' => $kind,
            'source_key' => $kept,
            'target_id' => $target,
            'import_id' => $import->id,
        ]);
    }

    /** @return Builder<ImportLink> */
    private static function query(Import $import, string $kind): Builder
    {
        return ImportLink::query()->where('bot_id', $import->bot_id)->where('migrator', $import->migrator)->where('kind', $kind);
    }

    /**
     * The thing's link, under its key as kept now or as an earlier version kept it — compared exactly, never as the
     * column's collation compares.
     */
    private static function find(Import $import, string $kind, string $key): ?ImportLink
    {
        foreach (self::forms($key) as $kept) {
            $link = self::query($import, $kind)->where('source_key', $kept)->get(['id', 'source_key', 'target_id'])->first(static fn(ImportLink $link): bool => $link->source_key === $kept);
            if ($link !== null) {
                return $link;
            }
        }

        return null;
    }

    /**
     * Each form a link may keep the key in, the one kept now first: as it is now (key()), as an earlier version kept it
     * (earlier()), or — plain, beside an earlier version's key the collation takes for it (add()) — its hash.
     *
     * @return list<string>
     */
    private static function forms(string $key): array
    {
        return array_values(array_unique([self::key($key), self::earlier($key), self::hashed($key)]));
    }

    /** The key as a link keeps it: as it is when plain and short, else its hash. */
    private static function key(string $key): string
    {
        return strlen($key) <= self::KEY_MAX && preg_match(self::PLAIN, $key) === 1 ? $key : self::hashed($key);
    }

    private static function hashed(string $key): string
    {
        return 'sha256:' . hash('sha256', $key);
    }

    /** The key as versions before 0.11.4 kept it: as it is up to the column's length. */
    private static function earlier(string $key): string
    {
        return strlen($key) <= self::KEY_MAX ? $key : self::hashed($key);
    }
}
