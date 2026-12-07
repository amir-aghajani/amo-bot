<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * How the recipe's panel says what goes wrong (`errors`): how the get request says there is no such user (required), how
 * the create request says the name is taken, and where the panel's own words of a refusal are (shown, cut short).
 */
final readonly class Errors
{
    private const WHERE = 'خطاها';

    public function __construct(
        public AnswerMatch $notFound,
        public ?AnswerMatch $taken = null,
        public ?string $message = null,
    ) {}

    public static function read(mixed $raw, Problems $problems): ?self
    {
        $raw = $problems->object($raw, self::WHERE, ['not_found', 'taken', 'message']);
        if ($raw === null) {
            return null;
        }
        $notFound = null;
        if (!isset($raw['not_found'])) {
            $problems->add(self::WHERE, 'نحوه گفتن «کاربر پیدا نشد» در جواب خواندن کاربر (not_found) داده نشده است.');
        } else {
            $notFound = AnswerMatch::read($raw['not_found'], self::WHERE . ' › کاربر پیدا نشد', $problems);
        }
        $taken = isset($raw['taken']) ? AnswerMatch::read($raw['taken'], self::WHERE . ' › نام تکراری است', $problems) : null;
        $message = isset($raw['message']) ? $problems->path($raw['message'], self::WHERE . ' › جای متن خطای پنل') : null;

        return $notFound === null ? null : new self($notFound, $taken, $message === '' ? null : $message);
    }

    /** @return array{not_found: array<string, mixed>, taken?: array<string, mixed>, message?: string} */
    public function toArray(): array
    {
        return ['not_found' => $this->notFound->toArray()]
            + ($this->taken !== null ? ['taken' => $this->taken->toArray()] : [])
            + ($this->message !== null ? ['message' => $this->message] : []);
    }
}
