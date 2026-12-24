<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Support\Input;

/**
 * A typed list of amounts offered as buttons, each with a price of its own or none (the shop's extras, a plan's): one a
 * line, or «،» «;» or a comma between them; the price after «=» «:» «-» («10=30000») or a space («۱۰ ۴۵۰۰۰»), in the
 * list's currency (Currencies::price()). Text that reads two ways — a decimal comma, «10=45،500», «5 10», «5-10» — is
 * said back to be typed again, never guessed at.
 */
final class PricedAmounts
{
    /** Below this many Toman, a price after a space or a dash is taken for another amount, or for the amount's own thousands. */
    private const LOOSE_LEAST = 1_000;

    /** A thousands mark that groups no thousands: «۱٬۵». */
    private const LOOSE_MARK = '/\p{Nd}+٬(?!\p{Nd}{3}(?!\p{Nd}))\p{Nd}*/u';

    /**
     * A price glued to a bare amount by a comma («10=1,5», «10 30,20»): a decimal comma, or the list's. One before exactly
     * three digits groups thousands («10=30,000»), one before an amount with its price separates («10=30000,20=55000»).
     */
    private const DECIMAL_COMMA = '/\d+\h*[=:\-\h]\h*\d+(?:\.\d+)?,(?!\d{3}(?!\d))\d+(?=\h*(?:\z|[\n،;؛,]))/u';

    /** A price and, after «،» with no space, exactly three digits («10=45،500»): its thousands, or the next amount. */
    private const PERSIAN_COMMA = '/\d+\h*[=:\-\h]\h*\d{1,3}(?:[,،]\d{3})*،\d{3}(?!\d)(?!\h*[=:\-]\h*\d)/u';

    /**
     * The amounts of `$typed`, in order; `$unread` words the refusal of a part (as typed, cut short) whose amount — or,
     * `true`, whose price — is none.
     *
     * @param \Closure(string, bool): string $unread
     * @return list<array{quantity: int, price: numeric-string|null}>
     * @throws ApiRefusal 422 on `$field`
     */
    public static function read(string $typed, Currency $currency, string $field, \Closure $unread): array
    {
        $refused = static fn(string $part, string $how): ApiRefusal => ApiRefusal::typed($field, '«' . Fmt::cut($part, 30) . '» خوانده نشد: ' . $how);
        $text = Input::listOf($typed);
        if (preg_match(self::LOOSE_MARK, $typed, $match) === 1 || preg_match(self::DECIMAL_COMMA, $text, $match) === 1) {
            throw $refused($match[0], 'برای اعشار نقطه بنویسید (مثل 1.5)، و مقدارها را با «،» یا خط تازه جدا کنید.');
        }
        if (preg_match(self::PERSIAN_COMMA, $text, $match) === 1) {
            throw $refused($match[0], 'هزارگان قیمت را با «,» جدا کنید یا بدون جداکننده بنویسید (مثل 45000)، و بین مقدارها بعد از «،» فاصله بگذارید.');
        }

        $amounts = [];
        foreach (preg_split('/[\n،;؛]|,(?!\d{3}(?!\d))/u', $text) ?: [$text] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            // A space or a dash may stand between two amounts too («5 10», «5-10»); «=» and «:» say a price.
            $loose = false;
            if (preg_match('/^(.*?)\h*([=:\-])\h*(.*)\z/u', $part, $match) === 1) {
                [$amount, $priced, $loose] = [$match[1], $match[3], $match[2] === '-'];
            } elseif (preg_match('/^(\S+)\h+(.+)\z/u', $part, $match) === 1) {
                [$amount, $priced, $loose] = [$match[1], $match[2], true];
            } else {
                [$amount, $priced] = [$part, null];
            }
            $quantity = Input::wholeOf($amount);
            $price = $priced === null ? null : Currencies::price($priced, $currency);
            if ($quantity === null || ($priced !== null && $price === null)) {
                throw ApiRefusal::typed($field, $unread(Fmt::cut($part, 30), $quantity !== null));
            }
            if ($loose && $price !== null && (preg_match('/^\d{3}\z/', (string) $priced) === 1 || ($currency->isBase() && (int) $price < self::LOOSE_LEAST))) {
                throw $refused($part, 'قیمت را بعد از «=» بنویسید (مثل 10=30000)، و مقدارها را با «،» یا خط تازه جدا کنید.');
            }
            $amounts[] = ['quantity' => $quantity, 'price' => $price];
        }

        return $amounts;
    }
}
