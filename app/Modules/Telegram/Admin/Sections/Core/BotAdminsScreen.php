<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Core;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerLookup;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\ListScreen;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\Screens;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * «🛡 مدیران ربات» (reached from «⚙️ تنظیمات»): the shop's admins — its customers whose role is admin (GET /users with
 * role=admin) —, searched and paged as the users list is, each row opening the customer's page (CustomerScreen); over
 * them, what an admin has now (powers(): in the main shop the owner's whole seat, in an agent's shop the agent's).
 * «➕ افزودن مدیر ربات» asks for one customer — «#number», a Telegram id or a @username — and looks them up through the
 * users list's search, an exact match first (CustomerLookup): one who is no admin yet
 * is asked about first, in red with who exactly and what is handed over (handsOver()), then made one (PUT
 * /users/{id}/role); one already an admin is said so; several are offered as buttons to their pages; none is said over
 * the question, asked again. The panel refuses what it refuses, said as every screen says it.
 *
 * Actions besides ListScreen's: `add` (asks), `set` (id: made an admin, once asked).
 */
final class BotAdminsScreen extends ListScreen
{
    public const ID = 'ba';

    public const TITLE = Icons::BOT_ADMINS . ' مدیران ربات';

    /** «➕ افزودن مدیر ربات». */
    public const ADD = '➕ افزودن مدیر ربات';

    /** What an admin's decisions keep, and what they never decide (another admin does it for them). */
    public const OWN = 'کارهایش به نام خودش ثبت می‌شود، ولی درباره حساب خودش کاری نمی‌کند: کیف پول، تخفیف اختصاصی، گروه «همکار»، سفارش و رسید خودش را مدیر دیگری انجام می‌دهد.';

    /** What else the role has besides the management (`%s` the broadcast command): the panel's mark and question. */
    public const ALSO = 'دستور %s و دکمه‌های گروه گزارش‌ها را هم دارد و از شرط‌های ربات (خاموش بودن، شماره موبایل، کانال‌ها) معاف است.';

    /**
     * What a bot admin has now (plain text): in the main shop, the whole management with the owner's access — but the
     * panel login, the owner's linked Telegram accounts (their role and ban too), the site's address, the main bot's token
     * and @username, the Bot API address, its webhook secret, the database, the panels' session settings, backups made
     * before 0.11.0 and rolling an update back, the owner's alone —; in an agent's shop, everything the agent has in their
     * bot. The panel's two cards (bot-admins-section, account-actions) name the same.
     */
    public static function powers(bool $main): string
    {
        return $main
            ? 'مدیر ربات با «⚙️ مدیریت» در ربات، همه مدیریت فروشگاه را با دسترسی مالک دارد: همه بخش‌ها و تنظیمات، روش‌های پرداخت، سرورها، نماینده‌ها، بیشتر تنظیمات پنل، پشتیبان‌گیری و بازگردانی، به‌روزرسانی و فروشگاه هر نماینده؛ جز ورود به پنل، حساب‌های تلگرام مالک، آدرس سایت، توکن و نام کاربری ربات اصلی، آدرس Bot API، رمز Webhook، دیتابیس، تنظیمات Session پنل‌ها، پشتیبان‌های ساخته‌شده پیش از نسخه 0.11.0 و برگرداندن به نسخه قبلی که با خود مالک می‌ماند.'
            : 'مدیر این ربات با «⚙️ مدیریت» در همین ربات، به هر چه نماینده در ربات خودش دارد دسترسی دارد: همه بخش‌ها و تنظیمات فروشگاه او.';
    }

    /** The warning before someone is made an admin (plain text): whom to make one, and what they reach. */
    public static function warning(bool $main): string
    {
        return 'فقط کسی را مدیر کنید که کاملا به او اعتماد دارید: ' . ($main
            ? 'به پول‌ها، سرورها، روش‌های پرداخت و پشتیبان‌های فروشگاه دسترسی پیدا می‌کند.'
            : 'به همه فروشگاه این ربات دسترسی پیدا می‌کند.');
    }

    /**
     * What the question before `$user` is made a bot admin says (HTML): who exactly — their name, number, @username and
     * Telegram id, so the one asked about is the one meant —, what they reach (powers()) and what else the role has
     * (ALSO), what their decisions keep (OWN) and, last, whom to make one (warning()). The list's «➕ افزودن مدیر ربات»
     * and the customer's page ask in these words.
     *
     * @param array<string, mixed> $user The users list's row
     */
    public static function handsOver(array $user, bool $main): string
    {
        $handle = Json::text($user, 'username');
        $named = Json::text($user, 'name') !== null;
        $who = array_filter([
            $named && $handle !== null ? Fmt::ltr('@' . $handle) : null,
            ($named || $handle !== null) && is_int($user['telegram_id'] ?? null) ? Fmt::code((string) $user['telegram_id']) : null,
        ]);

        return Fmt::e(Customer::name($user)) . ' ' . Fmt::id(Customer::int($user, 'id')) . ($who === [] ? '' : ' (' . implode(' · ', $who) . ')') . ' مدیر ربات می‌شود.' . "\n"
            . Fmt::e(self::powers($main)) . ' ' . sprintf(self::ALSO, Fmt::ltr('/broadcast')) . "\n"
            . Fmt::e(self::OWN) . "\n\n⚠️ " . Fmt::e(self::warning($main));
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(): string
    {
        return self::TITLE;
    }

    protected function path(): array
    {
        return [Words::ROOT, Fmt::bare(Words::SETTINGS)];
    }

    protected function parent(): string
    {
        return Screens::SETTINGS;
    }

    protected function endpoint(): string
    {
        return '/users';
    }

    protected function key(): string
    {
        return 'users';
    }

    /** Only the shop's admins, in the users list's own order. */
    protected function fixed(): array
    {
        return ['role' => 'admin'];
    }

    protected function noun(): string
    {
        return 'مدیر ربات';
    }

    protected function searchHint(): string
    {
        return 'نام، نام کاربری یا شناسه تلگرام مدیر.';
    }

    protected function empty(): string
    {
        $searched = (string) ($this->here?->state(self::ID)['search'] ?? '') !== '';

        return $searched ? 'مدیری با این جستجو پیدا نشد.' : 'هنوز مدیری ندارد؛ با «' . self::ADD . '» یکی را اضافه کنید.';
    }

    /** What an admin has now, said over the list. */
    protected function summary(array $meta): array
    {
        return [Fmt::e(self::powers($this->main())), '<i>' . Fmt::e(self::OWN) . '</i>'];
    }

    /** An admin as the users list has them, with when they were last seen. */
    protected function item(array $row): Button
    {
        return Button::to(Customer::label($row, 'last_seen'), CustomerScreen::ID, Nav::SHOW, (int) ($row['id'] ?? 0));
    }

    /** «➕ افزودن مدیر ربات» under the rows, and where else the role is given, folded away. */
    protected function extra(View $view, Admin $admin): void
    {
        $view->row(Button::to(self::ADD, self::ID, 'add')->primary())
            ->help('مدیر ربات را از صفحه هر کاربر در «' . Fmt::e(Icons::CUSTOMERS . ' کاربران') . '» هم می‌گذارید یا برمی‌دارید. مدیر ربات دستور ' . Fmt::ltr('/broadcast') . ' و دکمه‌های گروه گزارش‌ها را هم دارد و خاموش بودن ربات، شماره موبایل و کانال‌های اجباری جلویش را نمی‌گیرد.');
    }

    protected function action(Admin $admin, string $action, array $args): View
    {
        if ($action === 'add') {
            return $admin->ask($this->question());
        }
        $id = self::id($args);
        if ($action === 'set' && $id > 0) {
            $user = Customer::row($admin->api->get("/users/{$id}"));
            if (($user['role'] ?? null) === 'admin') {
                // A second tap, or another admin's meanwhile.
                $admin->notice(self::already($user));

                return $this->show($admin, []);
            }
            $user = Customer::row($admin->api->put("/users/{$id}/role", ['role' => 'admin']));
            $admin->notice('✅ ' . Customer::name($user) . ' مدیر ربات شد');
        }

        return $this->show($admin, []);
    }

    /**
     * The customer typed at «➕ افزودن مدیر ربات», looked up: one who is no admin yet asked about, one already an admin
     * said so, several offered, none refused (the question again).
     *
     * @throws ApiRefusal
     */
    protected function typed(Admin $admin, string $action, array $args, Answer $answer): View
    {
        if ($action !== 'add') {
            return $this->show($admin, []);
        }
        $term = CustomerLookup::term($answer);
        $found = CustomerLookup::find($admin, $term);
        if ($found->matches === []) {
            throw ApiRefusal::typed('user', 'کاربری با «' . $term . '» در این فروشگاه پیدا نشد؛ شماره را با # (مثل #۱۲)، شناسه عددی تلگرام یا نام کاربری را با @ بنویسید.');
        }
        if ($found->isSeveral()) {
            return $this->several($term, $found);
        }
        $user = $found->matches[0];
        if (($user['role'] ?? null) === 'admin') {
            $admin->notice(self::already($user));

            return $this->show($admin, []);
        }

        return $admin->confirm(
            'این کاربر مدیر ربات شود؟',
            Button::to(Words::yes('مدیر ربات شود'), self::ID, 'set', Customer::int($user, 'id')),
            Button::to(Words::CANCEL, self::ID),
            self::handsOver($user, $this->main()),
            danger: true,
        );
    }

    /** @param array<string, mixed> $user */
    private static function already(array $user): string
    {
        return 'ℹ️ ' . Customer::name($user) . ' از قبل مدیر ربات است.';
    }

    /** «➕ افزودن مدیر ربات»'s question. */
    private function question(): Prompt
    {
        return (new Prompt(
            'افزودن مدیر ربات',
            self::ID,
            'add',
            hint: 'شماره مشتری با # (مثل #۱۲)، شناسه عددی تلگرام یا نام کاربری با @ کسی که مدیر ربات می‌شود. باید پیش از این مشتری همین فروشگاه شده باشد.',
            cancel: Button::to(Words::CANCEL, self::ID),
        ))->example('@ali');
    }

    /**
     * The customers one answer found when it is not one alone: each a button to their page (where «🛡 مدیر ربات کردن»
     * is), and the question again.
     */
    private function several(string $term, CustomerLookup $found): View
    {
        $view = View::make(Icons::SEARCH . ' کدام کاربر؟', ...[...$this->path(), Fmt::bare(self::TITLE)])
            ->line(Fmt::number($found->total) . ' کاربر با «' . Fmt::ltr($term) . '» پیدا شد. صفحه کسی را که می‌خواهید باز کنید و «' . Fmt::e(CustomerScreen::MAKE_ADMIN) . '» را بزنید.');
        if ($found->isCut()) {
            // A whole @username typed is no help again: none of them has it exactly.
            $view->note(str_starts_with($term, '@')
                ? 'همه پیداشده‌ها اینجا نیستند؛ شماره مشتری را با # یا شناسه عددی تلگرامش را بنویسید تا همان یک نفر پیدا شود.'
                : 'همه پیداشده‌ها اینجا نیستند؛ دقیق‌تر بنویسید: شماره مشتری با #، شناسه عددی تلگرام یا نام کاربری کامل با @.');
        }
        $buttons = array_map(static fn(array $row): Button => Button::to(Customer::label($row, 'last_seen'), CustomerScreen::ID, Nav::SHOW, Customer::int($row, 'id')), $found->shown());

        return $view->grid(1, ...$buttons)
            ->row(Button::to(Icons::SEARCH . ' جستجوی دیگر', self::ID, 'add'))
            ->back(self::ID);
    }

    /** Whether the shop worked is the main one: its admins have the owner's seat, an agent's shop's the agent's. */
    private function main(): bool
    {
        return $this->here?->seat->shop()->isMain() ?? true;
    }
}
