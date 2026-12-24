<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * One operation as Roles reads it: the user noun its path is about (`user`, `client` … singular; null for none), the
 * words of its path after that noun (`trailing`: `/members/set-is-enabled` → set, is, enabled — fillers and the
 * address's own words left out), the words of its operationId and summary (`named`), and how it names one user
 * (Address). A role is decided by these words, its method and its shape — never by a panel's own names.
 */
final readonly class Facts
{
    /** Words that join a name's words without naming anything. */
    private const FILLERS = ['by', 'with', 'for', 'of', 'to', 'from', 'the', 'a', 'an', 'is', 'my', 'me', 'or', 'and', 'in', 'on', 'one', 'single', 'detail', 'info', 'endpoint', 'action', 'controller', 'handler', 'route'];

    /** An HTTP method, as an operationId may begin (`postUser`). */
    private const METHODS = ['get', 'post', 'put', 'patch', 'delete', 'head'];

    /**
     * @param list<string> $trailing
     * @param list<string> $named
     */
    public function __construct(
        public Operation $operation,
        public ?string $noun,
        public array $trailing,
        public array $named,
        public ?Address $address,
        /** Whether its path ends with the address's parameter: a REST item, `/users/{name}`. */
        public bool $item,
        /** Whether a parameter of its path comes after the noun: it is about one user by its path. */
        public bool $pathAddressed,
    ) {}

    public static function of(Operation $operation): self
    {
        $segments = array_values(array_filter(explode('/', $operation->path), static fn(string $segment): bool => $segment !== ''));
        // The user noun is the first that a parameter follows (`/users/{id}/subscription/revoke` is about a user), else
        // the last (`/account/users`).
        $at = null;
        $noun = null;
        foreach ($segments as $index => $segment) {
            $found = self::param($segment) === null ? array_values(array_intersect(Lexicon::words($segment), Lexicon::USERS)) : [];
            if ($found === []) {
                continue;
            }
            $followed = self::param($segments[$index + 1] ?? '') !== null;
            if ($at === null || $followed || self::param($segments[$at + 1] ?? '') === null) {
                [$at, $noun] = [$index, $found[0]];
            }
            if ($followed) {
                break;
            }
        }
        if ($noun === null) {
            $noun = self::nounOf([...$operation->tags, (string) $operation->operationId]);
        }
        $after = $at === null ? [] : array_slice($segments, $at + 1);
        $params = array_values(array_filter(array_map(self::param(...), $after), static fn(?string $param): bool => $param !== null));
        $address = null;
        $item = false;
        if ($params !== []) {
            $last = $params[count($params) - 1];
            $address = self::addressOf('path', $last, self::schemaOf($operation, $last, 'path'));
            $item = self::param((string) end($segments)) === $last;
        }
        $address ??= self::requiredAddress($operation);
        // One that names many users at once — a bulk change, a list of names or ids required — is about no one user.
        if (self::bulk($operation)) {
            $address = null;
        }

        $words = $at === null ? [] : array_values(array_diff(Lexicon::words($segments[$at]), [$noun]));
        foreach ($after as $segment) {
            if (self::param($segment) === null) {
                $words = [...$words, ...Lexicon::words($segment)];
            }
        }
        $own = $address === null ? [] : Lexicon::words($address->name);
        // A user's own parts after it (`subscription`, `service`) name no other thing.
        $trailing = array_values(array_diff($words, self::FILLERS, $own, Lexicon::USERS));
        $named = array_values(array_filter(Lexicon::words((string) $operation->operationId . ' ' . $operation->summary), static fn(string $word): bool => !Lexicon::numbering($word)));

        return new self($operation, $noun, $trailing, $named, $address, $item, $params !== []);
    }

    /** The operation as the owner reads it: `POST /members/new`. */
    public function label(): string
    {
        return $this->operation->method . ' ' . $this->operation->path;
    }

    /** @return list<string> Every word it is named by: its trailing path's, its operationId's and summary's */
    public function verbs(): array
    {
        return array_values(array_unique([...$this->trailing, ...$this->named]));
    }

    /** @param list<string> $words */
    public function says(array $words): bool
    {
        return Lexicon::any($this->verbs(), $words);
    }

    /**
     * The words that name something else than a user or an action on one — `package` in `/members/buy-package`, `owner`
     * in `/users/{name}/set-owner` —: its trailing path's, and of its operationId those that name another thing the
     * description has (`$things`: its paths' nouns, as Roles gathers them; a plan, a package or a product always) — a
     * generator's words (`UsingGET`, `_1`, `Controller`, `TheSpecified`) name nothing. An operation with one does something
     * else than a user's own create, read, change or delete.
     *
     * @param list<string> $things
     * @return list<string>
     */
    public function objects(array $things = []): array
    {
        $known = [
            ...Lexicon::CREATE, ...Lexicon::READ, ...Lexicon::UPDATE, ...Lexicon::DELETE, ...Lexicon::ENABLE, ...Lexicon::DISABLE,
            ...Lexicon::SWITCH, ...Lexicon::RESET, ...Lexicon::USAGE, ...Lexicon::ROTATE, ...Lexicon::LINK, ...Lexicon::LIST,
            ...Lexicon::USERS, ...Lexicon::ID, ...Lexicon::CONFIGS, ...self::FILLERS, ...self::METHODS, 'username', 'name',
        ];
        $own = $this->address === null ? [] : Lexicon::words($this->address->name);
        $named = array_intersect(Lexicon::words((string) $this->operation->operationId), [...$things, ...Lexicon::CATALOGUE]);
        $words = [...$this->trailing, ...array_diff($named, Lexicon::words($this->operation->path))];

        return array_values(array_unique(array_filter(array_diff($words, $known, $own), static fn(string $word): bool => !Lexicon::numbering($word))));
    }

    /**
     * The words of its path after the last segment that names one of `$nouns` (that segment's other words too), fillers
     * left out; null when none does: what a read of plans or of the credit says beside its noun.
     *
     * @param list<string> $nouns
     * @return list<string>|null
     */
    public function wordsAfter(array $nouns): ?array
    {
        $segments = array_values(array_filter(explode('/', $this->operation->path), static fn(string $segment): bool => $segment !== '' && self::param($segment) === null));
        $words = null;
        foreach ($segments as $segment) {
            $mine = Lexicon::words($segment);
            if (Lexicon::any($mine, $nouns)) {
                $words = array_values(array_diff($mine, $nouns));
            } elseif ($words !== null) {
                $words = [...$words, ...$mine];
            }
        }

        return $words === null ? null : array_values(array_diff($words, self::FILLERS));
    }

    /**
     * The schema of its first 2xx answer that has one; null for none described.
     *
     * @return array<string, mixed>|null
     */
    public function answer(): ?array
    {
        foreach ($this->operation->successes() as $reply) {
            if ($reply->schema !== null) {
                return $reply->schema;
            }
        }

        return null;
    }

    /**
     * Its body's fields, top-level alone.
     *
     * @return list<Field>
     */
    public function bodyFields(): array
    {
        return $this->operation->body === null ? [] : SchemaFields::body($this->operation->body->schema);
    }

    /** Its parameter `$name` in `$in`; null for none. */
    public function parameter(string $name, string $in): ?Parameter
    {
        foreach ($this->operation->parameters as $parameter) {
            if ($parameter->name === $name && $parameter->in === $in) {
                return $parameter;
            }
        }

        return null;
    }

    /** The name of a path segment that is a parameter (`{username}`); null for a literal one. */
    private static function param(string $segment): ?string
    {
        return preg_match('/^\{([^}]+)\}\z/', $segment, $match) === 1 ? $match[1] : null;
    }

    /**
     * The user noun among `$names` (tags, an operationId); null for none.
     *
     * @param list<string> $names
     */
    private static function nounOf(array $names): ?string
    {
        foreach ($names as $name) {
            $found = array_values(array_intersect(Lexicon::words($name), Lexicon::USERS));
            if ($found !== []) {
                return $found[0];
            }
        }

        return null;
    }

    /**
     * How a parameter or property `$name` names a user: its name (`username`, `name`, `client_name`), the panel's id for it
     * (`id`, `uuid`, `client_id`), or — a bare noun (`{user}`) — by its schema: an id where it is a number or a UUID;
     * null for anything else (`{token}`).
     *
     * @param array<string, mixed> $schema
     */
    private static function addressOf(string $in, string $name, array $schema): ?Address
    {
        $words = Lexicon::words($name);
        $field = new Field($name, $name, $schema, true, 0);
        // A plan's or a package's id names what is sold, not the user.
        if ($field->is('array') || $field->is('object') || Lexicon::any($words, Lexicon::CATALOGUE)) {
            return null;
        }
        $bare = $words !== [] && array_diff($words, Lexicon::USERS) === [];

        return match (true) {
            Lexicon::namesUsername($words) && !$bare, $words === ['name'], $words !== [] && end($words) === 'name' && count($words) === 2 && in_array($words[0], Lexicon::USERS, true) => new Address($in, $name, Address::NAME),
            // A user's path named by its email (`/clients/{email}`): the email is its name there.
            $in === 'path' && $words === ['email'] => new Address($in, $name, Address::NAME),
            // A user's id alone (`id`, `client_id`): another thing's (`server_id`, `group_id`) names no user.
            Lexicon::namesId($words) && array_diff($words, Lexicon::ID, Lexicon::USERS) === [] => new Address($in, $name, Address::ID),
            $bare => new Address($in, $name, $field->is('integer') || $field->format() === 'uuid' ? Address::ID : Address::NAME),
            default => null,
        };
    }

    /** Whether `$operation` acts on many users at once: named so (`bulk`, `batch`), or requiring a list of their names or ids. */
    private static function bulk(Operation $operation): bool
    {
        if (Lexicon::any(Lexicon::words((string) $operation->operationId . ' ' . $operation->summary), ['bulk', 'batch', 'mass'])) {
            return true;
        }
        foreach ($operation->body === null ? [] : SchemaFields::body($operation->body->schema) as $field) {
            $words = $field->words();
            if ($field->required && $field->is('array') && (Lexicon::namesUsername($words) || Lexicon::namesId($words) || $words === ['name'])) {
                return true;
            }
        }

        return $operation->body !== null && SchemaFields::types($operation->body->schema) === ['array'];
    }

    /**
     * How a required query parameter, else a required top-level body property, names a user — or, a read named to find
     * by it (`/users/findByUsername?username=`), an optional query parameter of the user's name —; null for none.
     */
    private static function requiredAddress(Operation $operation): ?Address
    {
        $finds = $operation->method === 'GET' && Lexicon::any(Lexicon::words((string) $operation->operationId . ' ' . $operation->path), ['find', 'by', 'lookup', 'search']);
        foreach ($operation->parameters as $parameter) {
            if ($parameter->in === 'query' && ($parameter->required || ($finds && Lexicon::namesUsername(Lexicon::words($parameter->name))))) {
                $address = self::addressOf('query', $parameter->name, $parameter->schema);
                if ($address !== null) {
                    return $address;
                }
            }
        }
        if ($operation->body === null) {
            return null;
        }
        $found = null;
        $optional = null;
        foreach (SchemaFields::body($operation->body->schema) as $field) {
            $address = self::addressOf('body', $field->name, $field->schema);
            // The panel's id first: a body that names a user by its id and also sends its name changes the name.
            if ($address !== null && $field->required && ($found === null || ($address->kind === Address::ID && $found->kind !== Address::ID))) {
                $found = $address;
            }
            // A change of the collection (`PATCH /users`) that requires neither names the user by its name, else its id.
            if ($address !== null && !$field->required && ($optional === null || ($address->kind === Address::NAME && $optional->kind !== Address::NAME))) {
                $optional = $address;
            }
        }

        return $found ?? (in_array($operation->method, ['PUT', 'PATCH'], true) ? $optional : null);
    }

    /**
     * The schema of `$operation`'s parameter `$name` in `$in`.
     *
     * @return array<string, mixed>
     */
    private static function schemaOf(Operation $operation, string $name, string $in): array
    {
        foreach ($operation->parameters as $parameter) {
            if ($parameter->name === $name && $parameter->in === $in) {
                return $parameter->schema;
            }
        }

        return [];
    }
}
