<?php

declare(strict_types=1);

namespace App\Modules\Rates\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/** Something the owner asked of «نرخ ارز» that cannot be done now: another fetch running, a rate to accept gone or moved. */
final class RateRefusedException extends DomainRuleException
{
    private function __construct(string $message, private readonly int $status, private readonly ?string $field = null)
    {
        parent::__construct($message);
    }

    /** The rates are being read already (the task, another tab's «دریافت دوباره»). */
    public static function busy(): self
    {
        return new self('نرخ‌ها همین حالا در حال دریافت‌اند؛ چند ثانیه دیگر صفحه را تازه کنید.', 409);
    }

    /** A rate of a currency switched off: switch it on first, where its rate is judged anew. */
    public static function off(): self
    {
        return new self('این ارز خاموش است؛ اول آن را در «نرخ ارز» روشن کنید.', 422, 'currency');
    }

    /** No rate of the currency is held or waiting. */
    public static function nothingToAccept(): self
    {
        return new self('نرخی برای پذیرفتن نیست؛ صفحه را تازه کنید.', 422, 'currency');
    }

    /** The rate held or waiting is not the one the owner saw: a run read a newer one meanwhile. */
    public static function moved(): self
    {
        return new self('نرخ پیشنهادی همین حالا عوض شد؛ صفحه را تازه کنید و نرخ تازه را ببینید.', 409, 'rate');
    }

    /** The rate held or waiting is older than the owner's limit: it would be no fresher than the one it replaces. */
    public static function tooOld(): self
    {
        return new self('نرخ پیشنهادی قدیمی است؛ اول «دریافت دوباره» را بزنید.', 422, 'rate');
    }

    /** A currency no rate is kept for: Toman, or one not in the catalog. */
    public static function noSuchCurrency(): self
    {
        return new self('این ارز در فهرست ارزها نیست.', 422, 'currency');
    }

    /** A source no driver is, or the manual rate, which reads nothing. */
    public static function noSuchSource(bool $manual): self
    {
        return new self($manual ? 'نرخ دستی را خودتان وارد می‌کنید و چیزی برای تست کردن ندارد.' : 'این منبع در فهرست منبع‌ها نیست.', 422, 'source');
    }

    public function status(): int
    {
        return $this->status;
    }

    protected function field(): ?string
    {
        return $this->field;
    }
}
