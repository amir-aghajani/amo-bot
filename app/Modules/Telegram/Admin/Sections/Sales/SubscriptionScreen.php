<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Sales;

use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Telegram\Admin\Door\ApiFile;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerRowsScreen;
use App\Modules\Telegram\Admin\Sections\Owner\Servers\ServerScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Support\Text;

/**
 * One service (the panel's service dialog, GET /subscriptions/{id}): its summary card as of the panel's last answer
 * (who, plan, server, devices, renewal, moments), its traffic and its time each with a bar of what is used, its link —
 * tapped or «📋 کپی لینک», copied — and its configs (one that is a file by its name, with a button that sends it) and
 * its username and password (each copied by its button) as its server delivers them («تحویل سرویس»), and every
 * operation its state allows (`actions`): «📥 به‌روزرسانی از پنل», «🎁 افزایش زمان و حجم» (ExtendScreen), switch it off
 * (asked first, a note for the customer or none) or on, move it to another server (a server picked, asked first; a
 * previous server that does not answer asks whether to move without it), hand it to another customer (their Telegram
 * id, whom it names shown before anything is sent) and delete it — asked first, with what would go back to the
 * customer's wallet (SubscriptionRefund). On the seat's own service (Customer::own()) only «📥 به‌روزرسانی از پنل» and
 * the link are offered: the rest is another admin's. A service the wallet pays as it is used («پرداخت به ازای مصرف»)
 * shows its meter in place of its traffic and time (ServiceMeter) and is never extended nor handed over (its `actions`
 * say so); its delete gives nothing back and never leaves its client.
 *
 * Actions (each with the service's id): `cf` (the place of a config that is a file: sends it), `sy`, `en`, `di` (asks)
 * → `dig` | `din`; `mv` (servers; page) → `mvs` (server: asks) → `mvg` (server) → `mvl` (server: without the previous
 * one); `tr` (asks the id) → `trg` (Telegram id); the delete's, SubscriptionRefund::ACTIONS.
 */
final class SubscriptionScreen extends BaseScreen
{
    public const ID = 'sbv';

    /** The way to move a service, and the picker's title. */
    public const MOVE = Sales::MOVE . ' انتقال به سرور دیگر';

    /** What moving a service does; of several, «هر» before it (MoveScreen). */
    public const MOVING = 'سرویس با زمان و حجم باقی‌مانده‌اش روی سرور مقصد ساخته و از سرور قبلی حذف می‌شود؛ لینک، کانفیگ‌ها و نام کاربری و رمزش عوض می‌شود و آنچه سرور مقصد تحویل می‌دهد (لینک اشتراک، کانفیگ‌ها یا نام کاربری و رمز) در تلگرام یا با ایمیل برای مشتری می‌رود. اگر سرور قبلی جواب ندهد، می‌پرسیم بدون حذف از آن ادامه دهیم یا انتقال لغو شود.';

    /** What its own server, picked for a service whose move was cut short, does (the panel's MoveDialog says the same). */
    private const ANEW = 'انتقال قبلی این سرویس نیمه‌کاره مانده است. اگر سرور مقصد آن انتقال دیگر جواب نمی‌دهد، می‌توانید همین سرور فعلی را هم انتخاب کنید تا سرویس همین‌جا دوباره ساخته شود. لینک مشتری عوض می‌شود و مصرفی که بعد از آخرین همگام‌سازی داشته حساب نمی‌شود.';

    /** The configs' section, in a word. */
    private const CONFIGS = '📄';

    /**
     * The most of the screen the configs take (characters of HTML): the rest of the card stays whole under Telegram's
     * length (View), the configs past it counted.
     */
    private const CONFIGS_MOST = 2000;

    /** The most configs that are files the screen has a button for: the rest are in the panel. */
    private const FILES_MOST = 10;

    /** The username and password's section, in a word. */
    private const CREDENTIALS = '🔐';

