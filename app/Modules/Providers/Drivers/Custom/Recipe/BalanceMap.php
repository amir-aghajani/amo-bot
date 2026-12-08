<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * Where the shop's account on the panel says its credit, in the answer of the «اعتبار پنل» request (`balance`): what is
 * left to spend (`available`, the panel's own number, shown as it is) and whether the account is blocked from selling
 * (`blocked`) — one of the two at least.
 */
final readonly class BalanceMap
{
    /** The answer in the editor's words (the «خواندن جواب» tab, the balance request's answer). */
    public const WHERE = 'خواندن جواب › اعتبار پنل';

    public function __construct(
        public ?string $available = null,
        public ?Flag $blocked = null,
    ) {}

    public static function read(mixed $raw, Problems $problems): ?self
    {
        $raw = $problems->object($raw, self::WHERE, ['available', 'blocked']);
        if ($raw === null) {
            return null;
        }
        if ((!isset($raw['available']) || $raw['available'] === '') && !isset($raw['blocked'])) {
            $problems->add(self::WHERE, '«اعتبار مانده» یا «مسدود بودن» را بدهید؛ یکی از این دو لازم است.');

            return null;
        }
        $available = isset($raw['available']) ? $problems->path($raw['available'], self::WHERE . ' › اعتبار مانده') : null;
        $blocked = isset($raw['blocked']) ? Flag::read($raw['blocked'], self::WHERE . ' › مسدود بودن', 'مقدارهای مسدود', $problems) : null;

        return new self($available === '' ? null : $available, $blocked);
    }

    /** @return array{available?: string, blocked?: array{path: string, values: list<mixed>}} */
    public function toArray(): array
    {
        return ($this->available !== null ? ['available' => $this->available] : []) + ($this->blocked !== null ? ['blocked' => $this->blocked->toArray()] : []);
    }
}
