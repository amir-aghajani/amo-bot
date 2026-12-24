<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Brings a 0.11.5 database to 0.12.0: a service may be delivered as its config links («تحویل سرویس», a server's
 * `meta.delivery` — no column), so its subscription link may be missing (`subscriptions.subscription_url` nullable: a
 * server delivering configs whose panel serves no link) and its configs are kept as last read (`subscriptions.configs`,
 * null until read — no service changes). «ساعت گزارش روزانه» and «ساعت قرعه‌کشی» take any minute now, under new field
 * names, so a panel favorite of either follows its field. See docs/Database.md for the rules an upgrade keeps.
 *
 * Every step changes one column only when the database lacks the change, and a favorite only while it has the old name,
 * so a run that stopped half-way is simply run again.
 */
return static function (Builder $schema, Connection $db): void {
    foreach ($schema->getColumns('subscriptions') as $column) {
        if ($column['name'] === 'subscription_url' && $column['nullable'] !== true) {
            $schema->table('subscriptions', static fn(Blueprint $table) => $table->string('subscription_url', 500)->nullable()->change());
        }
    }

    if (!$schema->hasColumn('subscriptions', 'configs')) {
        $schema->table('subscriptions', static fn(Blueprint $table) => $table->json('configs')->nullable()->after('subscription_url'));
    }

    // —— The settings search's favorites (`panel.favorites`, Admin\Services\PanelPreferences: each user's list, kept with
    // their shop) name a setting by its field (`setting:<page>#<field>`): daily_report_hour is daily_report_time now, and
    // lottery_hour lottery_time. Each list keeps its order; a setting it held under both names is held once. ——
    foreach ($db->table('settings')->where('key', 'panel.favorites')->get(['id', 'value']) as $row) {
        $favorites = is_string($row->value) ? json_decode($row->value, true) : null;
        if (!is_array($favorites) || !array_is_list($favorites)) {
            continue;
        }
        $renamed = array_values(array_unique(array_map(
            static fn(mixed $id): mixed => is_string($id) ? (string) preg_replace('/#(daily_report|lottery)_hour\z/', '#$1_time', $id) : $id,
            $favorites,
        ), SORT_REGULAR));
        if ($renamed !== $favorites) {
            $db->table('settings')->where('id', $row->id)->update([
                'value' => json_encode($renamed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }
};
