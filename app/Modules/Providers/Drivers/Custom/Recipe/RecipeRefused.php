<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * A recipe the check refused: every problem in the owner's words, each naming its request and field (`problems`, all of
 * them); the message the first few, one a line.
 */
final class RecipeRefused extends \RuntimeException
{
    /** The most problems the message says. */
    public const SAID = 6;

    /** @param list<string> $problems */
    public function __construct(
        /** @var list<string> Every problem found */
        public readonly array $problems,
    ) {
        $said = array_slice($problems, 0, self::SAID);
        $more = count($problems) - count($said);

        parent::__construct(implode("\n", $said) . ($more > 0 ? "\n" . sprintf('و %d مورد دیگر.', $more) : ''));
    }
}
