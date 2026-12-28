<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Forms;

use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\FieldRefused;
use App\Core\Forms\Fields\Numbers;
use App\Core\Forms\FieldType;
use App\Modules\Catalog\Services\CustomServices;

/**
 * The servers a customer builds a service on («سرویس دلخواه», CustomServiceSettings), kept by id as a list of whole
 * numbers (Numbers): none on which a service is never built (CustomServices::never()) — one that sells fixed packages, or
 * whose panel holds no traffic limit: a built service's terms are the customer's, its traffic always limited. One that
 * turned into such a server since is kept, and the builder leaves it out (CustomServices::servers()).
 *
 * @extends Field<list<int>>
 */
final class BuilderServers extends Field
{
    private readonly Numbers $numbers;

    /** @param \Closure(list<int>): ?string $refusal Why the first of those ids on which nothing is ever built is refused, naming it; null for none */
    public function __construct(string $name, string $key, string $label, int $most, private readonly \Closure $refusal)
    {
        $this->numbers = new Numbers($name, $key, [], label: $label, min: 1, max: PHP_INT_MAX, most: $most);
        parent::__construct($name, $key, []);
    }

    public function type(): FieldType
    {
        return $this->numbers->type();
    }

    public function read(array $input, mixed $kept): array
    {
        $ids = $this->numbers->read($input, $kept);
        $refused = $ids === [] ? null : ($this->refusal)($ids);
        if ($refused !== null) {
            throw new FieldRefused($refused);
        }

        return $ids;
    }

    public function cast(mixed $kept): array
    {
        return $this->numbers->cast($kept);
    }
}
