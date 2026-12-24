<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * The operations of a description each recipe request is, decided by HTTP semantics and words alone: first the user
 * resource — the noun (user, client, account …) whose operations carry a user's terms, then the one with the most of a
 * user's create, read, change, delete and list —, then each role among its operations, held by gates before any score:
 * a role about one user needs an operation that names one (Address) — never `POST /users/reset` or a bulk write —; an
 * operation whose path or operationId names something else (`/members/buy-package`, `/users/{name}/usage`) is never a
 * user's own create, read, change or delete; one whose path, operationId or summary names a write (`GET /wallet/topup`,
 * `deleteUser`) never only reads; and one operation is never both a read and a write — the write keeps it. A package
 * panel's catalogue and the shop's credit are looked for among every operation.
 */
final readonly class Roles
{
    /** The roles of a user's own life, by which the user resource is found. */
    private const BASIC = ['create', 'get', 'update', 'delete', 'list'];

    /** The roles looked for among the user resource's operations, in the order they are decided. */
    private const OWN = ['create', 'get', 'list', 'switch', 'enable', 'disable', 'update', 'delete', 'reset', 'rotate', 'configs', 'renew', 'add_days'];

    /** The roles that only read; an operation any other keeps is no read's. */
    private const READING = ['get', 'list', 'configs', 'catalogue', 'balance'];

    /** Words a catalogue answer's name may say of what can be sold now. */
    private const SELLABLE = ['enabled', 'enable', 'available', 'active', 'sellable', 'visible', 'public'];

    /**
     * The barred (`$barred`), by read role: an operation that would be it but for the word that says it does something
     * else (Lexicon::notRead()), and that word.
     *
     * @param array<string, list<array{Facts, int}>> $candidates By role, best first: the operation and its score
     * @param array<string, array{Facts, string}> $barred
     */
    public function __construct(
        /** The user noun (singular); null when the description has no user resource. */
        public ?string $noun,
        public array $candidates,
        /** Another user noun with user operations, passed over for the one carrying more of the terms; null for none. */
        public ?string $passed = null,
        public array $barred = [],
    ) {}

    /** @param list<Operation> $operations */
    public static function of(array $operations): self
    {
        $facts = array_map(Facts::of(...), $operations);
        $things = self::things($operations);
        [$noun, $passed] = self::nouns($facts, $things);
        $own = array_values(array_filter($facts, static fn(Facts $fact): bool => $noun !== null && $fact->noun === $noun));
        $candidates = [];
        $barred = [];
        foreach ([...array_fill_keys(self::OWN, $own), 'catalogue' => $facts, 'balance' => $facts] as $role => $among) {
            $candidates[$role] = self::ranked($role, $among, $things, $barred);
        }

        // An operation a write keeps is no read's: a GET named `suspend_user` switches a user off, it reads none.
        $writes = [];
        foreach (array_diff(self::OWN, self::READING) as $role) {
            if ($candidates[$role] !== []) {
                $writes[] = $candidates[$role][0][0];
            }
        }
        foreach (self::READING as $role) {
            $candidates[$role] = array_values(array_filter($candidates[$role], static fn(array $candidate): bool => !in_array($candidate[0], $writes, true)));
        }

        return new self($noun, $candidates, $passed, $barred);
    }

    /**
     * The user noun — the one whose operations carry most of a user's terms (usage, limit, end; a package), then most of
     * a user's own roles (BASIC) — and another with at least two of those roles, passed over for it; null for none.
     *
     * @param list<Facts> $facts
     * @param list<string> $things
     * @return array{string|null, string|null}
     */
    private static function nouns(array $facts, array $things): array
    {
        $byNoun = [];
        foreach ($facts as $fact) {
            $byNoun[$fact->noun ?? ''][] = $fact;
        }
        [$best, $bestRank] = [null, [0, 0]];
        [$passed, $passedRoles] = [null, 1];
        foreach (Lexicon::USERS as $noun) {
            $mine = $byNoun[$noun] ?? [];
            $roles = count(array_filter(self::BASIC, static fn(string $role): bool => array_filter(
                $mine,
                static fn(Facts $fact): bool => self::score($role, $fact, $things) !== null && self::bar($role, $fact) === null,
            ) !== []));
            $rank = [$roles > 0 ? self::termed($mine) : 0, $roles];
            if ($roles > 0 && $rank > $bestRank) {
                if ($bestRank[1] >= 2) {
                    [$passed, $passedRoles] = [$best, $bestRank[1]];
                }
                [$best, $bestRank] = [$noun, $rank];
            } elseif ($roles > $passedRoles) {
                [$passed, $passedRoles] = [$noun, $roles];
            }
        }

        return [$best, $passed];
    }

    /** The best operation for `$role`; null for none. */
    public function best(string $role): ?Facts
    {
        return $this->candidates[$role][0][0] ?? null;
    }

    /**
     * The other operations `$role` could be, after the best.
     *
     * @return list<Facts>
     */
    public function rivals(string $role): array
    {
        return array_map(static fn(array $candidate): Facts => $candidate[0], array_slice($this->candidates[$role] ?? [], 1));
    }

    /** Whether the best for `$role` is plain: alone, or ahead of the next by its words. */
    public function plain(string $role): bool
    {
        $candidates = $this->candidates[$role] ?? [];

        return count($candidates) === 1 || (count($candidates) > 1 && $candidates[0][1] > $candidates[1][1]);
    }

    /**
     * The nouns of the description's paths (its literal segments' words, no number or version): the other things an
     * operationId may name.
     *
     * @param list<Operation> $operations
     * @return list<string>
     */
    private static function things(array $operations): array
    {
        $things = [];
        foreach ($operations as $operation) {
            foreach (explode('/', $operation->path) as $segment) {
                if ($segment !== '' && !str_starts_with($segment, '{')) {
                    foreach (Lexicon::words($segment) as $word) {
                        $things[$word] = true;
                    }
                }
            }
        }

        return array_values(array_filter(array_keys($things), static fn(string $word): bool => !Lexicon::numbering($word)));
    }

    /**
     * The operations of `$facts` that may be `$role`, best first — the first read barred by its words noted in `$barred`.
     *
     * @param list<Facts> $facts
     * @param list<string> $things
     * @param array<string, array{Facts, string}> $barred
     * @return list<array{Facts, int}>
     */
    private static function ranked(string $role, array $facts, array $things, array &$barred): array
    {
        $ranked = [];
        foreach ($facts as $fact) {
            $score = self::score($role, $fact, $things);
            if ($score === null) {
                continue;
            }
            $word = self::bar($role, $fact);
            if ($word === null) {
                $ranked[] = [$fact, $score - ($fact->operation->deprecated ? 5 : 0)];
            } else {
                $barred[$role] ??= [$fact, $word];
            }
        }
        usort($ranked, static fn(array $a, array $b): int => $b[1] <=> $a[1]);

        return $ranked;
    }

    /** The word that keeps `$fact` from the read `$role` (Lexicon::notRead()); null for none, and for a role that writes. */
    private static function bar(string $role, Facts $fact): ?string
    {
        return in_array($role, self::READING, true) ? Lexicon::notRead($fact->operation) : null;
    }

    /**
     * How well `$fact` is `$role` by its method, its path and its shape: null where a gate refuses it, else more the
     * plainer it is. What a read is named (bar()) is not looked at here.
     *
     * @param list<string> $things
     */
    private static function score(string $role, Facts $fact, array $things): ?int
    {
        $method = $fact->operation->method;
        $trailing = $fact->trailing;
        $one = $fact->address !== null;
        $writes = in_array($method, ['POST', 'PUT', 'PATCH'], true);
        $within = static fn(array ...$lists): bool => array_diff($trailing, ...$lists) === [];
        // Asked last: it holds the operation's words against every path of the description.
        $plain = static fn(): bool => $fact->objects($things) === [];

        return match ($role) {
            // An array body is many users at once (a bulk create), never one.
            'create' => $method === 'POST' && !$fact->pathAddressed && $fact->operation->body !== null && SchemaFields::types($fact->operation->body->schema) !== ['array']
                && $within(Lexicon::CREATE) && $plain()
                ? 2 + ($fact->says(Lexicon::CREATE) ? 2 : 0) + ($trailing === [] ? 1 : 0) : null,
            'get' => $method === 'GET' && $fact->address !== null && $fact->address->in !== 'body' && $within(Lexicon::READ, ['search', 'lookup']) && $plain()
                ? 2 + ($fact->address->kind === Address::NAME ? 2 : 0) + ($fact->item ? 1 : 0) + ($fact->says(Lexicon::READ) ? 1 : 0) : null,
            // A GET of the collection, its answer a list of objects.
            'list' => $method === 'GET' && !$fact->pathAddressed && $within(Lexicon::LIST, Lexicon::READ) && self::onlyPages($fact) && SchemaFields::lists($fact->answer() ?? []) !== [] && $plain()
                ? 2 + ($fact->says(Lexicon::LIST) ? 1 : 0) + ($trailing === [] ? 1 : 0) : null,
            'update' => $writes && $one && $fact->operation->body !== null && $within(Lexicon::UPDATE) && ($method !== 'POST' || $fact->says(Lexicon::UPDATE)) && $plain()
                ? 2 + ($method !== 'POST' ? 2 : 0) + ($fact->says(Lexicon::UPDATE) ? 1 : 0) + ($fact->item ? 1 : 0) : null,
            'delete' => $one && $within(Lexicon::DELETE) && ($method === 'DELETE' || ($method === 'POST' && Lexicon::any($trailing, Lexicon::DELETE))) && $plain()
                ? 2 + ($method === 'DELETE' ? 2 : 0) + ($fact->says(Lexicon::DELETE) ? 1 : 0) + ($fact->item ? 1 : 0) : null,
            'enable' => $one && $method !== 'DELETE' ? self::switches($fact, Lexicon::ENABLE, Lexicon::DISABLE, $plain) : null,
            'disable' => $one && $method !== 'DELETE' ? self::switches($fact, Lexicon::DISABLE, Lexicon::ENABLE, $plain) : null,
            'switch' => $writes && $one && Lexicon::any($trailing, Lexicon::SWITCH) && $within(Lexicon::SWITCH, Lexicon::UPDATE)
                && Mapping::switchField($fact->bodyFields()) !== null && $plain() ? 4 : null,
            // A reset by its path (`/users/{name}/reset`), or a DELETE of the user's usage its words call a reset.
            'reset' => $one && $within(Lexicon::RESET, Lexicon::USAGE)
                && (Lexicon::any($trailing, Lexicon::RESET) || ($method === 'DELETE' && $trailing !== [] && $fact->says(Lexicon::RESET))) && $plain()
                ? 3 + ($method === 'POST' ? 1 : 0) : null,
            // A bare `renew` renews the user's plan; beside a link's word, the link.
            'rotate' => $method !== 'DELETE' && $one && Lexicon::any($trailing, Lexicon::ROTATE) && $within(Lexicon::ROTATE, Lexicon::LINK)
                && (!in_array('renew', $trailing, true) || Lexicon::any($trailing, Lexicon::LINK)) && $plain()
                ? 3 + ($method === 'POST' ? 1 : 0) : null,
            'configs' => $method === 'GET' && $one && Lexicon::any($trailing, Lexicon::CONFIGS) && $within(Lexicon::CONFIGS, Lexicon::READ, ['all', 'sub', 'subscription', 'share'])
                && Mapping::configsAnswer($fact) !== null && $plain() ? 3 : null,
            'renew' => $writes && $one && $fact->says(Lexicon::BUY) && !$fact->says(Lexicon::EXTEND)
                && (Lexicon::any([...$trailing, ...$fact->named], Lexicon::CATALOGUE) || $fact->says(['renew', 'renewal'])) && Mapping::find($fact->bodyFields(), Mapping::PACKAGE) !== null
                ? 3 + (Lexicon::any($trailing, Lexicon::BUY) ? 1 : 0) : null,
            'add_days' => $writes && $one && ($fact->says(Lexicon::EXTEND) || ($fact->says(['add']) && $fact->says(['day']))) && Mapping::find($fact->bodyFields(), Mapping::DAYS) !== null
                ? 3 + (Lexicon::any($trailing, Lexicon::EXTEND) ? 1 : 0) : null,
            'catalogue' => self::catalogue($fact),
            'balance' => self::balance($fact),
            default => throw new \LogicException("No role {$role}."),
        };
    }

    /**
     * How well `$fact` (of one user) switches it on or off (`$words`, never `$not`) by its path or name alone:
     * `POST /users/{name}/enable`.
     *
     * @param list<string> $words
     * @param list<string> $not
     * @param \Closure(): bool $plain
     */
    private static function switches(Facts $fact, array $words, array $not, \Closure $plain): ?int
    {
        $inPath = Lexicon::any($fact->trailing, $words);
        if ((!$inPath && ($fact->trailing !== [] || !Lexicon::any($fact->named, $words)))
            || $fact->says($not) || array_diff($fact->trailing, $words, Lexicon::SWITCH) !== [] || !$plain()) {
            return null;
        }

        return 3 + ($inPath ? 1 : 0) + ($fact->operation->method !== 'GET' ? 1 : 0);
    }

    /**
     * How well `$fact` is a package panel's catalogue: a read of plans, packages or products whose path says nothing
     * but reading beside its noun, nothing required, its answer a list of objects with a key and a title — one whose name
     * or description says what is sold now (`enabled`, `available`) and whose path names it first; RecipeBuilder puts
     * first the one a create's package field names.
     */
    private static function catalogue(Facts $fact): ?int
    {
        $words = [...Lexicon::words($fact->operation->path), ...$fact->named];
        $beside = self::beside($fact, $words, Lexicon::CATALOGUE, self::SELLABLE);
        if ($beside === null || Mapping::packageList($fact->answer() ?? []) === null) {
            return null;
        }

        return 2 + (Lexicon::any([...$words, ...Lexicon::words($fact->operation->description)], self::SELLABLE) ? 1 : 0) + ($beside ? 1 : 0);
    }

    /**
     * How well `$fact` reads the shop's credit: a GET of the balance, the credit or the wallet whose path says nothing
     * but reading beside it, nothing required, its answer an object.
     */
    private static function balance(Facts $fact): ?int
    {
        $beside = self::beside($fact, [...Lexicon::words($fact->operation->path), ...$fact->named], Lexicon::BALANCE);

        return $beside === null || !SchemaFields::isObject($fact->answer() ?? []) ? null : 2 + ($beside ? 2 : 0);
    }

    /**
     * Whether a read of the panel's own `$nouns` (its plans, its credit) names them in its path, rather than only in its
     * name; null for one that is no such read: no GET of nothing required, named (`$words`) by none of them, or whose path
     * says something else beside them than reading and `$also`.
     *
     * @param list<string> $words
     * @param list<string> $nouns
     * @param list<string> $also
     */
    private static function beside(Facts $fact, array $words, array $nouns, array $also = []): ?bool
    {
        if ($fact->operation->method !== 'GET' || $fact->pathAddressed || !Lexicon::any($words, $nouns) || !self::onlyPages($fact) || ($fact->operation->body->required ?? false)) {
            return null;
        }
        $after = $fact->wordsAfter($nouns);

        return array_diff($after ?? [], Lexicon::READ, Lexicon::LIST, $nouns, $also) === [] ? $after !== null : null;
    }

    /**
     * How many of a user's terms `$facts` send or answer: a usage, a limit, an end, a package — 0 to 4.
     *
     * @param list<Facts> $facts
     */
    private static function termed(array $facts): int
    {
        $kinds = [];
        foreach ($facts as $fact) {
            $answer = $fact->answer();
            $fields = [...$fact->bodyFields(), ...($answer === null ? [] : SchemaFields::fields($answer))];
            foreach ([Mapping::USED, Mapping::TRAFFIC, Mapping::EXPIRE, Mapping::PACKAGE] as $kind) {
                if (array_filter($fields, static fn(Field $field): bool => Mapping::is($field, $kind)) !== []) {
                    $kinds[$kind] = true;
                }
            }
        }

        return count($kinds);
    }

    /** Whether `$fact` requires no parameter but paging and headers. */
    private static function onlyPages(Facts $fact): bool
    {
        return array_filter($fact->operation->parameters, static fn(Parameter $parameter): bool => $parameter->required && $parameter->in !== 'header' && Paging::of($parameter) === null) === [];
    }
}
