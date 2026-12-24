<?php

declare(strict_types=1);

namespace Tests\Fakes;

/** A singleton the container makes around another (Engine): what TestHarnessTest watches a double get into. */
final class Car
{
    public function __construct(public readonly Engine $engine) {}
}
