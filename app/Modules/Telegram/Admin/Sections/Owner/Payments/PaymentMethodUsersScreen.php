<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Payments;

use App\Modules\Payments\Exceptions\OwnersRuleException;
use App\Modules\Payments\Exceptions\OwnRuleException;
use App\Modules\Payments\Services\PaymentMethodRules;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\ListScreen;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * A payment method's allow list («✅ لیست سفید»: customers who may use it even while it is off or their account younger
 * than it asks) or block list («🚫 لیست سیاه»: customers it is never offered to, whose receipts nothing approves by
 * itself) — the panel's «دسترسی» (GET /payment-methods/{id}/users?rule=), the latest change first (a customer put on it,
 * moved to it, or their note changed: `updated_at`), searched and paged as every list is, each customer a button — their
 * name and why — to their row (PaymentMethodUserScreen: who put them there and when, taken off). Not the wallet, which
 * takes no lists.
 *
 * «➕ افزودن مشتری» asks for one customer — «#number», a Telegram id, a @username, or a message of theirs forwarded —
 * and looks them up through the users list's search, an exact match first (as «🛡 مدیران ربات» does: lookup()); several
 * are offered as buttons, none is said over the question, asked again; the seat's own account is refused (nobody allows
 * or blocks themselves), and a Telegram account linked as the owner unless the seat is the owner; one on this list
 * already opens their row, one on the other list is said to move. Then why («توضیح», optional: «⏭ رد شدن»), and they are
 * put on it (POST /payment-methods/{id}/users) — only while they are where the question showed them (`expected_rule`,
 * carried as a letter, SEEN): moved meanwhile by another admin, nothing changes and their row shows as it now is (a block
 * never lifted unseen).
 *
 * Opened with the method's id and the list (`allow` or `block`), kept in the state with the page and the search; another
 * method's or list's opens on its first page. Actions besides ListScreen's: `add` (method, list: asks), `pick` (method,
 * list, customer: one of several found), `skip` (method, list, customer, seen: put on it without a note); answers: `add`,
 * `note` (method, list, customer, seen).
 */
final class PaymentMethodUsersScreen extends ListScreen
{
    public const ID = 'pml';

    /** The two lists' titles, by the API's rule. */
    public const TITLES = ['allow' => '✅ لیست سفید', 'block' => '🚫 لیست سیاه'];

    /** What each list does for the method `%s` (plain text): said over it, and on a customer's row. */
    public const ABOUT = [
        'allow' => 'این مشتری‌ها «%s» را حتی وقتی خاموش است یا حسابشان جوان‌تر از حداقل عمر حساب است می‌بینند؛ مبلغ‌ها و سقف روزانه کارت‌ها برایشان همان است.',
        'block' => '«%s» هرگز به این مشتری‌ها نشان داده نمی‌شود و پرداخت با آن برایشان رد می‌شود؛ رسیدشان خودکار تایید نمی‌شود و رسید تازه برای پرداخت بازشان پذیرفته نمی‌شود.',
    ];

    /** The longest note a list keeps (PaymentMethodRules::NOTE_MAX). */
    private const NOTE_MOST = 255;

    /** Where the customer was when «توضیح» was asked, as its question and «⏭ رد شدن» carry it: neither list, allow, block. */
    private const SEEN = ['n' => null, 'a' => 'allow', 'b' => 'block'];

    /** The most customers one answer offers as buttons when it finds several. */
    private const FOUND_MOST = 10;

    /** The most pages of the users list's search read for the one typed exactly (BotAdminsScreen::LOOKUP_PAGES). */
    private const LOOKUP_PAGES = 4;

    /** The most of a customer's name and of their note on their button. */
    private const NAME_SHOWN = 24;
    private const NOTE_SHOWN = 18;

    /** @var array<string, mixed> The method the list is of, read as the screen begins. */
    private array $method = [];

    /** The list shown: `allow` or `block`. */
    private string $rule = 'allow';

    public function __construct(private readonly OwnerLinks $owners) {}