    /** The longest username or password the screen shows (characters): beyond it, the panel shows it whole. */
    private const CREDENTIAL_MOST = 512;

    public function show(Admin $admin, array $args): View
    {
        CustomerRowsScreen::opened($admin, self::ID, self::id($args), $args);

        return $this->view($admin, self::service($admin, self::id($args)));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        switch ($action) {
            case 'cf':
                return $this->sendFile($admin, $id, $args);
            case 'sy':
                $service = self::row($admin->api->post("/subscriptions/{$id}/sync"));
                if (($service['status'] ?? '') === 'deleted') {
                    $admin->alert('کلاینت ' . self::name($service) . ' روی پنل پیدا نشد؛ اشتراک حذف‌شده علامت خورد.');
                } else {
                    $admin->notice(Sales::SYNC . ' سرویس ' . self::name($service) . ' از پنل به‌روز شد');
                }

                return $this->view($admin, $service);
            case 'en':
                $service = self::row($admin->api->post("/subscriptions/{$id}/enable"));
                $stillOff = ServiceMeter::stillOff($service);
                if ($stillOff !== null) {
                    $admin->alert('سرویس ' . self::name($service) . ' ' . $stillOff . '.');
                } else {
                    $admin->notice('✅ سرویس ' . self::name($service) . ' دوباره فعال شد');
                }

                return $this->view($admin, $service);
            case 'di':
                $service = self::service($admin, $id);

                return Sales::choose(
                    $admin,
                    'سرویس ' . self::name($service) . ' غیرفعال شود؟',
                    'کلاینت روی پنل خاموش می‌شود و تا فعال شدن دوباره وصل نمی‌شود. مشتری در تلگرام یا با ایمیل خبردار می‌شود.',
                    true,
                    Button::to(Sales::WITH_NOTE, self::ID, 'din', $id),
                    Button::to(Sales::WITHOUT_NOTE, self::ID, 'dig', $id),
                    Button::to(Words::CANCEL, self::ID, 'show', $id),
                );
            case 'dig':
                return $this->disabled($admin, $id, null);
            case 'din':
                return $admin->ask((new Prompt('توضیح برای مشتری', self::ID, 'din', [$id], 'مشتری این متن را با خبر غیرفعال شدن سرویسش می‌بیند.'))
                    ->example('استفاده خارج از قوانین')
                    ->limits(Sales::NOTE_LIMIT));
            case 'mv':
                return $this->servers($admin, self::service($admin, $id), self::page($args, 1));
            case 'mvs':
                $service = self::service($admin, $id);
                $target = Sales::serverName($admin, self::id($args, 1));

                return Sales::choose(
                    $admin,
                    'سرویس ' . self::name($service) . ' به «' . $target . '» منتقل شود؟',
                    Fmt::e(self::onItsOwn($service, self::id($args, 1)) ? self::ANEW : self::MOVING),
                    false,
                    Button::to(Words::yes('منتقل شود'), self::ID, 'mvg', $id, self::id($args, 1)),
                    Button::to(Words::CANCEL, self::ID, 'show', $id),
                );
            case 'mvg':
            case 'mvl':
                // «بدون حذف» was asked of the server it was on: moved since, its client there is another's to leave.
                if ($action === 'mvl' && !$admin->stillAbout($args, self::serverId($service = self::service($admin, $id)))) {
                    return $this->view($admin, $service);
                }

                return $this->moved($admin, $id, self::id($args, 1), $action === 'mvl');
            case 'tr':
                return $admin->ask((new Prompt('شناسه عددی تلگرام مشتری جدید', self::ID, 'tr', [$id], 'مشتری باید یک بار ربات این فروشگاه را استارت کرده باشد؛ پیش از انتقال، نامش را می‌بینید.'))
                    ->example('123456789')
                    ->limits('فقط عدد'));
            case 'trg':
                $service = self::row($admin->api->post("/subscriptions/{$id}/transfer", ['telegram_id' => self::id($args, 1)]));
                $admin->notice(Sales::HAND_OVER . ' سرویس ' . self::name($service) . ' به ' . Sales::customer(Json::part($service, 'user')) . ' منتقل شد');

                return $this->view($admin, $service);
        }
        if (in_array($action, SubscriptionRefund::ACTIONS, true)) {
            return SubscriptionRefund::act($admin, $action, $id, $args);
        }

        return $this->show($admin, $args);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $id = self::id($args);
        if (in_array($action, SubscriptionRefund::ANSWERS, true)) {
            return SubscriptionRefund::input($admin, $action, $id, $args, $answer);
        }

        return match ($action) {
            'din' => $this->disabled($admin, $id, $answer->text()),
            // As typed: the API reads the id (Input::telegramIdOf()) and refuses «52 52», never 5252.
            'tr' => $this->recipient($admin, $id, $answer->text()),
            default => $this->show($admin, $args),
        };
    }

