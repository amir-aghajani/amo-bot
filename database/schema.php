<?php

declare(strict_types=1);

use App\Modules\Payments\Drivers\Outside\OutsideGateway;
use App\Modules\Payments\Drivers\Wallet\WalletGateway;
use App\Modules\Tutorials\Support\Defaults;
use Illuminate\Database\Schema\Blueprint;

/*
 * Every table, in the order they are made (a foreign key only points at a table above it), and the rows a new shop
 * starts with — what a fresh install makes (Core\Database\Schema). A change here ships with the same change in
 * database/upgrades/<version>.php for installed shops; `php bin/console db:rebuild` follows it on a developer's
 * database. See docs/Database.md.
 */
return [
    'tables' => [
        /*
         * `change_versions` — the panels' live view (Core\Database\ChangeFeed): a version per area of the shop, bumped
         * when a write to one of its tables commits — the installation's (`users`), a shop's (`users.3`) and every
         * shop's (`users.*`). First: the rows a new shop starts with are counted as they are written.
         */
        'change_versions' => static function (Blueprint $table): void {
            $table->string('area', 32)->primary();
            $table->unsignedBigInteger('version')->default(0);
        },

        /*
         * The bots, each with a shop of its own: #1 is the main bot (its token and @username live in config.php), the
         * others agents' («نماینده»). A shop's rows carry `bot_id` (Bots\CurrentBot); servers, grants and the agency's
         * tables belong to the installation. `user_id` is the agent (a main-bot customer; no foreign key, since users
         * come later), whose bot runs while they have an agency level. `token` and `webhook_secret` are encrypted;
         * `telegram_id`, `username` and `title` are what Telegram reports; `problem` is what keeps the bot from running.
         * `panel_epoch` goes up to end the agent's panel sessions; `login_code` is the sha256 of their last one-time
         * panel link, valid until `login_code_expires_at`.
         *
         * An agent's terms of selling (Agency\Services\AgencyStanding): their agency ends at `agency_expires_at` (null:
         * never), and they buy at least `monthly_minimum` Toman of traffic each Jalali month (null: no minimum) —
         * `minimum_checked_month` is the last month («1405-07») judged against it, or the one it was set in, which is not
         * judged; `expiry_warned_at` and `minimum_warned_month` keep each warning to once. While `selling_suspended_at`
         * is set the shop sells nothing new — `suspension_reason` says why: expired, minimum or manual —, its bot and its
         * existing services running on. `bot_hidden_servers` (below the servers) are the servers the owner keeps from the
         * agent's shop.
         */
        'bots' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->nullable()->unique();
            $table->text('token')->nullable();
            $table->unsignedBigInteger('telegram_id')->nullable()->unique();
            $table->string('username', 64)->nullable();
            $table->string('title', 128)->nullable();
            $table->string('problem', 255)->nullable();
            $table->text('webhook_secret')->nullable();
            $table->unsignedInteger('panel_epoch')->default(0);
            $table->string('login_code', 64)->nullable();
            $table->timestamp('login_code_expires_at')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('agency_expires_at')->nullable();
            $table->timestamp('expiry_warned_at')->nullable();
            $table->decimal('monthly_minimum', 14, 2)->nullable();
            $table->string('minimum_checked_month', 7)->nullable();
            $table->string('minimum_warned_month', 7)->nullable();
            $table->timestamp('selling_suspended_at')->nullable();
            $table->string('suspension_reason', 16)->nullable();
            // When the servers and plans kept from the shop were last changed, for a form open on them (OpenedRow).
            $table->timestamp('hidden_saved_at')->nullable();
            $table->timestamps();
        },

        /*
         * Bookkeeping.
         *
         * `settings` — runtime settings a panel changes, per bot, a JSON `value` each (Settings\Services\Settings), plus
         * the bot's runtime state (Telegram\BotState). The installation's configuration is config.php, not this.
         *
         * `sequences` — named counters that only go up (Core\Database\Sequence), e.g. the number in "USER_7".
         */
        'settings' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('key', 191);
            $table->longText('value')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['bot_id', 'key']);
        },

        'sequences' => static function (Blueprint $table): void {
            $table->string('name', 64)->primary();
            $table->unsignedBigInteger('value')->default(0);
        },

        /*
         * «نمایندگی»: an agent runs a bot of their own and buys the traffic it sells at their level's `price_per_gb`.
         * A level agents are on cannot be deleted.
         */
        'agency_levels' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 32)->unique();
            $table->decimal('price_per_gb', 14, 2)->default(0);
            $table->integer('sort')->default(0);
            $table->timestamps();
        },

        /*
         * Customers of a bot's shop — whoever talked to the bot or signed in on its website (one person in two shops is
         * two customers). The owner's panel login is config.php's, not a user. The ways in are each unique in the shop
         * and each optional: `telegram_id` (none for a website-only customer, whom the bot never writes to), `email`
         * (lower case, stored only once proven), `password_hash` (bcrypt, only with an email) and `google_sub`.
         * Two-factor sign-in (RFC 6238): `totp_secret` (encrypted), `totp_recovery_codes` (keyed hashes, encrypted JSON),
         * `totp_enabled_at` (null: off) and `totp_last_step` (so no code is taken twice).
         *
         * `role` admin makes the customer one of the shop's admins (the bot's privileged commands, the website's admin
         * API). `phone` is a verified number (their own contact card, E.164). `bot_blocked` is Telegram's last word on
         * whether they blocked the bot. The balance is the last line of `wallet_transactions`. `referral_code` is their
         * own invite code; `referred_by` whoever brought them, set once at registration. An agent has an
         * `agency_level_id`, and `credit_limit` is how far below zero their wallet may go.
         *
         * `agency_requests` — a customer asking to become an agent (`kind` join), approved (with a level) or rejected (with
         * a `reason`) — or an agent asking for their agency's end to be moved on (`kind` renewal), approved with the end it
         * gave (`extended_to`; null: none at all).
         *
         * `wallet_transfers` — «انتقال موجودی»: money a customer sent another of the shop from their wallet, with the two
         * ledger lines it wrote (`debit_id`, `credit_id`) and the website request's Idempotency-Key (`request_key`).
         *
         * `customer_groups` — the admin's groups of customers («گروه»), members in `customer_group_user`. `with_referrals`:
         * a member's referrals join it too — whoever joins through a member's link, and the ones a customer put in it (or
         * a member, as the switch goes on) already has, down the chain.
         */
        'users' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->unsignedBigInteger('telegram_id')->nullable();
            $table->string('email', 191)->nullable();
            $table->string('password_hash', 255)->nullable();
            $table->string('google_sub', 191)->nullable();
            $table->text('totp_secret')->nullable();
            $table->text('totp_recovery_codes')->nullable();
            $table->timestamp('totp_enabled_at')->nullable();
            $table->unsignedInteger('totp_last_step')->nullable();
            $table->string('username', 64)->nullable();
            $table->string('first_name', 128)->nullable();
            $table->string('last_name', 128)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('status', 16)->default('active');
            $table->string('role', 16)->default('customer');
            $table->boolean('bot_blocked')->default(false);
            $table->foreignId('agency_level_id')->nullable()->constrained('agency_levels')->restrictOnDelete();
            $table->decimal('credit_limit', 14, 2)->default(0);
            // When the agent's terms were last changed (level, credit, end, minimum), for a form open on them
            // (OpenedRow): the row's `updated_at` moves with much else.
            $table->timestamp('agency_saved_at')->nullable();
            // A percent off whatever the customer buys, theirs for good (Discounts: «تخفیف اختصاصی»); 0 none.
            $table->unsignedTinyInteger('discount_percent')->default(0);
            // When an import learned they had bought in the bot the shop came from («انتقال از ربات دیگر»): no newcomer
            // here — no first-purchase price or code, no newcomers' test, no referral start gift; null: none known.
            $table->timestamp('bought_elsewhere_at')->nullable();
            // The last place taken in their purchases' order (`orders.paid_turn`): the next one is always after it.
            $table->unsignedBigInteger('last_paid_turn')->nullable();
            // Excused from the shop's phone rule (Telegram\Gates\PhoneRequirement): never asked for their number.
            $table->boolean('phone_exempt')->default(false);
            $table->string('referral_code', 16)->nullable()->unique();
            $table->foreignId('referred_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            // A sign-in finds its customer by one of these, in their shop; several customers without one share its null.
            $table->unique(['bot_id', 'telegram_id']);
            $table->unique(['bot_id', 'email']);
            $table->unique(['bot_id', 'google_sub']);
            // A sign-in by SMS finds its customer by their verified mobile, in their shop. Not unique: a number shared with
            // the bot is taken as Telegram vouches for it, and a number given up passes to someone else.
            $table->index(['bot_id', 'phone']);
            $table->index(['bot_id', 'status']);
            // A shop's customers newest first (the users screen), and the dashboard's newcomers by day.
            $table->index(['bot_id', 'created_at']);
            // The users screen in the order they were last seen, read off the index instead of sorting the shop.
            $table->index(['bot_id', 'last_seen_at']);
            // A referrer's referrals, counted from the index with the shop's `bot_id` filter (the referral lists, the
            // program's numbers).
            $table->index(['referred_by', 'bot_id']);
        },

        'agency_requests' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 16)->default('join');
            $table->string('status', 16)->default('pending');
            $table->string('note', 500)->nullable();
            $table->foreignId('level_id')->nullable()->constrained('agency_levels')->nullOnDelete();
            $table->timestamp('extended_to')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('reviewer', 64)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
            $table->index(['user_id', 'id']);
        },

        'wallet_transactions' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 8);
            $table->decimal('amount', 14, 2);
            $table->decimal('balance_after', 14, 2);
            $table->string('description')->nullable();
            // Who wrote a line by hand (a panel, a website admin), as Auth\Services\Reviewers keeps them; null for the
            // shop's own lines.
            $table->string('reviewer', 64)->nullable();
            // The Idempotency-Key of support's credit or debit that wrote the line; null for every other line.
            $table->string('request_key', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            // A customer's last line (their balance, off the index alone) and their ledger newest first. Named: the
            // default name would pass MySQL's 64 characters after the longest prefix.
            $table->index(['user_id', 'id', 'balance_after'], 'wallet_transactions_balance_index');
            // A key answered by the one line it wrote (WalletService).
            $table->unique(['user_id', 'request_key']);
        },

        'wallet_transfers' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            // The sender's line and the recipient's: a panel shows each line's other customer.
            $table->foreignId('debit_id')->unique()->constrained('wallet_transactions')->cascadeOnDelete();
            $table->foreignId('credit_id')->unique()->constrained('wallet_transactions')->cascadeOnDelete();
            // Null from the bot. The same key from the same sender is answered by this transfer.
            $table->string('request_key', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            // What a sender sent today (their daily cap), and a sender's key answered once.
            $table->index(['sender_id', 'created_at']);
            $table->unique(['sender_id', 'request_key']);
            $table->index('recipient_id');
        },

        'customer_groups' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('name', 32);
            // Its customers pay plans' agent prices («همکار»), as the agents do.
            $table->boolean('agent_pricing')->default(false);
            // A member's referrals join it too (Users\Services\CustomerGroups).
            $table->boolean('with_referrals')->default(false);
            $table->integer('sort')->default(0);
            $table->timestamps();

            $table->unique(['bot_id', 'name']);
        },

        'customer_group_user' => static function (Blueprint $table): void {
            $table->foreignId('customer_group_id')->constrained('customer_groups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            $table->primary(['customer_group_id', 'user_id']);
            $table->index('user_id');
        },

        /*
         * A shop's website (the Store API): one row per bot, made switched off the first time a panel asks. `key` is the
         * public store key in the API's address (a new one ends the old address); `url` and `origins` are the origins a
         * browser may call from. Sign-in: Telegram (`telegram_login`, `telegram_client_id`, `telegram_client_secret`
         * encrypted, needed for the redirect flow only), email sign-up (`email_signup`), Google (`google_client_id`). The
         * captcha its forms ask: `captcha_driver` (null: none) and `captcha_config` (encrypted JSON). Its admins
         * (Store\Http\StaffMiddleware): `staff_enabled`, `staff_strong_sign_in`, `staff_grants` (Auth\StaffGrant).
         *
         * `customer_sessions` — a website sign-in per device: `token_hash` (the bearer token's sha256; the token is shown
         * once), `device` and `ip` for the session list. Ends 30 days unused, or at `expires_at` (180 days after the
         * sign-in). `authenticated_at` is when a way in was last proven on it (changing how the account signs in asks
         * this within 15 minutes); `method` how it was signed in (Accounts\Enums\SignInMethod; null counts as a password
         * alone); `biometric_hash` the mini app's fingerprint secret's sha256, which proves a way in again on that session.
         *
         * `mini_apps` — a shop's Telegram mini app, one per bot (Store\Services\MiniApps): its switch, its own store key
         * (the mini app's address names it, and the Store API opens under it with the mini app's sign-in alone), how it
         * looks (`title`, `accent_color`, `logo_path` under storage/uploads/logos), an `announcement` with its link,
         * whether it opens full screen, whether it shows the reviews, and the bot's menu button that opens it
         * (`menu_button`, its `menu_button_text`).
         *
         * `auth_challenges` — the sign-in flows' short-lived secrets: nonces, OIDC states (with the PKCE challenge and
         * redirect address in `payload`, encrypted JSON), emailed codes (`subject` the address), a two-factor second
         * step, an authenticator secret awaiting its first code, a merge ticket. `secret_hash` is the secret's sha256
         * (keyed with APP_KEY for a code: six digits are no secret to a plain hash). Each is spent once by a conditional
         * DELETE, and one tried with codes at most `attempts` times.
         *
         * `account_merges` — every merge of two customers (Accounts\Services\AccountMerger): the account that stayed, the
         * merged one's former id and what identified it (`merged`), counts of what moved (`moved`), and the `actor`.
         */
        'websites' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->unique()->constrained('bots')->restrictOnDelete();
            $table->string('key', 24)->unique();
            $table->boolean('enabled')->default(false);
            $table->string('url', 255)->nullable();
            $table->json('origins')->nullable();
            $table->boolean('telegram_login')->default(false);
            $table->string('telegram_client_id', 32)->nullable();
            $table->text('telegram_client_secret')->nullable();
            $table->boolean('email_signup')->default(false);
            // Customers sign in with a code texted to their mobile (the installation's SMS sends it).
            $table->boolean('phone_login')->default(false);
            $table->string('google_client_id', 191)->nullable();
            $table->string('captcha_driver', 32)->nullable();
            $table->text('captcha_config')->nullable();
            $table->boolean('reviews_enabled')->default(false);
            $table->boolean('staff_enabled')->default(false);
            $table->boolean('staff_strong_sign_in')->default(true);
            $table->json('staff_grants')->nullable();
            $table->timestamps();
        },

        'mini_apps' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->unique()->constrained('bots')->restrictOnDelete();
            $table->string('key', 24)->unique();
            $table->boolean('enabled')->default(false);
            $table->string('title', 64)->nullable();
            $table->string('accent_color', 7)->nullable();
            $table->string('logo_path', 100)->nullable();
            $table->string('announcement', 500)->nullable();
            $table->string('announcement_url', 255)->nullable();
            $table->boolean('fullscreen')->default(true);
            $table->boolean('reviews_enabled')->default(false);
            $table->boolean('menu_button')->default(true);
            $table->string('menu_button_text', 32)->nullable();
            $table->timestamps();
        },

        'customer_sessions' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('device', 128)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('method', 16)->nullable();
            // The sha256 of the secret the mini app keeps behind the device's fingerprint or face (Telegram's
            // BiometricManager): proving it again counts as a recent sign-in on this session alone. Null: none set.
            $table->string('biometric_hash', 64)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('authenticated_at')->nullable();
            // Always set; a TIMESTAMP that may not be null needs a default in strict MySQL — one written without it has ended.
            $table->timestamp('expires_at')->useCurrent();
            $table->timestamp('created_at')->nullable();

            // A customer's sessions, newest first (their session list).
            $table->index(['user_id', 'id']);
        },

        'auth_challenges' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('purpose', 16);
            $table->string('subject', 191)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('secret_hash', 64);
            $table->text('payload')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            // Always set; a default only because strict MySQL wants one — a challenge written without it has expired.
            $table->timestamp('expires_at')->useCurrent();
            $table->timestamp('created_at')->nullable();

            // A secret the browser brings back, found in its shop (its own name: the columns', after the longest table
            // prefix, would reach MySQL's 64 characters).
            $table->index(['bot_id', 'purpose', 'secret_hash'], 'auth_challenges_secret_index');
            // A code emailed to an address, found by what it is for and the address (and the one it replaces).
            $table->index(['bot_id', 'purpose', 'subject']);
            // What has expired, for the hourly housekeeping.
            $table->index('expires_at');
        },

        'account_merges' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('merged_user_id');
            $table->json('merged');
            $table->json('moved');
            $table->string('actor', 64);
            $table->timestamp('created_at')->nullable();

            // A customer's merges, newest first (their page in the panels).
            $table->index(['user_id', 'id']);
        },

        /*
         * `keyed_requests` — the requests done once whose Idempotency-Key has no row of its own to be kept on
         * (Core\Database\KeyedRequests): a service extended, a message to a customer, a ticket opened, a review, a batch of
         * gift codes, a grant. `user_id` is the customer who sent it, 0 for support or a guest (so no foreign key); `digest`
         * what it asked, `status` doing, done or unsure, `outcome` what it came to (an id, a word). Kept a week.
         */
        'keyed_requests' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->unsignedBigInteger('user_id')->default(0);
            $table->string('key', 64);
            $table->string('digest', 64);
            $table->string('status', 8);
            $table->string('outcome', 32)->nullable();
            $table->timestamp('created_at')->nullable();

            // One request a key: of two at once, the index lets one in.
            $table->unique(['bot_id', 'user_id', 'key']);
            // The keys a week old, forgotten (ExpireOrdersTask).
            $table->index(['bot_id', 'created_at']);
        },

        /*
         * Every notice the shop sent a customer (Notifications\Services\Notices), kept for their website's feed however
         * it reached them: `type` (NoticeType), `text` (Telegram HTML), `subject_type` + `subject_id` (the order, service
         * or ticket to link to), `read_at`. Kept 180 days.
         */
        'notifications' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 32);
            $table->text('text');
            $table->string('subject_type', 16)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();

            // A customer's feed, newest first, a page at a time (GET /notifications).
            $table->index(['user_id', 'id']);
            // What a customer has not read: counted off the index alone (GET /me, the feed's meta), the feed's `unread`
            // page newest first (the id rides at its end), and the rows that marking them read writes.
            $table->index(['user_id', 'read_at']);
            // What aged out, for the hourly housekeeping (every shop's at once).
            $table->index('created_at');
        },

        /*
         * The VPN panels services are made on — the installation's, every bot sells on them. `password`, `api_token` and
         * `totp_secret` are encrypted; `meta` holds the connector's other settings. `last_checked_at` / `last_error` are
         * the last contact and why it failed (a failed panel is left alone a while). `serves_subscriptions` is what the
         * last check learned (null: never asked); a server serving no subscription links is not sold.
         *
         * `proxy_*` are the SOCKS5 proxy the shop reaches the panel through, when `proxy_enabled` (a panel the shop's host
         * cannot reach directly): its host, port and optional login; `proxy_password` is encrypted.
         *
         * `test_*` are the free test accounts («اکانت تست») the panel gives: whether it gives them, and what each gets —
         * traffic, hours, and whether the hours count from the first connection (`test_on_hold`) or from the moment the
         * test is made.
         *
         * `server_inbounds` mirrors what the panel attaches clients to, by the connector's own `remote_key` — never the
         * protocol settings, which carry every client's secrets. `is_selectable` is the admin offering it for sale;
         * `enabled` follows the panel (one it no longer lists is kept, switched off).
         */
        'servers' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 100);
            $table->string('driver', 32);
            $table->string('base_url');
            $table->string('username', 128)->nullable();
            $table->text('password')->nullable();
            $table->text('api_token')->nullable();
            $table->text('totp_secret')->nullable();
            $table->boolean('proxy_enabled')->default(false);
            $table->string('proxy_host')->nullable();
            $table->unsignedSmallInteger('proxy_port')->nullable();
            $table->string('proxy_username')->nullable();
            $table->text('proxy_password')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('capacity')->nullable();
            $table->integer('sort')->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->text('last_error')->nullable();
            $table->boolean('serves_subscriptions')->nullable();
            $table->json('meta')->nullable();
            $table->boolean('test_enabled')->default(false);
            // 500 MB.
            $table->unsignedBigInteger('test_traffic_bytes')->default(524288000);
            $table->unsignedInteger('test_duration_hours')->default(24);
            $table->boolean('test_on_hold')->default(true);
            // Since when its new purchases and its renewals are closed (null: open), and when renewals last opened again:
            // an ended service's removal counts from no earlier (ServiceCleanup).
            $table->timestamp('sales_closed_at')->nullable();
            $table->timestamp('renewals_closed_at')->nullable();
            $table->timestamp('renewals_opened_at')->nullable();
            // Since when its services are frozen (null: they run), what their customers are told of why, whether they are
            // told at all, and the last service its panel refused to switch off, or on again, with why.
            $table->timestamp('frozen_at')->nullable();
            $table->string('freeze_reason', 300)->nullable();
            $table->boolean('freeze_notify')->default(false);
            $table->string('freeze_failure', 500)->nullable();
            $table->timestamps();

            $table->index(['is_active', 'sort']);
        },

        'server_inbounds' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('server_id')->constrained('servers')->cascadeOnDelete();
            $table->string('remote_key', 191);
            $table->string('tag', 128);
            $table->string('protocol', 32)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('remark')->nullable();
            $table->boolean('enabled')->default(true);
            $table->boolean('is_selectable')->default(false);
            $table->string('network', 32)->nullable();
            $table->string('security', 32)->nullable();
            $table->unsignedInteger('client_count')->default(0);
            // On a panel that sells fixed packages (a reseller's plans) each row is one: its traffic (0 = unlimited), its
            // whole days (0 = never ends), its devices (0 = none kept) and its price as the panel writes it — what a plan
            // paired with it must equal. Null on every other panel.
            $table->unsignedBigInteger('package_bytes')->nullable();
            $table->unsignedInteger('package_days')->nullable();
            $table->unsignedInteger('package_ip_limit')->nullable();
            $table->string('package_price', 64)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['server_id', 'remote_key']);
        },

        /*
         * What is for sale, each bot its own. A plan is a term, traffic and a price (0 traffic or term: unlimited), in a
         * category or none. `plan_servers` is where it is sold, one row per server: `all_inbounds` sells every inbound
         * the server marks selectable, else the rows of `plan_server_inbounds`. A purchase picks one server and gets one
         * client on all of that entry's inbounds. `sort` is the customer-facing order.
         */
        'plan_categories' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('name', 64);
            // The premium emoji the bot draws for the name's leading emoji (Telegram\Texts\PremiumText); null for none.
            $table->string('emoji_id', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort')->default(0);
            $table->timestamps();

            $table->unique(['bot_id', 'name']);
            $table->index(['is_active', 'sort']);
        },

        'plans' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('plan_categories')->nullOnDelete();
            $table->string('name', 128);
            // The premium emoji the bot draws for the name's leading emoji (Telegram\Texts\PremiumText); null for none.
            $table->string('emoji_id', 20)->nullable();
            $table->text('description')->nullable();
            // A note under its checkout («یادداشت پیش‌فاکتور»), a purchase's and a renewal's; null for none.
            $table->text('checkout_note')->nullable();
            $table->decimal('price', 14, 2);
            // The price of a customer's first purchase in the shop («قیمت خرید اول»), below the price; null for none.
            $table->decimal('first_purchase_price', 14, 2)->nullable();
            // The price for agents and «همکار» customer groups («قیمت نماینده»), below the price; null for none.
            $table->decimal('agent_price', 14, 2)->nullable();
            // The term in hours from the first connection (a daily plan's days × 24); 0 for no limit.
            $table->unsignedInteger('duration_hours')->default(720);
            $table->decimal('traffic_gb', 10, 2)->default(0);
            $table->unsignedInteger('ip_limit')->default(0);
            // The plan's own prices for extra traffic and time (ExtrasSettings' form, by field); null for the shop's.
            $table->json('extras')->nullable();
            // Its button in the bot's plan list: Telegram's colour (null: the client's) and how many share its row (1–3).
            $table->string('button_style', 16)->nullable();
            $table->unsignedTinyInteger('button_row')->default(1);
            // The label its card wears in the mini app and on the website (Catalog\Enums\PlanBadge); null for none.
            $table->string('badge', 16)->nullable();
            $table->boolean('is_active')->default(true);
            // Where it is sold: in the purchase lists («در خرید») and in renewals («در تمدید»), both by default.
            $table->boolean('for_purchase')->default(true);
            $table->boolean('for_renewal')->default(true);
            // The currency its prices are written in («ارز قیمت»; Rates\Enums\Currency, IRT for Toman); for another one, its
            // prices as written (price, first_purchase_price, agent_price: decimal text at the currency's scale), the
            // regular price fixed in other currencies (code → decimal text, charged as is by a method in that currency),
            // and the pricing rate and rounding step its Toman prices — the columns above, which every reader uses —
            // were last worked out at.
            $table->string('price_currency', 8)->default('IRT');
            $table->text('base_prices')->nullable();
            $table->text('fixed_prices')->nullable();
            $table->string('priced_rate', 32)->nullable();
            $table->unsignedInteger('priced_step')->nullable();
            // How it is paid for: `term` — its price buys a period and a quota —, or `usage` («پرداخت به ازای مصرف»): its
            // price is a one-time creation fee and the wallet pays each GB the service uses at `gb_price`, the Toman per GB
            // worked out like the prices above (as written in the plan's currency under `base_prices`). Never changed once
            // an order or a service points at the plan.
            $table->string('billing', 8)->default('term');
            $table->decimal('gb_price', 14, 2)->nullable();
            // An agent's plan the owner keeps from sale («پنهان‌شده توسط پشتیبانی»), whatever its own switch says.
            $table->boolean('hidden_by_owner')->default(false);
            $table->integer('sort')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort']);
        },

        'plan_servers' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignId('server_id')->constrained('servers')->cascadeOnDelete();
            $table->boolean('all_inbounds')->default(false);
            $table->integer('sort')->default(0);
            $table->timestamps();

            $table->unique(['plan_id', 'server_id']);
        },

        'plan_server_inbounds' => static function (Blueprint $table): void {
            $table->foreignId('plan_server_id')->constrained('plan_servers')->cascadeOnDelete();
            $table->foreignId('server_inbound_id')->constrained('server_inbounds')->cascadeOnDelete();

            $table->primary(['plan_server_id', 'server_inbound_id']);
        },

        /*
         * The servers the owner keeps from an agent's shop: its plans are not sold on them, its free tests not given there
         * and its services not moved there; the services it already has on them run on (Bots\Models\Bot::hidesServer()).
         */
        'bot_hidden_servers' => static function (Blueprint $table): void {
            $table->foreignId('bot_id')->constrained('bots')->cascadeOnDelete();
            $table->foreignId('server_id')->constrained('servers')->cascadeOnDelete();

            $table->primary(['bot_id', 'server_id']);
        },

        /*
         * A customer's service: one client on one panel. `remote_name` is the client's panel-wide name ("amir_1",
         * "USER_7"); `subscription_url` its subscription link and `configs` its config links as last read — what the
         * customer gets of them is the server's delivery («تحویل سرویس»): a server delivering configs may have a panel
         * that serves no link (null), and configs stay null until read. Counters, quota and term mirror the panel as
         * of `last_synced_at`; `status` is the shop's own. A change made on the panel holds the row with a lease, so two
         * never interleave. `is_test` marks a free test account: no plan, never renewed, removed once it ends while its
         * shop cleans up. `ended_at` is when it ended — its deadline, or when the shop found its traffic used up or its
         * client gone from the panel; null while it runs —, what the automatic removal of ended services counts from.
         *
         * `test_accounts` — the free tests given, each shop's: what the quota counts, so a test removed from its panel
         * still counts. A row is claimed (`issued_at` null) before the panel is asked, issued once the service is made,
         * and deleted again when that failed. `subscription_id` is the service while it lasts. The terms are kept as
         * they were given.
         */
        'subscriptions' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->boolean('is_test')->default(false);
            // When the customer added it to their account by sending its link: a client on the panel the shop did not
            // sell (ServiceClaims). It has no plan until a renewal gives it one.
            $table->timestamp('claimed_at')->nullable();
            $table->foreignId('server_id')->constrained('servers')->restrictOnDelete();
            $table->string('remote_name', 191);
            // The customer's own name for it («نام دلخواه»), shown beside its client name; null for none.
            $table->string('label', 32)->nullable();
            $table->string('subscription_url', 500)->nullable();
            $table->json('configs')->nullable();
            // The username and password the customer signs in with, on a server that hands them over (an account
            // panel's, or one the shop made with its recipe's secret): encrypted, as last read; null until read.
            $table->text('credentials')->nullable();
            $table->string('status', 16)->default('active');
            $table->unsignedBigInteger('traffic_limit_bytes')->default(0);
            $table->unsignedBigInteger('upload_bytes')->default(0);
            $table->unsignedBigInteger('download_bytes')->default(0);
            $table->unsignedInteger('ip_limit')->default(0);
            // The term in hours from the first connection (0: never ends); starts_at / expires_at stay null until the
            // panel starts the clock.
            $table->unsignedInteger('duration_hours')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            // When support switched it off.
            $table->timestamp('disabled_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            // The customer's «تمدید خودکار» switch, and when they were last told their wallet could not pay it (once per
            // renewal window).
            $table->boolean('auto_renew')->default(false);
            $table->timestamp('renewal_notified_at')->nullable();
            // When the customer was reminded of the end / of low traffic: once while past the threshold, cleared when
            // back under it.
            $table->timestamp('expiry_reminded_at')->nullable();
            $table->timestamp('traffic_reminded_at')->nullable();
            // A renewal queued behind the period in use (bought before that period ended): at period_ends_at at most
            // next_period_bytes remains (unused traffic not carried; null: nothing capped) and the device limit becomes
            // next_period_ip_limit (null: as it is).
            $table->timestamp('period_ends_at')->nullable();
            $table->unsignedBigInteger('next_period_bytes')->nullable();
            $table->unsignedInteger('next_period_ip_limit')->nullable();
            // When the device limit last went back to a package's (a renewal's, at once or when its queued period
            // began): extra devices bought before then are no longer in it.
            $table->timestamp('ip_limit_reset_at')->nullable();
            // The traffic of its current count used — or lost when a renewed period began — before the panel's counters
            // last started afresh with what was left as the quota (a move to another server, a renewed period begun, an
            // ended service renewed with its traffic carried): the count's whole is the quota plus this, which a prorated
            // refund reads (Subscriptions\Services\RefundQuotes). 0 again once a renewal starts the count afresh.
            $table->unsignedBigInteger('prior_used_bytes')->default(0);
            // When it last changed hands (a transfer, or a client added by its link): only orders made since count
            // towards a prorated refund. Null for one that never did.
            $table->timestamp('owner_since')->nullable();
            // When an order last brought it back after it ended (its time passed or its traffic used up), and what its
            // traffic count had used by then: only orders delivered since count towards a prorated refund, which leaves
            // what was used before out of their share. Null and 0 for one that never ended.
            $table->timestamp('counted_from')->nullable();
            $table->unsignedBigInteger('counted_used_bytes')->default(0);
            $table->string('lease_token', 32)->nullable();
            $table->timestamp('leased_until')->nullable();
            // «پرداخت به ازای مصرف»: the wallet pays the traffic it uses (`metered`, the row's own, never its plan's). The
            // panel's used bytes last metered (the cursor: a reading above it is new usage), the usage metered and not yet
            // turned into money, the Toman per GB last charged at, what was charged in all (bytes and Toman) and when last;
            // switched off for balance (when the shop decided it, why — `wallet`: the customer's own balance, `pool`: the
            // agent's traffic in an agent's shop —, and whether the panel confirmed it) — apart from support's
            // `disabled_at` —; and when the customer was last warned their balance runs low.
            $table->boolean('metered')->default(false);
            $table->unsignedBigInteger('meter_counter_bytes')->default(0);
            $table->unsignedBigInteger('meter_unbilled_bytes')->default(0);
            $table->decimal('meter_gb_price', 14, 2)->nullable();
            $table->unsignedBigInteger('meter_billed_bytes')->default(0);
            $table->decimal('meter_spent', 14, 2)->default(0);
            $table->timestamp('meter_charged_at')->nullable();
            $table->timestamp('meter_off_at')->nullable();
            $table->string('meter_off_reason', 8)->nullable();
            $table->boolean('meter_panel_off')->default(false);
            $table->timestamp('meter_warned_at')->nullable();
            // A move to another server past undoing: the new client, and what the move writes on this row once its old
            // client is gone (DTO\KeptMove: encrypted JSON), kept before the old panel is asked to delete it. Null but
            // while a move is at that point, or its process died there: the next change of the service finishes it.
            $table->text('moving')->nullable();
            // Frozen with its server (status `frozen`): since when — its dates here are as they were then, and read moved on
            // by the time since (Models\Subscription) —, whether its panel has the client off, its freezes until then,
            // which its dates have in them and the moments kept of its orders have not ("from-to" in unix time, in order,
            // by commas, "+seconds" behind one for what its panel rounded its end up by: Subscription::frozenSeconds()),
            // when its customer was told (null: they were not, and are not told that it runs again), and when its panel was
            // last asked to switch it.
            $table->timestamp('frozen_at')->nullable();
            $table->boolean('frozen_off')->default(false);
            $table->text('freezes')->nullable();
            $table->timestamp('freeze_told_at')->nullable();
            $table->timestamp('freeze_tried_at')->nullable();
            $table->timestamps();

            $table->unique(['server_id', 'remote_name']);
            // A server's metered services, for the meter's minute run.
            $table->index(['metered', 'server_id']);
            // A customer's services by state, counted from the index with the shop's `bot_id` filter (users screen).
            $table->index(['user_id', 'bot_id', 'status']);
            // A shop's services by state and deadline: the screen's tabs and counts, ending soon, automatic renewal, reminders.
            $table->index(['bot_id', 'status', 'expires_at']);
            // The same across every shop: the sync's servers, the mass gift's audience.
            $table->index(['status', 'expires_at']);
            // A server's services by state: its room, its page and the servers list, a grant's audience.
            $table->index(['server_id', 'status']);
            // A plan's services by state (the plans screen), and the renewed periods due to begin.
            $table->index(['plan_id', 'status']);
            $table->index(['bot_id', 'period_ends_at']);
            // A shop's test accounts by state: the clean-up's and the screen's.
            $table->index(['bot_id', 'is_test', 'status']);
            // Those whose customers were told of a freeze, looked through every minute for the ones that run again.
            $table->index('freeze_told_at');
        },

        'test_accounts' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('server_id')->nullable()->constrained('servers')->nullOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->unsignedBigInteger('traffic_bytes');
            $table->unsignedInteger('duration_hours');
            $table->boolean('on_hold');
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();

            // A customer's tests in a window (their quota); the shop's in a day (its cap) and newest first (the list).
            $table->index(['user_id', 'bot_id', 'created_at']);
            $table->index(['bot_id', 'created_at']);
            // A service's test, let go when the service is deleted (ProvisioningService).
            $table->index('subscription_id');
        },

        /*
         * Days and traffic given to running services (an outage made good, a gift), with the `reason` customers read
         * when `notify`. A grant covers the services in its `audience` that existed when it was issued
         * (`upto_subscription_id`), each named once in `grant_shares`, and has a part per server they were on then
         * (`grant_parts`), worked through by whoever holds its lease. A grant's status is its parts'. One part runs per
         * server at a time: `running_server_id` (generated) is unique.
         *
         * `grant_shares` — a service's share of a grant, in the part of the server it was on when the grant was issued,
         * wherever it has moved since: `reached_at` is when its turn came (null: still to come), written before its panel
         * is touched, so it is given once. A share outlives its service (no foreign key), which is then passed by.
         * `grant_parts.moved` counts those reached on another server than the part's.
         */
        'grants' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('days')->default(0);
            $table->unsignedBigInteger('traffic_bytes')->default(0);
            $table->string('reason', 500)->nullable();
            $table->boolean('notify')->default(true);
            $table->boolean('include_unstarted')->default(false);
            $table->string('audience', 8);
            // The customer group of a mass gift to one group (`audience` group).
            $table->foreignId('customer_group_id')->nullable()->constrained('customer_groups')->nullOnDelete();
            $table->unsignedBigInteger('upto_subscription_id')->default(0);
            $table->string('reviewer', 191)->nullable();
            $table->timestamp('created_at')->nullable();
        },

        'grant_parts' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('grant_id')->constrained('grants')->cascadeOnDelete();
            // No cascade: MySQL refuses one on a column a stored generated column is computed from (running_server_id).
            // A server deleted takes its parts with it in ServerService::delete().
            $table->foreignId('server_id')->constrained('servers')->restrictOnDelete();
            $table->string('status', 16);
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('granted')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('moved')->default(0);
            $table->string('waiting_reason', 500)->nullable();
            $table->string('last_failure', 500)->nullable();
            $table->string('lease_token', 32)->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('running_server_id')->nullable()->storedAs("case when status = 'running' then server_id end");

            $table->unique(['grant_id', 'server_id']);
            $table->unique('running_server_id');
            // A server's parts, newest first (its page), and whether one runs there; the parts under way (the task).
            $table->index(['server_id', 'status']);
            $table->index('status');
        },

        'grant_shares' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('grant_id')->constrained('grants')->cascadeOnDelete();
            $table->foreignId('grant_part_id')->constrained('grant_parts')->cascadeOnDelete();
            $table->unsignedBigInteger('subscription_id');
            $table->timestamp('reached_at')->nullable();

            $table->unique(['grant_id', 'subscription_id']);
            // A part's shares still to come, in the services' order (its own name: the columns' would be too long).
            $table->index(['grant_part_id', 'reached_at', 'subscription_id'], 'grant_shares_next_index');
        },

        /*
         * `kept_gifts` — the gifts of days and traffic on their way to a panel (Subscriptions\Services\KeptGifts), each
         * here from before the panel is asked until it is known what became of it. `kind` + `subject_id`: what it is of —
         * a spin of the wheel, a winner of the draw, a grant's part (DTO\GiftFor) —; `state` sending (its process is at it,
         * or died) or unsure (the panel never answered); `details` (JSON) what is sent, as an order keeps a change
         * (`orders.sending`), and what settling it needs (a spin's cost, the agent's traffic drawn); `created_at` when it
         * began, then when it turned unsure: its time to be settled is counted from it. `bot_id` is the shop of the
         * service. No foreign key on `subscription_id`: a gift outlives its service, for its spin's cost to go back and its
         * grant to count it. A prize of Toman or of a plan's free service, which goes to none, is owed here too, with
         * `subscription_id` 0 (Rewards\Services\Rewards::owe()). Beside the gifts, a free test's client about to be made
         * (KeptClients): `kind` test, `subscription_id` 0 — there is no service yet —, `subject_id` its `test_accounts` row,
         * `details` the client; and a queued period being begun (KeptGifts::keepPeriod()): `kind` period, `subject_id` the
         * service again, `details` which period, and whether its counters were emptied.
         */
        'kept_gifts' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->unsignedBigInteger('subscription_id');
            $table->string('kind', 8);
            $table->unsignedBigInteger('subject_id');
            $table->string('state', 8);
            $table->text('details');
            $table->timestamp('created_at')->nullable();

            // One row a gift; and a service's gifts, which every change of it asks for first (its own name: the columns',
            // after the longest table prefix, would pass MySQL's 64 characters).
            $table->unique(['subscription_id', 'kind', 'subject_id'], 'kept_gifts_unique');
            // Those whose time to be settled has come (GiveGiftsTask, GrantsTask).
            $table->index(['kind', 'state', 'created_at']);
        },

        /*
         * A server's services moved to another in bulk («انتقال سرویس‌ها»): `mode` migrate («مهاجرت») while the source's
         * panel answers, rescue («نجات») when it does not. A job covers every shop's services on the source when it was
         * started (`upto_subscription_id`) — the active ones, those switched off by support with `include_disabled`, only
         * `plan_ids`' when given — and is worked through past its cursor by whoever holds its lease; `carrying` is the
         * service at the cursor from its claim until it is counted passed by or failed, so each is counted once. One open
         * job (queued, running, paused) per source: `open_source_id` (generated) is unique; MySQL cannot cascade on the
         * column it is computed from, so ServerService::delete() removes a server's jobs itself.
         *
         * `migration_failures` — each service a job could not move, and why. `migration_leftovers` — each client a move
         * left on a panel (a rescue's on the source's, one a panel did not say it deleted or made), a job's or a single
         * move's (no `migration_id`), or a metered service's that a restore of its shop left out; removed once that panel
         * answers again (`removed_at`); it outlives its job, which a deleted server takes with it.
         */
        'server_migrations' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('source_server_id')->constrained('servers')->restrictOnDelete();
            $table->foreignId('target_server_id')->constrained('servers')->restrictOnDelete();
            $table->string('mode', 8);
            $table->boolean('include_disabled')->default(false);
            $table->json('plan_ids')->nullable();
            $table->boolean('notify')->default(true);
            $table->string('status', 16);
            $table->unsignedBigInteger('upto_subscription_id')->default(0);
            $table->unsignedBigInteger('last_subscription_id')->default(0);
            $table->unsignedBigInteger('carrying')->nullable();
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('moved')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->string('waiting_reason', 500)->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('last_failure', 500)->nullable();
            $table->string('reviewer', 191)->nullable();
            $table->string('lease_token', 32)->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('open_source_id')->nullable()->storedAs("case when status in ('queued', 'running', 'paused') then source_server_id end");

            $table->unique('open_source_id');
            // A server's jobs, newest first (its page); whether a server is the target of one open; the jobs under way (the task).
            $table->index(['source_server_id', 'status']);
            $table->index(['target_server_id', 'status']);
            $table->index('status');
        },

        'migration_failures' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('migration_id')->constrained('server_migrations')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->string('remote_name', 191);
            $table->string('reason', 500);
            $table->timestamp('created_at')->nullable();

            $table->index('migration_id');
            $table->index('subscription_id');
        },

        'migration_leftovers' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('migration_id')->nullable()->constrained('server_migrations')->nullOnDelete();
            $table->foreignId('server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->string('remote_name', 191);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('removed_at')->nullable();

            // A server's clients still to remove (its page, the task); a job's.
            $table->index(['server_id', 'removed_at']);
            $table->index('migration_id');
            $table->index('subscription_id');
        },

        /*
         * Money.
         *
         * `payment_methods` — one row per instance of a gateway driver: `config` is the driver's settings, `sort` the
         * checkout order, `min_amount` and `max_amount` the amounts it is offered for (null: no bound), `min_account_days`
         * how old a customer's account must be to be offered it (null or 0: any). The wallet is a built-in row of every shop.
         *
         * `payment_cards` — the cards a card-to-card method shows, one picked at random per payment among the enabled ones
         * whose `daily_cap` (Toman a day on the shop's clock; null: none) leaves room; `bank` is the owner's word for it.
         * `payment_card_groups` — the customer groups a card is shown to (none: everyone): a member of one is shown one
         * of their groups' cards, the cards for everyone only when none of those has room; nobody else sees it.
         *
         * `payment_method_users` — a customer on a method's allow list (`rule` allow: offered it even while it is switched
         * off, whatever their account's age) or block list (block: never offered it, its open payments taking no receipt),
         * once per method; `note` says why, `created_by` who put them there (as Auth\Services\Reviewers names them).
         *
         * `orders` — a purchase (`plan_id` and the chosen `server_id`), a renewal or an extra (`subscription_id`), a
         * wallet top-up, or an agent's traffic (`traffic_bytes`). `status` moves pending → paid → processing → fulfilled
         * (or failed), every step a compare-and-swap so nothing is delivered twice. `notes` is why it failed or was
         * cancelled, in words anyone may read; `diagnosis` the panel's failure in full — or, on a delivered order, what
         * it was handed over without (configs a panel did not give beside the link) —, shown to the owner alone.
         * `created_by` and `support_note` mark one support made for its customer by hand, paid at once: free, from the
         * wallet, or by the outside row — money support took outside the shop, another built-in row of every shop.
         *
         * `request_keys` — the website's ordering requests by Idempotency-Key and the order each came to, with the way to
         * pay it asked for: the same request again gets that order back, never a second one. Kept a week.
         *
         * `payments` — one attempt to pay an order through a method (a method with payments is never deleted); a card
         * transfer's `card_id` is the card it was shown, the same every time it is shown (a card with payments is never
         * deleted either). A receipt sent in the bot is Telegram's file (`receipt_file_id`, `receipt_message_id`); one
         * uploaded on the website is a file under storage/uploads/receipts (`receipt_path`). `note` is the latest
         * verdict's word; `reviewer` who decided (none when the review window accepted it).
         *
         * `referral_commissions` — what a payment earned the referrer, once per payment; `referrer_id` is kept as it was
         * when earned, and `notified_at` is claimed by the one message that tells them.
         *
         * `traffic_transactions` — an agent's prepaid traffic ledger (Agency\Services\TrafficPool): purchases, sales and
         * renewals drawn, extensions, refunds and adjustments. `bytes` is signed; `balance_after` is what the bot may still
         * sell.
         */
        'payment_methods' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('driver', 32);
            $table->string('label', 60);
            $table->json('config');
            $table->decimal('min_amount', 14, 2)->nullable();
            $table->decimal('max_amount', 14, 2)->nullable();
            $table->unsignedSmallInteger('min_account_days')->nullable();
            $table->boolean('enabled')->default(true);
            $table->integer('sort')->default(0);
            $table->timestamps();

            $table->index(['enabled', 'sort']);
        },

        'payment_cards' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods')->cascadeOnDelete();
            $table->string('number', 16);
            $table->string('holder', 100);
            $table->string('bank', 60)->nullable();
            $table->boolean('enabled')->default(true);
            $table->integer('sort')->default(0);
            $table->decimal('daily_cap', 14, 2)->nullable();
            $table->timestamps();

            // A method's cards in their order (its form, the pick).
            $table->index(['payment_method_id', 'sort']);
        },

        'payment_card_groups' => static function (Blueprint $table): void {
            $table->foreignId('payment_card_id')->constrained('payment_cards')->cascadeOnDelete();
            $table->foreignId('customer_group_id')->constrained('customer_groups')->cascadeOnDelete();

            $table->primary(['payment_card_id', 'customer_group_id']);
            $table->index('customer_group_id');
        },

        'payment_method_users' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('rule', 8);
            $table->string('note', 255)->nullable();
            $table->string('created_by', 64)->nullable();
            $table->timestamps();

            // A customer once per method (its lists) — named short: Laravel's name passes MySQL's 64 after a long prefix —; a
            // customer's rules in their shop (their page, the checkout).
            $table->unique(['payment_method_id', 'user_id'], 'payment_method_users_method_user_unique');
            $table->index(['bot_id', 'user_id']);
        },

        /*
         * Discounts. `discount_codes` — a code typed at checkout: `type` percent, fixed or free and its `value` (a percent
         * capped at `max_discount`, or Toman), limited by `min_amount`, `order_types`, its plans — those of `plan_ids` and
         * those filed under `category_ids` (both null: any) —, `server_ids` (null: any), `first_purchase_only`, its window
         * and its uses (`max_uses`, `per_user`). A use is an order made with it that is not cancelled, so an unpaid order
         * gives its use back by itself. `sales` — a timed percent off plans and categories («فروش ویژه»), named as a
         * code's are. `loyalty_tiers` — tiers by what a customer spent («سطح وفاداری»), each a discount and extra
         * cashback. A customer's own discount is `users.discount_percent`.
         */
        'discount_codes' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('code', 32);
            $table->string('note', 191)->nullable();
            $table->string('type', 8);
            $table->decimal('value', 14, 2)->default(0);
            $table->decimal('max_discount', 14, 2)->nullable();
            $table->decimal('min_amount', 14, 2)->nullable();
            $table->json('order_types')->nullable();
            $table->json('plan_ids')->nullable();
            $table->json('category_ids')->nullable();
            $table->json('server_ids')->nullable();
            $table->boolean('first_purchase_only')->default(false);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('per_user')->nullable();
            $table->boolean('enabled')->default(true);
            // A code of one customer's alone (`user_id`), or of anyone but one (`not_user_id`: the buyer whose gift for a
            // friend it is); both null: anyone's. `gifted`: an order's gift made it (order_gifts.discount_code_id).
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('not_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('gifted')->default(false);
            $table->timestamps();

            // A code a customer types, found in their shop (its case aside: kept in upper case).
            $table->unique(['bot_id', 'code']);
            // The codes list without the gifts' own, and those that ended, cleaned up.
            $table->index(['bot_id', 'gifted', 'ends_at']);
        },

        'sales' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('name', 64);
            $table->unsignedTinyInteger('percent');
            $table->json('order_types')->nullable();
            $table->json('plan_ids')->nullable();
            $table->json('category_ids')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            // The sales a shop runs now, read with every price shown.
            $table->index(['bot_id', 'enabled', 'ends_at']);
        },

        'loyalty_tiers' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('name', 32);
            $table->decimal('min_spent', 14, 2)->default(0);
            $table->unsignedTinyInteger('discount_percent')->default(0);
            $table->unsignedTinyInteger('cashback_percent')->default(0);
            $table->timestamps();

            $table->unique(['bot_id', 'name']);
        },

        /*
         * Cashback rules («کش‌بک»): a percent of what an order paid, credited once it is delivered, per kind of order
         * (null: purchases and renewals), customer group and way to pay (null: any).
         */
        'cashback_rules' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->unsignedTinyInteger('percent');
            $table->json('order_types')->nullable();
            $table->foreignId('customer_group_id')->nullable()->constrained('customer_groups')->cascadeOnDelete();
            $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['bot_id', 'enabled']);
        },

        /*
         * The lucky wheel's prizes («گردونه شانس»): a `kind` (nothing, wallet, traffic, days, a free plan), its `amount`,
         * and a `weight`, its share of the wheel.
         */
        'wheel_prizes' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('label', 64);
            $table->string('kind', 16);
            $table->decimal('amount', 14, 2)->nullable();
            $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->unsignedInteger('weight')->default(1);
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['bot_id', 'enabled']);
        },

        /*
         * Gifts that come with a purchase or a renewal («هدیه همراه خرید»). `gift_offers` — one offer: the plans and
         * categories it is for (both null: every plan, as a sale's), when it holds (a purchase, a renewal, one made at
         * least `early_days` before the period in use ends; a first purchase only; its window), how many orders may take
         * it (`max_uses`, `per_user`), and how its gifts go: all of them, one the customer picks, or one drawn by weight
         * (`mode`). `gift_items` — what it gives: days, traffic (GB, or a percent of the plan's), devices, wallet credit
         * (Toman, or a percent of what is paid up to `max_amount`), a free service (`plan_id`), or a discount code
         * (Toman or percent up to `max_amount`, good for `code_days`, for the buyer or a friend of theirs). What an order
         * was promised and given is its `order_gifts`.
         */
        'gift_offers' => static function (Blueprint $table): void {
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

            // The offers a shop runs now, read with every plan shown.
            $table->index(['bot_id', 'enabled']);
        },

        'gift_items' => static function (Blueprint $table): void {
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
        },

        'orders' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 16);
            $table->string('status', 16)->default('pending');
            $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->foreignId('server_id')->nullable()->constrained('servers')->nullOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            // What an order brings: traffic (an agent's, a service's extra, or a built service's) and days (a service's extra
            // time, or a built service's term), and devices (extra devices, or a built service's limit).
            $table->unsignedBigInteger('traffic_bytes')->nullable();
            $table->unsignedInteger('days')->nullable();
            $table->unsignedInteger('devices')->nullable();
            // A purchase's client name the buyer asked for (typed, or drawn at random); null for the shop's pattern.
            $table->string('client_name', 64)->nullable();
            // How a renewal adds its package (Subscriptions\Enums\RenewalMethod); null for any other order. The renewals
            // ahead its checkout showed as replaced (`replaces_seen`, a JSON list of order ids; null: none shown): its
            // delivery replaces only those.
            $table->string('renewal_method', 16)->nullable();
            $table->text('replaces_seen')->nullable();
            // A renewal's change as its delivery is about to send it to the panel (JSON: the terms, what it writes on the
            // service and on itself, the orders it replaces): a delivery resumed after the panel took it records it as
            // kept, never working it out again; null once delivered.
            $table->text('sending')->nullable();
            // What a renewal gave its service — the term and traffic it added as delivered (signed: a reset that replaced
            // more than it gave gave less than nothing), its plan when it had none (one added by its link), a term when it
            // never ended, a quota when it was unlimited —, what its refund takes back; the term (in hours, and the
            // deadline; null: waiting for the first connection) and the traffic left that a package without them
            // replaced, which its refund puts back; and what it started afresh (its term, its traffic count, its device
            // limit; extra days for a service whose time ran out start its term afresh too), which an earlier order's
            // refund no longer takes, and hands on to it. Its device limit too: the one it set at once, or queued behind
            // the period in use (ip_limit_queued), and what that replaced (the service's limit, or the limit queued
            // before; null: none; set at once, when the limit had last gone back to a package's), which its refund puts
            // back.
            $table->integer('given_hours')->nullable();
            $table->bigInteger('given_bytes')->nullable();
            $table->boolean('gave_plan')->default(false);
            // The plan a renewal onto another plan replaced (null: it changed none), which its refund puts back.
            $table->unsignedBigInteger('plan_was')->nullable();
            $table->boolean('gave_term')->default(false);
            $table->boolean('gave_quota')->default(false);
            $table->unsignedInteger('term_was')->nullable();
            $table->timestamp('expires_was')->nullable();
            $table->unsignedBigInteger('quota_was')->nullable();
            $table->boolean('reset_term')->default(false);
            $table->boolean('reset_traffic')->default(false);
            $table->boolean('reset_ip_limit')->default(false);
            $table->unsignedInteger('given_ip_limit')->nullable();
            $table->unsignedInteger('ip_limit_was')->nullable();
            $table->boolean('ip_limit_queued')->default(false);
            $table->timestamp('ip_limit_reset_was')->nullable();
            $table->decimal('amount', 14, 2);
            // Which of the plan's prices it was made at (Orders\Enums\OrderPricing).
            $table->string('pricing', 16)->default('regular');
            // The gifts its buyer picked where an offer lets them choose one (gift_items ids in order, "12,45"), as they were
            // sent; null: none was. What it promises is its order_gifts, and `gifts_key` the key of that promise
            // (GiftPromise::key(); null: nothing), which a request made again with its Idempotency-Key must have shown.
            $table->string('gift_picks', 191)->nullable();
            $table->string('gifts_key', 8)->nullable();
            // What came off its price (Orders\DTO\Quote): the total, the lines (source, words, Toman), and the code used.
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->json('discounts')->nullable();
            // What it came to in currencies other than Toman where its price was written exactly in them (its plan's own
            // currency and fixed prices, an extras list's or the builder's), after its discounts: code → decimal text.
            $table->text('priced')->nullable();
            $table->foreignId('discount_code_id')->nullable()->constrained('discount_codes')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->text('diagnosis')->nullable();
            // An order support made for its customer by hand (Orders\Services\ManualOrders): who made it — the name a
            // decision keeps —, and their note; both null for an order the customer made.
            $table->string('created_by', 191)->nullable();
            $table->text('support_note')->nullable();
            // Its place among its customer's purchases and months of usage in the order they were paid, taken under a lock on
            // their row as it was paid (User::takePaidTurn()): of any two the smaller was paid first, whatever the clock said.
            // Null for any other order, and one not paid.
            $table->unsignedBigInteger('paid_turn')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            // When a refund took back what a renewal or an extra gave its service: once — or a newer renewal replaced a
            // renewal whose period had not begun (`replaced_by`: that order's id; its money stays with the shop).
            $table->timestamp('taken_back_at')->nullable();
            $table->unsignedBigInteger('replaced_by')->nullable();
            // The share of it a prorated refund gave back when support deleted its service (Toman): null while none did. A
            // payment's full refund is refused once it is set, and no prorated refund counts the order again.
            $table->decimal('refunded_amount', 14, 2)->nullable();
            // What a purchase or a renewal delivered — its package's traffic and term as they were then, whatever its plan
            // says since —, which a prorated refund counts what is left of (extra devices: the hours of the period they
            // were charged for); null for one delivered before they were kept and the 0.11.1 upgrade could not tell, and
            // for every other order. A renewal that started the traffic count afresh keeps what the count it ended had
            // used (`used_before_bytes`), which its refund puts back on the service's `prior_used_bytes`.
            $table->unsignedBigInteger('delivered_bytes')->nullable();
            $table->unsignedInteger('delivered_hours')->nullable();
            $table->unsignedBigInteger('used_before_bytes')->nullable();
            $table->timestamps();

            // A customer's orders by status, counted from the index with the shop's `bot_id` filter (the users screen,
            // their page, the unpaid ones a website's checkout may leave open).
            $table->index(['user_id', 'bot_id', 'status']);
            $table->index('subscription_id');
            // The orders a renewal replaced (the orders screen's «جایگزین سفارش #M»).
            $table->index('replaced_by');
            // A plan's sales (the plans screen).
            $table->index(['plan_id', 'status']);
            // A shop's orders by status and type (the screen's tabs, its type filter and their counts, the dashboard's
            // attention card) and by day (the dates, the dashboard's orders but the months of usage charges), each with
            // what an order kept (Order::keptAmount()): counted and summed from the index alone. Named short: Laravel's
            // names pass MySQL's 64 after a long prefix.
            $table->index(['bot_id', 'status', 'type', 'amount', 'refunded_amount'], 'orders_tally_index');
            $table->index(['bot_id', 'created_at', 'status', 'type', 'amount', 'refunded_amount'], 'orders_day_index');
            // A code's uses — in all, and a customer's —, counted from the index (Discounts\Services\DiscountCodes).
            $table->index(['discount_code_id', 'user_id', 'status']);
            // What each customer of the shop spent (Order::spending() at Order::keptAmount()) summed from the index alone,
            // customer by customer: the loyalty tiers' counts and the users screen's tier filter. Without it MySQL walks
            // the user_id index above and reads every order's row — seconds on a large shop with little memory. Named
            // short: Laravel's name passes MySQL's 64 after a long prefix.
            $table->index(['bot_id', 'user_id', 'status', 'type', 'amount', 'refunded_amount'], 'orders_spending_index');
        },

        /*
         * What an order's gift offers promised it, fixed as it was made — an offer edited or deleted since changes none —,
         * and what became of each (`status`: promised, due once its delivery begins, given, void, taken back;
         * Rewards\Services\OrderGifts). A gift all or picked is a row of its own; a lucky box is one row whose `kind` is
         * null until its draw, `options` (JSON) what it may give with their weights. `amount` is what it comes to: days,
         * devices, Toman, or a code's percent or Toman; traffic is `bytes`. `worth` is what it cost the shop in Toman where
         * that is known (wallet credit, a free service's price). `capped` and `first_only` are the offer's as it was
         * promised. A free service is an order of its own (`gift_order_id`), a code its row (`discount_code_id`).
         */
        'order_gifts' => static function (Blueprint $table): void {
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
            // When its giving last failed: the task that gives what is still due waits longer each time.
            $table->timestamp('tried_at')->nullable();
            $table->timestamps();

            // An offer's orders, counted for its caps.
            $table->index(['gift_offer_id', 'order_id']);
            // What is still due, over every shop; and a shop's gifts by day (the report and its list).
            $table->index(['status', 'id']);
            $table->index(['bot_id', 'status', 'given_at']);
        },

        /*
         * Rewards given. `gift_codes` — wallet credit or a free plan («کد هدیه»), made in batches, redeemed once.
         * `wheel_spins` — each spin: who, the prize as it was, the outcome. `cashbacks` — an order's cashback, once.
         * `lottery_draws` — a night's draw among buyers, and `lottery_winners`.
         */
        'gift_codes' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('code', 32);
            $table->string('batch', 64)->nullable();
            $table->string('kind', 8);
            $table->decimal('amount', 14, 2)->nullable();
            $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('redeemed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('redeemed_at')->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            // The Idempotency-Key of the request that made its batch, on every code of it; null without one.
            $table->string('request_key', 64)->nullable();
            $table->timestamps();

            $table->unique(['bot_id', 'code']);
            // A batch's codes, the newest first (the panel's list).
            $table->index(['bot_id', 'batch']);
            // The codes a request made, for the same request sent again (GiftCodes::make()).
            $table->index(['bot_id', 'request_key']);
        },

        'wheel_spins' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('wheel_prize_id')->nullable()->constrained('wheel_prizes')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('label', 64);
            $table->decimal('amount', 14, 2)->nullable();
            $table->string('outcome', 191)->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            // A customer's last spin (the wheel's cooldown) and a shop's spins newest first (the panel's list).
            $table->index(['user_id', 'created_at']);
            $table->index(['bot_id', 'created_at']);
        },

        'cashbacks' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('percent');
            $table->decimal('amount', 14, 2);
            $table->timestamp('reversed_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'bot_id']);
        },

        // «پرداخت به ازای مصرف»: one line a wallet charge of a metered service — its bytes, Toman, the price per GB it was
        // charged at, the wallet line that took it and (an agent's shop) the bytes drawn from the agent's traffic —, gathered
        // into the customer's month's `usage` order once that month is over (`order_id`, null until then).
        'usage_charges' => static function (Blueprint $table): void {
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

            $table->index(['bot_id', 'created_at']);
            // A shop's charges not yet gathered into a month's order (order_id null), oldest first: the rollup's probe.
            $table->index(['bot_id', 'order_id', 'created_at']);
            $table->index(['subscription_id', 'order_id']);
            $table->index(['user_id', 'order_id', 'created_at']);
        },

        'lottery_draws' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            // The shop's day it drew (its zone's), once a day.
            $table->date('day');
            $table->unsignedInteger('entries')->default(0);
            $table->string('prize_kind', 16);
            $table->decimal('prize_amount', 14, 2)->nullable();
            $table->foreignId('prize_plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['bot_id', 'day']);
        },

        'lottery_winners' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('lottery_draw_id')->constrained('lottery_draws')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('outcome', 191)->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index('user_id');
        },

        'request_keys' => static function (Blueprint $table): void {
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('key', 64);
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            // The way to pay the request asked for; null only on keys kept before this column (any way is then accepted).
            $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            // The order a customer's request came to by its key (OrderService::keyed()) — one order a key.
            $table->primary(['user_id', 'key']);
            // The keys a week old, forgotten (ExpireOrdersTask).
            $table->index('created_at');
        },

        'payments' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods')->restrictOnDelete();
            $table->foreignId('card_id')->nullable()->constrained('payment_cards')->restrictOnDelete();
            $table->string('status', 16)->default('pending');
            $table->decimal('amount', 14, 2);
            // The currency its gateway was asked in when not Toman (NOWPayments' USD), what it was asked in it, and the
            // Toman per unit behind it (the payment rate, or the one the order's exact price in it comes to); `amount` stays Toman.
            $table->string('currency', 8)->nullable();
            $table->string('currency_amount', 32)->nullable();
            $table->string('currency_rate', 32)->nullable();
            // What it was worth in Toman (Payment::worth(): its foreign sum at its rate, never above `amount`) — what money it
            // brings back and what the shop's takings count; null for a Toman payment (worth its `amount`).
            $table->decimal('worth', 14, 2)->nullable();
            $table->string('reference', 191)->nullable();
            // An online gateway's invoice (GatewayKind::Online): the page the customer pays on, until when it takes money
            // there, the gateway's own details of it, and when the shop last asked the gateway about it.
            $table->string('link', 1000)->nullable();
            $table->timestamp('link_expires_at')->nullable();
            $table->json('invoice')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('receipt_file_id', 255)->nullable();
            $table->string('receipt_path', 255)->nullable();
            // The receipt picture's fingerprint (a SHA-256 in hex): the same picture sent for two payments of the shop has
            // the same one. Null for no receipt, or one kept before it was.
            $table->string('receipt_digest', 64)->nullable();
            $table->string('receipt_name', 255)->nullable();
            $table->string('receipt_note', 1024)->nullable();
            $table->integer('receipt_message_id')->nullable();
            $table->timestamp('receipt_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('reviewer', 64)->nullable();
            $table->timestamps();

            // A shop's payments by status — the screen's tabs, the receipts waiting for review — and its takings by day (the
            // dashboard's revenue, the daily report: the method, what it brought in — Payment::takings() — and the order,
            // whether a refund was a top-up's); its payments by the day they were made (the screen's dates), with their
            // takings: both summed from the index alone. Named short: the columns' names would pass MySQL's 64.
            $table->index(['bot_id', 'status', 'paid_at', 'payment_method_id', 'amount', 'worth', 'order_id'], 'payments_worth_index');
            $table->index(['bot_id', 'created_at', 'status', 'amount', 'worth'], 'payments_day_index');
            // A method's payments, counted from the index; and the one its gateway's webhook names, by its reference.
            $table->index(['payment_method_id', 'bot_id']);
            $table->index(['payment_method_id', 'reference']);
            // The shop's payments a receipt picture was sent for.
            $table->index(['bot_id', 'receipt_digest']);
            // What a card took in today (its daily cap), summed from the index alone; a card's payments, counted from it —
            // both read without the shop's `bot_id` filter (PaymentCards): a card's payments are its shop's.
            $table->index(['card_id', 'created_at', 'status', 'amount']);
        },

        // The bank's deposit SMS a phone app (Payments\Deposits: ForApp) forwards to the shop, each once (by the app's own
        // id for it): what it said, and what came of it — the card payment it approved, or why none.
        'deposits' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('source', 16);
            $table->string('external_id', 100);
            $table->string('status', 16);
            $table->unsignedBigInteger('amount_rial')->nullable();
            $table->string('bank', 60)->nullable();
            $table->string('sender', 60)->nullable();
            $table->text('body')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            // Each SMS once per shop and source; a shop's deposits newest first (the screen, its tabs), and its old ones
            // pruned by their day.
            $table->unique(['bot_id', 'source', 'external_id']);
            $table->index(['bot_id', 'status', 'created_at']);
            $table->index(['bot_id', 'created_at']);
        },

        /*
         * Payments made straight on a blockchain (Payments\Drivers\Chain): the installation's, no shop's — one wallet may
         * serve several methods and shops, and a transfer pays one payment of them all. A payment is named by its number
         * with no foreign key, on purpose: an amount shown and a transfer spent stay so when the payment's row is gone.
         * Sums are the coin's base units as digits (Drivers\Chain\Units), too long for an integer column.
         *
         * `chain_wallets` — each coin's wallet the shop reads, in the network's one form of an `address`; `account` is where
         * the network keeps the coin's transfers to it (the address itself, but for a token on TON). `cursor` is where the
         * next read goes on from, in the network's own words; `read_at` when the last read that came to the list's end
         * ended; `read_to` the moment, on the network's clock, up to which the list was then whole; before `gap_until`
         * transfers may be missing, the network not listing them. Neither ever goes back. `failures` counts the reads in a
         * row that came no further, the last one made at `failed_at`; `failing_from` is the first of them that the network
         * answered beside, none while it is out of reach. The lease is held by the one reader at work.
         *
         * `chain_transfers` — each transfer that came to a wallet, once: `position` tells apart equal ones of one
         * transaction. `payment_id` is the payment it paid, taken in one conditional update; null for none yet.
         * `held_payment_id` the payment support was told of it for: the first one it held as a stranger's or was more money
         * of, until it is told as a held payment's own, which then takes that one's place (ChainBook::tellOnce()).
         *
         * `chain_asks` — the amount each payment asks (`units`): the shop's ask (`asked`) and a part below its last decimal
         * (`tail`) that no other row of the wallet has, until `until`, well after the shop stops asking; `memo` the comment
         * its transfer is to carry, where the network has one. `opened_at` and `until` are on the network's clock. The shop
         * (`bot_id`) and customer (`user_id`) are kept for the most each may ask at once, with no foreign key as the
         * payment. `looked`: when each transaction named on the payment was last asked about, last came to nothing, and
         * was not known to the network.
         *
         * An address and a transaction's id are told apart by their bytes (`binary`): a letter's case is part of both on TON.
         */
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

            $table->unique(['network', 'coin', 'address']);
        },

        'chain_transfers' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('wallet_id')->constrained('chain_wallets')->restrictOnDelete();
            $table->binary('transaction', 80);
            $table->string('units', 78);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamp('made_at')->nullable();
            $table->string('memo', 16)->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('held_payment_id')->nullable();

            $table->unique(['wallet_id', 'transaction', 'units', 'position'], 'chain_transfers_once_unique');
            // A payment's transfer, by its amount or its memo; those that paid nothing: the late ones, and the oldest, dropped.
            $table->index(['wallet_id', 'units', 'made_at']);
            $table->index(['wallet_id', 'memo']);
            $table->index(['wallet_id', 'payment_id', 'made_at'], 'chain_transfers_unpaid_index');
        },

        'chain_asks' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('wallet_id')->constrained('chain_wallets')->restrictOnDelete();
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('bot_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('asked', 78);
            $table->string('units', 78);
            $table->unsignedSmallInteger('tail');
            $table->string('memo', 16)->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('until')->nullable();
            $table->json('looked')->nullable();

            // One amount a payment however often it is opened; no amount, end of one or memo two payments'.
            $table->unique(['wallet_id', 'payment_id', 'asked']);
            $table->unique(['wallet_id', 'units']);
            $table->unique(['wallet_id', 'tail']);
            $table->unique(['wallet_id', 'memo']);
            // The ones whose time is over, freed.
            $table->index(['wallet_id', 'until']);
        },

        'referral_commissions' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('payment_id')->unique()->constrained('payments')->cascadeOnDelete();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('rate');
            $table->decimal('commission', 14, 2);
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            // What a referrer earned, summed from the index alone with the shop's `bot_id` filter (their numbers — the
            // bot's, the website's, their page's —, the referrers list; its own name: the columns' would pass MySQL's 64
            // characters).
            $table->index(['referrer_id', 'bot_id', 'commission'], 'referral_commissions_earned_index');
        },

        /*
         * The referral program beyond commissions. `referral_bonuses` — the start gift («هدیه شروع») to the referrer and
         * the newcomer, once per newcomer, on joining or on the first purchase (`trigger`). `referral_rewards` — a free plan
         * each time a referrer's buying referrals reach a `milestone`. `referral_alerts` — referrals that look made up
         * («زیرمجموعه فیک»): why, and how many.
         */
        'referral_bonuses' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('invitee_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('referrer_amount', 14, 2)->default(0);
            $table->decimal('invitee_amount', 14, 2)->default(0);
            $table->string('trigger', 16);
            $table->timestamp('created_at')->nullable();

            $table->index('referrer_id');
        },

        'referral_rewards' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('milestone');
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['referrer_id', 'milestone']);
        },

        'referral_alerts' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 32);
            $table->unsignedInteger('count')->default(0);
            $table->timestamp('created_at')->nullable();

            $table->index(['referrer_id', 'created_at']);
            $table->index(['bot_id', 'created_at']);
        },

        'traffic_transactions' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->constrained('bots')->restrictOnDelete();
            $table->string('type', 16);
            $table->bigInteger('bytes');
            $table->bigInteger('balance_after');
            $table->string('description', 255)->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('reviewer', 191)->nullable();
            // The Idempotency-Key of the owner's adjustment that wrote the line; null for every other line.
            $table->string('request_key', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            // A bot's balance off the index alone, as a wallet's: the charge that locks its last line locks that line only.
            $table->index(['bot_id', 'id', 'balance_after'], 'traffic_transactions_balance_index');
            $table->index('order_id');
            // A key answered by the one line it wrote (TrafficPool::adjust()).
            $table->unique(['bot_id', 'request_key']);
        },

        /*
         * Support tickets (Support\Services\Tickets). `tickets` — a customer's question («تیکت») from the website or the
         * bot, maybe about a service: `status` open (waiting on support), answered or closed; `last_message_at` orders every
         * list; `customer_unread` says support wrote since they last read; a closed one may carry a `rating`.
         *
         * `ticket_messages` — the conversation: `author`, support's `reviewer`, the `body`, at most one picture (Telegram's
         * `attachment_file_id`, or an upload's `attachment_path` under storage/uploads/tickets, cleared 30 days after the
         * ticket closes while `attachment_name` stays), and the `channel` it was written in.
         */
        'tickets' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('subject', 120);
            $table->string('status', 16)->default('open');
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->timestamp('last_message_at')->nullable();
            $table->boolean('customer_unread')->default(false);
            // When support last read it (opened it in a panel or answered it): the customer's messages up to then show as read.
            $table->timestamp('support_read_at')->nullable();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->string('rating_note', 500)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            // A customer's tickets, the latest activity first, a page at a time (the website's list).
            $table->index(['user_id', 'last_message_at']);
            // A shop's tickets by status, the latest activity first — the panels' tabs —, and the open ones counted off
            // the index alone (the queue: the sidebar, the dashboard, the list's own count).
            $table->index(['bot_id', 'status', 'last_message_at']);
            // The tickets about a service, let go of as it is deleted (the foreign key's).
            $table->index('subscription_id');
        },

        'ticket_messages' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->string('author', 16);
            $table->string('reviewer', 191)->nullable();
            $table->text('body');
            $table->string('attachment_file_id', 255)->nullable();
            $table->string('attachment_path', 100)->nullable();
            $table->string('attachment_name', 255)->nullable();
            $table->string('channel', 8);
            // The Idempotency-Key of the request that wrote it: support's answer (a panel, the website's admin API), or the
            // customer's message (the website, the mini app); null without one.
            $table->string('request_key', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            // A ticket's conversation in order (its page), and its messages counted from the index (the panels' list).
            $table->index(['ticket_id', 'id']);
            // A key answered by the one message it wrote (Tickets::answer(), write()).
            $table->unique(['ticket_id', 'request_key']);
            // The uploaded pictures the shop keeps still — few: a customer's are a budget's, and they go a while after
            // their ticket closed — read from the index alone for the housekeeping that lets them go
            // (TicketAttachments::prune()), never every message of every ticket closed.
            $table->index('attachment_path');
        },

        /*
         * Customers' reviews of the shop («نظرات»), written on its website and shown once approved: the writer (null for a
         * guest), the `name` signed, a `rating` of 1–5, the `body`, a `context` line, an `avatar` key from the site's own
         * set (never an address), `status` pending, approved or rejected, and who decided it, when.
         */
        'reviews' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 64);
            $table->unsignedTinyInteger('rating');
            $table->string('body', 600);
            $table->string('context', 100)->nullable();
            $table->string('avatar', 32)->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('reviewer', 191)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            // A shop's reviews by status, the newest first — the website's approved ones and the panels' tabs, a page at a
            // time —, counted, and their ratings averaged, from the index alone (the website's summary, the queue's
            // pending count, each list's own).
            $table->index(['bot_id', 'status', 'id', 'rating']);
            // A customer's reviews, carried to the account that stays by a merge and let go of as theirs goes (the
            // foreign key's).
            $table->index('user_id');
        },

        /*
         * «آموزش» (Tutorials): how to connect, each shop its own, under the bot's «📚 آموزش», in the mini app and on the
         * website. `tutorial_platforms` — a device («🤖 اندروید»), its name unique in the shop: its `kind` (android, ios,
         * windows, macos, linux, tv or other — the mini app shows the customer's own first) and a `note` above its guides.
         *
         * `tutorial_guides` — a platform's guides, usually one VPN app each, its title unique on its platform: the steps
         * (`body`), install `links` (a list of label and address), the address that hands the app a subscription link
         * (`import_url`, the mini app's «اتصال سریع») and whether it is ⭐ `featured`.
         *
         * `tutorial_media` — a guide's pictures, videos, GIFs, files and links (`kind`): a file in storage/uploads/tutorials
         * (`path`, the shop's own sub-folder; never in a backup), a Telegram file id of the bot `telegram_bot` names (a
         * file id is one bot's), or both; a link's `url` and button `label`.
         *
         * Every shop starts with the default devices and guides (Tutorials\Support\Defaults): the main shop's below.
         */
        'tutorial_platforms' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('name', 64);
            // The premium emoji the bot draws for the name's leading emoji (Telegram\Texts\PremiumText); null for none.
            $table->string('emoji_id', 20)->nullable();
            $table->string('kind', 16)->default('other');
            $table->text('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort')->default(0);
            $table->timestamps();

            $table->unique(['bot_id', 'name']);
            $table->index(['bot_id', 'is_active', 'sort']);
        },

        'tutorial_guides' => static function (Blueprint $table): void {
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
            // A shop's platform's guides in order (named: the default name would pass MySQL's 64 characters after the
            // longest prefix).
            $table->index(['bot_id', 'platform_id', 'is_active', 'sort'], 'tutorial_guides_list_index');
        },

        'tutorial_media' => static function (Blueprint $table): void {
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
        },

        /*
         * Each bot's own Telegram state.
         *
         * `telegram_updates` — every update a bot took, recorded before it is served so one Telegram sends again is served
         * once; kept two days (ReceivedUpdates::KEEP_HOURS). `chat_id` is the chat it counts against, so a chat faster than
         * a person is left unanswered while it keeps on.
         *
         * `telegram_sessions` — one row per chat: the conversation `state` and `data` (keys starting with `_` are the
         * chat's own facts and outlive a flow; the rest is the step's scratch).
         *
         * `bot_channels` — the channels a customer must join first; the bot must be an admin there (`bot_is_admin`, the
         * last check's finding). Each row has a public `username` or a private `invite_link`.
         *
         * `broadcasts` — a bot admin's /broadcast: their own message copied or forwarded to an `audience`, in batches past
         * the `last_user_id` cursor under a lease, with link `buttons` and optional pins (`broadcast_pins` keeps where).
         * `progress_message_id` is the admin's live progress message. A row of `kind` unpin takes its `source_id`'s pins
         * off again; it has no message of its own.
         *
         * `report_topics` — the topics the bot made in its report group, one per `topic`; a null `thread_id` is one being
         * made by whoever holds the lease, so two processes never make it twice.
         *
         * `report_messages` — the report group's queue (Telegram takes 20 a minute in a group), sent by `priority` then in
         * order, waiting out a flood limit instead of being lost. A receipt sent in the bot is copied
         * (`copy_chat_id`/`copy_message_id`), a picture the shop keeps sent from `photo_path`. `ref` / `reply_ref` /
         * `clears_buttons` thread a report under an earlier one and take its buttons off; `ticket_id` keeps a ticket's
         * reports while it is open. A message the bot writes in the group outside the queue (a rejection's prompt) is
         * recorded as one sent, so a reply is matched by the message it answers, never by its text.
         *
         * `custom_emojis` — the premium emoji an admin showed the bot (/emoji), for the editors' picker: the plain `emoji`
         * it stands for, a still picture (`file_id`), and how Telegram draws it (`format`, `animation_file_id`,
         * `repaint`).
         */
        'telegram_updates' => static function (Blueprint $table): void {
            $table->foreignId('bot_id')->constrained('bots')->restrictOnDelete();
            $table->unsignedBigInteger('update_id');
            $table->bigInteger('chat_id')->nullable();
            $table->timestamp('received_at')->useCurrent();

            $table->primary(['bot_id', 'update_id']);
            $table->index('received_at');
            // A chat's pace, counted off the index (named: the default name would pass MySQL's 64 characters).
            $table->index(['bot_id', 'chat_id', 'received_at'], 'telegram_updates_pace_index');
        },

        'telegram_sessions' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->bigInteger('chat_id');
            $table->string('state', 128)->nullable();
            $table->json('data')->nullable();

            $table->unique(['bot_id', 'chat_id']);
        },

        'bot_channels' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->bigInteger('chat_id');
            $table->string('type', 16);
            $table->string('title', 128);
            $table->string('username', 64)->nullable();
            $table->string('invite_link', 255)->nullable();
            $table->boolean('bot_is_admin')->default(true);
            $table->timestamp('checked_at')->nullable();
            $table->integer('sort')->default(0);
            $table->timestamps();

            $table->unique(['bot_id', 'chat_id']);
        },

        'broadcasts' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('kind', 8)->default('message');
            $table->foreignId('source_id')->nullable()->constrained('broadcasts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reviewer', 191)->nullable();
            $table->integer('message_id')->nullable();
            $table->string('mode', 8)->nullable();
            $table->string('audience', 16)->nullable();
            $table->unsignedBigInteger('audience_id')->nullable();
            $table->boolean('pin')->default(false);
            $table->json('buttons')->nullable();
            $table->string('content', 16)->nullable();
            $table->string('excerpt', 255)->nullable();
            $table->string('status', 16)->default('sending');
            $table->integer('total')->default(0);
            $table->integer('sent')->default(0);
            $table->integer('blocked')->default(0);
            $table->integer('failed')->default(0);
            $table->unsignedBigInteger('last_user_id')->default(0);
            // The customer claimed and not counted yet: still the cursor's when a run is taken over, its worker died at them.
            $table->unsignedBigInteger('sending_to')->nullable();
            // Of `failed`, the customers a worker died at: whether the message reached them nobody knows.
            $table->unsignedInteger('interrupted')->default(0);
            $table->integer('progress_message_id')->nullable();
            $table->string('lease_token', 32)->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index('status');
        },

        'broadcast_pins' => static function (Blueprint $table): void {
            $table->foreignId('broadcast_id')->constrained('broadcasts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->integer('message_id');

            $table->primary(['broadcast_id', 'user_id']);
        },

        /*
         * `report_chats` — each bot's report group (Telegram\Reports\ReportGroupState): the group connected, what keeps
         * reports from it (`problem`), until when sending waits (`paused_until`), the connect link's one-time `code`
         * (encrypted) and the last group that could not be connected (`attempt_*`). Runtime state, read afresh.
         */
        'report_chats' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->unique()->constrained('bots')->restrictOnDelete();
            $table->bigInteger('chat_id')->nullable();
            $table->string('title', 128)->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->string('problem', 32)->nullable();
            $table->timestamp('paused_until')->nullable();
            $table->text('code')->nullable();
            $table->timestamp('code_expires_at')->nullable();
            $table->string('attempt_title', 128)->nullable();
            $table->string('attempt_problem', 32)->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamps();
        },

        'report_topics' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('topic', 32);
            $table->integer('thread_id')->nullable();
            $table->string('lease_token', 32)->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->timestamps();

            $table->unique(['bot_id', 'topic']);
        },

        'report_messages' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('topic', 32);
            $table->unsignedTinyInteger('priority')->default(1);
            $table->text('text');
            $table->bigInteger('copy_chat_id')->nullable();
            $table->integer('copy_message_id')->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->json('keyboard')->nullable();
            $table->string('ref', 64)->nullable();
            $table->unsignedBigInteger('ticket_id')->nullable();
            $table->string('reply_ref', 64)->nullable();
            $table->boolean('clears_buttons')->default(false);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('lease_token', 32)->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->bigInteger('chat_id')->nullable();
            $table->integer('message_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamps();

            // A bot's queue in sending order, and what it sent in the last minute, read off the index.
            $table->index(['bot_id', 'sent_at', 'failed_at', 'priority'], 'report_messages_queue_index');
            // Pruning: reports of no ticket under a null `ticket_id` (ReportSender::prune()), a ticket's by its ticket
            // (pruneTickets()), so the reports kept for open tickets are never read again.
            $table->index(['bot_id', 'ticket_id', 'sent_at', 'failed_at'], 'report_messages_pruning_index');
            $table->index('ref');
            // The report an admin's reply answers, by the message it replied to (Reports\TicketReplies).
            $table->index(['chat_id', 'message_id']);
        },

        'custom_emojis' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('emoji_id', 32);
            $table->string('emoji', 32);
            $table->string('file_id', 255)->nullable();
            $table->string('format', 8)->nullable();
            $table->string('animation_file_id', 255)->nullable();
            $table->boolean('repaint')->default(false);
            $table->timestamps();

            $table->unique(['bot_id', 'emoji_id']);
        },

        /*
         * «انتقال از ربات دیگر» (Imports): another bot's data brought into a shop. `imports` — one import: the bot it is
         * from (`migrator`, the driver's key), how its data arrives (`source`: a backup file or its database) and its
         * `phase` (Imports\Enums\ImportPhase). Reading keeps the source's cursor (`reading`), a database's connection
         * encrypted (`connection`, gone once read), and the tables it found (`schema`); then what the data holds
         * (`survey`), the panels' connections encrypted (`panels`), the owner's `choices`, and, importing, the `stage`
         * and the last staged row it wrote (`cursor`), what each kind came to (`counts`), and why it failed (`error`).
         *
         * `import_rows` — the staged copy, its rows' `id` their seq: only the tables and columns the migrator reads, each
         * row a JSON object of strings and nulls, its secrets encrypted; deleted once the import ends.
         *
         * `import_links` — what an import brought, each thing of the other bot by its own key (`source_key`) and what it
         * became here (`target_id`): what a later import of the same bot recognises and does not bring twice.
         *
         * `import_problems` — what an import could not bring, and why (Imports\Enums\ProblemReason), for its report.
         */
        'imports' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('migrator', 32);
            $table->string('source', 16);
            $table->string('phase', 16);
            $table->string('file_name', 191)->nullable();
            $table->json('reading')->nullable();
            $table->text('connection')->nullable();
            $table->json('schema')->nullable();
            $table->string('version', 32)->nullable();
            $table->json('survey')->nullable();
            $table->text('panels')->nullable();
            $table->json('choices')->nullable();
            $table->string('stage', 24)->nullable();
            $table->unsignedBigInteger('cursor')->default(0);
            $table->json('counts')->nullable();
            $table->text('error')->nullable();
            $table->string('reviewer', 64)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index('phase');
        },

        'import_rows' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('import_id')->constrained('imports')->cascadeOnDelete();
            $table->string('table_name', 64);
            $table->longText('data');

            // A table's rows in order, after a seq.
            $table->index(['import_id', 'table_name', 'id']);
        },

        'import_links' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
            $table->string('migrator', 32);
            $table->string('kind', 24);
            $table->string('source_key', 191);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->foreignId('import_id')->nullable()->constrained('imports')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            // Named: the default name would pass MySQL's 64 characters after the longest prefix.
            $table->unique(['bot_id', 'migrator', 'kind', 'source_key'], 'import_links_source_unique');
        },

        'import_problems' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('import_id')->constrained('imports')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->string('source_key', 191);
            $table->string('reason', 32);
            $table->string('detail', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            // A report's problems by reason, and by kind.
            $table->index(['import_id', 'reason']);
            $table->index(['import_id', 'kind']);
        },

        /*
         * «نرخ ارز» (Rates): the installation's one set of exchange rates, the owner's, in Toman per unit — kept as text
         * in the decimals' own form ("295699", "13828245455.12345678"), never a float: SQLite keeps a decimal column's
         * value as one, and a rate is compared, accepted and shown exactly as read.
         *
         * `exchange_rates` — a row a currency (Rates\Enums\Currency): its `live_rate`, the last good read of its
         * sources (`source`, at `fetched_at`; `source_time` when the source dated it), and its `pricing_rate`, what every
         * price in it comes to Toman at (moved to the live rate only past the owner's threshold, at `priced_at`) — both
         * before the owner's markup. `status` is where it stands (RateStatus: missing, waiting, fresh, held); a rate the
         * spike guard holds, or a first rate waiting for the owner, is `held_rate` (from `held_source`, read at
         * `held_at`: when it was read, or priced if earlier). `last_error` is why the last run read nothing new;
         * `held_alerted` and `stale_alerted` keep each alert to the report group to once an episode, and
         * `held_alerted_at` a hold's to once in a few hours, however it flaps (RateUpdater::ALERT_COOLDOWN_HOURS).
         *
         * `exchange_rate_history` — what each run changed (`event`: live, pricing, held, waiting, accepted, manual),
         * kept a few days (RateUpdater::HISTORY_DAYS): the spike guard reads the rate a window began at from it.
         */
        'exchange_rates' => static function (Blueprint $table): void {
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
        },

        'exchange_rate_history' => static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('currency', 8);
            $table->string('event', 16);
            $table->string('rate', 32);
            $table->string('source', 32)->nullable();
            $table->timestamp('created_at')->nullable();

            // A currency's changes in order; the oldest pruned.
            $table->index(['currency', 'created_at']);
            $table->index('created_at');
        },
    ],

    // The rows a new shop starts with, put into a table when it is made (never by a rebuild).
    'rows' => [
        // The main bot (its token lives in config.php).
        'bots' => static fn(): array => [
            ['id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ],
        // The wallet and the outside row (money support took outside the shop): the payment methods every shop has (an
        // agent's shop gets its own as it opens).
        'payment_methods' => static fn(): array => [
            ['driver' => WalletGateway::key(), 'label' => WalletGateway::label(), 'config' => '[]', 'enabled' => true, 'sort' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['driver' => OutsideGateway::key(), 'label' => OutsideGateway::label(), 'config' => '[]', 'enabled' => true, 'sort' => 2, 'created_at' => now(), 'updated_at' => now()],
        ],
        // The default «آموزش»: its devices, then their guides (an agent's shop gets its own as it opens).
        'tutorial_platforms' => static fn(): array => Defaults::platformRows(now()),
        'tutorial_guides' => static fn(): array => Defaults::guideRows(now()),
    ],
];
