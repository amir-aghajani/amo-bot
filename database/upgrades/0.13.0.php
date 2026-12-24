<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Brings a 0.12.1 database to 0.13.0: a renewal that replaces the renewals ahead or moves its service onto another plan,
 * where a plan is sold, «نرخ ارز» (the exchange rates, prices in a currency), «پرداخت به ازای مصرف» (usage plans, the
 * services' meters and their charges) and «هدیه همراه خرید» (gift offers and what each order was promised), and the
 * requests done once that have no row to keep their key on (`keyed_requests`), the gifts of days and traffic on their way
 * to a panel (`kept_gifts`), and when an agent's terms and what is kept from their shop were last changed
 * (`users.agency_saved_at`, `bots.hidden_saved_at`); the indexes the payments' and orders' sums are read from follow what
 * they sum now; the order each customer's purchases were paid in (`orders.paid_turn`, `users.last_paid_turn`) and the
 * fingerprint of a receipt's picture (`payments.receipt_digest`); the customer a broadcast is at, and how many its workers
 * died at (`broadcasts.sending_to`, `interrupted`); a service's move past undoing (`subscriptions.moving`); the services
 * of a grant, each named once (`grant_shares`, `grant_parts.moved`), in place of its parts' cursors
 * (`grant_parts.last_subscription_id`), and the one a bulk move has in hand (`server_migrations.carrying`); and a column
 * nothing read goes (`loyalty_tiers.sort`).
 * Every new column is null or at the default that keeps things as they were, every new table empty but for the services
 * of the grants under way: of 0.12.1's rows the paid purchases are given their places in that order and
 * their customers the last of theirs, and what a panel last said as it failed is emptied (`servers.last_error`,
 * `migration_leftovers.last_error`). See docs/Database.md for the rules an upgrade keeps.
 *
 * Every step adds one table, column, index or foreign key only when the database lacks it, or drops one only while it is
 * there, so a run that stopped half-way is simply run again: each table is made as schema.php makes it, then each of its
 * indexes and keys is added again if MySQL had not got to it (as 0.9.0.php does).
 *
 * `$rest`, where the runner gives one, is called after each table, column, index and batch: what was done so far is kept,
 * so the runner may end its request there (Upgrades::run()). It takes how far the longest step is, in percent.
 */
return static function (Builder $schema, Connection $db, ?Closure $rest = null): void {
    $rest ??= static function (?int $percent = null): void {};

    $addColumn = static function (string $table, string $column, Closure $define) use ($schema, $rest): void {
        if (!$schema->hasColumn($table, $column)) {
            $schema->table($table, $define);
            $rest();
        }
    };

    $createTable = static function (string $table, Closure $columns) use ($schema, $rest): void {
        if (!$schema->hasTable($table)) {
            $schema->create($table, $columns);
            $rest();
        }
    };

    /**
     * @param list<string> $columns
     * @param string|null $name As schema.php names it; null for Laravel's usual name
     */
    $addIndex = static function (string $table, array $columns, ?string $name = null) use ($schema, $rest): void {
        if (!$schema->hasIndex($table, $columns)) {
            $schema->table($table, static fn(Blueprint $blueprint) => $blueprint->index($columns, $name));
            $rest();
        }
    };

    /**
     * @param list<string> $columns
     * @param string|null $name As schema.php names it; null for Laravel's usual name
     */
    $addUnique = static function (string $table, array $columns, ?string $name = null) use ($schema): void {
        if (!$schema->hasIndex($table, $columns, 'unique')) {
            $schema->table($table, static fn(Blueprint $blueprint) => $blueprint->unique($columns, $name));
        }
    };

    /**
     * Called once the index that takes its place is there.
     *
     * @param list<string> $columns Its columns: Laravel's name for it begins with the tables' prefix
     */
    $dropIndex = static function (string $table, array $columns) use ($schema): void {
        foreach ($schema->getIndexes($table) as $index) {
            if ($index['columns'] === $columns) {
                $schema->table($table, static fn(Blueprint $blueprint) => $blueprint->dropIndex($index['name']));
            }
        }
    };

    // `$onDelete` as schema.php's restrictOnDelete(), cascadeOnDelete() and nullOnDelete() write it; the key gets
    // Laravel's usual name. A table's keys are read once: MySQL looks through every database the account sees for them.
    $keys = [];
    $addForeignKey = static function (string $table, string $column, string $references, string $onDelete) use ($schema, $rest, &$keys): void {
        $keys[$table] ??= array_column($schema->getForeignKeys($table), 'columns');
        if (!in_array([$column], $keys[$table], true)) {
            $schema->table($table, static fn(Blueprint $blueprint) => $blueprint->foreign($column)->references('id')->on($references)->onDelete($onDelete));
            $rest();
        }
    };

    // —— Renewals: the renewals ahead a checkout showed, the change a delivery is about to send, the plan a renewal
    // replaced, and the order that replaced a renewal (the orders screen's «جایگزین سفارش #M» finds them by it) ——
    $addColumn('orders', 'replaces_seen', static fn(Blueprint $table) => $table->text('replaces_seen')->nullable()->after('renewal_method'));
    $addColumn('orders', 'sending', static fn(Blueprint $table) => $table->text('sending')->nullable()->after('replaces_seen'));
    $addColumn('orders', 'plan_was', static fn(Blueprint $table) => $table->unsignedBigInteger('plan_was')->nullable()->after('gave_plan'));
    $addColumn('orders', 'replaced_by', static fn(Blueprint $table) => $table->unsignedBigInteger('replaced_by')->nullable()->after('taken_back_at'));
    $addIndex('orders', ['replaced_by']);

    // —— Where a plan is sold: in the purchase lists and in renewals, every plan in both as before ——
    $addColumn('plans', 'for_purchase', static fn(Blueprint $table) => $table->boolean('for_purchase')->default(true)->after('is_active'));
    $addColumn('plans', 'for_renewal', static fn(Blueprint $table) => $table->boolean('for_renewal')->default(true)->after('for_purchase'));

    // —— «نرخ ارز»: the rates, a row a currency, and what changed them ——
    $createTable('exchange_rates', static function (Blueprint $table): void {
        $table->string('currency', 8)->primary();
        $table->string('live_rate', 32)->nullable();
        $table->string('pricing_rate', 32)->nullable();
        $table->string('source', 32)->nullable();
        $table->timestamp('fetched_at')->nullable();
        $table->timestamp('source_time')->nullable();
        $table->timestamp('priced_at')->nullable();
        $table->string('status', 16)->default('missing');
        $table->string('held_rate', 32)->nullable();
        $table->string('held_source', 32)->nullable();
        $table->timestamp('held_at')->nullable();
        $table->string('last_error', 500)->nullable();
        $table->boolean('held_alerted')->default(false);
        $table->timestamp('held_alerted_at')->nullable();
        $table->boolean('stale_alerted')->default(false);
        $table->timestamp('updated_at')->nullable();
    });
    $createTable('exchange_rate_history', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('currency', 8);
        $table->string('event', 16);
        $table->string('rate', 32);
        $table->string('source', 32)->nullable();
        $table->timestamp('created_at')->nullable();
    });
    $addIndex('exchange_rate_history', ['currency', 'created_at']);
    $addIndex('exchange_rate_history', ['created_at']);

    // —— Prices in a currency: a plan's (IRT, Toman, for every plan before), an order's exact ones and a payment's ——
    $addColumn('plans', 'price_currency', static fn(Blueprint $table) => $table->string('price_currency', 8)->default('IRT')->after('for_renewal'));
    $addColumn('plans', 'base_prices', static fn(Blueprint $table) => $table->text('base_prices')->nullable()->after('price_currency'));
    $addColumn('plans', 'fixed_prices', static fn(Blueprint $table) => $table->text('fixed_prices')->nullable()->after('base_prices'));
    $addColumn('plans', 'priced_rate', static fn(Blueprint $table) => $table->string('priced_rate', 32)->nullable()->after('fixed_prices'));
    $addColumn('plans', 'priced_step', static fn(Blueprint $table) => $table->unsignedInteger('priced_step')->nullable()->after('priced_rate'));
    $addColumn('orders', 'priced', static fn(Blueprint $table) => $table->text('priced')->nullable()->after('discounts'));
    $addColumn('payments', 'currency', static fn(Blueprint $table) => $table->string('currency', 8)->nullable()->after('amount'));
    $addColumn('payments', 'currency_amount', static fn(Blueprint $table) => $table->string('currency_amount', 32)->nullable()->after('currency'));
    $addColumn('payments', 'currency_rate', static fn(Blueprint $table) => $table->string('currency_rate', 32)->nullable()->after('currency_amount'));
    $addColumn('payments', 'worth', static fn(Blueprint $table) => $table->decimal('worth', 14, 2)->nullable()->after('currency_rate'));

    // —— «پرداخت به ازای مصرف»: a plan's billing (`term` for every plan before) and its price per GB, a service's meter
    // (its minute run finds a server's metered services by the index), and the wallet charges ——
    $addColumn('plans', 'billing', static fn(Blueprint $table) => $table->string('billing', 8)->default('term')->after('priced_step'));
    $addColumn('plans', 'gb_price', static fn(Blueprint $table) => $table->decimal('gb_price', 14, 2)->nullable()->after('billing'));
    $addColumn('subscriptions', 'metered', static fn(Blueprint $table) => $table->boolean('metered')->default(false)->after('leased_until'));
    $addColumn('subscriptions', 'meter_counter_bytes', static fn(Blueprint $table) => $table->unsignedBigInteger('meter_counter_bytes')->default(0)->after('metered'));
    $addColumn('subscriptions', 'meter_unbilled_bytes', static fn(Blueprint $table) => $table->unsignedBigInteger('meter_unbilled_bytes')->default(0)->after('meter_counter_bytes'));
    $addColumn('subscriptions', 'meter_gb_price', static fn(Blueprint $table) => $table->decimal('meter_gb_price', 14, 2)->nullable()->after('meter_unbilled_bytes'));
    $addColumn('subscriptions', 'meter_billed_bytes', static fn(Blueprint $table) => $table->unsignedBigInteger('meter_billed_bytes')->default(0)->after('meter_gb_price'));
    $addColumn('subscriptions', 'meter_spent', static fn(Blueprint $table) => $table->decimal('meter_spent', 14, 2)->default(0)->after('meter_billed_bytes'));
    $addColumn('subscriptions', 'meter_charged_at', static fn(Blueprint $table) => $table->timestamp('meter_charged_at')->nullable()->after('meter_spent'));
    $addColumn('subscriptions', 'meter_off_at', static fn(Blueprint $table) => $table->timestamp('meter_off_at')->nullable()->after('meter_charged_at'));
    $addColumn('subscriptions', 'meter_off_reason', static fn(Blueprint $table) => $table->string('meter_off_reason', 8)->nullable()->after('meter_off_at'));
    $addColumn('subscriptions', 'meter_panel_off', static fn(Blueprint $table) => $table->boolean('meter_panel_off')->default(false)->after('meter_off_reason'));
    $addColumn('subscriptions', 'meter_warned_at', static fn(Blueprint $table) => $table->timestamp('meter_warned_at')->nullable()->after('meter_panel_off'));
    // A service's move to another server past undoing, kept until its row is the new client's (it stands after the meter's).
    $addColumn('subscriptions', 'moving', static fn(Blueprint $table) => $table->text('moving')->nullable()->after('meter_warned_at'));
    $addIndex('subscriptions', ['metered', 'server_id']);
    $createTable('usage_charges', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
        $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
        $table->foreignId('server_id')->nullable()->constrained('servers')->nullOnDelete();
        $table->unsignedBigInteger('bytes');
        $table->decimal('amount', 14, 2);
        $table->decimal('gb_price', 14, 2);
        $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
        $table->unsignedBigInteger('pool_bytes')->default(0);
        $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
        $table->timestamp('created_at')->nullable();
    });
    $addIndex('usage_charges', ['bot_id', 'created_at']);
    $addIndex('usage_charges', ['bot_id', 'order_id', 'created_at']);
    $addIndex('usage_charges', ['subscription_id', 'order_id']);
    $addIndex('usage_charges', ['user_id', 'order_id', 'created_at']);
    $addForeignKey('usage_charges', 'bot_id', 'bots', 'restrict');
    $addForeignKey('usage_charges', 'user_id', 'users', 'cascade');
    $addForeignKey('usage_charges', 'subscription_id', 'subscriptions', 'set null');
    $addForeignKey('usage_charges', 'server_id', 'servers', 'set null');
    $addForeignKey('usage_charges', 'wallet_transaction_id', 'wallet_transactions', 'set null');
    $addForeignKey('usage_charges', 'order_id', 'orders', 'set null');

    // An agent's traffic balance, read under a lock at every charge, comes off an index that covers it, in place of one
    // MySQL passes over at times for the primary key — locking every line newer than the bot's last.
    $addIndex('traffic_transactions', ['bot_id', 'id', 'balance_after'], 'traffic_transactions_balance_index');
    $dropIndex('traffic_transactions', ['bot_id', 'id']);

    // The takings and the orders' sums off their indexes alone again: what a payment was worth and what a prorated refund
    // gave back of an order join them, and an order's type the days' — each new index before the one it replaces goes —;
    // and the payment a gateway's webhook names, found by its reference.
    $addIndex('payments', ['bot_id', 'status', 'paid_at', 'payment_method_id', 'amount', 'worth', 'order_id'], 'payments_worth_index');
    $dropIndex('payments', ['bot_id', 'status', 'paid_at', 'payment_method_id', 'amount', 'order_id']);
    $addIndex('payments', ['bot_id', 'created_at', 'status', 'amount', 'worth'], 'payments_day_index');
    $dropIndex('payments', ['bot_id', 'created_at', 'status', 'amount']);
    $addIndex('payments', ['payment_method_id', 'reference']);
    $addIndex('orders', ['bot_id', 'status', 'type', 'amount', 'refunded_amount'], 'orders_tally_index');
    $dropIndex('orders', ['bot_id', 'status', 'type', 'amount']);
    $addIndex('orders', ['bot_id', 'created_at', 'status', 'type', 'amount', 'refunded_amount'], 'orders_day_index');
    $dropIndex('orders', ['bot_id', 'created_at', 'status', 'amount']);

    // —— «هدیه همراه خرید»: the offers, what each gives, what every order was promised and given, what an order's buyer
    // picked with the key of what its checkout promised, and whom a discount code is for (anyone, for every code before) ——
    $createTable('gift_offers', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->string('name', 64);
        $table->string('mode', 8)->default('all');
        $table->boolean('on_purchase')->default(true);
        $table->boolean('on_renewal')->default(false);
        $table->unsignedInteger('early_days')->nullable();
        $table->json('plan_ids')->nullable();
        $table->json('category_ids')->nullable();
        $table->boolean('first_purchase_only')->default(false);
        $table->timestamp('starts_at')->nullable();
        $table->timestamp('ends_at')->nullable();
        $table->unsignedInteger('max_uses')->nullable();
        $table->unsignedInteger('per_user')->nullable();
        $table->boolean('enabled')->default(true);
        $table->timestamps();
    });
    $createTable('gift_items', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('gift_offer_id')->constrained('gift_offers')->cascadeOnDelete();
        $table->string('kind', 16);
        $table->decimal('amount', 14, 2)->nullable();
        $table->boolean('percent')->default(false);
        $table->decimal('max_amount', 14, 2)->nullable();
        $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
        $table->unsignedInteger('code_days')->nullable();
        $table->boolean('code_for_friend')->default(false);
        $table->unsignedInteger('weight')->default(1);
        $table->unsignedInteger('sort')->default(0);
        $table->timestamps();
    });
    $createTable('order_gifts', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
        $table->foreignId('gift_offer_id')->nullable()->constrained('gift_offers')->nullOnDelete();
        $table->foreignId('gift_item_id')->nullable()->constrained('gift_items')->nullOnDelete();
        $table->string('offer_name', 64);
        $table->string('mode', 8);
        $table->string('kind', 16)->nullable();
        $table->decimal('amount', 14, 2)->nullable();
        $table->unsignedBigInteger('bytes')->nullable();
        $table->boolean('percent')->default(false);
        $table->decimal('max_amount', 14, 2)->nullable();
        $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
        $table->string('plan_name', 191)->nullable();
        $table->unsignedInteger('code_days')->nullable();
        $table->boolean('code_for_friend')->default(false);
        $table->json('options')->nullable();
        $table->boolean('capped')->default(false);
        $table->boolean('first_only')->default(false);
        $table->decimal('worth', 14, 2)->nullable();
        $table->string('status', 16)->default('promised');
        $table->string('reason', 24)->nullable();
        $table->foreignId('gift_order_id')->nullable()->constrained('orders')->nullOnDelete();
        $table->foreignId('discount_code_id')->nullable()->constrained('discount_codes')->nullOnDelete();
        $table->timestamp('given_at')->nullable();
        $table->timestamp('tried_at')->nullable();
        $table->timestamps();
    });
    $addColumn('orders', 'gift_picks', static fn(Blueprint $table) => $table->string('gift_picks', 191)->nullable()->after('pricing'));
    $addColumn('orders', 'gifts_key', static fn(Blueprint $table) => $table->string('gifts_key', 8)->nullable()->after('gift_picks'));
    $addColumn('discount_codes', 'user_id', static fn(Blueprint $table) => $table->unsignedBigInteger('user_id')->nullable()->after('enabled'));
    $addColumn('discount_codes', 'not_user_id', static fn(Blueprint $table) => $table->unsignedBigInteger('not_user_id')->nullable()->after('user_id'));
    $addColumn('discount_codes', 'gifted', static fn(Blueprint $table) => $table->boolean('gifted')->default(false)->after('not_user_id'));
    $addIndex('gift_offers', ['bot_id', 'enabled']);
    $addIndex('order_gifts', ['gift_offer_id', 'order_id']);
    $addIndex('order_gifts', ['status', 'id']);
    $addIndex('order_gifts', ['bot_id', 'status', 'given_at']);
    $addIndex('discount_codes', ['bot_id', 'gifted', 'ends_at']);
    $addForeignKey('gift_offers', 'bot_id', 'bots', 'restrict');
    $addForeignKey('gift_items', 'gift_offer_id', 'gift_offers', 'cascade');
    $addForeignKey('gift_items', 'plan_id', 'plans', 'set null');
    $addForeignKey('order_gifts', 'bot_id', 'bots', 'restrict');
    $addForeignKey('order_gifts', 'order_id', 'orders', 'cascade');
    $addForeignKey('order_gifts', 'gift_offer_id', 'gift_offers', 'set null');
    $addForeignKey('order_gifts', 'gift_item_id', 'gift_items', 'set null');
    $addForeignKey('order_gifts', 'plan_id', 'plans', 'set null');
    $addForeignKey('order_gifts', 'gift_order_id', 'orders', 'set null');
    $addForeignKey('order_gifts', 'discount_code_id', 'discount_codes', 'set null');
    $addForeignKey('discount_codes', 'user_id', 'users', 'cascade');
    $addForeignKey('discount_codes', 'not_user_id', 'users', 'set null');

    // —— Requests done once: the keys that have no row of their own, and the one a batch of gift codes was made under ——
    $createTable('keyed_requests', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->unsignedBigInteger('user_id')->default(0);
        $table->string('key', 64);
        $table->string('digest', 64);
        $table->string('status', 8);
        $table->string('outcome', 32)->nullable();
        $table->timestamp('created_at')->nullable();
    });
    $addUnique('keyed_requests', ['bot_id', 'user_id', 'key']);
    $addIndex('keyed_requests', ['bot_id', 'created_at']);
    $addForeignKey('keyed_requests', 'bot_id', 'bots', 'restrict');
    $addColumn('gift_codes', 'request_key', static fn(Blueprint $table) => $table->string('request_key', 64)->nullable()->after('order_id'));
    $addIndex('gift_codes', ['bot_id', 'request_key']);

    // —— When an agent's terms, and what is kept from their shop, were last changed: what a form open on them is held to ——
    $addColumn('users', 'agency_saved_at', static fn(Blueprint $table) => $table->timestamp('agency_saved_at')->nullable()->after('credit_limit'));
    $addColumn('bots', 'hidden_saved_at', static fn(Blueprint $table) => $table->timestamp('hidden_saved_at')->nullable()->after('suspension_reason'));

    // —— The gifts of days and traffic on their way to a panel. A development copy of 0.13.0 kept them among the main shop's
    // settings, where nothing reads them any more ——
    $createTable('kept_gifts', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->unsignedBigInteger('subscription_id');
        $table->string('kind', 8);
        $table->unsignedBigInteger('subject_id');
        $table->string('state', 8);
        $table->text('details');
        $table->timestamp('created_at')->nullable();
    });
    $addUnique('kept_gifts', ['subscription_id', 'kind', 'subject_id'], 'kept_gifts_unique');
    $addIndex('kept_gifts', ['kind', 'state', 'created_at']);
    $addForeignKey('kept_gifts', 'bot_id', 'bots', 'restrict');
    $db->table('settings')->where('key', 'like', 'gifts.sending.%')->delete();

    // —— The order a customer's purchases were paid in, which decides the first one. Those paid already get it from when
    // they were paid, in microseconds as a new one's is — of two in one second the smaller id was first, as until now —, and
    // their customer the largest of theirs, which their next one comes after though the server's clock is put back. One
    // cancelled is none of them: what was paid for it later went to the wallet. A batch of orders and its customers are
    // written together, so a run cut short leaves none between, and the next one's query passes over those that have theirs ——
    $addColumn('users', 'last_paid_turn', static fn(Blueprint $table) => $table->unsignedBigInteger('last_paid_turn')->nullable()->after('bought_elsewhere_at'));
    $addColumn('orders', 'paid_turn', static fn(Blueprint $table) => $table->unsignedBigInteger('paid_turn')->nullable()->after('support_note'));
    $cases = static fn(array $turns): string => 'CASE id' . implode('', array_map(static fn(int $id, int $turn): string => " WHEN {$id} THEN {$turn}", array_keys($turns), $turns)) . ' END';
    $firstPaid = $db->table('payments')->selectRaw('MIN(paid_at)')->whereColumn('payments.order_id', 'orders.id');
    $newest = (int) $db->table('orders')->max('id');
    $last = 0;
    do {
        $orders = $db->table('orders')->select(['id', 'user_id'])->selectSub($firstPaid, 'first_paid')
            ->whereIn('type', ['purchase', 'usage'])->where('status', '!=', 'cancelled')->whereNull('paid_turn')->where('id', '>', $last)->orderBy('id')->limit(500)->get();
        $turns = $latest = [];
        foreach ($orders as $order) {
            $last = (int) $order->id;
            if ($order->first_paid !== null) {
                $turns[$last] = (new DateTimeImmutable((string) $order->first_paid, new DateTimeZone('UTC')))->getTimestamp() * 1_000_000;
                $latest[(int) $order->user_id] = max($latest[(int) $order->user_id] ?? 0, $turns[$last]);
            }
        }
        if ($turns !== []) {
            $db->transaction(static function () use ($db, $cases, $turns, $latest): void {
                $db->table('orders')->whereIn('id', array_keys($turns))->whereNull('paid_turn')->update(['paid_turn' => $db->raw($cases($turns))]);
                $db->table('users')->whereIn('id', array_keys($latest))->whereRaw('COALESCE(last_paid_turn, 0) < ' . $cases($latest))->update(['last_paid_turn' => $db->raw($cases($latest))]);
            });
            $rest(intdiv($last * 100, $newest));
        }
    } while ($orders->isNotEmpty());

    // —— What a panel said as it last failed, kept before its server's own secrets were masked in it: emptied once, as the
    // next contact writes it again. The server reads as not asked since, not as one that answered and is down anew. Once is
    // while the column dropped last of all is there: an error kept since is masked, and the owner's to see (a restore of a
    // whole installation's older backup empties the file's own: Backups\Restorer) ——
    if ($schema->hasColumn('loyalty_tiers', 'sort')) {
        $db->table('servers')->whereNotNull('last_error')->update(['last_error' => null, 'last_checked_at' => null]);
        $db->table('migration_leftovers')->whereNotNull('last_error')->update(['last_error' => null]);
    }

    // —— A broadcast's customer claimed and not counted yet, and how many a worker died at: none so far ——
    $addColumn('broadcasts', 'sending_to', static fn(Blueprint $table) => $table->unsignedBigInteger('sending_to')->nullable()->after('last_user_id'));
    $addColumn('broadcasts', 'interrupted', static fn(Blueprint $table) => $table->unsignedInteger('interrupted')->default(0)->after('sending_to'));

    // —— The receipt pictures' fingerprints, which find one sent for two payments: kept from now on ——
    $addColumn('payments', 'receipt_digest', static fn(Blueprint $table) => $table->string('receipt_digest', 64)->nullable()->after('receipt_path'));
    $addIndex('payments', ['bot_id', 'receipt_digest']);

    // —— A grant's services, each named once wherever it moves, and how many a part reached on another server ——
    $createTable('grant_shares', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('grant_id')->constrained('grants')->cascadeOnDelete();
        $table->foreignId('grant_part_id')->constrained('grant_parts')->cascadeOnDelete();
        $table->unsignedBigInteger('subscription_id');
        $table->timestamp('reached_at')->nullable();
    });
    $addUnique('grant_shares', ['grant_id', 'subscription_id']);
    $addIndex('grant_shares', ['grant_part_id', 'reached_at', 'subscription_id'], 'grant_shares_next_index');
    $addForeignKey('grant_shares', 'grant_id', 'grants', 'cascade');
    $addForeignKey('grant_shares', 'grant_part_id', 'grant_parts', 'cascade');
    $addColumn('grant_parts', 'moved', static fn(Blueprint $table) => $table->unsignedInteger('moved')->default(0)->after('failed'));

    // —— The service a bulk move has in hand: none so far ——
    $addColumn('server_migrations', 'carrying', static fn(Blueprint $table) => $table->unsignedBigInteger('carrying')->nullable()->after('last_subscription_id'));

    // What is dropped goes last: 0.12.1's code writes it, and is what the shop runs again when a step above fails.
    // Each grant under way gets its services by its parts' cursors — those a cursor had come to as reached —, and the cursors
    // go. While they are there 0.12.1 may have worked by them since an earlier try: a part that try wrote is written anew
    // when its cursor has passed a service named as still to come, and what it named of a grant that ended since goes.
    $now = gmdate('Y-m-d H:i:s');
    $over = ['finished_at' => $now, 'waiting_reason' => null, 'lease_token' => null, 'leased_until' => null];
    $running = static fn(): QueryBuilder => $db->table('grant_parts')->where('status', 'running');
    if ($schema->hasColumn('grant_parts', 'last_subscription_id')) {
        $db->table('grant_shares')->whereNull('reached_at')->whereNotIn('grant_id', $running()->select('grant_id'))->delete();
        $parts = $db->table('grant_parts')->join('grants', 'grants.id', '=', 'grant_parts.grant_id')->whereIn('grant_id', $running()->select('grant_id'))
            ->orderBy('grant_parts.id')->get(['grant_parts.id', 'grant_id', 'server_id', 'grant_parts.status', 'last_subscription_id', 'audience', 'customer_group_id', 'upto_subscription_id']);
        foreach ($parts as $part) {
            $cursor = $part->status === 'running' ? $part->last_subscription_id : $part->upto_subscription_id;
            $named = static fn(): QueryBuilder => $db->table('grant_shares')->where('grant_part_id', $part->id);
            if ($named()->exists() && !$named()->whereNull('reached_at')->where('subscription_id', '<=', $cursor)->exists()) {
                continue;
            }
            // One an earlier try named under another of the grant's parts, and moved since, stays there.
            $services = $db->table('subscriptions')
                ->selectRaw('?, ?, id, CASE WHEN id <= ? THEN ? END', [$part->grant_id, $part->id, $cursor, $now])
                ->where('server_id', $part->server_id)->where('id', '<=', $part->upto_subscription_id)
                ->where('status', 'active')->where('is_test', false)->where('metered', false)
                ->whereNotIn('id', $db->table('grant_shares')->select('subscription_id')->where('grant_id', $part->grant_id));
            if ($part->audience === 'agents') {
                $services->whereIn('bot_id', $db->table('bots')->select('id')->where('id', '!=', 1)->whereIn('user_id', $db->table('users')->select('id')->whereNotNull('agency_level_id')));
            } elseif ($part->audience === 'group') {
                $services->whereIn('user_id', $db->table('customer_group_user')->select('user_id')->where('customer_group_id', $part->customer_group_id));
            }
            $db->transaction(static function () use ($db, $named, $services): void {
                $named()->delete();
                $db->table('grant_shares')->insertUsing(['grant_id', 'grant_part_id', 'subscription_id', 'reached_at'], $services);
            });
            $rest();
        }
        // One whose cursor had seen it through is over.
        $running()->whereNotIn('id', $db->table('grant_shares')->select('grant_part_id')->whereNull('reached_at'))->update(['status' => 'done'] + $over);
        $schema->table('grant_parts', static fn(Blueprint $table) => $table->dropColumn('last_subscription_id'));
    }
    // One in a backup made before 0.13.0 and restored: its cursor had no column to go into, so nobody can say who had their
    // days. It is stopped, never begun again. (0.12.1 made no part for a server with no services; one of 0.13.0's whose
    // services had moved as it was made counts none, and is finished by its next turn.)
    $running()->where('total', '>', 0)->whereNotIn('id', $db->table('grant_shares')->select('grant_part_id'))->update(['status' => 'cancelled'] + $over);

    // —— The keys a shop has lived without since its installation was cut short inside a table: until 0.13.0 the installer
    // took a table that was there for whole, though MySQL is sent each of its indexes and foreign keys after it. Every table
    // is held to schema.php — by columns; one a later version adds waits for its own upgrade — and given what it lacks. A
    // key its rows would break is left out, or the shop would stay closed: it is written down with how many rows stand in
    // its way (`upgrade.missing_keys` in the main shop's settings), for the owner to be told (Modules\Updates\MissingKeys).
    // One written down before and lacking still was told already ——
    $foreign = null;
    if ($db->getDriverName() === 'mysql') {
        // One question for all tables: Laravel's own, a table at a time, takes seconds each on a server with many databases.
        $foreign = [];
        foreach ($db->select('select table_name as t, column_name as c from information_schema.key_column_usage where table_schema = database() and referenced_table_name is not null') as $key) {
            $foreign[$key->t][] = [$key->c];
        }
    }
    $lacking = [];
    foreach ((require dirname(__DIR__) . '/schema.php')['tables'] as $table => $define) {
        if (!$schema->hasTable($table)) {
            continue;
        }
        $blueprint = new Blueprint($db, $table);
        $blueprint->create();
        $define($blueprint);
        // A key named on its column (`->unique()`) is no command until the table is compiled.
        foreach ($blueprint->getColumns() as $column) {
            foreach (['unique', 'index'] as $kind) {
                if ($column->get($kind) === true) {
                    $blueprint->{$kind}($column->get('name'));
                }
            }
        }
        $there = $schema->getColumnListing($table);
        $indexes = $schema->getIndexes($table);
        $has = [
            'index' => array_column($indexes, 'columns'),
            'unique' => array_column(array_filter($indexes, static fn(array $index): bool => $index['unique']), 'columns'),
            'foreign' => $foreign === null ? array_column($schema->getForeignKeys($table), 'columns') : ($foreign[$db->getTablePrefix() . $table] ?? []),
        ];
        foreach ($blueprint->getCommands() as $key) {
            $kind = $key->get('name');
            $columns = (array) $key->get('columns');
            if (!isset($has[$kind]) || in_array($columns, $has[$kind], true) || array_diff($columns, $there) !== [] || ($kind === 'foreign' && !$schema->hasTable($key->get('on')))) {
                continue;
            }
            $rows = 0;
            if ($kind === 'unique') {
                $twice = $db->table($table)->selectRaw('COUNT(*) AS many')->groupBy($columns)->havingRaw('COUNT(*) > 1');
                array_map(static fn(string $column): QueryBuilder => $twice->whereNotNull($column), $columns);
                $rows = (int) $db->query()->fromSub($twice, 'twice')->sum('many');
            } elseif ($kind === 'foreign') {
                $rows = $db->table($table)->whereNotNull($columns[0])->whereNotIn($columns[0], $db->table($key->get('on'))->select($key->get('references')))->count();
            }
            if ($rows === 0) {
                try {
                    $schema->table($table, static fn(Blueprint $add) => match ($kind) {
                        'index' => $add->index($columns, $key->get('index')),
                        'unique' => $add->unique($columns, $key->get('index')),
                        'foreign' => $add->foreign($columns, $key->get('index'))->references($key->get('references'))->on($key->get('on'))->onDelete($key->get('onDelete')),
                    });
                    $rest();

                    continue;
                } catch (PDOException) {
                    // The database refuses it for a reason of its own (a limit, a name taken): left out and told as well.
                }
            }
            $lacking[] = ['table' => $table, 'kind' => $kind, 'columns' => $columns, 'rows' => $rows];
        }
    }
    $mark = static fn(): QueryBuilder => $db->table('settings')->where('bot_id', 1)->where('key', 'upgrade.missing_keys');
    $names = static fn(array $keys): array => array_map(static fn(array $key): string => "{$key['table']} {$key['kind']} " . implode(',', $key['columns']), $keys);
    $told = json_decode((string) $mark()->value('value'), true);
    if ($lacking === []) {
        $mark()->delete();
    } elseif (!is_array($told) || $names($told['keys'] ?? []) !== $names($lacking)) {
        $db->table('settings')->updateOrInsert(['bot_id' => 1, 'key' => 'upgrade.missing_keys'], ['value' => json_encode(['keys' => $lacking, 'told' => false], JSON_THROW_ON_ERROR), 'updated_at' => $now]);
    }

    // The loyalty tiers' order, which nothing read (they go by `min_spent`). The very last step: while it is there the
    // database is from before 0.13.0 (the panels' errors above).
    if ($schema->hasColumn('loyalty_tiers', 'sort')) {
        $schema->table('loyalty_tiers', static fn(Blueprint $table) => $table->dropColumn('sort'));
    }
};