    /**
     * A config of the service that is a file, sent under the screen (button `cf`: its place, and a mark of the config
     * and the customer it was drawn for) — while the service still offers it as the button did: one changed or handed to
     * another customer since, or a service gone from its panel, is said so, the screen drawn again as it is now.
     *
     * @param list<string> $args
     */
    private function sendFile(Admin $admin, int $id, array $args): View
    {
        $service = self::service($admin, $id);
        $config = (self::kept($service) ?? [])[self::id($args, 1)] ?? '';
        if (($service['status'] ?? '') === 'deleted') {
            $admin->alert(Words::CHANGED_SINCE);
        } elseif ($admin->stillAbout($args, $config, self::customerId($service))) {
            $file = ConfigFile::read($config);
            if ($file !== null && $admin->send(new ApiFile($file->text, 'text/plain', $file->name), 'کانفیگ سرویس ' . Fmt::e(self::name($service)))) {
                $admin->notice('📎 فایل ' . Text::isolated($file->name) . ' فرستاده شد');
            }
        }

        return $this->view($admin, $service);
    }

    /**
     * The customer whose service it is.
     *
     * @param array<string, mixed> $service
     */
    private static function customerId(array $service): int
    {
        return (int) (Json::part($service, 'user')['id'] ?? 0);
    }

    /**
     * The service's configs as last read from its panel; null when they never were.
     *
     * @param array<string, mixed> $service
     * @return list<string>|null
     */
    private static function kept(array $service): ?array
    {
        return is_array($service['configs'] ?? null) ? array_values(array_filter($service['configs'], is_string(...))) : null;
    }

    /**
     * A button for each config that is a file, FILES_MOST at most: it sends the file — marked with the config and the
     * customer whose it is.
     *
     * @param list<string> $configs
     * @return list<Button>
     */
    private static function fileButtons(int $id, int $customer, array $configs): array
    {
        $buttons = [];
        foreach ($configs as $i => $config) {
            $file = ConfigFile::read($config);
            if ($file !== null && count($buttons) < self::FILES_MOST) {
                $buttons[] = Button::to('📎 دریافت فایل ' . Text::isolated(Fmt::cut($file->name, 30)), self::ID, 'cf', $id, $i)->about($config, $customer);
            }
        }

        return $buttons;
    }

    /**
     * The service `$id` as GET /subscriptions/{id} answers it.
     *
     * @return array<string, mixed>
     */
    public static function service(Admin $admin, int $id): array
    {
        return self::row($admin->api->get("/subscriptions/{$id}"));
    }

    /**
     * The service an answer carries.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function row(array $answer): array
    {
        return Json::part($answer, 'subscription');
    }

    /**
     * The client's name on its panel, isolated in a Persian line.
     *
     * @param array<string, mixed> $service
     */
    public static function name(array $service): string
    {
        return Text::isolated((string) ($service['name'] ?? ''));
    }

