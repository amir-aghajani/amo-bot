<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers;

use App\Core\Drivers\Driver;
use App\Core\Drivers\Registry;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\FieldType;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Drivers\Outside\OutsideGateway;
use App\Modules\Payments\Enums\GatewayKind;
use cebe\openapi\spec\Schema;
use Tests\HttpTestCase;
use Tests\TestCase;

/**
 * A driver's form is what its request takes: the panels draw a driver's form from its description and send its fields by
 * their names — a secret with its `clear_<name>` —, and the API description holds each driver's request to a closed
 * shape of its own (resources/api/openapi.yaml). The two name the same fields, both ways, and agree on what a form
 * cannot leave out; a family's shapes are its registered drivers', and nothing else.
 */
final class DriverFormsTest extends TestCase
{
    /**
     * What a server's form has beside its connector's: which save of the row it was opened on (Core\Database\OpenedRow), the
     * server's own columns, what its customers get («تحویل سرویس»), and its button among a plan's locations in the bot
     * (Providers\Services\ServerService).
     */
    private const SERVER = ['updated_at', 'name', 'emoji_id', 'delivery', 'link_configs', 'capacity', 'notes', 'is_active', 'button_style', 'button_row'];

    /**
     * Each request a family's drivers are saved by — a oneOf of a shape per driver — with its registry's container entry,
     * the field of it that names the driver, the fields every shape has beside the driver's own, and the words a shape may
     * name that are no driver (mail's, SMS's and the website captcha's `none`). A server is added and changed by one, and tried
     * by another — a saved one's under its `id`. A payment method's are held below: a new one and a saved one differ.
     */
    private const FAMILIES = [
        // `opened`: what the form was opened on, which a save of config.php's groups sends beside its fields (OpenedSettings);
        // the website's captcha goes inside the website's own save, which carries it.
        'DatabaseRequest' => ['entry' => 'database.drivers', 'names' => 'driver', 'beside' => ['opened'], 'none' => []],
        'ConfigMailRequest' => ['entry' => 'mail.drivers', 'names' => 'transport', 'beside' => ['opened', 'from_address', 'from_name'], 'none' => ['none']],
        'ConfigSmsRequest' => ['entry' => 'sms.drivers', 'names' => 'driver', 'beside' => ['opened', 'agents'], 'none' => ['none']],
        'WebsiteCaptchaRequest' => ['entry' => 'captcha.drivers', 'names' => 'driver', 'beside' => [], 'none' => ['none']],
        'ServerRequest' => ['entry' => 'panel.drivers', 'names' => 'driver', 'beside' => self::SERVER, 'none' => []],
        'ServerTestRequest' => ['entry' => 'panel.drivers', 'names' => 'driver', 'beside' => ['id', ...self::SERVER], 'none' => []],
    ];

    /**
     * What a connector's request has beyond its form, by its key: «پنل سفارشی»'s pass of a test run, or the choice to sell
     * without one, which a save keeps beside the form's fields (Providers\Contracts\KeepsBesideItsForm).
     */
    private const BEYOND = ['custom' => ['recipe_pass', 'sell_untried']];

    /**
     * What a payment method's form has beside its driver's: which save of the row it was opened on (Core\Database\OpenedRow),
     * the label the customer picks it by, its switch, its bounds and the account age it asks (the wallet's asks none).
     */
    private const METHOD = ['updated_at', 'label', 'enabled', 'min_amount', 'max_amount', 'min_account_days'];

    /** What a card method's form (GatewayKind::Manual) has beside those, and cannot leave out: its cards (PaymentCards). */
    private const CARDS = ['cards'];

    public function testEveryDriversRequestTakesItsFormsFieldsAndNothingElse(): void
    {
        foreach (self::FAMILIES as $request => $family) {
            ['entry' => $entry, 'names' => $names, 'beside' => $beside] = $family;
            $shapes = self::shapes($request, $names);
            $drivers = $this->drivers($entry);

            foreach ($drivers as $driver) {
                $shape = $shapes[$driver->key()] ?? self::fail("{$request} has no shape for the driver {$driver->key()}.");
                [$fields, $required] = self::form($driver);
                $fields = [...$fields, ...(self::BEYOND[$driver->key()] ?? [])];

                self::assertEqualsCanonicalizing($fields, array_values(array_diff(array_keys($shape->properties), [$names, ...$beside])), "{$request}: {$driver->key()}'s fields are its form's, both ways");
                self::assertEqualsCanonicalizing($required, array_values(array_diff($shape->required ?? [], [$names, ...$beside])), "{$request}: what {$driver->key()}'s form cannot leave out");
                self::assertSame([], array_values(array_diff([$names, ...$beside], array_keys($shape->properties))), "{$request}: {$driver->key()}'s shape names it, beside the rest");
            }

            $keys = array_map(static fn(Driver $driver): string => $driver->key(), $drivers);
            self::assertEqualsCanonicalizing([...$keys, ...$family['none']], array_keys($shapes), "{$request}: a shape per driver registered, and nothing else");
            // Choosing none is a settings save like any other: it carries what its form was opened on, and nothing more.
            $alone = in_array('opened', $beside, true) ? ['opened', $names] : [$names];
            foreach ($family['none'] as $word) {
                self::assertEqualsCanonicalizing($alone, array_keys($shapes[$word]->properties), "{$request}: {$word} takes nothing but itself");
            }
        }
    }

