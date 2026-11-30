<?php

declare(strict_types=1);

namespace App\Core\Http;

/** Work a web request leaves for after its answer (AfterResponse::defer()), made from the container only when it runs. */
interface AfterResponseJob
{
    public function afterResponse(): void;
}