    /**
     * The server the service is on.
     *
     * @param array<string, mixed> $service
     */
    private static function serverId(array $service): int
    {
        return (int) (Json::part($service, 'server')['id'] ?? 0);
    }

    /**
     * Whether `$server` is the one the service is on: made anew there, not moved.
     *
     * @param array<string, mixed> $service
     */
    private static function onItsOwn(array $service, int $server): bool
    {
        return self::serverId($service) === $server;
    }

    private function disabled(Admin $admin, int $id, ?string $note): View
    {
        $service = self::row($admin->api->post("/subscriptions/{$id}/disable", $note === null ? null : ['note' => $note]));
        $admin->notice('⏸ سرویس ' . self::name($service) . ' غیرفعال شد');

        return $this->view($admin, $service);
    }

    /**
     * «🔀 انتقال به سرور دیگر»: the servers it may go to, View::CHOICES_MOST a page (page `$page`) — those that cannot take
     * it now listed with the server's reason. Its own server among them only after a move cut short (`move_cut_short`).
     *
     * @param array<string, mixed> $service
     */
    private function servers(Admin $admin, array $service, int $page): View
    {
        $id = (int) ($service['id'] ?? 0);
        $server = Json::part($service, 'server');
        $anew = Json::on($service, 'move_cut_short');
        [$choices, $closed] = Sales::targets($admin, $anew ? [] : [self::serverId($service)], self::ID, 'mvs', [$id]);
        $view = View::make(self::MOVE, ...Sales::under(Sales::SERVICES, self::name($service)))
            ->card(['سرور فعلی' => Fmt::e(Fmt::name((string) ($server['name'] ?? '')))]);
        if ($anew) {
            $view->line()->line('⚠️ ' . Fmt::e(self::ANEW));
        }
        if ($closed !== []) {
            $view->section('⛔️ سرورهایی که الان سرویس نمی‌گیرند')->lines(...$closed);
        }
        if ($choices === []) {
            $view->line()->line('سروری نیست که این سرویس الان به آن منتقل شود.');
        }

        return $view->paged(1, $choices, $page, static fn(int $to): array => [self::ID, 'mv', [$id, $to]])->help(Fmt::e(self::MOVING))->back(self::ID, 'show', $id);
    }

    /**
     * Move the service to `$server` — without its previous server when `$leave` —: the service as it then is; a previous
     * server that does not answer asks whether to go on without it (its client left there until it answers, then removed
     * by itself).
     */
    private function moved(Admin $admin, int $id, int $server, bool $leave): View
    {
        try {
            $service = self::row($admin->api->post("/subscriptions/{$id}/move", ['server_id' => $server, 'leave_previous' => $leave]));
        } catch (ApiRefusal $refusal) {
            $previous = $refusal->field('previous');
            if ($previous === null || $leave) {
                throw $refusal;
            }
            $service = self::service($admin, $id);
            $from = Fmt::name((string) (Json::part($service, 'server')['name'] ?? ''));

            return Sales::choose(
                $admin,
                'سرور قبلی جواب نداد',
                '⚠️ ' . Fmt::e($previous) . "\n" . Fmt::e(self::onItsOwn($service, $server)
                    ? 'سرویس روی همین سرور «' . $from . '» دوباره ساخته شود؟ کلاینت‌های قبلی، هر وقت پنلشان جواب بدهد، خودکار حذف می‌شوند.'
                    : 'بدون حذف از «' . $from . '» منتقل شود؟ کلاینت قبلی روی آن سرور می‌ماند تا سرور دوباره جواب بدهد، بعد خودکار حذف می‌شود.'),
                false,
                Button::to(Sales::MOVE . ' انتقال بدون حذف از سرور قبلی', self::ID, 'mvl', $id, $server)->about(self::serverId($service)),
                Button::to(Words::CANCEL, self::ID, 'show', $id),
            );
        }
        $to = Fmt::name((string) (Json::part($service, 'server')['name'] ?? ''));
        $admin->notice(Sales::MOVE . ' سرویس ' . self::name($service) . ' به «' . $to . '» منتقل شد' . ($leave ? '؛ کلاینت قبلی روی سرور قبلی ماند' : ''));

        return $this->view($admin, $service);
    }

