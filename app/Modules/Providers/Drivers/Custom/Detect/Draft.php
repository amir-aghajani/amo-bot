<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * What RecipeBuilder made of a description: the recipe (`version: 1`, as the editor takes it — whole or with gaps the
 * findings name; null only when the description has no user resource at all; a package panel's with its `packages`
 * part) and each finding.
 */
final readonly class Draft
{
    /**
     * @param array<string, mixed>|null $recipe
     * @param list<Finding> $findings
     */
    public function __construct(
        public ?array $recipe,
        public array $findings,
    ) {}
}
