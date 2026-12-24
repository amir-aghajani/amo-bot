<?php

declare(strict_types=1);

namespace AmoBot\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A pattern that ends at `$` lets a final line break by: PCRE's `$` matches before it too, so `/^\w+$/` takes "abc\n".
 * Any text written as a pattern is read, not only what a preg_* call is given: most are constants, or a form field's
 * `pattern`, used elsewhere. The `D` modifier ends `$` at the very end; with `m` it is the end of each line, on purpose.
 *
 * @implements Rule<Expr>
 */
final class WholeTextPatternRule implements Rule
{
    /** A text in a pattern's shape: a delimiter, the pattern, the same delimiter, PCRE's modifiers. */
    private const PATTERN = '/\A\s*([\/~#%!@|])(.+)\1([imsxADSUXJun]*)\z/s';

    /** A `$` where the pattern can end — last, or last in a group or a branch —, past escapes and character classes. */
    private const ENDS_AT_DOLLAR = '/\A(?:\\\\.|\[\^?\]?(?:\\\\.|[^\]\\\\])*+\]|[^\\\\\[$]|\$(?![|)]|\z))*+\$/s';

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof String_ && !$node instanceof Concat && !$node instanceof InterpolatedString) {
            return [];
        }
        if (preg_match(self::PATTERN, self::text($node, $scope), $read) !== 1
            || strpbrk($read[3], 'Dm') !== false
            || preg_match(self::ENDS_AT_DOLLAR, $read[2]) !== 1) {
            return [];
        }

        return [
            RuleErrorBuilder::message('This pattern ends at `$`, which also matches before a final line break: end it with `\z`.')
                ->identifier('amobot.wholeTextPattern')
                ->build(),
        ];
    }

    /** The text `$node` makes, a letter in place of each part only known as it runs. */
    private static function text(Node $node, Scope $scope): string
    {
        return match (true) {
            $node instanceof String_, $node instanceof InterpolatedStringPart => $node->value,
            $node instanceof Concat => self::text($node->left, $scope) . self::text($node->right, $scope),
            $node instanceof InterpolatedString => implode('', array_map(static fn(Node $part): string => self::text($part, $scope), $node->parts)),
            $node instanceof Expr => ($scope->getType($node)->getConstantStrings()[0] ?? null)?->getValue() ?? 'x',
            default => 'x',
        };
    }
}
