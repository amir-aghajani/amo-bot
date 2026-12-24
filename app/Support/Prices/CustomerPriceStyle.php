<?php

declare(strict_types=1);

namespace App\Support\Prices;

/**
 * The price style of the customer the current work answers (set by its door through run()): the bot's message style
 * while it handles a customer's update, the web style while the Store API answers a customer. Read only by wording that
 * is a customer's alone — a refusal of their checkout, transfer, top-up or extra —, so a message reached through code
 * that carries no style still speaks in the customer's; null outside one (admin work, tasks), where such wording is
 * canonical. Wording an admin may read too (Messages::balance(), Reward::words()) takes its style explicitly instead.
 */
final class CustomerPriceStyle
{
    private static ?PriceStyle $current = null;

    public static function current(): ?PriceStyle
    {
        return self::$current;
    }

    /** The current customer's style, else the canonical one: what a customer's own wording shows. */
    public static function orCanonical(): PriceStyle
    {
        return self::$current ?? PriceStyle::canonical();
    }

    /**
     * Run `$work` answering a customer who sees `$style`, restoring the previous style afterwards, even on a throw.
     *
     * @template T
     * @param \Closure(): T $work
     * @param-immediately-invoked-callable $work
     * @return T
     */
    public static function run(PriceStyle $style, \Closure $work): mixed
    {
        return self::during($style, $work);
    }

    /**
     * Run `$work` answering no customer — admin work reached from inside a customer's (a staff call, an admin's screen) —,
     * so customer wording in it is canonical; the previous style comes back afterwards, even on a throw.
     *
     * @template T
     * @param \Closure(): T $work
     * @param-immediately-invoked-callable $work
     * @return T
     */
    public static function without(\Closure $work): mixed
    {
        return self::during(null, $work);
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @param-immediately-invoked-callable $work
     * @return T
     */
    private static function during(?PriceStyle $style, \Closure $work): mixed
    {
        $before = self::$current;
        self::$current = $style;

        try {
            return $work();
        } finally {
            self::$current = $before;
        }
    }
}