    /** The panels draw a field's unit after its label («نرخ هر دلار (تومان)»): no driver's label says it again. */
    public function testNoFieldsLabelSaysItsOwnUnit(): void
    {
        $united = 0;
        foreach (['database.drivers', 'mail.drivers', 'sms.drivers', 'captcha.drivers', 'panel.drivers', 'payment.drivers'] as $entry) {
            foreach ($this->drivers($entry) as $driver) {
                foreach ($driver->describe()->form->describe() as $field) {
                    if ($field['unit'] !== null) {
                        $united++;
                        self::assertStringNotContainsString("({$field['unit']})", $field['label'], "{$driver->key()}: {$field['name']}'s label, which the panels follow with «({$field['unit']})»");
                    }
                }
            }
        }
        self::assertGreaterThan(0, $united, 'fields with a unit were read');
    }

    /** A secret bound to it is judged moved by how a host is kept, not letter by letter: the form names no field for that. */
    public function testEveryPanelsProxyHostIsDescribedAsAHost(): void
    {
        foreach ($this->drivers('panel.drivers') as $driver) {
            self::assertSame('host', array_column($driver->describe()->form->describe(), 'type', 'name')['proxy_host'] ?? null, $driver->key());
        }
    }

    public function testTheWaysEmailGoesOutAreNoneAndTheMailDrivers(): void
    {
        $keys = array_map(static fn(Driver $driver): string => $driver->key(), $this->drivers('mail.drivers'));

        self::assertSame(['none', ...$keys], HttpTestCase::apiDescription()->components->schemas['MailTransport']->enum ?? null);
    }

    public function testTheWaysCodesGoOutBySmsAreNoneAndTheSmsDrivers(): void
    {
        $keys = array_map(static fn(Driver $driver): string => $driver->key(), $this->drivers('sms.drivers'));

        self::assertSame(['none', ...$keys], HttpTestCase::apiDescription()->components->schemas['SmsDriver']->enum ?? null);
    }

    public function testEveryKindOfFieldIsOneTheDescriptionNames(): void
    {
        self::assertSame(
            array_map(static fn(FieldType $type): string => $type->value, FieldType::cases()),
            HttpTestCase::apiDescription()->components->schemas['FieldType']->enum ?? null,
            'what a field holds is a kind the panels draw',
        );
    }

    public function testTheCaptchasAWebsiteMayAskAreTheCaptchaDrivers(): void
    {
        $keys = array_map(static fn(Driver $driver): string => $driver->key(), $this->drivers('captcha.drivers'));
        $schemas = HttpTestCase::apiDescription()->components->schemas;

        self::assertSame($keys, $schemas['CaptchaDriver']->enum ?? null, 'what a page draws its widget for');
        self::assertSame(['none', ...$keys], $schemas['Website']->properties['captcha']->properties['driver']->enum ?? null, 'what the panels show the website asks');
    }

