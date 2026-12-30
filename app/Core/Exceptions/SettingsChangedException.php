<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * Settings changed by someone since the form was opened (Core\Forms\OpenedSettings): a 422 on `opened` alone, nothing
 * saved, with what each changed setting holds now (`now` in the answer).
 */
final class SettingsChangedException extends DomainRuleException
{
    public const CHANGED_SINCE = 'بعد از باز شدن این صفحه، همین تنظیمات جای دیگری عوض شده است؛ برای همین چیزی ذخیره نشد. اگر باز هم مقدار خودتان را می‌خواهید، دوباره ذخیره کنید.';

    /** @param non-empty-array<string, mixed> $now By field name, as a screen shows it */
    public function __construct(public readonly array $now)
    {
        parent::__construct(self::CHANGED_SINCE);
    }

    /** @return array{now: non-empty-array<string, mixed>} */
    public function facts(): array
    {
        return ['now' => $this->now];
    }

    protected function field(): string
    {
        return 'opened';
    }
}
