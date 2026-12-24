<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Brings a 0.11.0 database to 0.11.1: «آموزش» — each shop's devices (`tutorial_platforms`), their guides
 * (`tutorial_guides`) and the guides' media (`tutorial_media`), every shop given the default devices with their guides —;
 * who may use a payment method (`payment_methods.min_account_days`, `payment_method_users`); and the share of an order a
 * prorated refund gave back (`orders.refunded_amount`) with what that refund reads: what a purchase or renewal delivered
 * (`orders.delivered_bytes`, `delivered_hours`), what a count a reset-traffic renewal ended had used
 * (`orders.used_before_bytes`), and of the service the traffic its count used before the panel's counters last started
 * afresh (`prior_used_bytes`), when it last changed hands (`owner_since`) and when an order last brought it back after it
 * ended (`counted_from`, `counted_used_bytes`). See docs/Database.md for the rules an upgrade keeps.
 *
 * The defaults: the run that makes `tutorial_platforms` first leaves a mark in `settings` (`upgrade.tutorial_defaults`),
 * and while it is there each shop with no device gets them, in one transaction; the mark goes after the last shop. So a
 * run stopped anywhere gives the shops left theirs when run again, and a later run — a restore of an older backup runs
 * every upgrade since — finds no mark: a shop that emptied its «آموزش» keeps it empty.
 *
 * What 0.11.0 did not keep is filled in on every run, only where still unknown and only for what is from before — a
 * restored shop's rows beside shops long past this —, by a few statements over all the rows:
 * - what a purchase or renewal delivered: a service the customer built its own gigabytes and days, a renewal that
 *   started nothing afresh its own `given_*`, any other its plan's — only while the plan was not changed after the order
 *   was delivered (`plans.updated_at`); else it stays unknown, and a prorated refund reads it off the plan;
 * - `prior_used_bytes`, while 0: what the orders since the count began delivered beyond its quota, where all of their
 *   traffic is known (free traffic given before a move is kept nowhere: taken as none). Only in the shops marked for it
 *   (`upgrade.prior_used` in their `settings`) until it is done: every shop while the last column is not made yet, else
 *   one with an order whose delivery this run fills in. In any other a quota below what was delivered is one support
 *   lowered since;
 * - `counted_from`: the latest standing order that brought it back after its time ran out — a renewal that started its
 *   term afresh by any method but «ریست زمان» (not a term ended or first given by the package), or extra days that did
 *   (one brought back from used-up traffic, or by «ریست زمان», is not told apart) — and, in the same statement, when that
 *   order is a renewal that carried the traffic count on, what the count had used by then (`counted_used_bytes`): its
 *   seeded `prior_used_bytes`, as the renewal's delivery writes both; else it stays 0. A renewal whose hours are known
 *   was delivered since, and wrote both itself if it brought the service back: so the hours are filled in after;
 * - `owner_since`: the notice of its last transfer to its owner (`notifications`, kept 180 days), else the last order of
 *   it another customer made.
 *
 * Every step adds one table, column, index or foreign key, only when the database lacks it, so a run that stopped
 * half-way is simply run again: each table is made as schema.php makes it, then each of its indexes and keys is added
 * again if MySQL had not got to it (as 0.9.0.php does).
 */
