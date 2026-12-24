<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * What the routes of the shop's screens name in their address, for the tests that walk them with another shop's rows
 * (RouteGuardsTest, AnotherShopsRowsTest): each makes a row of every kind here.
 */
trait RowKinds
{
    /**
     * What each route that names a row (`{id}`) names, by the address before it: the row's kind. A route of a kind not
     * here fails the walks.
     */
    private const ROW_KINDS = [
        '/broadcasts' => 'broadcast',
        '/plans/categories' => 'category',
        '/plans' => 'plan',
        '/users' => 'customer',
        '/customer-groups' => 'group',
        '/orders' => 'order',
        '/payments' => 'payment',
        '/tickets' => 'ticket',
        '/reviews' => 'review',
        '/subscriptions' => 'subscription',
        '/payment-methods' => 'method',
        '/bot/channels' => 'channel',
        '/bot/custom-emojis' => 'emoji',
        '/gift-codes' => 'gift_code',
        '/wheel/prizes' => 'wheel_prize',
        '/referrals/alerts' => 'referral_alert',
        '/loyalty/tiers' => 'loyalty_tier',
        '/cashback/rules' => 'cashback_rule',
        '/discount-codes' => 'discount_code',
        '/sales' => 'sale',
        '/purchase-gifts' => 'gift_offer',
        '/tutorials/platforms' => 'tutorial_platform',
        '/tutorials/guides' => 'tutorial_guide',
        '/tutorials/media' => 'tutorial_media',
    ];

    /** A premium emoji's picture and animation are no row of a shop's: any a text carries is drawn, kept or not. */
    private const NOT_A_ROW = ['/bot/custom-emojis/{id}/image', '/bot/custom-emojis/{id}/animation'];
}
