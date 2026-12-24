<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use AmoBot\PHPStan\WholeTextPatternRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * The analysis's rule on patterns that end at `$` (phpstan/src): what it reports, wherever the pattern is written, and
 * the dollar signs it leaves alone.
 *
 * @extends RuleTestCase<WholeTextPatternRule>
 */
final class WholeTextPatternRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new WholeTextPatternRule();
    }

    public function testAPatternThatEndsAtADollarSignIsReported(): void
    {
        $message = 'This pattern ends at `$`, which also matches before a final line break: end it with `\z`.';

        $this->analyse([__DIR__ . '/../../Fixtures/phpstan/whole-text-patterns.php'], array_map(static fn(int $line): array => [$message, $line], range(10, 18)));
    }
}