    public function show(Admin $admin, array $args): View
    {
        $this->here = $admin;
        if (!$this->begin($admin, $args)) {
            return $admin->open(PaymentMethodsScreen::ID);
        }
        $id = (int) ($this->method['id'] ?? 0);

        // Back to the method, and a window kept from before refreshes its own method's list, whichever the chat opened since.
        return parent::show($admin, [])->back(PaymentMethodScreen::ID, Nav::SHOW, $id)->refresh(self::ID, Nav::SHOW, $id, $this->rule);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        // What names its method and list asks or puts on that one, whichever list the state has moved to since.
        if (!$this->begin($admin, in_array($action, ['add', 'pick', 'skip'], true) ? $args : [])) {
            return $admin->open(PaymentMethodsScreen::ID);
        }

        return parent::act($admin, $action, $args);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        if (!$this->begin($admin, in_array($action, ['add', 'note'], true) ? $args : [])) {
            return $admin->open(PaymentMethodsScreen::ID);
        }

        return parent::input($admin, $action, $args, $answer);
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(): string
    {
        return self::TITLES[$this->rule];
    }

    protected function path(): array
    {
        return PaymentWords::under((string) ($this->method['label'] ?? ''));
    }

    protected function endpoint(): string
    {
        return '/payment-methods/' . (int) ($this->method['id'] ?? 0) . '/users';
    }

    protected function key(): string
    {
        return 'users';
    }

    protected function fixed(): array
    {
        return ['rule' => $this->rule];
    }

    protected function noun(): string
    {
        return 'مشتری';
    }

    protected function searchHint(): string
    {
        return 'نام، نام کاربری، ایمیل یا شناسه تلگرام مشتری؛ یا شماره مشتری با # (مثل #۱۲).';
    }

    protected function empty(): string
    {
        $searched = (string) ($this->here?->state(self::ID)['search'] ?? '') !== '';

        return $searched ? 'مشتری‌ای با این جستجو در این لیست نیست.' : 'هنوز کسی در این لیست نیست؛ با «' . Words::add('مشتری') . '» یکی را اضافه کنید.';
    }

    /** What the list does for the method, over the rows. */
    protected function summary(array $meta): array
    {
        return [Fmt::e(sprintf(self::ABOUT[$this->rule], (string) ($this->method['label'] ?? '')))];
    }

    /** A customer on the list: their name and why, to their row. */
    protected function item(array $row): Button
    {
        $user = Json::part($row, 'user');
        $note = Json::text($row, 'note');

        return Button::to(self::who($user, self::NAME_SHOWN) . ($note === null ? '' : ' · ' . Fmt::cut($note, self::NOTE_SHOWN)), PaymentMethodUserScreen::ID, Nav::SHOW, (int) ($this->method['id'] ?? 0), Customer::int($user, 'id'));
    }

    /** «➕ افزودن مشتری» under the rows, naming the method and the list (a window kept from before adds to its own). */
    protected function extra(View $view, Admin $admin): void
    {
        $view->row(Button::to(Words::add('مشتری'), self::ID, 'add', (int) ($this->method['id'] ?? 0), $this->rule)->primary());
    }

    protected function parent(): string
    {
        return PaymentMethodScreen::ID;
    }

    protected function action(Admin $admin, string $action, array $args): View
    {
        $user = self::id($args, 2);
        switch ($action) {
            case 'add':
                return $admin->ask($this->question());
            case 'pick':
                if ($user > 0) {
                    return $this->found($admin, Customer::row(Customer::read($admin, $user)));
                }
                break;
            case 'skip':
                if ($user > 0) {
                    return $this->put($admin, $user, null, $args[3] ?? null);
                }
                break;
        }

        return $this->show($admin, []);
    }

    /**
     * The customer typed or forwarded at «➕ افزودن مشتری», looked up — one asked why, several offered, none refused (the
     * question again) —; and why, typed at «توضیح»: they are put on the list.
     *
     * @throws ApiRefusal
     */
    protected function typed(Admin $admin, string $action, array $args, Answer $answer): View
    {
        if ($action === 'note' && self::id($args, 2) > 0) {
            return $this->put($admin, self::id($args, 2), $answer->text(), $args[3] ?? null);
        }
        if ($action !== 'add') {
            return $this->show($admin, []);
        }
        [$term, $forwarded] = self::term($answer);
        [$exact, $rows, $total] = $this->lookup($admin, $term, $forwarded);
        if ($rows === [] || ($forwarded && $exact === [])) {
            throw ApiRefusal::typed('user', $forwarded
                ? 'فرستنده این پیام هنوز مشتری این فروشگاه نشده است.'
                : 'مشتری‌ای با «' . $term . '» در این فروشگاه پیدا نشد؛ شماره را با # (مثل #۱۲)، شناسه عددی تلگرام یا نام کاربری را با @ بنویسید، یا پیامی از او را فوروارد کنید.');
        }
        // What is exactly what was typed, else whatever the search found by a part of it.
        [$matches, $count] = $exact !== [] ? [$exact, count($exact)] : [$rows, $total];
        if ($count > 1 || count($matches) > 1) {
            return $this->several($term, $matches, max($count, count($matches)));
        }

        return $this->found($admin, $matches[0]);
    }

    /**
     * The method of `$args` (its id, and the list: `allow` or `block`) — none given, the one the state keeps —, read and
     * kept for the hooks; another method's or list's than the state's opens on its first page, its search cleared. False
     * for none that takes lists (gone, or the wallet).
     *
     * @param list<string> $args
     * @throws ApiRefusal
     */
    private function begin(Admin $admin, array $args): bool
    {
        $this->here = $admin;
        $state = $admin->state(self::ID);
        $id = self::id($args) > 0 ? self::id($args) : (int) ($state['method'] ?? 0);
        $rule = $args[1] ?? $state['rule'] ?? 'allow';
        $this->rule = is_string($rule) && isset(self::TITLES[$rule]) ? $rule : 'allow';
        if ($id !== (int) ($state['method'] ?? 0) || $this->rule !== ($state['rule'] ?? null)) {
            $admin->remember(self::ID, ['method' => $id, 'rule' => $this->rule, 'page' => 1, 'search' => '']);
        }
        $method = Methods::find($admin, $id);
        if ($method === null || ($method['builtin'] ?? false) === true) {
            return false;
        }
        $this->method = $method;

        return true;
    }

    /** «➕ افزودن مشتری»'s question: who — typed, or a message of theirs forwarded (any message: `file`). */
    private function question(): Prompt
    {
        $id = (int) ($this->method['id'] ?? 0);

        return (new Prompt(
            'افزودن به ' . Fmt::bare(self::TITLES[$this->rule]),
            self::ID,
            'add',
            [$id, $this->rule],
            'شماره مشتری با # (مثل #۱۲)، شناسه عددی تلگرام یا نام کاربری با @ — یا پیامی از خود او را همین‌جا فوروارد کنید.',
            Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id, $this->rule),
            file: true,
        ))->example('@ali');
    }

