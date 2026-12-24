<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;

/** A handler that always throws — `$failure`, put in the container with it, or any —: how the dispatcher answers a broken screen. */
final class BoomHandler implements Handler
{
    public function __construct(private readonly \Throwable $failure = new \RuntimeException('boom')) {}

    public function handle(Context $ctx): void
    {
        throw $this->failure;
    }
}
