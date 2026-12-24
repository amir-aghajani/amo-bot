<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Support\Persian;

/**
 * A decoded description being read: its root, what reading it may cost (nodes walked, nesting, memory), its local refs
 * looked up, and the notes on what was left out — deduplicated and capped, since a hostile file can repeat one fault
 * thousands of times.
 */
final class DescriptionDocument
{
    /** The most notes kept; the rest are counted in one closing line. */
    private const MOST_NOTES = 20;

    /** The most memory reading may add past the decoded document (refs inlined share what they can). */
    private const MOST_MEMORY = 32 * 1_048_576;

    /** The longest ref looked up, in bytes: one aliased everywhere is split into its parts at every use. */
    private const LONGEST_REF = 1000;

    /** How many nodes pass between two looks at the memory used (a walk of many nodes at once always looks). */
    private const MEMORY_EVERY = 256;

    public const TOO_MANY_NODES = "فایل توضیح \u{2068}API\u{2069} پس از باز کردن ارجاع‌هایش بیش از اندازه بزرگ می‌شود و خوانده نشد.";

    public const TOO_DEEP = "ساختار فایل توضیح \u{2068}API\u{2069} بیش از %s لایه تو در تو است و خوانده نشد.";

    /** How many nodes were walked so far. */
    private int $walked = 0;

    private readonly int $memory;

    /** @var array<string, true> notes kept, as keys */
    private array $notes = [];

    private int $moreNotes = 0;

    /** @param array<mixed> $root */
    public function __construct(public readonly array $root)
    {
        $this->memory = memory_get_usage();
    }

    /** Counts `$nodes` more nodes walked; refuses past MOST_NODES or when reading has used too much memory. */
    public function walk(int $nodes = 1): void
    {
        $before = $this->walked;
        $this->walked += $nodes;
        if ($this->walked > ApiDescription::MOST_NODES) {
            throw new DescriptionRefused(self::TOO_MANY_NODES);
        }
        if (($nodes > 1 || intdiv($before, self::MEMORY_EVERY) !== intdiv($this->walked, self::MEMORY_EVERY)) && memory_get_usage() - $this->memory > self::MOST_MEMORY) {
            throw new DescriptionRefused(self::TOO_MANY_NODES);
        }
    }

    /** How many nodes were walked so far. */
    public function walked(): int
    {
        return $this->walked;
    }

    /** Refuses a nesting past MOST_DEPTH. */
    public function deepen(int $depth): void
    {
        if ($depth > ApiDescription::MOST_DEPTH) {
            throw new DescriptionRefused(sprintf(self::TOO_DEEP, Persian::digits(ApiDescription::MOST_DEPTH)));
        }
    }

    /** Keeps one note (once, however often it is said). */
    public function note(string $note): void
    {
        if (isset($this->notes[$note])) {
            return;
        }
        if (count($this->notes) >= self::MOST_NOTES) {
            $this->moreNotes++;

            return;
        }
        $this->notes[$note] = true;
    }

    /** @return list<string> */
    public function notes(): array
    {
        $notes = array_map('strval', array_keys($this->notes));
        if ($this->moreNotes > 0) {
            $notes[] = sprintf('و %s مورد دیگر.', Persian::digits($this->moreNotes));
        }

        return $notes;
    }

    /**
     * What a local ref points at: `[true, value]`, or `[false, null]` with a note — a remote ref (never fetched), a ref
     * that is no JSON pointer or is past LONGEST_REF, or one whose place the document lacks.
     *
     * @return array{bool, mixed}
     */
    public function lookup(string $ref): array
    {
        if (!str_starts_with($ref, '#')) {
            $this->note(sprintf('ارجاع بیرونی %s خوانده نشد؛ فقط ارجاع‌های داخل همین فایل خوانده می‌شوند.', Problems::latin($ref)));

            return [false, null];
        }
        $pointer = strlen($ref) > self::LONGEST_REF ? null : rawurldecode(substr($ref, 1));
        if ($pointer === null || ($pointer !== '' && !str_starts_with($pointer, '/'))) {
            $this->note(sprintf('ارجاع %s در فایل پیدا نشد.', Problems::latin($ref)));

            return [false, null];
        }
        $node = $this->root;
        foreach ($pointer === '' ? [] : array_slice(explode('/', $pointer), 1) as $token) {
            $token = str_replace(['~1', '~0'], ['/', '~'], $token);
            if (!is_array($node) || !array_key_exists($token, $node)) {
                $this->note(sprintf('ارجاع %s در فایل پیدا نشد.', Problems::latin($ref)));

                return [false, null];
            }
            $node = $node[$token];
        }

        return [true, $node];
    }

    /**
     * An object that may be a ref (a parameter, a response, a request body, a path item, a security scheme), its refs
     * followed to the object itself: null when one is remote, broken, loops back or is no object.
     *
     * @return array<mixed>|null
     */
    public function deref(mixed $node, int $depth = 0): ?array
    {
        $this->walk();
        $seen = [];
        while (is_array($node) && isset($node['$ref']) && is_string($node['$ref'])) {
            $ref = $node['$ref'];
            $this->walk();
            $this->deepen($depth + count($seen));
            if (isset($seen[$ref])) {
                $this->note(sprintf('ارجاع %s به خودش برمی‌گردد و خوانده نشد.', Problems::latin($ref)));

                return null;
            }
            $seen[$ref] = true;
            [$found, $node] = $this->lookup($ref);
            if (!$found) {
                return null;
            }
        }

        return is_array($node) ? $node : null;
    }

    /**
     * A plain value (an example, a default, an enum, an extension) as it is, walked so its nodes are counted and its depth
     * capped; a YAML date or time back to text, any other object and YAML's `.nan` and `.inf` dropped (null: no text
     * or JSON holds them).
     */
    public function plain(mixed $value, int $depth = 0): mixed
    {
        $this->walk();
        if ($value instanceof \DateTimeInterface) {
            return self::dateText($value);
        }
        if (is_object($value) || (is_float($value) && !is_finite($value))) {
            return null;
        }
        if (!is_array($value)) {
            return $value;
        }
        $this->deepen($depth);
        foreach ($value as $key => $item) {
            $plain = $this->plain($item, $depth + 1);
            if ($plain !== $item) {
                $value[$key] = $plain;
            }
        }

        return $value;
    }

    /**
     * A scalar of the document as text ('' for none, a collection, or YAML's `.nan` and `.inf`): a YAML number or date back
     * to how it was likely written.
     */
    public static function text(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            is_float($value) => match (true) {
                !is_finite($value) => '',
                floor($value) === $value && abs($value) < 1e15 => sprintf('%.1f', $value),
                default => (string) $value,
            },
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof \DateTimeInterface => self::dateText($value),
            default => '',
        };
    }

    /** A YAML date as written: a day alone at midnight, else ISO 8601 with its offset. */
    private static function dateText(\DateTimeInterface $date): string
    {
        if ($date->format('H:i:s.u') === '00:00:00.000000' && $date->getOffset() === 0) {
            return $date->format('Y-m-d');
        }

        return rtrim(rtrim($date->format('Y-m-d\TH:i:s.u'), '0'), '.') . ($date->getOffset() === 0 ? 'Z' : $date->format('P'));
    }
}
