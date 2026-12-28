<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Security\SecretMask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A credential an outside service writes back is masked in whichever form its language, its format or its page writes it. */
final class SecretMaskTest extends TestCase
{
    /** Secrets that each writer changes another part of: quotes, a slash, markup, a backslash, letters beyond ASCII. */
    private const SECRETS = [
        'signs' => 'Ab1/c+d=e"f&g<h>i\'j k!(x)*~\z',
        'a double quote' => 'Tr0ub"4dor\3',
        'Persian' => 'رمز/عبور"1&2',
        'plain' => 'Tr0ub4dor!3',
        'base64 with its signs' => '>>>???ÿÿ',
    ];

    /** @return iterable<string, array{\Closure(string): string}> */
    public static function writers(): iterable
    {
        $escaped = static fn(string $json): string => substr($json, 1, -1);
        $json = [
            'PHP\'s JSON' => 0,
            'PHP\'s, letters left' => JSON_UNESCAPED_UNICODE,
            'Python\'s' => JSON_UNESCAPED_SLASHES,
            'JavaScript\'s' => JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            'Go\'s' => JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP,
        ];
        foreach ($json as $case => $flags) {
            $write = static fn(string $secret): string => $escaped((string) json_encode($secret, $flags));
            yield $case => [$write];
            yield "{$case}, on a page" => [static fn(string $secret): string => htmlspecialchars($write($secret))];
            yield "{$case}, on a page of Go's" => [static fn(string $secret): string => str_replace(['&quot;', '&#039;'], ['&#34;', '&#39;'], htmlspecialchars($write($secret)))];
        }
        yield 'itself' => [static fn(string $secret): string => $secret];
        yield 'an address' => [rawurlencode(...)];
        yield 'a query' => [urlencode(...)];
        yield 'JavaScript\'s encodeURIComponent' => [static fn(string $secret): string => strtr(rawurlencode($secret), ['%21' => '!', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*'])];
        yield 'Python\'s quote' => [static fn(string $secret): string => str_replace('%2F', '/', rawurlencode($secret))];
        yield 'an address inside another' => [static fn(string $secret): string => rawurlencode(rawurlencode($secret))];
        yield 'a page' => [static fn(string $secret): string => htmlspecialchars($secret)];
        yield 'a page, its quotes in part' => [static fn(string $secret): string => htmlspecialchars($secret, ENT_COMPAT)];
        yield 'a page of Python\'s' => [static fn(string $secret): string => str_replace('&#039;', '&#x27;', htmlspecialchars($secret))];
        yield 'XML text' => [static fn(string $secret): string => htmlspecialchars($secret, ENT_XML1 | ENT_NOQUOTES)];
        yield 'XML text on a page' => [static fn(string $secret): string => htmlspecialchars(htmlspecialchars($secret, ENT_XML1 | ENT_NOQUOTES))];
        yield 'Python\'s repr' => [static fn(string $secret): string => str_replace(['\\', "'"], ['\\\\', "\\'"], $secret)];
        yield 'Python\'s repr between double quotes' => [static fn(string $secret): string => str_replace('\\', '\\\\', $secret)];
        yield 'base64' => [base64_encode(...)];
        yield 'base64 without its padding' => [static fn(string $secret): string => rtrim(base64_encode($secret), '=')];
        yield 'an address\'s base64' => [static fn(string $secret): string => rtrim(strtr(base64_encode($secret), '+/', '-_'), '=')];
    }

    /** @param \Closure(string): string $write */
    #[DataProvider('writers')]
    public function testASecretWrittenBackIsMaskedWhole(\Closure $write): void
    {
        foreach (self::SECRETS as $case => $secret) {
            self::assertSame('bad ' . SecretMask::MASK . ' here', SecretMask::hide("bad {$write($secret)} here", [$secret]), $case);
        }
    }

    /** HTTP Basic's login is base64 already: quoted without the padding it was sent with. */
    public function testALoginInBase64IsMaskedWithoutItsPaddingToo(): void
    {
        foreach (['root:abcde', 'root:abcdef'] as $login) {
            $sent = base64_encode($login);
            self::assertStringEndsWith('=', $sent);

            self::assertSame('Basic ' . SecretMask::MASK . ', Basic ' . SecretMask::MASK, SecretMask::hide('Basic ' . rtrim($sent, '=') . ", Basic {$sent}", [$sent]));
        }
        self::assertSame('no pass', SecretMask::hide('no pass', ['pass=']), 'a password that only ends in a sign is no base64');
    }

    /** Every form is looked for in each text: an ordinary secret has few, each named once. */
    public function testAnOrdinarySecretHasFewFormsAndNoneTwice(): void
    {
        $forms = SecretMask::forms(['Tr0ub4dor-3']);

        self::assertSame(array_values(array_unique($forms)), $forms);
        self::assertLessThanOrEqual(3, count($forms), implode(' ', $forms));
    }
}
