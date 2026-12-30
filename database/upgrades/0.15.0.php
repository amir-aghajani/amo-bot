<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Brings a 0.14.0 database (whose tables are 0.13.0's) to 0.15.0: payments made straight on a blockchain — the wallets the
 * shop watches (`chain_wallets`), the transfers that came to them (`chain_transfers`) and the amount each payment asks
 * there (`chain_asks`). Three new, empty tables; no row changes. An address and a transaction's id are `binary`, compared by
 * their bytes: MySQL compares text whatever its case, which on TON tells two wallets apart. See docs/Database.md for the
 * rules an upgrade keeps.
 *
 * Every step adds one table, index, foreign key or column, only when the database lacks it, so a run that stopped half-way
 * is simply run again. One table after another, each finished before the next is made: its columns alone, then its
 * indexes, then its foreign key — the indexes first, or MySQL would give the key an index of its own. The last step of all
 * is `chain_asks.looked`, by which Core\Database\DatabaseVersion knows this version: read off the tables alone, a run cut
 * before it is one still to be made — so whatever is read as this version has every unique key that a transfer, or an
 * amount, is one payment's by.
 */
return static function (Builder $schema, Connection $db, ?Closure $rest = null): void {
    $rest ??= static function (): void {};

    $tables = [
        'chain_wallets' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('network', 16);
            $table->string('coin', 8);
            $table->binary('address', 128);
            $table->binary('account', 128);
            $table->string('cursor', 64);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('read_to')->nullable();
            $table->timestamp('gap_until')->nullable();
            $table->unsignedInteger('failures')->default(0);
            $table->timestamp('failing_from')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('lease_token', 32)->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->timestamps();
        },
        'chain_transfers' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('wallet_id');
            $table->binary('transaction', 80);
            $table->string('units', 78);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamp('made_at')->nullable();
            $table->string('memo', 16)->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('held_payment_id')->nullable();
        },
        'chain_asks' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('wallet_id');
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('bot_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('asked', 78);
            $table->string('units', 78);
            $table->unsignedSmallInteger('tail');
            $table->string('memo', 16)->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('until')->nullable();
        },
    ];
    $uniques = [
        'chain_wallets' => [[['network', 'coin', 'address']]],
        'chain_transfers' => [[['wallet_id', 'transaction', 'units', 'position'], 'chain_transfers_once_unique']],
        'chain_asks' => [[['wallet_id', 'payment_id', 'asked']], [['wallet_id', 'units']], [['wallet_id', 'tail']], [['wallet_id', 'memo']]],
    ];
    $indexes = [
        'chain_wallets' => [],
        'chain_transfers' => [[['wallet_id', 'units', 'made_at']], [['wallet_id', 'memo']], [['wallet_id', 'payment_id', 'made_at'], 'chain_transfers_unpaid_index']],
        'chain_asks' => [[['wallet_id', 'until']]],
    ];
    foreach ($tables as $name => $define) {
        if (!$schema->hasTable($name)) {
            $schema->create($name, $define);
            $rest();
        }
        foreach ($uniques[$name] as $unique) {
            if (!$schema->hasIndex($name, $unique[0], 'unique')) {
                $schema->table($name, static fn(Blueprint $table) => $table->unique($unique[0], $unique[1] ?? null));
                $rest();
            }
        }
        foreach ($indexes[$name] as $index) {
            if (!$schema->hasIndex($name, $index[0])) {
                $schema->table($name, static fn(Blueprint $table) => $table->index($index[0], $index[1] ?? null));
                $rest();
            }
        }
        if ($name !== 'chain_wallets' && !in_array(['wallet_id'], array_column($schema->getForeignKeys($name), 'columns'), true)) {
            $schema->table($name, static fn(Blueprint $table) => $table->foreign('wallet_id')->references('id')->on('chain_wallets')->restrictOnDelete());
            $rest();
        }
    }

    if (!$schema->hasColumn('chain_asks', 'looked')) {
        $schema->table('chain_asks', static fn(Blueprint $table) => $table->json('looked')->nullable());
        $rest();
    }
};
