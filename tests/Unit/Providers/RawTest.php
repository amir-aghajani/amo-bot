<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\Support\Raw;
use PHPUnit\Framework\TestCase;

/** A panel's loosely typed JSON read: a number in any shape, one no integer holds as none, its words as one line, and base64 in either alphabet. */
final class RawTest extends TestCase
{
    public function testAWholeNumberIsReadInAnyShapeAndADefaultStandsForAnythingElse(): void
    {
        $raw = ['int' => 12, 'text' => '12', 'float' => 12.9, 'long' => (float) (2 ** 53), 'word' => 'twelve', 'list' => [12], 'null' => null];

        self::assertSame([12, 12, 12, 2 ** 53], [Raw::int($raw, 'int'), Raw::int($raw, 'text'), Raw::int($raw, 'float'), Raw::int($raw, 'long')]);
        foreach (['word', 'list', 'null', 'missing'] as $key) {
            self::assertSame(7, Raw::int($raw, $key, 7), $key);
        }
    }

    public function testANumberNoIntegerHoldsIsTheDefaultNeverAnotherNumber(): void
    {
        foreach ([1e30, -1e30, '1e30', '99999999999999999999', 9.3e18] as $value) {
            self::assertSame(7, Raw::int(['n' => $value], 'n', 7), (string) $value);
        }
        self::assertSame(PHP_INT_MAX, Raw::int(['n' => (string) PHP_INT_MAX], 'n'));
    }

    public function testAPanelsWordsAreOneLineWhetherASentenceOrAList(): void
    {
        self::assertSame(['no such user', 'name is short; name is taken', '', ''], [Raw::line('no such user'), Raw::line(['name is short', '', ['x'], 'name is taken']), Raw::line(null), Raw::line([])]);
    }

    public function testBase64IsReadInEitherAlphabetPaddedOrNot(): void
    {
        $text = "\xFB\xFF\xFE?";

        self::assertSame($text, Raw::base64(base64_encode($text)));
        self::assertSame($text, Raw::base64(rtrim(strtr(base64_encode($text), '+/', '-_'), '=')));
        foreach (['', '!!!!', 'abcde'] as $none) {
            self::assertNull(Raw::base64($none), $none);
        }
    }
}
