<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Markdown;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Notes in Markdown cut to a bound: whole when they fit, else at the end of a paragraph or a list item, a link and a code span whole. */
final class MarkdownTest extends TestCase
{
    /** @return iterable<string, array{string, int, string}> */
    public static function cuts(): iterable
    {
        yield 'just at the bound' => ["One.\n\n- Two", 11, "One.\n\n- Two"];
        yield 'one over: the last item goes' => ["One.\n\n- Two", 10, 'One.'];
        yield 'after a list item, its second line with it' => ["- One\n  and more\n- Two\n- Three", 24, "- One\n  and more\n- Two"];
        yield 'an item too long for the room is left out whole' => ["- One\n- Two goes on\n  and on", 22, '- One'];
        yield 'a heading is not left without its text' => ["One.\n\n### Fixed\n\n- Two is long", 20, 'One.'];
        yield 'a link in the item it falls in goes with it' => ["- One\n- See [the page](https://example.com/a)", 30, '- One'];
        yield 'a code span in the item it falls in goes with it' => ["- One\n- Run `php bin/console x`", 20, '- One'];
        yield 'a blank line inside a code block ends nothing' => ["One.\n\n```\na\n\nb\n```\n\nTwo.", 14, 'One.'];
        yield 'an emoji is two units' => ["👍👍\n\nTwo.", 9, '👍👍'];
        yield 'a first paragraph too long: between two words' => ['One two three', 9, 'One two…'];
        yield 'and before the link it would end in' => ['See [the long page](https://example.com/a) now', 25, 'See…'];
        yield 'and before the code span it would end in' => ['Run `php bin/console x` now', 15, 'Run…'];
        yield 'one word longer than the room' => ['Onetwothree', 5, 'Onet…'];
    }

    #[DataProvider('cuts')]
    public function testItIsCutWhereAReaderWouldStop(string $text, int $units, string $start): void
    {
        self::assertSame($start, Markdown::start($text, $units));
    }

    /** @return iterable<string, array{string}> Notes nobody wrote for a reader, whose marks open and never close */
    public static function hostile(): iterable
    {
        yield 'runs of backticks, each longer than the last' => [implode(' ', array_map(static fn(int $n): string => str_repeat('`', $n), range(1, 480)))];
        yield 'backticks apart' => [str_repeat('` a', 40_000)];
        yield 'brackets' => [str_repeat('[', 120_000)];
        yield 'half links' => [str_repeat('[a](', 30_000)];
    }

    #[DataProvider('hostile')]
    public function testNotesMadeToBeSlowAreCutAsFastAsAnyOther(string $text): void
    {
        $at = getrusage();
        $start = Markdown::start($text, 60_000);
        $took = getrusage();

        self::assertStringEndsWith('…', $start);
        self::assertLessThan(1.0, $took['ru_utime.tv_sec'] - $at['ru_utime.tv_sec'] + ($took['ru_utime.tv_usec'] - $at['ru_utime.tv_usec']) / 1e6, 'seconds of work');
    }

    public function testFarOverTheBoundItKeepsAsMuchAsFits(): void
    {
        $items = array_map(static fn(int $n): string => "- Item {$n} with [a page](https://example.com/{$n}) and `code {$n}`.", range(1, 3000));
        $start = Markdown::start(implode("\n", $items), 20000);

        $kept = explode("\n", $start);
        self::assertSame(array_slice($items, 0, count($kept)), $kept, 'whole items');
        self::assertLessThanOrEqual(20000, strlen($start));
        self::assertGreaterThan(20000 - 80, strlen($start));
    }
}