    /**
     * Whom the typed Telegram id names — the server's own look-up, refusing as the transfer would (its words over the
     * question, which still waits) —, before anything is sent: asked to confirm.
     */
    private function recipient(Admin $admin, int $id, string $telegram): View
    {
        $recipient = Json::part($admin->api->get("/subscriptions/{$id}/transfer", ['telegram_id' => $telegram]), 'recipient');
        $service = self::service($admin, $id);
        $to = (int) ($recipient['telegram_id'] ?? 0);

        return Sales::choose(
            $admin,
            'سرویس ' . self::name($service) . ' به ' . Sales::customer($recipient) . ' منتقل شود؟',
            Sales::quote(Sales::customerFacts($recipient)) . "\n" . Fmt::e('سرویس با همین لینک، زمان و حجم به حساب مشتری دیگری می‌رود و «تمدید خودکار» آن خاموش می‌شود. هر دو مشتری در تلگرام یا با ایمیل خبردار می‌شوند. دستگاه‌های مشتری قبلی تا وقتی مشتری جدید «تغییر لینک» را نزند وصل می‌مانند.'),
            false,
            Button::to(Words::yes('به این مشتری منتقل شود'), self::ID, 'trg', $id, $to),
            Button::to(Words::CANCEL, self::ID, 'show', $id),
        );
    }

    /**
     * The service's time (HTML lines): when it ends, as the bot words it — its date and what is left («حجم تمام شده» once
     * its traffic is used up), a bar of the term used while it runs —, its term while it waits for the first connection,
     * never — or, deleted, the date on record —; then the period it was renewed into and the shop's own removal of it,
     * when they are coming.
     *
     * @param array<string, mixed> $service
     * @return list<string>
     */
    private static function time(array $service): array
    {
        $expires = Json::text($service, 'expires_at');
        $hours = (int) ($service['duration_hours'] ?? 0);
        $next = Json::part($service, 'next_period');
        $removes = Json::text($service, 'removes_at');
        $lines = [];
        if (($service['status'] ?? '') === 'deleted') {
            $lines[] = 'پایان: ' . ($expires === null ? Fmt::NONE : Fmt::date($expires));
        } elseif ($expires === null) {
            $lines[] = $hours > 0 ? 'در انتظار اولین اتصال · ' . Fmt::hours($hours) . ' از اولین اتصال' : 'بدون تاریخ پایان (نامحدود)';
        } else {
            $end = Fmt::moment($expires);
            $start = Fmt::moment(Json::text($service, 'starts_at'));
            // Its traffic used up before its date: said so in place of the days left, as the customer's card says it.
            $traffic = Json::part($service, 'traffic');
            $depleted = (int) ($traffic['limit'] ?? 0) > 0 && (int) ($traffic['used'] ?? 0) >= (int) ($traffic['limit'] ?? 0);
            $lines[] = 'پایان: <b>' . Fmt::e(Messages::expiry($end, $hours, $depleted)) . '</b>' . (Json::on($service, 'expiring_soon') ? ' ⏳' : '');
            if ($end !== null && $start !== null && $end > $start) {
                $lines[] = Fmt::bar(now()->getTimestamp() - $start->getTimestamp(), $end->getTimestamp() - $start->getTimestamp()) . ' · مدت ' . Fmt::hours($hours);
            } elseif ($hours > 0) {
                $lines[] = 'مدت: ' . Fmt::hours($hours);
            }
        }
        if ($next !== []) {
            $lines[] = 'دوره بعدی: از ' . Fmt::date(Json::text($next, 'starts_at')) . '، حداکثر ' . Fmt::bytes((int) ($next['traffic'] ?? 0)) . ' <i>(تمدید شده؛ حجم مصرف‌نشده دوره فعلی تا آن روز قابل استفاده است)</i>';
        }
        if ($removes !== null) {
            $lines[] = 'حذف خودکار: ' . Sales::removal($removes);
        }

        return $lines;
    }

