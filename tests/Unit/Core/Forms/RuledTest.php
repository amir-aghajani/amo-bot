<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Forms;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\Ruled;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\Form;
use PHPUnit\Framework\TestCase;

/** A Ruled field: its own rule first, then everything of the wrapped field, a kept secret's binding included. */
final class RuledTest extends TestCase
{
    public function testItsRuleComesFirstAndItsFieldSaysTheRest(): void
    {
        $form = new Form('site', [
            new Text('host', 'host', '', label: 'سرور', max: 255),
            new Ruled(
                new Secret('password', 'password', '', pattern: '/^.+\z/', mismatch: 'x', boundTo: ['host' => null], moved: 'رمز را دوباره وارد کنید.'),
                static fn(array $values): ?string => $values['host'] === 'refused.example' ? 'این سرور پذیرفته نیست.' : null,
            ),
        ]);
        $kept = static fn(Field $field): mixed => ['host' => 'mail.example.com', 'password' => 'kept'][$field->key];

        self::assertSame(['host' => 'mail.example.com', 'password' => 'kept'], $form->check(['host' => 'mail.example.com'], $kept), 'kept while what it belongs with stays');
        self::assertSame(['password' => ['این سرور پذیرفته نیست.']], self::refused($form, ['host' => 'refused.example', 'password' => 'new'], $kept), 'its own rule');
        self::assertSame(['password' => ['رمز را دوباره وارد کنید.']], self::refused($form, ['host' => 'elsewhere.example'], $kept), "its field's: the kept one goes nowhere new");
    }

    public function testTheSecretItWrapsIsBoundToFieldsOfItsFormToo(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('"host"');

        new Form('site', [new Ruled(
            new Secret('password', 'password', '', pattern: '/^.+\z/', mismatch: 'x', boundTo: ['host' => null], moved: 'x'),
            static fn(array $values): ?string => null,
        )]);
    }

    /**
     * What the form refused, field by field.
     *
     * @param array<string, mixed> $input
     * @param \Closure(Field<mixed>): mixed $kept
     * @return array<string, list<string>>
     */
    private static function refused(Form $form, array $input, \Closure $kept): array
    {
        try {
            $form->check($input, $kept);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        self::fail('taken');
    }
}
