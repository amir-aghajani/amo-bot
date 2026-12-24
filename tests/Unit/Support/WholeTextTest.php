<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Core\Database\Upgrades;
use App\Core\Drivers\Registry;
use App\Core\Forms\Fields\Clock;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\FieldRefused;
use App\Core\Scheduling\Scheduler;
use App\Modules\Rewards\Services\GiftCodes;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Telegram\Api\BotToken;
use App\Support\BankCard;
use League\OpenAPIValidation\Schema\Exception\KeywordMismatch;
use League\OpenAPIValidation\Schema\SchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;
use Tests\TestCase;

/**
 * What judges a whole text judges all of it: the same text with a line break after it is another text, and refused —
 * by the shared checks, by the pattern of a driver's field, and by the check the tests hold every request and answer to.
 */
final class WholeTextTest extends TestCase
{
    /** A text each field's pattern takes, by its registry's container entry, its driver and its name. */
    private const FIELDS = [
        'database.drivers' => ['mysql' => ['host' => 'localhost', 'database' => 'shop', 'password' => 'secret', 'socket' => '/run/mysqld.sock', 'prefix' => 'amo_']],
        'mail.drivers' => ['smtp' => ['host' => 'mail.example.com', 'password' => 'secret'], 'resend' => ['resend_key' => 're_12345678']],
        'sms.drivers' => ['ippanel' => ['api_key' => 'abcdefghijklmnop', 'from' => '+983000505', 'pattern' => 'code1', 'variable' => 'code']],
        'captcha.drivers' => ['turnstile' => ['site_key' => '0x4AAA', 'secret_key' => '0x4AAA']],
        'panel.drivers' => ['custom' => ['api_token' => 'token', 'password' => 'secret']],
    ];

    /** @return iterable<string, array{\Closure(string): bool, string}> */
    public static function checks(): iterable
    {
        yield 'a card number' => [BankCard::isValid(...), '6037997700001119'];
        yield 'a time of day' => [static fn(string $text): bool => Scheduler::minuteOf($text) !== null, '09:30'];
        yield 'a kept clock' => [static fn(string $text): bool => (new Clock('at', 'at', '06:15', 'ساعت', 'ساعت نیست.'))->cast($text) !== '06:15', '09:30'];
        yield 'a refund quote\'s fingerprint' => [static fn(string $text): bool => preg_match(RefundQuotes::FINGERPRINT, $text) === 1, 'abc1234567'];
        yield 'an upgrade\'s file' => [static fn(string $text): bool => preg_match(Upgrades::FILE, $text) === 1, '0.12.0.php'];
        yield 'a bot token' => [BotToken::isWellFormed(...), '123456789:' . str_repeat('A', 35)];
        yield 'a gift code' => [static fn(string $text): bool => preg_match(GiftCodes::SHAPE, $text) === 1, 'NOWRUZ'];
    }

    /** @param \Closure(string): bool $takes */
    #[DataProvider('checks')]
    public function testALineBreakAfterItIsNoPartOfIt(\Closure $takes, string $text): void
    {
        self::assertTrue($takes($text), 'taken as it is');
        self::assertFalse($takes($text . "\n"), 'refused with a line break after it');
    }

    public function testADriversFieldTakesNoLineBreakAfterItsValue(): void
    {
        foreach (self::FIELDS as $entry => $drivers) {
            foreach ($drivers as $driver => $samples) {
                foreach ($samples as $name => $sample) {
                    // The pattern by itself: what is read is trimmed before it, and it must be right without that.
                    $field = $this->field($entry, $driver, $name);
                    $pattern = (new \ReflectionProperty($field, 'pattern'))->getValue($field);
                    self::assertIsString($pattern);
                    self::assertSame([1, 0], [preg_match($pattern, $sample), preg_match($pattern, $sample . "\n")], "{$driver}: {$name}");
                }
            }
        }
    }

    /** Taking the «%»s off uncovers a line break the trim before it did not reach: the field's own words refuse it. */
    public function testALineBreakUncoveredAsAFieldIsTidiedIsRefusedInItsWords(): void
    {
        $variable = $this->field('sms.drivers', 'ippanel', 'variable');

        self::assertSame('code', $variable->read(['variable' => "%code%\n"], null));
        try {
            $variable->read(['variable' => "%code\n%"], null);
            self::fail('a line break was taken');
        } catch (FieldRefused $refused) {
            self::assertStringStartsWith('نام متغیر را همان‌طور که در متن الگو آمده بنویسید', $refused->getMessage());
        }
    }

    public function testTheApisOwnPatternsTakeNoLineBreakAfterAValue(): void
    {
        $key = HttpTestCase::apiDescription()->components->schemas['Website']->properties['key'];
        $value = str_repeat('0a', 12);
        (new SchemaValidator())->validate($value, $key);

        $this->expectException(KeywordMismatch::class);
        (new SchemaValidator())->validate($value . "\n", $key);
    }

    /** @return Field<mixed> */
    private function field(string $entry, string $driver, string $name): Field
    {
        $registry = $this->app()->container()->get($entry);
        self::assertInstanceOf(Registry::class, $registry);

        return array_column($registry->get($driver)->describe()->form->fields, null, 'name')[$name];
    }
}