    /**
     * Traffic used against the quota (HTML lines): the amounts and the share, and a bar — or unlimited.
     *
     * @param array<string, mixed> $traffic
     * @return list<string>
     */
    private static function usage(array $traffic): array
    {
        $used = (int) ($traffic['used'] ?? 0);
        $limit = (int) ($traffic['limit'] ?? 0);
        if ($limit <= 0) {
            return ['<b>' . Fmt::bytes($used) . '</b> مصرف · حجم نامحدود'];
        }

        return [
            '<b>' . Fmt::bytes($used) . '</b> از ' . Fmt::bytes($limit) . ' · ' . Fmt::bytes(max(0, $limit - $used)) . ' مانده',
            Fmt::bar($used, $limit) . ' ' . Messages::percent($used, $limit),
        ];
    }

    /**
     * The service's configs as last read from its panel (HTML lines): each copyable, its name over it as the customer
     * reads it (ServiceCard::configName()) — one that is a file by its name alone, its button sends it (fileButtons())
     * —, as many as CONFIGS_MOST holds and how many more — or, the first already too long for it, how many there are —;
     * or that none were read yet (a gone service's, never will be), or the panel gave none. A gone service's work no
     * more.
     *
     * @param list<string>|null $configs
     * @return list<string>
     */
    private static function configs(?array $configs, bool $dead): array
    {
        if ($configs === null) {
            return [$dead ? '<i>پیش از حذف سرویس از پنل خوانده نشده بود.</i>' : '<i>هنوز از پنل خوانده نشده است؛ با «به‌روزرسانی از پنل» خوانده می‌شود.</i>'];
        }
        if ($configs === []) {
            return ['<i>پنل برای این سرویس کانفیگی نداد.</i>'];
        }

        $lines = [];
        $used = 0;
        foreach ($configs as $i => $config) {
            $name = ServiceCard::configName($config);
            $line = ConfigFile::is($config) ? '📎 فایل ' . Text::isolated(Fmt::e($name ?? '')) : ($name === null ? '' : Fmt::e($name) . "\n") . Fmt::code($config);
            if ($used + mb_strlen($line) > self::CONFIGS_MOST) {
                $lines[] = $i === 0
                    ? Fmt::number(count($configs)) . ' کانفیگ دارد که در این صفحه جا نمی‌شود؛ در پنل مدیریت دیده می‌شود.'
                    : 'و ' . Fmt::number(count($configs) - $i) . ' کانفیگ دیگر؛ همه در پنل مدیریت دیده می‌شوند.';

                break;
            }
            $lines[] = $line;
            $used += mb_strlen($line) + 1;
        }
        if ($dead) {
            $lines[] = '<i>این کانفیگ‌ها دیگر کار نمی‌کنند.</i>';
        }

        return $lines;
    }

    /**
     * The username and password kept for the service (the row's `credentials`), each half only when known.
     *
     * @param array<string, mixed> $service
     * @return array{username?: string, password?: string}
     */
    private static function credentials(array $service): array
    {
        $kept = Json::part($service, 'credentials');
        $known = [];
        foreach (['username', 'password'] as $half) {
            if (is_string($kept[$half] ?? null) && $kept[$half] !== '') {
                $known[$half] = $kept[$half];
            }
        }

        return $known;
    }

