<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * No guide's file is taken now: the host's disk is nearly full (Uploads::ROOM, the room every upload keeps). A
 * 503, as a receipt's picture is refused then (Users\Exceptions\StorageFullException): the request itself is fine, the
 * host cannot take it now. An agent's quota full is the shop's own rule, a 422 on `file` (TutorialFiles).
 */
final class DiskFullException extends DomainRuleException
{
    public function __construct()
    {
        parent::__construct('فضای ذخیره سرور پر شده و فعلا فایلی پذیرفته نمی‌شود؛ کمی بعد دوباره امتحان کنید.');
    }

    public function status(): int
    {
        return 503;
    }
}
