<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A guide's file was asked for that cannot be served (404): no such item, a link, one customers do not see (its guide or
 * its device switched off — an item has no switch of its own), or its file not on the host — gone after a restore, or the
 * bot's alone.
 */
final class MediaUnavailableException extends DomainRuleException
{
    public function __construct()
    {
        parent::__construct('این فایل در دسترس نیست.');
    }

    public function status(): int
    {
        return 404;
    }
}