return static function (Builder $schema, Connection $db): void {
    $marker = 'upgrade.tutorial_defaults';
    $seeding = 'upgrade.prior_used';
    $wrap = static fn(string $column): string => $db->getQueryGrammar()->wrap($column);

    $createTable = static function (string $table, Closure $columns) use ($schema): void {
        if (!$schema->hasTable($table)) {
            $schema->create($table, $columns);
        }
    };

    /**
     * @param list<string> $columns
     * @param string|null $name As schema.php names it; null for Laravel's usual name
     */
    $addIndex = static function (string $table, array $columns, bool $unique = false, ?string $name = null) use ($schema): void {
        if (!$schema->hasIndex($table, $columns, $unique ? 'unique' : null)) {
            $schema->table($table, static fn(Blueprint $blueprint) => $unique ? $blueprint->unique($columns, $name) : $blueprint->index($columns, $name));
        }
    };

    // `$onDelete` as schema.php's restrictOnDelete() and cascadeOnDelete() write it; the key gets Laravel's usual name.
    $addForeignKey = static function (string $table, string $column, string $references, string $onDelete) use ($schema): void {
        foreach ($schema->getForeignKeys($table) as $key) {
            if ($key['columns'] === [$column]) {
                return;
            }
        }
        $schema->table($table, static fn(Blueprint $blueprint) => $blueprint->foreign($column)->references('id')->on($references)->onDelete($onDelete));
    };

    // An update only when a row needs it: a run again writes nothing.
    /** @param array<string, mixed> $values */
    $fill = static function (Query $rows, array $values): void {
        if ((clone $rows)->exists()) {
            $rows->update($values);
        }
    };

    // —— «آموزش»: the mark first (see above), then the tables ——
    if (!$schema->hasTable('tutorial_platforms') && !$db->table('settings')->where('key', $marker)->exists()) {
        $main = $db->table('bots')->min('id');
        if ($main !== null) {
            $db->table('settings')->insert(['bot_id' => (int) $main, 'key' => $marker, 'value' => 'true', 'updated_at' => gmdate('Y-m-d H:i:s')]);
        }
    }

    $createTable('tutorial_platforms', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->string('name', 64);
        $table->string('emoji_id', 20)->nullable();
        $table->string('kind', 16)->default('other');
        $table->text('note')->nullable();
        $table->boolean('is_active')->default(true);
        $table->integer('sort')->default(0);
        $table->timestamps();

        $table->unique(['bot_id', 'name']);
        $table->index(['bot_id', 'is_active', 'sort']);
    });

    $createTable('tutorial_guides', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->foreignId('platform_id')->constrained('tutorial_platforms')->cascadeOnDelete();
        $table->string('title', 64);
        $table->string('emoji_id', 20)->nullable();
        $table->text('body')->nullable();
        $table->json('links')->nullable();
        $table->string('import_url', 512)->nullable();
        $table->boolean('featured')->default(false);
        $table->boolean('is_active')->default(true);
        $table->integer('sort')->default(0);
        $table->timestamps();

        $table->unique(['platform_id', 'title']);
        $table->index(['bot_id', 'platform_id', 'is_active', 'sort'], 'tutorial_guides_list_index');
    });

    $createTable('tutorial_media', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->foreignId('guide_id')->constrained('tutorial_guides')->cascadeOnDelete();
        $table->string('kind', 16);
        $table->string('path', 255)->nullable();
        $table->string('file_name', 128)->nullable();
        $table->string('mime', 96)->nullable();
        $table->unsignedBigInteger('size')->nullable();
        $table->string('telegram_file_id', 255)->nullable();
        $table->string('telegram_bot', 32)->nullable();
        $table->string('url', 512)->nullable();
        $table->string('label', 64)->nullable();
        $table->text('caption')->nullable();
        $table->integer('sort')->default(0);
        $table->timestamps();

        $table->index(['bot_id', 'guide_id', 'sort']);
    });

    // MySQL makes a table, then each of its indexes and keys, as statements of their own: a run that stopped between them
    // is completed here — every index, then every foreign key, each added only while it is missing.
    $addIndex('tutorial_platforms', ['bot_id', 'name'], unique: true);
    $addIndex('tutorial_platforms', ['bot_id', 'is_active', 'sort']);
    $addIndex('tutorial_guides', ['platform_id', 'title'], unique: true);
    $addIndex('tutorial_guides', ['bot_id', 'platform_id', 'is_active', 'sort'], name: 'tutorial_guides_list_index');
    $addIndex('tutorial_media', ['bot_id', 'guide_id', 'sort']);
    $addForeignKey('tutorial_platforms', 'bot_id', 'bots', 'restrict');
    $addForeignKey('tutorial_guides', 'bot_id', 'bots', 'restrict');
    $addForeignKey('tutorial_guides', 'platform_id', 'tutorial_platforms', 'cascade');
    $addForeignKey('tutorial_media', 'bot_id', 'bots', 'restrict');
    $addForeignKey('tutorial_media', 'guide_id', 'tutorial_guides', 'cascade');

    // —— The defaults, while the mark is there: this release's copy of Tutorials\Support\Defaults (UpgradesTest holds the two equal) ——
    if ($db->table('settings')->where('key', $marker)->exists()) {
        $steps = static function (string ...$steps): string {
            $lines = [];
            foreach (array_values($steps) as $index => $step) {
                $lines[] = strtr((string) ($index + 1), ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']) . '. ' . $step;
            }

            return implode("\n", $lines);
        };
        $copyLink = 'در «سرویس‌های من» سرویس خود را باز کنید و لینک اشتراک آن را کپی کنید.';
        $happConnect = 'یک سرور را انتخاب کنید و دکمه بزرگ اتصال را بزنید؛ بار اول اجازه افزودن VPN را بدهید.';
        $v2rayNg = [
            'title' => 'v2rayNG',
            'body' => $steps(
                'برنامه v2rayNG را از Google Play یا صفحه GitHub آن نصب کنید.',
                $copyLink,
                'در v2rayNG از منوی کناری «گروه اشتراک» (Subscription group setting) را باز کنید، با + یک گروه بسازید، لینک را در قسمت URL بگذارید و ذخیره کنید.',
                'در صفحه اصلی برنامه از منوی سه‌نقطه بالا «به‌روزرسانی اشتراک» (Update subscription) را بزنید تا سرورها بیایند.',
                'یک سرور را انتخاب کنید و دکمه گرد پایین صفحه را بزنید؛ درخواست اتصال VPN اندروید را تایید کنید.',
            ),
            'links' => [
                ['label' => 'Google Play', 'url' => 'https://play.google.com/store/apps/details?id=com.v2ray.ang'],
                ['label' => 'GitHub', 'url' => 'https://github.com/2dust/v2rayNG/releases'],
            ],
            'import_url' => 'v2rayng://install-sub?url={link_encoded}#{name}',
            'featured' => true,
        ];
        $happ = static fn(string $install, string $connect): array => [
            'title' => 'Happ',
            'body' => $steps($install, $copyLink, 'در Happ دکمه + بالای صفحه را بزنید و افزودن از کلیپ‌بورد (From clipboard) را انتخاب کنید.', $connect),
            'links' => null,
            'import_url' => 'happ://add/{link}',
            'featured' => false,
        ];
        $hiddify = [
            'title' => 'Hiddify',
            'body' => $steps('برنامه Hiddify را نصب کنید.', $copyLink, 'در Hiddify دکمه «پروفایل جدید» را بزنید و «افزودن از کلیپ‌بورد» را انتخاب کنید.', 'دکمه بزرگ اتصال را بزنید؛ بار اول اجازه افزودن VPN را بدهید.'),
            'links' => null,
            'import_url' => 'hiddify://import/{link}#{name}',
            'featured' => false,
        ];
        $streisand = [
            'title' => 'Streisand',
            'body' => $steps(
                'برنامه Streisand را از App Store نصب کنید.',
                $copyLink,
                'در Streisand دکمه + بالای صفحه را بزنید و افزودن از کلیپ‌بورد را انتخاب کنید.',
                'یک سرور را انتخاب کنید و کلید اتصال را روشن کنید؛ بار اول اجازه افزودن VPN را بدهید.',
            ),
            'links' => null,
            'import_url' => 'streisand://import/{link}#{name}',
            'featured' => true,
        ];
        $v2rayN = [
            'title' => 'v2rayN',
            'body' => $steps(
                'آخرین نسخه v2rayN برای ویندوز را از صفحه GitHub آن دانلود کنید، فایل را از حالت فشرده خارج کنید و v2rayN را باز کنید.',
                $copyLink,
                'در v2rayN از منوی «گروه اشتراک» (Subscription group) گزینه «تنظیمات گروه اشتراک» را باز کنید، «افزودن» را بزنید، لینک را در قسمت URL بگذارید و تایید کنید.',
                'از همان منو «به‌روزرسانی اشتراک» (Update subscription) را بزنید تا سرورها بیایند.',
                'یک سرور را انتخاب کنید و Enter را بزنید تا سرور فعال شود؛ بعد پایین پنجره «پراکسی سیستم» را روی Set system proxy بگذارید.',
            ),
            'links' => [['label' => 'GitHub', 'url' => 'https://github.com/2dust/v2rayN/releases']],
            'import_url' => null,
            'featured' => true,
        ];
        $defaults = [
            ['name' => '🤖 اندروید', 'kind' => 'android', 'guides' => [$v2rayNg, $happ('برنامه Happ را از Google Play نصب کنید.', $happConnect), $hiddify]],
            ['name' => '🍏 آیفون و آیپد', 'kind' => 'ios', 'guides' => [$streisand, $happ('برنامه Happ را از App Store نصب کنید.', $happConnect), $hiddify]],
            ['name' => '💻 ویندوز', 'kind' => 'windows', 'guides' => [$v2rayN, $happ('نسخه ویندوز برنامه Happ را نصب کنید.', 'یک سرور را انتخاب کنید و دکمه بزرگ اتصال را بزنید.'), $hiddify]],
            ['name' => '🍎 مک', 'kind' => 'macos', 'guides' => [$streisand, $happ('نسخه مک برنامه Happ را نصب کنید.', $happConnect), $hiddify]],
        ];

        // Every shop — the main one and each agent's — gets them all, switched on, in this order (one with a device already, none).
        foreach ($db->table('bots')->orderBy('id')->pluck('id') as $bot) {
            if ($db->table('tutorial_platforms')->where('bot_id', $bot)->exists()) {
                continue;
            }
            $db->transaction(static function () use ($db, $bot, $defaults): void {
                $now = gmdate('Y-m-d H:i:s');
                foreach ($defaults as $position => $platform) {
                    $id = $db->table('tutorial_platforms')->insertGetId([
                        'bot_id' => $bot, 'name' => $platform['name'], 'emoji_id' => null, 'kind' => $platform['kind'], 'note' => null,
                        'is_active' => true, 'sort' => $position + 1, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    foreach ($platform['guides'] as $place => $guide) {
                        $db->table('tutorial_guides')->insert([
                            'bot_id' => $bot, 'platform_id' => $id, 'title' => $guide['title'], 'emoji_id' => null, 'body' => $guide['body'],
                            'links' => $guide['links'] === null ? null : json_encode($guide['links'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                            'import_url' => $guide['import_url'], 'featured' => $guide['featured'], 'is_active' => true, 'sort' => $place + 1,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                    }
                }
            });
        }
        $db->table('settings')->where('key', $marker)->delete();
    }

    // —— Who may use a payment method, and a prorated refund's mark on its orders ——
    if (!$schema->hasColumn('payment_methods', 'min_account_days')) {
        $schema->table('payment_methods', static function (Blueprint $table): void {
            $table->unsignedSmallInteger('min_account_days')->nullable();
        });
    }
    $createTable('payment_method_users', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->foreignId('payment_method_id')->constrained('payment_methods')->cascadeOnDelete();
        $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
        $table->string('rule', 8);
        $table->string('note', 255)->nullable();
        $table->string('created_by', 64)->nullable();
        $table->timestamps();

        $table->unique(['payment_method_id', 'user_id'], 'payment_method_users_method_user_unique');
        $table->index(['bot_id', 'user_id']);
    });
    $addIndex('payment_method_users', ['payment_method_id', 'user_id'], unique: true, name: 'payment_method_users_method_user_unique');
    $addIndex('payment_method_users', ['bot_id', 'user_id']);
    $addForeignKey('payment_method_users', 'bot_id', 'bots', 'restrict');
    $addForeignKey('payment_method_users', 'payment_method_id', 'payment_methods', 'cascade');
    $addForeignKey('payment_method_users', 'user_id', 'users', 'cascade');
    if (!$schema->hasColumn('orders', 'refunded_amount')) {
        $schema->table('orders', static function (Blueprint $table): void {
            $table->decimal('refunded_amount', 14, 2)->nullable();
        });
    }
    // The shops whose services' `prior_used_bytes` is to be seeded, marked before anything that tells them is written.
    $mark = static function (Query $shops) use ($db, $seeding): void {
        foreach ($shops->pluck('id') as $bot) {
            if (!$db->table('settings')->where('bot_id', $bot)->where('key', $seeding)->exists()) {
                $db->table('settings')->insert(['bot_id' => $bot, 'key' => $seeding, 'value' => 'true', 'updated_at' => gmdate('Y-m-d H:i:s')]);
            }
        }
    };
    if (!$schema->hasColumn('subscriptions', 'counted_used_bytes')) {
        $mark($db->table('bots'));
    }
    // What a prorated refund reads (see above).
    $columns = [
        'delivered_bytes' => 'orders', 'delivered_hours' => 'orders', 'used_before_bytes' => 'orders', 'prior_used_bytes' => 'subscriptions',
        'owner_since' => 'subscriptions', 'counted_from' => 'subscriptions', 'counted_used_bytes' => 'subscriptions',
    ];
    foreach ($columns as $column => $table) {
        if (!$schema->hasColumn($table, $column)) {
            $schema->table($table, static function (Blueprint $blueprint) use ($column): void {
                match ($column) {
                    'delivered_bytes', 'used_before_bytes' => $blueprint->unsignedBigInteger($column)->nullable(),
                    'delivered_hours' => $blueprint->unsignedInteger('delivered_hours')->nullable(),
                    'prior_used_bytes', 'counted_used_bytes' => $blueprint->unsignedBigInteger($column)->default(0),
                    'owner_since', 'counted_from' => $blueprint->timestamp($column)->nullable(),
                };
            });
        }
    }

    // —— What 0.11.0 did not keep (see above): each rule fills only what is still unknown, so the order of the rules is
    // their precedence — a built service's, then a renewal's own, then the plan's ——
    $unknown = static fn(string $column): Query => $db->table('orders')->whereIn('type', ['purchase', 'renewal'])->where('status', 'fulfilled')->whereNull($column);
    $built = static fn(Query $orders): Query => $orders->whereNull('plan_id')->where(static fn(Query $own) => $own->whereNotNull('traffic_bytes')->orWhereNotNull('days'));
    // Its plan, not changed since the order was delivered (its `fulfilled_at`, or when it was made).
    $plan = static fn(Query $plans): Query => $plans->from('plans')->whereColumn('plans.id', 'orders.plan_id')->whereNotNull('plans.updated_at')
        ->whereRaw($wrap('plans.updated_at') . ' <= coalesce(' . $wrap('orders.fulfilled_at') . ', ' . $wrap('orders.created_at') . ')');
    // The traffic first (the hours last of all: see above).
    $traffic = [
        [$built($unknown('delivered_bytes')), $db->raw('coalesce(' . $wrap('traffic_bytes') . ', 0)')],
        [$unknown('delivered_bytes')->where('type', 'renewal')->where('reset_traffic', false)->whereNotNull('given_bytes'), $db->raw('case when ' . $wrap('given_bytes') . ' < 0 then 0 else ' . $wrap('given_bytes') . ' end')],
        [$unknown('delivered_bytes')->whereExists($plan), $plan($db->query())->selectRaw('round(' . $wrap('plans.traffic_gb') . ' * 1073741824)')],
    ];
    foreach ($traffic as [$orders]) {
        $mark((clone $orders)->distinct()->select('bot_id as id'));
    }
    foreach ($traffic as [$orders, $bytes]) {
        $fill($orders, ['delivered_bytes' => $bytes]);
    }

    // What the services' counts used before their panel's counters last started afresh, while 0: in the order the orders
    // were delivered, a reset-traffic renewal starting the count afresh; one statement for each 500 services.
    $db->table('subscriptions')
        ->whereIn('bot_id', $db->table('settings')->select('bot_id')->where('key', $seeding))
        ->where('traffic_limit_bytes', '>', 0)
        ->where('prior_used_bytes', 0)
        ->select(['id', 'traffic_limit_bytes'])
        ->chunkById(500, static function ($services) use ($db, $wrap): void {
            $orders = $db->table('orders')
                ->whereIn('subscription_id', $services->pluck('id')->all())
                ->whereIn('type', ['purchase', 'renewal', 'extra_traffic'])
                ->where('status', 'fulfilled')
                ->whereNull('taken_back_at')
                ->get(['id', 'subscription_id', 'type', 'reset_traffic', 'delivered_bytes', 'traffic_bytes', 'fulfilled_at', 'created_at'])
                ->groupBy('subscription_id');
            $seeds = [];
            foreach ($services as $service) {
                $list = $orders->get($service->id)?->all() ?? [];
                usort($list, static fn(object $a, object $b): int => [(string) ($a->fulfilled_at ?? $a->created_at), (int) $a->id] <=> [(string) ($b->fulfilled_at ?? $b->created_at), (int) $b->id]);
                $delivered = 0;
                foreach ($list as $order) {
                    $bytes = $order->type === 'extra_traffic' ? $order->traffic_bytes : $order->delivered_bytes;
                    if ($bytes === null) {
                        continue 2;
                    }
                    $delivered = ((bool) $order->reset_traffic ? 0 : $delivered) + (int) $bytes;
                }
                if ($delivered > (int) $service->traffic_limit_bytes) {
                    $seeds[(int) $service->id] = $delivered - (int) $service->traffic_limit_bytes;
                }
            }
            if ($seeds !== []) {
                $cases = implode(' ', array_map(static fn(int $id, int $prior): string => "when {$id} then {$prior}", array_keys($seeds), $seeds));
                $db->table('subscriptions')->whereIn('id', array_keys($seeds))->where('prior_used_bytes', 0)
                    ->update(['prior_used_bytes' => $db->raw('case ' . $wrap('id') . " {$cases} else " . $wrap('prior_used_bytes') . ' end')]);
            }
        });
    if ($db->table('settings')->where('key', $seeding)->exists()) {
        $db->table('settings')->where('key', $seeding)->delete();
    }

    // The latest standing order that brought it back after its time ran out (ServiceTerms: `reset_term` on a renewal by any
    // method but reset_time, of a package with a term, to a service that had one; or on extra days) — when it was
    // delivered, as RefundQuotes reads it.
    $revived = static fn(Query $orders): Query => $orders->from('orders')
        ->whereColumn('orders.subscription_id', 'subscriptions.id')
        ->where('orders.status', 'fulfilled')
        ->whereNull('orders.taken_back_at')
        ->where('orders.reset_term', true)
        ->where('orders.given_hours', '>', 0)
        ->where('orders.gave_term', false)
        ->where(static fn(Query $dated) => $dated->whereNotNull('orders.fulfilled_at')->orWhereNotNull('orders.created_at'))
        ->where(static fn(Query $kind) => $kind->where('orders.type', 'extra_time')->orWhere(static fn(Query $renewal) => $renewal
            ->where('orders.type', 'renewal')
            ->where(static fn(Query $method) => $method->whereNull('orders.renewal_method')->orWhere('orders.renewal_method', '!=', 'reset_time'))));
    // A renewal that carried the count on (`reset_traffic` false) started the panel's counters afresh with what was left,
    // so what the count had used then is what it used before them (`prior_used_bytes`, seeded above): ProvisioningService's
    // revived() and priorUsed() write the two alike. Only with the `counted_from` this statement fills, never one known.
    $latest = static fn(Query $orders): Query => $orders->selectRaw('max(coalesce(' . $wrap('orders.fulfilled_at') . ', ' . $wrap('orders.created_at') . '))');
    $carried = $latest($revived($db->query()))->where('orders.type', 'renewal')->where('orders.reset_traffic', false);
    $last = $latest($revived($db->query()));
    // …one from before among them.
    $before = static fn(Query $orders): Query => $revived($orders)->where(static fn(Query $kind) => $kind->where('orders.type', 'extra_time')->orWhereNull('orders.delivered_hours'));
    $fill($db->table('subscriptions')->whereNull('counted_from')->whereExists($before), [
        'counted_from' => $latest($revived($db->query())),
        'counted_used_bytes' => $db->query()->selectRaw(
            'case when ' . $wrap('subscriptions.counted_used_bytes') . ' = 0 and (' . $carried->toSql() . ') = (' . $last->toSql() . ') then '
            . $wrap('subscriptions.prior_used_bytes') . ' else ' . $wrap('subscriptions.counted_used_bytes') . ' end',
            [...$carried->getBindings(), ...$last->getBindings()],
        ),
    ]);

    // The hours each order delivered, by the same rules.
    $fill($built($unknown('delivered_hours')), ['delivered_hours' => $db->raw('coalesce(' . $wrap('days') . ', 0) * 24')]);
    $fill($unknown('delivered_hours')->where('type', 'renewal')->where('reset_term', false)->whereNotNull('given_hours'), ['delivered_hours' => $db->raw('case when ' . $wrap('given_hours') . ' < 0 then 0 else ' . $wrap('given_hours') . ' end')]);
    $fill($unknown('delivered_hours')->whereExists($plan), ['delivered_hours' => $plan($db->query())->select('plans.duration_hours')]);

    // When it last changed hands: the notice of its last transfer to its owner, else the last order of it another made.
    $received = static fn(Query $notices): Query => $notices->from('notifications')
        ->whereColumn('notifications.user_id', 'subscriptions.user_id')
        ->where('notifications.type', 'service_received')
        ->where('notifications.subject_type', 'subscription')
        ->whereColumn('notifications.subject_id', 'subscriptions.id')
        ->whereNotNull('notifications.created_at');
    $fill($db->table('subscriptions')->whereNull('owner_since')->whereExists($received), ['owner_since' => $received($db->query())->selectRaw('max(' . $wrap('notifications.created_at') . ')')]);
    $others = static fn(Query $orders): Query => $orders->from('orders')
        ->whereColumn('orders.subscription_id', 'subscriptions.id')
        ->whereColumn('orders.user_id', '!=', 'subscriptions.user_id')
        ->whereNotNull('orders.created_at');
    $fill($db->table('subscriptions')->whereNull('owner_since')->whereExists($others), ['owner_since' => $others($db->query())->selectRaw('max(' . $wrap('orders.created_at') . ')')]);
};