    /**
     * The one customer found: refused for the seat's own account and an account linked as the owner (but by the owner),
     * their row for one on this list already, else why asked («توضیح», optional) — one on the other list said to move —,
     * the question and «⏭ رد شدن» carrying where they are now (SEEN).
     *
     * @param array<string, mixed> $user The users list's row
     * @throws ApiRefusal
     */
    private function found(Admin $admin, array $user): View
    {
        $id = (int) ($this->method['id'] ?? 0);
        $userId = Customer::int($user, 'id');
        if (Customer::own($admin, $userId)) {
            throw ApiRefusal::typed('user', OwnRuleException::MESSAGE);
        }
        if (PaymentMethodUserScreen::ownersFor($admin, $this->owners, $user)) {
            throw ApiRefusal::typed('user', OwnersRuleException::MESSAGE);
        }
        $listed = PaymentMethodUserScreen::row($admin, $id, $userId);
        $seen = (string) array_search($listed['rule'] ?? null, self::SEEN, true);
        if (($listed['rule'] ?? null) === $this->rule) {
            $admin->notice('ℹ️ ' . Customer::name($user) . ' همین حالا در ' . Fmt::bare(self::TITLES[$this->rule]) . ' است.');

            return $admin->open(PaymentMethodUserScreen::ID, Nav::SHOW, [$id, $userId]);
        }
        $other = $this->rule === 'allow' ? 'block' : 'allow';
        $hint = Fmt::e(Customer::name($user)) . ' ' . Fmt::id($userId) . ' به ' . Fmt::e(Fmt::bare(self::TITLES[$this->rule])) . ' «' . Fmt::e((string) ($this->method['label'] ?? '')) . '» اضافه می‌شود.'
            . ($listed !== null ? "\n⚠️ الان در " . Fmt::e(Fmt::bare(self::TITLES[$other])) . ' است و از آن به این لیست می‌رود.' : '')
            . "\n" . 'چرا؟ دلیلش کنار نامش می‌ماند' . ($this->rule === 'block' ? '، مثلا «رسید جعلی».' : '، مثلا «مشتری قدیمی و مطمئن».');

        return $admin->ask((new Prompt('توضیح', self::ID, 'note', [$id, $this->rule, $userId, $seen], $hint, Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id, $this->rule)))
            ->limits('اختیاری؛ حداکثر ' . Fmt::plain(Fmt::number(self::NOTE_MOST)) . ' نویسه')
            ->ways(Button::to(Words::SKIP, self::ID, 'skip', $id, $this->rule, $userId, $seen)));
    }

    /**
     * The customer `$userId` put on the list with why (`$note`; null none), and the list from its first page — while they
     * are still where «توضیح» showed them (`$seen`, a SEEN key, sent as `expected_rule`): moved meanwhile, nothing changes
     * and their row shows as it now is, why in an alert. A question or a button carrying none (drawn before it did) asks
     * again as they now stand.
     *
     * @throws ApiRefusal
     */
    private function put(Admin $admin, int $userId, ?string $note, ?string $seen): View
    {
        $id = (int) ($this->method['id'] ?? 0);
        if ($seen === null || !array_key_exists($seen, self::SEEN)) {
            return $this->found($admin, Customer::row(Customer::read($admin, $userId)));
        }
        try {
            $answer = $admin->api->post("/payment-methods/{$id}/users", ['user_id' => $userId, 'rule' => $this->rule, PaymentMethodRules::EXPECTED => self::SEEN[$seen]] + ($note === null ? [] : ['note' => $note]));
        } catch (ApiRefusal $refusal) {
            if ($refusal->field(PaymentMethodRules::EXPECTED) === null) {
                throw $refusal;
            }
            $admin->alert($refusal->lines());

            return $admin->open(PaymentMethodUserScreen::ID, Nav::SHOW, [$id, $userId]);
        }
        $admin->notice('✅ ' . Customer::name(Json::part(Json::part($answer, 'user'), 'user')) . ' به ' . Fmt::bare(self::TITLES[$this->rule]) . ' اضافه شد');
        $admin->remember(self::ID, ['page' => 1, 'search' => '']);

        return $this->show($admin, []);
    }

    /**
     * What was sent at «➕ افزودن مشتری»: a forwarded message's sender's Telegram id (and that it was forwarded), else
     * the words typed — refused for a sender Telegram hides, or a forward from a channel or a group.
     *
     * @return array{0: string, 1: bool}
     * @throws ApiRefusal
     */
    private static function term(Answer $answer): array
    {
        $message = $answer->message();
        $origin = $message['forward_origin'] ?? null;
        if (is_array($origin)) {
            $sender = $origin['sender_user']['id'] ?? null;
            if (($origin['type'] ?? null) === 'user' && is_int($sender)) {
                return [(string) $sender, true];
            }

            throw ApiRefusal::typed('user', ($origin['type'] ?? null) === 'hidden_user'
                ? 'فرستنده این پیام حسابش را در فوروارد پنهان کرده است؛ شناسه عددی تلگرام یا نام کاربری‌اش را بنویسید.'
                : 'این پیام از یک کاربر نیست؛ پیامی را فوروارد کنید که خود او فرستاده، یا شناسه‌اش را بنویسید.');
        }
        $term = mb_substr(trim($answer->latin()), 0, 100);
        if ($term === '') {
            throw ApiRefusal::typed('user', 'شماره مشتری، شناسه تلگرام یا نام کاربری را بنویسید، یا پیامی از او را فوروارد کنید.');
        }

        return [$term, false];
    }

    /**
     * What `$term` finds among the shop's customers (GET /users' search): the rows exactly what was typed (exact()) —
     * looked for page after page, up to LOOKUP_PAGES, as the search finds by a part, newest first —, the first page's rows
     * and how many the search found. `$forwarded`: `$term` is a forwarded message's sender's Telegram id, matched as that
     * alone.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: int}
     * @throws ApiRefusal
     */
    private function lookup(Admin $admin, string $term, bool $forwarded): array
    {
        $first = [];
        $total = 0;
        for ($page = 1; $page <= self::LOOKUP_PAGES; $page++) {
            $found = $admin->api->get('/users', ['search' => $term, 'page' => $page]);
            $rows = Json::rows($found, 'users');
            $meta = Json::part($found, 'meta');
            if ($page === 1) {
                [$first, $total] = [$rows, (int) ($meta['total'] ?? count($rows))];
            }
            $exact = $forwarded
                ? array_values(array_filter($rows, static fn(array $row): bool => ($row['telegram_id'] ?? null) === (int) $term))
                : self::exact($rows, $term);
            if ($exact !== [] || $page >= (int) ($meta['last_page'] ?? 1)) {
                return [$exact, $first, $total];
            }
        }

        return [[], $first, $total];
    }

    /**
     * The rows that are exactly what was typed — «#number» as a customer's number alone, a bare number as a customer's
     * number or Telegram id, a handle as the whole username (BotAdminsScreen's).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function exact(array $rows, string $term): array
    {
        if (str_starts_with($term, '#')) {
            $digits = substr($term, 1);

            return ctype_digit($digits) ? array_values(array_filter($rows, static fn(array $row): bool => ($row['id'] ?? null) === (int) $digits)) : [];
        }
        $number = ctype_digit($term) ? (int) $term : null;
        $handle = mb_strtolower(ltrim($term, '@'));

        return array_values(array_filter($rows, static fn(array $row): bool => ($number !== null && (($row['id'] ?? null) === $number || ($row['telegram_id'] ?? null) === $number))
            || ($handle !== '' && is_string($row['username'] ?? null) && mb_strtolower($row['username']) === $handle)));
    }

    /**
     * The customers one answer found when it is not one alone: each a button that picks them, FOUND_MOST of them —
     * `$total` how many there are —, and the question again.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function several(string $term, array $rows, int $total): View
    {
        $id = (int) ($this->method['id'] ?? 0);
        $view = View::make(Icons::SEARCH . ' کدام مشتری؟', ...[...$this->path(), Fmt::bare(self::TITLES[$this->rule])])
            ->line(Fmt::number($total) . ' مشتری با «' . Fmt::ltr($term) . '» پیدا شد؛ کسی را که می‌خواهید بزنید.');
        if ($total > self::FOUND_MOST || count($rows) > self::FOUND_MOST) {
            $view->note('همه پیداشده‌ها این‌جا نیستند؛ دقیق‌تر بنویسید: شماره مشتری با #، شناسه عددی تلگرام یا نام کاربری کامل با @.');
        }
        $buttons = array_map(fn(array $row): Button => Button::to(Customer::label($row, 'last_seen'), self::ID, 'pick', $id, $this->rule, Customer::int($row, 'id')), array_slice($rows, 0, self::FOUND_MOST));

        return $view->grid(1, ...$buttons)
            ->row(Button::to(Icons::SEARCH . ' جستجوی دیگر', self::ID, 'add', $id, $this->rule))
            ->back(self::ID, Nav::SHOW, $id, $this->rule);
    }

    /**
     * A customer as a row's button names them: their mark and name, cut to `$most`, kept in its own direction.
     *
     * @param array<string, mixed> $user
     */
    public static function who(array $user, int $most = 40): string
    {
        return Icons::CUSTOMER . ' ' . Customer::isolate(Fmt::cut(trim(Customer::name($user), "\u{2068}\u{2069}"), $most));
    }
}
