<?php

declare(strict_types=1);

namespace Tests\Unit\Imports;

use App\Modules\Imports\Records\ImportedPanel;
use App\Modules\Imports\Survey\Survey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A panel of the other bot as the review shows it: its address, never a login or a key written in it. */
final class ImportedPanelTest extends TestCase
{
    #[DataProvider('addresses')]
    public function testTheReviewShowsAnAddressWithoutTheLoginWrittenInIt(?string $kept, ?string $shown): void
    {
        $survey = new Survey(null, [], '0', [new ImportedPanel('de', 'DE', 'x-ui_single', $kept, '3x-ui', null, ['base_url' => (string) $kept, 'password' => 's3cret'], 1)]);

        self::assertSame($shown, $survey->toArray()['panels'][0]['url']);
        self::assertStringNotContainsString('s3cret', (string) json_encode($survey->toArray()));
    }

    /** @return iterable<string, array{string|null, string|null}> */
    public static function addresses(): iterable
    {
        yield 'as it is' => ['https://Panel.example:2053/base/', 'https://Panel.example:2053/base/'];
        yield 'a login' => ['https://admin:s3cret@panel.example:2053/base', 'https://panel.example:2053/base'];
        yield 'a login on an IPv6 host' => ['http://admin:s3cret@[2001:db8::1]:54321', 'http://[2001:db8::1]:54321'];
        yield 'no scheme' => ['panel.example:2053/base', 'panel.example:2053/base'];
        yield 'a login and no scheme' => ['admin:s3cret@panel.example', 'panel.example'];
        yield 'a key in its query, one in its fragment' => ['https://panel.example/p?token=s3cret#s3cret', 'https://panel.example/p'];
        yield 'a password an address cannot carry' => ['https://admin:12#s3cret@panel.example', null];
        yield 'no address' => ['s3cret s3cret://', null];
        yield 'none' => [null, null];
    }
}
