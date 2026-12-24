<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

use App\Modules\Providers\Drivers\Custom\Templates;

/**
 * How every request carries the sign-in (the recipe's `auth.token`, or `auth.login.send`): a header `name` with `value`
 * (a template holding `{{token}}`, as "Bearer {{token}}"), a query parameter `name` that is the token itself (its value
 * kept as `{{token}}`, whatever was sent), or a cookie `name` with `value`.
 */
final readonly class Attach
{
    public const HEADER = 'header';
    public const QUERY = 'query';
    public const COOKIE = 'cookie';

    /** A header's, a query parameter's or a cookie's name: English letters, digits and `_ . -`. */
    private const NAME = '/^[A-Za-z0-9_.-]{1,100}\z/';

    /** What a query parameter's value is: the token itself. */
    private const TOKEN_ITSELF = '{{token}}';

    /** Each way's name in the editor's words. */
    private const NAMES = [self::HEADER => 'نام هدر', self::QUERY => 'نام پارامتر', self::COOKIE => 'نام کوکی'];

    public function __construct(
        public string $in,
        public string $name,
        public string $value,
    ) {}

    /**
     * @param list<string> $ways Where it may go: header, query (and cookie for a sign-in's)
     * @param string $valueLabel The value's field in the editor's words
     */
    public static function read(mixed $raw, string $where, array $ways, Problems $problems, string $valueLabel = 'مقدار'): ?self
    {
        $raw = $problems->object($raw, $where, ['in', 'name', 'value']);
        if ($raw === null) {
            return null;
        }
        $in = $problems->choice($raw['in'] ?? null, "{$where} › توکن کجا فرستاده شود", $ways);
        $named = "{$where} › " . (self::NAMES[$in ?? ''] ?? 'نام');
        $name = $problems->text($raw['name'] ?? null, $named, max: 100);
        if ($name !== null && preg_match(self::NAME, $name) !== 1) {
            $problems->add($named, 'فقط حروف انگلیسی، رقم و - _ . است.');
            $name = null;
        }
        // A query parameter is the token itself: its value is not read.
        $valued = "{$where} › {$valueLabel}";
        $value = $in === self::QUERY ? self::TOKEN_ITSELF : $problems->text($raw['value'] ?? null, $valued, max: 500);
        if ($in !== self::QUERY && $value !== null) {
            Templates::check($value, Templates::TOKEN, $valued, $problems);
            if (!str_contains($value, self::TOKEN_ITSELF)) {
                $problems->add($valued, 'باید جای‌نمای {{token}} را داشته باشد (مثل Bearer {{token}}).');
                $value = null;
            }
        }

        return $in === null || $name === null || $value === null ? null : new self($in, $name, $value);
    }

    /** @return array{in: string, name: string, value: string} */
    public function toArray(): array
    {
        return ['in' => $this->in, 'name' => $this->name, 'value' => $this->value];
    }
}
