<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Brings a 0.12.0 database to 0.12.1: «پنل سفارشی» reaches panels that sell fixed packages — a server's inbounds may be
 * a reseller's packages, each with its terms (`server_inbounds.package_*`, null on every other panel) — and servers may
 * hand over the username and password a customer signs in with (`subscriptions.credentials`, encrypted, null until
 * read). No row changes. See docs/Database.md for the rules an upgrade keeps.
 *
 * Every step adds a column only when the database lacks it, so a run that stopped half-way is simply run again.
 */
return static function (Builder $schema, Connection $db): void {
    $packages = [
        'package_bytes' => static fn(Blueprint $table) => $table->unsignedBigInteger('package_bytes')->nullable()->after('client_count'),
        'package_days' => static fn(Blueprint $table) => $table->unsignedInteger('package_days')->nullable()->after('package_bytes'),
        'package_ip_limit' => static fn(Blueprint $table) => $table->unsignedInteger('package_ip_limit')->nullable()->after('package_days'),
        'package_price' => static fn(Blueprint $table) => $table->string('package_price', 64)->nullable()->after('package_ip_limit'),
    ];
    foreach ($packages as $column => $add) {
        if (!$schema->hasColumn('server_inbounds', $column)) {
            $schema->table('server_inbounds', $add);
        }
    }

    if (!$schema->hasColumn('subscriptions', 'credentials')) {
        $schema->table('subscriptions', static fn(Blueprint $table) => $table->text('credentials')->nullable()->after('configs'));
    }
};
