<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Brings a 0.11.1 database to 0.11.2: the customer groups a card-to-card card is shown to (`payment_card_groups`; a card
 * in none is shown to everyone, as every card was), and a group's switch that brings its members' referrals in with them
 * (`customer_groups.with_referrals`, false by default — no group changes); and the index each customer's spending is
 * summed from (`orders_spending_index`: the loyalty tiers' counts and the users screen's tier filter, seconds without it
 * on a large shop). See docs/Database.md for the rules an upgrade keeps.
 *
 * Every step adds one table, column, index or foreign key, only when the database lacks it, so a run that stopped
 * half-way is simply run again: the table is made with its columns and primary key alone (one statement), then its index,
 * then its foreign keys — the index first, or MySQL would give a key an index of its own and the index would never be
 * added under its name.
 */
return static function (Builder $schema, Connection $db): void {
    if (!$schema->hasColumn('customer_groups', 'with_referrals')) {
        $schema->table('customer_groups', static function (Blueprint $table): void {
            $table->boolean('with_referrals')->default(false);
        });
    }

    if (!$schema->hasIndex('orders', ['bot_id', 'user_id', 'status', 'type', 'amount', 'refunded_amount'])) {
        $schema->table('orders', static fn(Blueprint $table) => $table->index(['bot_id', 'user_id', 'status', 'type', 'amount', 'refunded_amount'], 'orders_spending_index'));
    }

    if (!$schema->hasTable('payment_card_groups')) {
        $schema->create('payment_card_groups', static function (Blueprint $table): void {
            $table->foreignId('payment_card_id');
            $table->foreignId('customer_group_id');

            $table->primary(['payment_card_id', 'customer_group_id']);
        });
    }
    if (!$schema->hasIndex('payment_card_groups', ['customer_group_id'])) {
        $schema->table('payment_card_groups', static fn(Blueprint $table) => $table->index('customer_group_id'));
    }
    foreach (['payment_card_id' => 'payment_cards', 'customer_group_id' => 'customer_groups'] as $column => $references) {
        $has = false;
        foreach ($schema->getForeignKeys('payment_card_groups') as $key) {
            $has = $has || $key['columns'] === [$column];
        }
        if (!$has) {
            $schema->table('payment_card_groups', static fn(Blueprint $table) => $table->foreign($column)->references('id')->on($references)->cascadeOnDelete());
        }
    }
};
