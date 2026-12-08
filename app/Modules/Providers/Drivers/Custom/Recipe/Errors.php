<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * How the recipe's panel says what goes wrong (`errors`): how the get request says there is no such user (required), how
 * the create request says the name is taken, how a purchase — a create or a renewal; days added are refused for the
 * panel's own reasons — says the shop's account on the panel has not credit enough, and where the panel's own words of a
 * refusal are (shown, cut short).
 */
final readonly class Errors
{
    private const WHERE = 'خطاها';

    public function __construct(
        public AnswerMatch $notFound,
        public ?AnswerMatch $taken = null,
        public ?string $message = null,
        public ?AnswerMatch $noCredit = null,
    ) {}

    public static function read(mixed $raw, Problems $problems): ?self
    {
        $raw = $problems->object($raw, self::WHERE, ['not_found', 'taken', 'no_credit', 'message']);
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
        $noCredit = isset($raw['no_credit']) ? AnswerMatch::read($raw['no_credit'], self::WHERE . ' › اعتبار کافی نیست', $problems) : null;
        $message = isset($raw['message']) ? $problems->path($raw['message'], self::WHERE . ' › جای متن خطای پنل') : null;

        return $notFound === null ? null : new self($notFound, $taken, $message === '' ? null : $message, $noCredit);
    }

    /** @return array{not_found: array<string, mixed>, taken?: array<string, mixed>, no_credit?: array<string, mixed>, message?: string} */
    public function toArray(): array
    {
        return ['not_found' => $this->notFound->toArray()]
            + ($this->taken !== null ? ['taken' => $this->taken->toArray()] : [])
            + ($this->noCredit !== null ? ['no_credit' => $this->noCredit->toArray()] : [])
            + ($this->message !== null ? ['message' => $this->message] : []);
    }
}
