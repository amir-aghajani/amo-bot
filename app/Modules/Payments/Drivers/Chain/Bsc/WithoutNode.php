<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Bsc;

use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\FieldRefused;
use App\Core\Forms\FieldType;
use App\Support\Input;

/**
 * The wallet's address as an agent's shop's form has it (BscChainDriver): that form has no field for a node of one's
 * own, and a form does not say of a value it has no field for that it was not kept — this one refuses such a save, under
 * itself, the one field that form shows. Everything else is the wrapped field's.
 *
 * @extends Field<string>
 */
final class WithoutNode extends Field
{
    public const REFUSED = 'آدرس نود اختصاصی فقط در فروشگاه اصلی وارد می‌شود. در فروشگاه نماینده واریزها همیشه از نودهای عمومی شبکه خوانده می‌شود؛ روش را بدون آدرس نود ذخیره کنید.';

    /** @param Field<string> $address */
    public function __construct(private readonly Field $address, private readonly string $node)
    {
        parent::__construct($address->name, $address->key, $address->default, $address->spec);
    }

    public function type(): FieldType
    {
        return $this->address->type();
    }

    public function required(): bool
    {
        return $this->address->required();
    }

    public function read(array $input, mixed $kept): string
    {
        if (Input::text($input, $this->node) !== '') {
            throw new FieldRefused(self::REFUSED);
        }

        return $this->address->read($input, $kept);
    }

    public function cast(mixed $kept): string
    {
        return $this->address->cast($kept);
    }

    public function present(mixed $value): mixed
    {
        return $this->address->present($value);
    }

    public function conflict(array $values): ?string
    {
        return $this->address->conflict($values);
    }

    public function boundTo(): array
    {
        return $this->address->boundTo();
    }

    public function leftBehind(array $input, array $values, array $before): ?string
    {
        return $this->address->leftBehind($input, $values, $before);
    }

    public function describe(): array
    {
        return $this->address->describe();
    }
}
