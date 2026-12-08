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
 * numbers (Numbers): none that sells fixed packages (CustomServices::PACKAGE) — a built service's terms are the
 * customer's, never a panel's package. One that took to selling packages since is kept, and the builder leaves it out
 * (CustomServices::servers()).
 *
 * @extends Field<list<int>>
 */
final class BuilderServers extends Field
{
    private readonly Numbers $numbers;

    /** @param \Closure(list<int>): ?string $packages The name of a server among those ids that sells fixed packages; null for none */
    public function __construct(string $name, string $key, string $label, int $most, private readonly \Closure $packages)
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
        $package = $ids === [] ? null : ($this->packages)($ids);
        if ($package !== null) {
            throw new FieldRefused(sprintf('«%s»: %s', $package, CustomServices::PACKAGE));
        }

        return $ids;
    }

    public function cast(mixed $kept): array
    {
        return $this->numbers->cast($kept);
    }
}
