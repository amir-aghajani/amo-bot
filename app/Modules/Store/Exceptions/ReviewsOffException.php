<?php

declare(strict_types=1);

namespace App\Modules\Store\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * The website or the mini app shows and takes no reviews (its `reviews_enabled` off, a website's default): GET and POST
 * /reviews are a 404, in words that read right through either door.
 */
final class ReviewsOffException extends DomainRuleException
{
    public const MESSAGE = 'نظرات مشتریان خاموش است: نظری نشان داده نمی‌شود و نظر تازه‌ای گرفته نمی‌شود.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function status(): int
    {
        return 404;
    }
}
