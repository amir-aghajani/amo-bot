<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * Support's «دوباره بده» of an order's gift gave nothing (Services\GiftGiving::again()), in support's words: the gift is
 * not one waiting to be given, or what kept it from being given still does. It stands as it did.
 */
final class GiftNotGivenException extends DomainRuleException
{
    public const NOT_WAITING = 'این هدیه منتظر دادن نیست؛ وضعیت سفارش را دوباره ببینید.';
    public const ORDER_CLOSED = 'سفارش این هدیه تحویل نشده یا بازپرداخت شده است؛ هدیه‌اش داده نمی‌شود.';
    public const NO_SERVER = 'هیچ سروری الان نمی‌تواند سرویس رایگان این هدیه را تحویل دهد؛ وقتی سروری در دسترس بود دوباره امتحان کنید.';
    public const SUSPENDED = 'فروش این فروشگاه متوقف است؛ تا باز شدنش فقط شارژ کیف پول داده می‌شود.';
    public const GONE = 'پلن این سرویس رایگان دیگر در فروشگاه نیست؛ این هدیه داده نمی‌شود.';
    public const BROKE = 'این هدیه داده نشد؛ خطای آن در لاگ ثبت شد. چند دقیقه دیگر دوباره امتحان کنید.';
}
