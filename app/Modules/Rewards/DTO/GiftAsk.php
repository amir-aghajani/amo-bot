<?php

declare(strict_types=1);

namespace App\Modules\Rewards\DTO;

use App\Core\Exceptions\ValidationException;
use App\Support\Input;

/**
 * What a checkout says of gifts as it makes the order: the gifts picked where an offer lets the customer choose (`picks`,
 * GiftItem ids; an offer nobody picked of gives its first), and the promise it showed (`seen`, GiftPromise::key(); null
 * from a place that shows none — an old button, a website that knows of no gifts, an automatic renewal —, which takes
 * what holds now without asking).
 */
final readonly class GiftAsk
{
    /** `gift_picks` that is no list of gifts' ids. */
    public const NOT_PICKS = 'هدیه‌های انتخاب‌شده درست فرستاده نشده است؛ صفحه را تازه کنید.';

    /** The most gifts one checkout picks. */
    private const PICKS_MAX = 20;

    /** @var list<int> In order, each once */
    public array $picks;

    /** @param list<int> $picks */
    public function __construct(array $picks = [], public ?string $seen = null)
    {
        $picks = array_values(array_unique($picks));
        sort($picks);
        $this->picks = $picks;
    }

    /**
     * What a request says of gifts: `gift_picks`, the ids of the gifts picked, and `expected_gifts`, the promise its page
     * showed — each left out, none.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `gift_picks`: no list of ids
     */
    public static function read(array $input): self
    {
        $sent = $input['gift_picks'] ?? [];
        $picks = [];
        foreach (is_array($sent) && count($sent) <= self::PICKS_MAX ? $sent : [null] as $pick) {
            $picks[] = Input::integerOf($pick) ?? throw ValidationException::on('gift_picks', self::NOT_PICKS);
        }
        $seen = Input::text($input, 'expected_gifts');

        return new self($picks, $seen === '' ? null : $seen);
    }

    /** The picks as an order keeps them (`gift_picks`): "12,45"; null for none. */
    public function text(): ?string
    {
        return $this->picks === [] ? null : implode(',', $this->picks);
    }

    /** What an order kept (`gift_picks`), read back. */
    public static function picksOf(?string $text): self
    {
        return new self($text === null || $text === '' ? [] : array_map(intval(...), explode(',', $text)));
    }
}
