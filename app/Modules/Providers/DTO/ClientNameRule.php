<?php

declare(strict_types=1);

namespace App\Modules\Providers\DTO;

use App\Modules\Providers\Enums\NameProblem;

/**
 * What a panel takes as a client's name (Capabilities::$names): its length, its characters, and whether two separators
 * (`_ - . @`) may stand side by side. The shop makes every name of its own fit() the rule of the panel it goes to
 * (Subscriptions\Services\ClientNaming), so a panel never refuses one; a name a buyer typed, or one a client already
 * carries elsewhere (moved, claimed by its link), is asked whether it is allowed() as it is.
 */
final readonly class ClientNameRule
{
    /** A separator followed by more. */
    private const RUN = '/([_.@-])[_.@-]+/';

    public function __construct(
        public int $min = 1,
        /** null = the panel sets none. */
        public ?int $max = null,
        /** The characters it takes, as the inside of a regex character class ("A-Za-z0-9_.@-"); null = any. */
        public ?string $characters = null,
        /** Whether two separators may stand side by side ("ali__1"). */
        public bool $separatorRuns = true,
        /**
         * The panel takes lower-case letters alone (Guard's), or keeps every name so (Marzneshin's): fit() lowers a name's
         * letters before it drops anything, and a name a buyer types is lowered before it is asked whether it is allowed()
         * (ClientNaming::asTyped()).
         */
        public bool $lowercase = false,
        /**
         * What every name the shop makes on the panel begins with; null = nothing. For a panel that makes an account of
         * its server out of the name (an SSH panel: a Linux account, whose password it then sets): under a prefix of the
         * shop's own, no name a buyer chooses — typed, or their Telegram username in the shop's pattern — is an account the
         * server already has. fit() and led() put it before a name that lacks it; one without it is refused (problem()).
         * In the panel's own characters and case.
         */
        public ?string $prefix = null,
        /**
         * Words no name on the panel may hold, in any case (X-Panel's device count leaves out every session whose line
         * holds "root": a customer by such a name would be held to no limit). fit() takes them out; a name with one is
         * refused (problem()).
         *
         * @var list<string>
         */
        public array $without = [],
    ) {}

    /** Why the panel would refuse `$name`; null when it takes it as it is. */
    public function problem(string $name): ?NameProblem
    {
        $length = mb_strlen($name);

        return match (true) {
            $length < $this->min || ($this->max !== null && $length > $this->max) => NameProblem::Length,
            $this->characters !== null && preg_match('/^[' . $this->characters . ']*$/Du', $name) !== 1 => NameProblem::Characters,
            $this->prefix !== null && !str_starts_with($name, $this->prefix) => NameProblem::Characters,
            $this->holdsOneOf($this->bare($name)) => NameProblem::Characters,
            !$this->separatorRuns && preg_match(self::RUN, $name) === 1 => NameProblem::Runs,
            default => null,
        };
    }

    /** Whether the panel takes `$name` as it is. */
    public function allows(string $name): bool
    {
        return $this->problem($name) === null;
    }

    /** `$name` without the panel's prefix: what a buyer typed of it, or the shop's pattern made. */
    public function bare(string $name): string
    {
        return $this->prefix !== null && str_starts_with($name, $this->prefix) ? substr($name, strlen($this->prefix)) : $name;
    }

    /** How many characters of a name are the shop's or its buyer's to fill: `$max` less the prefix; null = any number. */
    public function room(): ?int
    {
        return $this->max === null ? null : max(0, $this->max - mb_strlen($this->prefix ?? ''));
    }

    /** `$name` under the panel's prefix: as it is where the panel has none or the name carries it already. */
    public function led(string $name): string
    {
        return $this->prefix === null || str_starts_with($name, $this->prefix) ? $name : $this->prefix . $name;
    }

    /**
     * `$name` as the panel takes it: lowered where the panel takes lower case alone ("USER_1" → "user_1"), the characters
     * it does not take dropped, the words it may not hold taken out, the panel's prefix put before one that lacks it
     * (led()), each run of separators cut to its first, cut to `$max`, and too short padded with zeros — leading ones
     * ("7" → "007"), or after a prefix ("xp_" + "a" on a panel of five: "xp_a0"). A name longer than the panel takes loses
     * its end: the shop makes its own no longer than room() (ClientNaming::next()), so the part that tells two apart stays.
     */
    public function fit(string $name): string
    {
        if ($this->lowercase) {
            $name = mb_strtolower($name);
        }
        if ($this->characters !== null) {
            $name = (string) preg_replace('/[^' . $this->characters . ']/u', '', $name);
        }
        $bare = $this->bare($name);
        while ($this->holdsOneOf($bare)) {
            $bare = str_ireplace($this->without, '', $bare);
        }
        $name = $this->led($bare === $this->bare($name) ? $name : $bare);
        if (!$this->separatorRuns) {
            // Under its prefix already: one that ends in a separator may make a run with the name's first.
            $name = (string) preg_replace(self::RUN, '$1', $name);
        }
        if ($this->max !== null) {
            $name = mb_substr($name, 0, $this->max);
        }
        $zeros = str_repeat('0', max(0, $this->min - mb_strlen($name)));

        return $this->prefix !== null ? $name . $zeros : $zeros . $name;
    }

    /** Whether `$name` holds a word no name on the panel may. */
    private function holdsOneOf(string $name): bool
    {
        foreach ($this->without as $word) {
            if ($word !== '' && stripos($name, $word) !== false) {
                return true;
            }
        }

        return false;
    }
}