    /**
     * The username and password as last read from its panel (HTML lines), each copyable — a half past CREDENTIAL_MOST
     * said too long for this screen, never shown cut —; or that none were read yet (a gone service's, never will be).
     * A gone service's work no more.
     *
     * @param array{username?: string, password?: string} $credentials
     * @return list<string>
     */
    private static function credentialLines(array $credentials, bool $dead): array
    {
        if ($credentials === []) {
            return [$dead ? '<i>پیش از حذف سرویس از پنل خوانده نشده بود.</i>' : '<i>هنوز از پنل خوانده نشده است؛ با «به‌روزرسانی از پنل» خوانده می‌شود.</i>'];
        }
        $lines = [];
        foreach (['username' => 'نام کاربری', 'password' => 'رمز'] as $half => $label) {
            if (isset($credentials[$half])) {
                $lines[] = $label . ': ' . (mb_strlen($credentials[$half]) > self::CREDENTIAL_MOST ? '<i>در این صفحه جا نمی‌شود؛ در پنل مدیریت دیده می‌شود.</i>' : Fmt::code($credentials[$half]));
            }
        }
        if ($dead) {
            $lines[] = '<i>این‌ها دیگر کار نمی‌کنند.</i>';
        }

        return $lines;
    }

    /** @param array<string, mixed> $service */
    private function view(Admin $admin, array $service): View
    {
        $id = (int) ($service['id'] ?? 0);
        $status = (string) ($service['status'] ?? '');
        $plan = Json::text(Json::part($service, 'plan'), 'name');
        $claimed = Json::text($service, 'claimed_at') !== null;
        $devices = Json::part($service, 'next_devices');
        $hours = (int) ($service['duration_hours'] ?? 0);
        $test = Json::on($service, 'is_test');
        $link = (string) ($service['link'] ?? '');
        $dead = $status === 'deleted';
        $server = Json::part($service, 'server');
        // Paid for as used: its meter in place of its traffic and time (ServiceMeter) — its state said there, once.
        $metered = ServiceMeter::of($service) !== null;

        $view = View::make(Icons::SERVICES . ' ' . (string) ($service['name'] ?? ''), ...Sales::under(Sales::SERVICES))->card([
            'وضعیت' => $metered ? null : Fmt::e(Sales::word(Sales::subscriptionStatuses(), $status)) . ($status === 'disabled' && Json::text($service, 'disabled_at') !== null ? ' · از ' . Fmt::date(Json::text($service, 'disabled_at'), true) : ''),
            ...Sales::customerFacts(Json::part($service, 'user')),
            'پلن' => ($test ? 'اکانت تست رایگان' : ($plan !== null ? Fmt::e(Fmt::name($plan)) : ($claimed ? 'بدون پلن' : 'سرویس دلخواه'))) . ($metered ? ' · پرداخت به ازای مصرف' : ''),
            'سرور' => Fmt::e(Fmt::name((string) ($server['name'] ?? ''))),
            'کاربر هم‌زمان' => Messages::devices((int) ($service['ip_limit'] ?? 0)) . ($devices === [] ? '' : ' · از ' . Fmt::date(Json::text($devices, 'from')) . ': ' . Messages::devices((int) ($devices['devices'] ?? 0))),
            'تمدید خودکار' => $hours > 0 && !$test ? Fmt::onOff(Json::on($service, 'auto_renew')) : null,
            ($claimed ? 'افزودن با لینک' : 'خرید') => Sales::when($service, $claimed ? 'claimed_at' : 'created_at'),
            'اولین اتصال' => Sales::when($service, 'starts_at'),
            // One the shop took off its panel itself has none, and none is to come.
            'آخرین پرسش از پنل' => Sales::when($service, 'last_synced_at') ?? ($dead ? null : 'هنوز نه'),
            'شماره' => Fmt::id($id),
        ]);
        $delivery = Delivery::of($service['delivery'] ?? null);
        $configs = self::kept($service);
        $charges = 0;
        if ($metered) {
            $charges = ServiceMeter::section($admin, $view, $service);
        } else {
            $view->section('📶 حجم')->lines(...self::usage(Json::part($service, 'traffic')))
                ->section('⏳ زمان')->lines(...self::time($service));
        }
        // What the customer is handed, as its server delivers it («تحویل سرویس»): the link, the configs, or both.
        if ($delivery->link() || $link !== '') {
            $view->section(Sales::LINK . ' لینک اشتراک')
                ->line($dead ? Fmt::ltr($link) . "\n<i>این لینک دیگر کار نمی‌کند.</i>" : Fmt::code($link));
        }
        if ($delivery->configs() || ($configs ?? []) !== []) {
            $view->section(self::CONFIGS . ' کانفیگ‌ها')->lines(...self::configs($configs, $dead));
        }
        $credentials = self::credentials($service);
        if ($delivery->credentials() || $credentials !== []) {
            $view->section(self::CREDENTIALS . ' نام کاربری و رمز')->lines(...self::credentialLines($credentials, $dead));
        }
        if ($claimed && $plan === null && !$test) {
            $view->note('بدون پلن: مشتری هنگام تمدید یکی از پلن‌هایی را که روی سرور این سرویس فروخته می‌شوند انتخاب می‌کند.');
        }

        $actions = Json::part($service, 'actions');
        // One of the shop's admins changes nothing of their own service but reading it again (SubscriptionActions,
        // ServiceTransfers: ActorRefusedException::ownService()).
        $own = Customer::own($admin, (int) (Json::part($service, 'user')['id'] ?? 0));
        $changes = $own ? [] : $actions;
        if ($own && array_filter(array_intersect_key($actions, array_flip(['enable', 'extend', 'move', 'transfer', 'disable', 'delete']))) !== []) {
            $view->note('این سرویس خود شماست؛ تغییرش با مدیر دیگری است.');
        }
        $view->row(
            Json::on($changes, 'enable') ? Button::to(Words::ACTIVATE, self::ID, 'en', $id)->success() : null,
            Json::on($changes, 'extend') ? Button::to(ExtendScreen::TITLE, ExtendScreen::ID, 'new', $id)->primary() : null,
        );
        $view->grid(
            2,
            Json::on($actions, 'sync') ? Button::to(Sales::SYNC . ' به‌روزرسانی از پنل', self::ID, 'sy', $id) : null,
            Json::on($changes, 'move') ? Button::to(self::MOVE, self::ID, 'mv', $id) : null,
            Json::on($changes, 'transfer') ? Button::to(Sales::HAND_OVER . ' انتقال به مشتری دیگر', self::ID, 'tr', $id) : null,
            // A link of nothing, or too long to copy whole, is left out (Button::fits()); so are the username and password.
            $dead ? null : Button::copy(Words::copy('لینک'), $link),
            $dead ? null : Button::copy(Words::copy('نام کاربری'), $credentials['username'] ?? ''),
            $dead ? null : Button::copy(Words::copy('رمز'), $credentials['password'] ?? ''),
        );
        $view->grid(1, ...$dead ? [] : self::fileButtons($id, self::customerId($service), $configs ?? []));
        $view->row($charges > 0 ? Button::to(UsageChargesScreen::TITLE . ' (' . Fmt::number($charges) . ')', UsageChargesScreen::ID, Nav::SHOW, $id) : null);
        $view->row(...Sales::customerButtons(Json::part($service, 'user')));
        $view->row($admin->link(Icons::SERVERS . ' سرور ' . Fmt::name((string) ($server['name'] ?? '')), ServerScreen::ID, Nav::SHOW, (int) ($server['id'] ?? 0)));
        // What switches it off or ends it, last.
        $view->row(
            Json::on($changes, 'disable') ? Button::to(Words::DEACTIVATE, self::ID, 'di', $id)->danger() : null,
            Json::on($changes, 'delete') ? Button::to(Words::DELETE . ' سرویس', self::ID, 'de', $id)->danger() : null,
        );

        [$back, $at] = CustomerRowsScreen::back($admin, self::ID, $id, SubscriptionsScreen::ID);

        return $view->back($back, Nav::SHOW, ...$at)->refresh(self::ID, 'show', $id);
    }
}
