<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Trial;

/** A test run's own check of a step failed — the panel answered, but not as the recipe says it should: why, in the owner's words. */
final class StepFailed extends \RuntimeException {}
