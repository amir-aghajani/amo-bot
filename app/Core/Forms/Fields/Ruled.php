<?php

declare(strict_types=1);

namespace App\Core\Forms\Fields;

use App\Core\Forms\FieldType;

/**
 * Wraps a field with a rule against the other fields' values as the save would leave them (`$rule` answers the refusal,
 * or null); everything else is the wrapped field's. For a switch that needs another field (Telegram sign-in, its Client
 * ID), a field a switch needs (the website on, its address), or a choice among the switches that are on (the renewal
 * methods' default).
 *
 * @template T
 * @extends Field<T>
 */
final class Ruled extends Field
{
    /**
     * @param Field<T> $field
     * @param \Closure(array<string, mixed>): ?string $rule
     */
    public function __construct(
        private readonly Field $field,
        private readonly \Closure $rule,
    ) {
        parent::__construct($field->name, $field->key, $field->default, $field->spec);
    }

    public function type(): FieldType
    {
        return $this->field->type();
    }

    public function required(): bool
    {
        return $this->field->required();
    }

    public function read(array $input, mixed $kept): mixed
    {
        return $this->field->read($input, $kept);
    }

    public function cast(mixed $kept): mixed
    {
        return $this->field->cast($kept);
    }

    public function present(mixed $value): mixed
    {
        return $this->field->present($value);
    }

    public function conflict(array $values): ?string
    {
        return ($this->rule)($values) ?? $this->field->conflict($values);
    }

    public function boundTo(): array
    {
        return $this->field->boundTo();
    }

    public function leftBehind(array $input, array $values, array $before): ?string
    {
        return $this->field->leftBehind($input, $values, $before);
    }

    public function describe(): array
    {
        return $this->field->describe();
    }
}
