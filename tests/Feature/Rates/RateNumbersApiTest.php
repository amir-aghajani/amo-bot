<?php

declare(strict_types=1);

namespace Tests\Feature\Rates;

use App\Modules\Rates\Services\RateSettings;
use App\Modules\Settings\Models\Setting;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;

/**
 * The numbers of «نرخ ارز» at the API's door: text that is no number is refused under its field and nothing is kept —
 * never read as another number, a markup or a jump limit ten times what was typed («۱٪۵» was once saved as 15 by the
 * bot's side of these fields) —, and a bound is held to its last hundredth.
 */
final class RateNumbersApiTest extends HttpTestCase
{
    private const PATH = '/api/admin/rates/settings';

    /** Every field a number is typed in, as the request holds it and as its refusal names it. */
    private const FIELDS = [
        'markup' => 'currencies.USDT.markup',
        'manual_rate' => 'currencies.USDT.manual_rate',
        'threshold' => 'threshold',
        'spike' => 'spike',
        'agreement' => 'agreement',
        'max_age_hours' => 'max_age_hours',
        'rounding_step' => 'rounding_step',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    /** @return iterable<string, array{string}> */
    public static function noNumbers(): iterable
    {
        yield 'a percent sign for the point' => ['۱٪۵'];
        yield 'the same in Latin' => ['1%5'];
        yield 'two points' => ['1.5.2'];
        yield 'two signs' => ['--5'];
        yield 'a sign at the end' => ['5-'];
        yield 'a power of ten' => ['1e1'];
        yield 'hexadecimal' => ['0x10'];
        yield 'a fraction' => ['1/5'];
        yield 'words' => ['ده'];
        yield 'a number in words of its own' => ['5 تا'];
        yield 'groups of the wrong size' => ['1,0000'];
        yield 'a point with nothing after it' => ['5.'];
        yield 'infinity' => ['INF'];
        yield 'another line' => ["5\n7"];
        yield 'more digits than a number holds' => [str_repeat('9', 400)];
    }

    #[DataProvider('noNumbers')]
    public function testWhatIsNoNumberIsRefusedUnderItsFieldAndNothingIsKept(string $typed): void
    {
        foreach (self::FIELDS as $name => $field) {
            $response = $this->patchJson(self::PATH, $this->sends($name, $typed));

            self::assertSame([422, [$field]], [$response->getStatusCode(), array_keys($this->decode($response)['errors'] ?? [])], "{$name}: " . $response->getBody());
        }

        self::assertSame(0, Setting::query()->where('key', RateSettings::KEY)->count(), 'nothing kept');
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2: list<string>, 3?: array<string, string>}> The field, the ends it takes, what is just past them, and what is kept first so that nothing but its own bounds refuses it */
    public static function bounds(): iterable
    {
        yield 'the markup' => ['markup', ['-50', '100', '100.00'], ['-50.01', '100.01', '100.001']];
        yield 'the threshold' => ['threshold', ['0', '50'], ['-0.01', '50.01'], ['spike' => '100']];
        yield 'the threshold, below the jump limit' => ['threshold', ['19.99'], ['20'], ['spike' => '20']];
        yield 'the jump limit' => ['spike', ['1', '100'], ['0.99', '100.01'], ['threshold' => '0']];
        yield 'the jump limit, above the threshold' => ['spike', ['1.01'], ['1'], ['threshold' => '1']];
        yield 'the agreement' => ['agreement', ['0.1', '20'], ['0.09', '20.01']];
        yield 'the most a rate may be old' => ['max_age_hours', ['1', '72'], ['0', '73', '1.5', '-1']];
        yield 'the manual rate' => ['manual_rate', ['0.00000001'], ['0', '0.000000001', '-1']];
    }

    /**
     * @param list<string> $taken
     * @param list<string> $refused
     * @param array<string, string> $first
     */
    #[DataProvider('bounds')]
    public function testABoundIsHeldToItsLastDecimal(string $name, array $taken, array $refused, array $first = []): void
    {
        if ($first !== []) {
            self::assertSame(200, $this->patchJson(self::PATH, $first)->getStatusCode());
        }
        foreach ($taken as $value) {
            $response = $this->patchJson(self::PATH, $this->sends($name, $value));
            self::assertSame(200, $response->getStatusCode(), "{$name} {$value}: " . $response->getBody());
        }
        // The two that must stay apart are refused under the threshold, whichever of them was sent.
        foreach ($refused as $value) {
            $response = $this->patchJson(self::PATH, $this->sends($name, $value));
            self::assertSame([422, 1], [$response->getStatusCode(), count($this->decode($response)['errors'] ?? [])], "{$name} {$value}: " . $response->getBody());
        }
    }

    /** @return array<string, mixed> */
    private function sends(string $name, string $value): array
    {
        return str_starts_with(self::FIELDS[$name], 'currencies.') ? ['currencies' => ['USDT' => [$name => $value]]] : [$name => $value];
    }
}
