<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Brings a 0.15.0 database to 0.15.1: a server's new purchases and its renewals may be closed, and its services frozen —
 * switched off on their panel, the time and traffic left of each kept (Subscriptions\Services\ServerFreezes). Columns
 * and one index, the columns empty or off: no server is closed, no service frozen, and no row changes. See
 * docs/Database.md for the rules an upgrade keeps.
 *
 * Every step is taken only when the database lacks what it adds, so a run that stopped half-way is simply run again. The
 * services' come last: `subscriptions.freeze_tried_at`, by which Core\Database\DatabaseVersion knows this version, last
 * of all.
 */
return static function (Builder $schema, Connection $db, ?Closure $rest = null): void {
    $rest ??= static function (): void {};

    $tables = [
        'servers' => [
            'sales_closed_at' => static fn(Blueprint $table) => $table->timestamp('sales_closed_at')->nullable()->after('test_on_hold'),
            'renewals_closed_at' => static fn(Blueprint $table) => $table->timestamp('renewals_closed_at')->nullable()->after('sales_closed_at'),
            'renewals_opened_at' => static fn(Blueprint $table) => $table->timestamp('renewals_opened_at')->nullable()->after('renewals_closed_at'),
            'frozen_at' => static fn(Blueprint $table) => $table->timestamp('frozen_at')->nullable()->after('renewals_opened_at'),
            'freeze_reason' => static fn(Blueprint $table) => $table->string('freeze_reason', 300)->nullable()->after('frozen_at'),
            'freeze_notify' => static fn(Blueprint $table) => $table->boolean('freeze_notify')->default(false)->after('freeze_reason'),
            'freeze_failure' => static fn(Blueprint $table) => $table->string('freeze_failure', 500)->nullable()->after('freeze_notify'),
        ],
        'subscriptions' => [
            'frozen_at' => static fn(Blueprint $table) => $table->timestamp('frozen_at')->nullable()->after('moving'),
            'frozen_off' => static fn(Blueprint $table) => $table->boolean('frozen_off')->default(false)->after('frozen_at'),
            'freezes' => static fn(Blueprint $table) => $table->text('freezes')->nullable()->after('frozen_off'),
            'freeze_told_at' => static fn(Blueprint $table) => $table->timestamp('freeze_told_at')->nullable()->after('freezes'),
        ],
    ];
    foreach ($tables as $name => $columns) {
        foreach ($columns as $column => $add) {
            if (!$schema->hasColumn($name, $column)) {
                $schema->table($name, $add);
                $rest();
            }
        }
    }
    if (!$schema->hasIndex('subscriptions', ['freeze_told_at'])) {
        $schema->table('subscriptions', static fn(Blueprint $table) => $table->index('freeze_told_at'));
        $rest();
    }
    if (!$schema->hasColumn('subscriptions', 'freeze_tried_at')) {
        $schema->table('subscriptions', static fn(Blueprint $table) => $table->timestamp('freeze_tried_at')->nullable()->after('freeze_told_at'));
        $rest();
    }
};