    /**
     * A payment method is its driver's form beside the label the customer picks it by and its switch: a new one names its
     * driver — but a built-in driver's, which is never added —, a method's form again names none (its row's driver
     * stands) and is one shape per driver all the same, and its row shows the form's fields as the row keeps them.
     */
    public function testAPaymentMethodsRequestsAndRowAreItsDriversForm(): void
    {
        // The outside row is support's alone: the payment methods screen neither lists nor answers for it.
        $drivers = array_values(array_filter($this->drivers('payment.drivers'), static fn(Driver $driver): bool => $driver->key() !== OutsideGateway::key()));
        $added = self::shapes('PaymentMethodCreateRequest', 'driver');
        $changed = [];
        foreach (HttpTestCase::apiDescription()->components->schemas['PaymentMethodUpdateRequest']->oneOf ?? [] as $shape) {
            self::assertInstanceOf(Schema::class, $shape);
            self::assertFalse($shape->additionalProperties, 'PaymentMethodUpdateRequest: every shape is closed');
            $changed[] = $shape;
        }
        // The rows by the driver each names: the one of a driver no longer installed names none.
        $rows = [];
        foreach (HttpTestCase::apiDescription()->components->schemas['PaymentMethodRow']->oneOf ?? [] as $row) {
            self::assertInstanceOf(Schema::class, $row);
            foreach ($row->properties['driver']->enum ?? [] as $key) {
                $rows[(string) $key] = $row;
            }
        }

        $addable = [];
        foreach ($drivers as $driver) {
            [$fields, $required] = self::form($driver);
            if (($driver->describe()->traits[GatewayDriver::KIND] ?? null) === GatewayKind::Manual->value) {
                $fields = [...$fields, ...self::CARDS];
                $required = [...$required, ...self::CARDS];
            }
            $key = $driver->key();
            if (($driver->describe()->traits[GatewayDriver::BUILTIN] ?? false) !== true) {
                $addable[] = $key;
                $shape = $added[$key] ?? self::fail("PaymentMethodCreateRequest has no shape for the driver {$key}.");
                self::assertEqualsCanonicalizing($fields, array_values(array_diff(array_keys($shape->properties), ['driver', ...self::METHOD])), "PaymentMethodCreateRequest: {$key}'s fields are its form's, both ways");
                self::assertEqualsCanonicalizing(['driver', 'label', ...$required], $shape->required ?? [], "PaymentMethodCreateRequest: what a new {$key} method cannot leave out");
            }

            $own = array_values(array_filter($changed, static fn(Schema $shape): bool => self::sorted(array_diff(array_keys($shape->properties), self::METHOD)) === self::sorted($fields)));
            self::assertCount(1, $own, "PaymentMethodUpdateRequest: one shape is {$key}'s form, both ways");
            self::assertEqualsCanonicalizing($required, $own[0]->required ?? [], "PaymentMethodUpdateRequest: what {$key}'s form cannot leave out");

            $row = $rows[$key] ?? self::fail("PaymentMethodRow has no shape for the driver {$key}.");
            // The row's settings are the form's alone: a card method lists its cards beside them.
            $names = array_map(static fn(Field $field): string => $field->name, $driver->describe()->form->fields);
            self::assertEqualsCanonicalizing($names, array_keys($row->properties['config']->properties ?? []), "PaymentMethodRow: {$key}'s settings are its form's fields");
            self::assertSame(in_array('cards', $fields, true), in_array('cards', $row->required ?? [], true), "PaymentMethodRow: {$key}'s cards are listed when it has them");
        }

        self::assertEqualsCanonicalizing($addable, array_keys($added), 'PaymentMethodCreateRequest: a shape per driver a method is added of, and nothing else');
        // Drivers whose forms are alike (nothing to set, as the wallet's) would share one shape.
        $forms = array_unique(array_map(static fn(Driver $driver): string => (string) json_encode(self::form($driver)), $drivers));
        self::assertCount(count($forms), $changed, 'PaymentMethodUpdateRequest: a shape per driver\'s form, and nothing else');
        self::assertEqualsCanonicalizing(array_map(static fn(Driver $driver): string => $driver->key(), $drivers), array_keys($rows), 'PaymentMethodRow: a shape per driver, beside the one of a driver gone');
    }

    /**
     * @param array<string> $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /**
     * A request's shapes by the driver each names.
     *
     * @return array<string, Schema>
     */
    private static function shapes(string $request, string $names): array
    {
        $shapes = [];
        foreach (HttpTestCase::apiDescription()->components->schemas[$request]->oneOf ?? [] as $shape) {
            self::assertInstanceOf(Schema::class, $shape);
            $named = $shape->properties[$names]->enum ?? [];
            self::assertCount(1, $named, "{$request}: every shape names one driver by `{$names}`");
            self::assertFalse($shape->additionalProperties, "{$request}: every shape is closed");
            $shapes[(string) $named[0]] = $shape;
        }

        return $shapes;
    }

    /** @return list<Driver> */
    private function drivers(string $entry): array
    {
        $registry = $this->app()->container()->get($entry);
        self::assertInstanceOf(Registry::class, $registry);

        return $registry->all();
    }

    /**
     * What a driver's request carries by its form — every field, a secret's clear flag beside it — and what it cannot
     * leave out: a required field that is no secret (a blank secret keeps the stored one) nor a custom panel's recipe (one
     * left out keeps the stored one too), and shown always.
     *
     * @return array{list<string>, list<string>}
     */
    private static function form(Driver $driver): array
    {
        $fields = [];
        $required = [];
        foreach ($driver->describe()->form->fields as $field) {
            $fields[] = $field->name;
            if ($field->type() === FieldType::Secret) {
                $fields[] = 'clear_' . $field->name;
            } elseif ($field->required() && ($field->spec->when ?? []) === [] && $field->type() !== FieldType::Recipe) {
                $required[] = $field->name;
            }
        }

        return [$fields, $required];
    }
}
