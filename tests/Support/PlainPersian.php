<?php

declare(strict_types=1);

namespace Tests\Support;

/** What every Persian sentence a connector shows must keep (docs/Conventions.md, "Persian text"), for its tests. */
trait PlainPersian
{
    /** No diacritic, no hamza form, no Arabic yeh or kaf, and every direction isolate closed. */
    private static function assertPlainPersian(string $text, string $name): void
    {
        self::assertSame(0, preg_match('/[\x{064B}-\x{0655}\x{0670}\x{0623}-\x{0625}\x{06C0}\x{06C2}\x{064A}\x{0643}]/u', $text), "{$name}: a diacritic, a hamza form or an Arabic letter");
        self::assertSame(substr_count($text, "\u{2068}"), substr_count($text, "\u{2069}"), "{$name}: every isolate closed");
    }

    /** No Latin word outside its isolates, where it would jump to the wrong end of a right-to-left line. */
    private static function assertLatinSetApart(string $text, string $name): void
    {
        self::assertDoesNotMatchRegularExpression('/[A-Za-z]/', (string) preg_replace('/\x{2068}[^\x{2069}]*\x{2069}/u', '', $text), "{$name}: a Latin word outside its isolates");
    }
}
