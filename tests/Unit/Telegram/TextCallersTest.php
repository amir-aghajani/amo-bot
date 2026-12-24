<?php

declare(strict_types=1);

namespace Tests\Unit\Telegram;

use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * Every call that fills in a text of the bot gives it exactly the variables the catalog declares: BotTexts throws on a
 * mismatch, but only once the line runs, in front of a customer. Read off the source, so a branch no test walks is held to
 * it too; a call whose text or values are worked out elsewhere (a variable, a method's answer) is left to BotTexts.
 */
final class TextCallersTest extends TestCase
{
    /** BotTexts' methods that say a text without variables. */
    private const BARE = ['get', 'message', 'inMessage'];

    /** Those that fill a text in with the values given beside it. */
    private const FILLED = ['render', 'part'];

    /** Those that say nothing: a wording kept, put back or shown to the admin. */
    private const UNFILLED = ['isCustomized', 'save', 'reset', 'present'];

    public function testEveryCallGivesATextTheVariablesTheCatalogDeclares(): void
    {
        $wrong = [];
        $checked = [];
        foreach (self::calls() as [$where, $method, $texts, $given]) {
            foreach ($texts as $text) {
                $declared = array_keys($text->spec()->variables);
                $checked[$text->value] = true;
                if (array_diff($declared, $given) !== [] || array_diff($given, $declared) !== []) {
                    $wrong[] = sprintf('%s: %s(%s) takes [%s], is given [%s]', $where, $method, $text->name, implode(', ', $declared), implode(', ', $given));
                }
            }
        }

        self::assertSame([], $wrong);
        self::assertGreaterThan(count(BotText::cases()) / 2, count($checked), 'the calls are still found as they are written');
    }

    /** A method of BotTexts that takes a text and is on none of the lists would have its calls passed over in silence. */
    public function testEveryMethodThatTakesATextIsKnownHere(): void
    {
        $takeAText = array_filter(
            (new \ReflectionClass(BotTexts::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn(\ReflectionMethod $method): bool => (string) ($method->getParameters()[0] ?? null)?->getType() === BotText::class,
        );

        self::assertEqualsCanonicalizing([...self::BARE, ...self::FILLED, ...self::UNFILLED], array_map(static fn(\ReflectionMethod $method): string => $method->getName(), $takeAText));
    }

    /** The reading itself: what a call names and gives, whatever a comment or a string beside it says. */
    public function testACallIsReadOffTheCodeNotOffWordsThatLookLikeOne(): void
    {
        $source = <<<'PHP'
            <?php
            // $texts->render(BotText::Welcome, ['name' => 1]);
            $said = '$texts->render(BotText::Welcome, [\'name\' => 1])';
            $texts->render(BotText::Welcome, [/* 'name' => 1 */ 'nmae' => 1]);
            $texts->part($long ? BotText::Welcome : BotText::WelcomeNameless, ['a' => 1] + ['b' => 2]);
            $texts->render($some, ['name' => 1]);
            $texts->render(BotText::Welcome, $values);
            $texts->get(BotText::WelcomeNameless);
            PHP;

        self::assertSame([
            ['x.php:4', 'render', [BotText::Welcome], ['nmae']],
            ['x.php:5', 'part', [BotText::Welcome, BotText::WelcomeNameless], ['a', 'b']],
            ['x.php:8', 'get', [BotText::WelcomeNameless], []],
        ], iterator_to_array(self::callsIn($source, 'x.php'), false));
    }

    /** @return iterable<array{string, string, list<BotText>, list<string>}> Each call: where, the method, the texts it may be of, the variables given */
    private static function calls(): iterable
    {
        $root = dirname(__DIR__, 3) . '/app';
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (str_contains($source, 'BotText::')) {
                yield from self::callsIn($source, $file->getBasename());
            }
        }
    }

    /** @return iterable<array{string, string, list<BotText>, list<string>}> The calls of one file's `$source` (calls()) */
    private static function callsIn(string $source, string $file): iterable
    {
        $statements = (new ParserFactory())->createForHostVersion()->parse($source) ?? [];
        foreach ((new NodeFinder())->findInstanceOf($statements, MethodCall::class) as $call) {
            $method = $call->name instanceof Identifier ? $call->name->name : '';
            $args = array_values(array_filter($call->args, static fn(mixed $arg): bool => $arg instanceof Arg && !$arg->unpack));
            if ($args === []) {
                continue;
            }
            $texts = self::texts($args[0]->value);
            $given = match (true) {
                in_array($method, self::BARE, true) => [],
                in_array($method, self::FILLED, true) => isset($args[1]) ? self::keys($args[1]->value) : [],
                default => null,
            };
            if ($texts !== null && $given !== null) {
                yield ["{$file}:{$call->getStartLine()}", $method, $texts, $given];
            }
        }
    }

    /** @return list<BotText>|null The texts the expression names — one, or a choice between some —; null when it does not say */
    private static function texts(Expr $expression): ?array
    {
        $choices = match (true) {
            $expression instanceof Ternary && $expression->if !== null => [$expression->if, $expression->else],
            $expression instanceof Match_ => array_map(static fn($arm): Expr => $arm->body, $expression->arms),
            default => null,
        };
        if ($choices !== null) {
            $texts = array_map(self::texts(...), $choices);

            return in_array(null, $texts, true) ? null : array_merge(...$texts);
        }
        if (!$expression instanceof ClassConstFetch || !$expression->class instanceof Name || $expression->class->getLast() !== 'BotText' || !$expression->name instanceof Identifier) {
            return null;
        }
        $text = constant(BotText::class . '::' . $expression->name->name);

        return $text instanceof BotText ? [$text] : null;
    }

    /** @return list<string>|null The keys of an array written out in the call, or of several added up; null for any other */
    private static function keys(Expr $expression): ?array
    {
        if ($expression instanceof Plus) {
            $left = self::keys($expression->left);
            $right = self::keys($expression->right);

            return $left === null || $right === null ? null : [...$left, ...$right];
        }
        if (!$expression instanceof Array_) {
            return null;
        }
        $keys = [];
        foreach ($expression->items as $item) {
            if ($item->unpack || !$item->key instanceof String_) {
                return null;
            }
            $keys[] = $item->key->value;
        }

        return $keys;
    }
}
