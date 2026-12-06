<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Catalog;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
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
use App\Support\Persian;
use App\Support\Unit;

/**
 * The plan form (the panel's «افزودن پلن» / «ویرایش» dialog) as a wizard: a new plan asks what it must have field by
 * field — name, category, price, traffic, term, devices, servers — then the optional description and the first-purchase
 * and agent prices («⏭ رد شدن»), each question saying the value now, an example and the limits; then, and for an edit at
 * once, a summary: every field once, in the form's four tabs as cards, and «✏️ {field}» for the tab open — the checkout
 * note, the bot button's colour and width, the badge, the premium emoji, the switch (saying the state a tap sets), the
 * servers (PlanServersScreen), the extras prices (PlanExtrasScreen) —, the tabs as chips, and one save of the whole
 * draft. A save the panel refuses keeps the draft and opens the first tab with something to fix, each refusal over its
 * field.
 *
 * The draft (PlanDraft) is the chat's: `id` (0: new), `d`, `seq` (the step of a new plan's questions, null after),
 * `tab`, `err` (the last refusal's messages by field), `title` (the name the plan had), `shop` (the shop it is made in:
 * in any other it is none, draft()).
 *
 * An edit starts from the plan as the panel lists it at that tap (it has no route for one plan), never from a list read
 * before.
 *
 * Actions: `new`, `edit` (id), `sum` (tab), `f` (field, page of its choices: edit it), `v` (field, value: a picked one),
 * `x` (field: emptied), `skip` (field), `next`, `tog` (1|0: the switch set), `save`, `drop` (asks), `gone` (drops the
 * draft).
 */
final class PlanEditScreen extends BaseScreen
{
    public const ID = 'ple';

    /** What a new plan is asked, in order; the summary has the rest. */
    private const SEQUENCE = ['name', 'category_id', 'price', 'traffic_gb', 'duration_hours', 'ip_limit', 'servers', 'description', 'first_purchase_price', 'agent_price'];

    /** The fields that may be left blank. */
    private const OPTIONAL = ['description', 'checkout_note', 'first_purchase_price', 'agent_price', 'emoji_id'];

    /** Each tab's fields as the summary offers them. */
    private const FIELDS = [
        'details' => ['name', 'emoji_id', 'category_id', 'description', 'checkout_note', 'button_style', 'button_row', 'badge', 'is_active'],
        'quota' => ['price', 'first_purchase_price', 'agent_price', 'traffic_gb', 'duration_hours', 'ip_limit'],
        'servers' => ['servers'],
        'extras' => ['extras'],
    ];

    /** The emoji of each field picked among buttons (choose()), over its picker. */
    private const ICONS = ['category_id' => Icons::CATEGORIES, 'button_style' => '🎨', 'button_row' => '↔️', 'badge' => '🏷'];

    /** The badge choice's «بدون برچسب», the colour's «پیش‌فرض»: a button's data holds no blank value. */
    private const NONE = 'none';

    /** A new plan's way from its questions on to the summary, the rest left as it comes. */
    private const TO_SUMMARY = '📋 خلاصه و ساختن';

    /** What an answer to a typed field looks like (Prompt::example()). */
    private const EXAMPLES = [
        'name' => 'یک‌ماهه ۳۰ گیگ',
        'description' => 'مناسب استفاده روزانه',
        'checkout_note' => 'پس از پرداخت، لینک اشتراک همین‌جا فرستاده می‌شود.',
        'price' => '۱۲۰۰۰۰',
        'first_purchase_price' => '۹۰۰۰۰',
        'agent_price' => '۱۰۰۰۰۰',
        'traffic_gb' => '۳۰',
        'duration_hours' => '۳۰',
        'ip_limit' => '۲',
    ];

    /** What an answer to a typed field may be (Prompt::limits()): its least and its most, as PlanService takes them. */
    private const LIMITS = [
        'name' => 'حداکثر ۱۲۸ نویسه',
        'description' => 'حداکثر ۲٬۰۰۰ نویسه',
        'checkout_note' => 'حداکثر ۵۰۰ نویسه',
        'first_purchase_price' => 'کمتر از قیمت پلن',
        'agent_price' => 'کمتر از قیمت پلن',
        'traffic_gb' => '۰ یعنی نامحدود؛ حداکثر ۱۰۰٬۰۰۰ گیگابایت',
        'duration_hours' => '۰ یعنی نامحدود؛ حداکثر ۳٬۶۵۰ روز',
        'ip_limit' => 'از ۰ (نامحدود) تا ۱٬۰۰۰',
    ];

    /** An agent's shop's traffic: no unlimited, every sale drawn from the agent's pool. */
    private const AGENT_TRAFFIC = 'بیش از صفر؛ حداکثر ۱۰۰٬۰۰۰ گیگابایت';

    public function show(Admin $admin, array $args): View
    {
        if (self::draft($admin) === null) {
            return $admin->open(PlansScreen::ID);
        }
        // Shown (a question let go of, say), it is the summary: no more questions follow.
        $admin->remember(self::ID, ['seq' => null]);

        return $this->summary($admin);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $field = (string) ($args[0] ?? '');
        if ($action === 'new') {
            self::begin($admin, 0, PlanDraft::fresh(), '');

            return $this->step($admin, 0);
        }
        if ($action === 'edit') {
            $id = self::id($args);
            foreach (PlansScreen::plans($admin) as $plan) {
                if ((int) $plan['id'] === $id) {
                    self::begin($admin, $id, PlanDraft::of($plan), (string) $plan['name']);

                    return $this->summary($admin);
                }
            }

            return $admin->open(PlansScreen::ID);
        }
        $draft = self::draft($admin);
        if ($draft === null) {
            return $admin->open(PlansScreen::ID);
        }

        switch ($action) {
            case 'sum':
                $admin->remember(self::ID, ['seq' => null] + (isset(PlanDraft::TABS[$field]) ? ['tab' => $field] : []));

                return $this->summary($admin);
            case 'f':
                return $this->field($admin, $field, $draft, self::page($args, 1));
            case 'v':
                $value = self::picked($field, (string) ($args[1] ?? ''));
                if ($value === false) {
                    break;
                }
                self::put($admin, [$field => $value], $field);

                return $this->after($admin, $field);
            case 'x':
                if (!in_array($field, self::OPTIONAL, true)) {
                    break;
                }
                self::put($admin, [$field => in_array($field, ['description', 'checkout_note'], true) ? '' : null], $field);

                return $this->after($admin, $field);
            case 'skip':
            case 'next':
                return $this->step($admin, (int) ($admin->state(self::ID)['seq'] ?? count(self::SEQUENCE)) + 1);
            case 'tog':
                if (in_array($field, ['1', '0'], true)) {
                    self::put($admin, ['is_active' => $field === '1'], 'is_active');
                }

                return $this->summary($admin);
            case 'save':
                return $this->save($admin, $draft);
            case 'drop':
                return $admin->confirm(
                    'این پیش‌نویس کنار گذاشته شود؟',
                    Button::to(Words::yes('کنار گذاشته شود', CatalogFmt::emoji(Words::DELETE)), self::ID, 'gone'),
                    Button::to(Words::CANCEL, self::ID, 'sum'),
                    'آنچه این‌جا نوشته شده ذخیره نمی‌شود.',
                    danger: true,
                );
            case 'gone':
                $id = (int) ($admin->state(self::ID)['id'] ?? 0);
                $admin->forget(self::ID);

                return $id > 0 ? $admin->open(PlanScreen::ID, Nav::SHOW, [$id]) : $admin->open(PlansScreen::ID);
        }

        return $this->summary($admin);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $field = (string) ($args[0] ?? '');
        $draft = self::draft($admin);
        if ($action !== 'f' || $draft === null) {
            return $this->show($admin, []);
        }
        $changes = match ($field) {
            'name' => ['name' => $answer->text(), 'emoji_id' => CatalogFmt::nameEmoji($answer, $answer->text(), is_string($draft['emoji_id'] ?? null) ? $draft['emoji_id'] : null)],
            'emoji_id' => self::premium($answer, (string) ($draft['name'] ?? '')),
            'description', 'checkout_note' => [$field => $answer->text()],
            'price', 'first_purchase_price', 'agent_price' => [$field => (string) (self::free($answer) ?? $answer->amount(Unit::Toman) ?? throw ApiRefusal::typed($field, 'مبلغ را به تومان و بدون اعشار بنویسید، مثل ۱۲۰۰۰۰ یا «۱۲۰ هزار تومان»؛ برای رایگان ۰.'))],
            'traffic_gb' => ['traffic_gb' => self::gigabytes($answer) ?? throw ApiRefusal::typed($field, 'حجم را به گیگابایت بنویسید، مثل ۳۰ یا ۰.۵؛ ۰ یعنی نامحدود.')],
            'duration_hours' => ['duration_hours' => self::hours($answer) ?? throw ApiRefusal::typed($field, 'مدت را به روز بنویسید، مثل ۳۰، یا به ساعت، مثل «۱۲ ساعت»؛ ۰ یعنی نامحدود.')],
            'ip_limit' => ['ip_limit' => self::unlimited($answer) ?? $answer->amount(Unit::Device) ?? throw ApiRefusal::typed($field, 'تعداد کاربر را با یک عدد بنویسید؛ ۰ یعنی نامحدود.')],
            default => null,
        };
        if ($changes === null) {
            return $this->summary($admin);
        }
        self::put($admin, $changes, $field);

        return $this->after($admin, $field);
    }

    /**
     * The draft being made or edited in the shop on screen; null with none. One begun in another shop is none here: the
     * owner's pick of a shop since deleted falls back to the main shop (AdminSeats), and that shop's draft is not this
     * one's to save. A draft an older version kept names no shop: it is the one on screen.
     *
     * @return array<string, mixed>|null
     */
    public static function draft(Admin $admin): ?array
    {
        $state = $admin->state(self::ID);
        $draft = $state['d'] ?? null;
        $shop = $admin->seat->shop()->id;

        return is_array($draft) && ($state['shop'] ?? $shop) === $shop ? $draft : null;
    }

    /**
     * A draft begun afresh — a new plan's (`$id` 0) or plan `$id`'s, `$title` the name it has —, in the shop on screen:
     * nothing of the last one kept, a server half picked for it neither.
     *
     * @param array<string, mixed> $draft
     */
    private static function begin(Admin $admin, int $id, array $draft, string $title): void
    {
        $admin->forget(self::ID);
        $admin->forget(PlanServersScreen::ID);
        $admin->remember(self::ID, ['id' => $id, 'd' => $draft, 'seq' => null, 'tab' => 'details', 'err' => [], 'title' => $title, 'shop' => $admin->seat->shop()->id]);
    }

    /**
     * `$changes` into the draft; the refusal of `$field` gone with them (it is being fixed).
     *
     * @param array<string, mixed> $changes
     */
    public static function put(Admin $admin, array $changes, string $field): void
    {
        $state = $admin->state(self::ID);
        $errors = Json::part($state, 'err');
        foreach (array_keys($errors) as $refused) {
            if (explode('.', (string) $refused)[0] === $field) {
                unset($errors[$refused]);
            }
        }
        $admin->remember(self::ID, ['d' => array_replace(self::draft($admin) ?? PlanDraft::fresh(), $changes), 'err' => $errors]);
    }

    /** Whether the draft is a new plan's, still on its questions: the servers' screen goes on to the next. */
    public static function asking(Admin $admin): bool
    {
        return ($admin->state(self::ID)['seq'] ?? null) !== null;
    }

    /**
     * The form's choices: the categories and every server with its inbounds and why it cannot sell now.
     *
     * @return array{categories: list<array<string, mixed>>, servers: list<array<string, mixed>>}
     */
    public static function options(Admin $admin): array
    {
        $options = $admin->api->get('/plans/options');

        return [
            'categories' => Json::rows($options, 'categories'),
            'servers' => Json::rows($options, 'servers'),
        ];
    }

    /**
     * The path of a screen of the plan form: «مدیریت › فروشگاه › پلن‌ها» and the sections `$more` between.
     *
     * @return list<string>
     */
    public static function under(string ...$more): array
    {
        return CatalogFmt::under(Fmt::bare(PlansScreen::TITLE), ...$more);
    }

    /** After a field is set: the next question of a new plan's, else the summary on the field's tab. */
    private function after(Admin $admin, string $field): View
    {
        $seq = $admin->state(self::ID)['seq'] ?? null;
        if ($seq !== null) {
            return $this->step($admin, (int) $seq + 1);
        }
        $admin->remember(self::ID, ['tab' => PlanDraft::tab($field)]);

        return $this->summary($admin);
    }

    /** A new plan's question `$index`; past the last, the summary. */
    private function step(Admin $admin, int $index): View
    {
        $field = self::SEQUENCE[$index] ?? null;
        if ($field === null) {
            $admin->remember(self::ID, ['seq' => null, 'tab' => 'details']);

            return $this->summary($admin);
        }
        $admin->remember(self::ID, ['seq' => $index]);
        if ($field === 'category_id' && self::options($admin)['categories'] === []) {
            return $this->step($admin, $index + 1);
        }

        return $this->field($admin, $field, self::draft($admin) ?? PlanDraft::fresh());
    }

    /**
     * Editing one field: a question, a choice (page `$page` of its choices), or its own screen; the switch is the
     * summary's button.
     *
     * @param array<string, mixed> $draft
     */
    private function field(Admin $admin, string $field, array $draft, int $page = 1): View
    {
        $asking = self::asking($admin);
        $new = (int) ($admin->state(self::ID)['id'] ?? 0) === 0;
        switch ($field) {
            case 'servers':
                return $admin->open(PlanServersScreen::ID);
            case 'extras':
                return $admin->open(PlanExtrasScreen::ID);
            case 'is_active':
                return $this->summary($admin);
            case 'category_id':
            case 'button_style':
            case 'button_row':
            case 'badge':
                return $this->choose($admin, $field, $draft, $page);
        }
        if (!isset(PlanDraft::LABELS[$field])) {
            return $this->summary($admin);
        }

        $agentShop = !$admin->seat->shop()->isMain();
        [$question, $hint, $choices] = self::question($field, $agentShop);

        // The premium emoji's hint carries its own markup (an isolated @BotFather).
        $lines = [$field === 'emoji_id' ? $hint : Fmt::e($hint)];
        $current = $draft[$field] ?? null;
        $set = $current !== null && $current !== '';
        $index = array_search($field, self::SEQUENCE, true);
        if ($asking && $index !== false) {
            $lines[] = '<i>' . Words::step($index + 1, count(self::SEQUENCE)) . '</i>';
        }
        $cancel = Button::to(Words::CANCEL, self::ID, $asking && $new && $field === self::SEQUENCE[0] ? 'gone' : 'sum');
        $prompt = new Prompt($question, self::ID, 'f', [$field], implode("\n", $lines), $cancel);
        if ($set) {
            // The value to copy in the form an answer takes: a text whole, as typed; the traffic in gigabytes, as the
            // draft keeps it (the summary says less than one in megabytes); any other amount as the summary says it (the
            // answer's reader takes that too); the premium emoji only whether it has one.
            $text = is_scalar($current) ? (string) $current : '';
            $prompt->current(match (true) {
                in_array($field, ['name', 'description', 'checkout_note'], true) => $text,
                $field === 'traffic_gb' && (float) $text > 0 => Persian::digits(strtr($text, ['.' => '٫'])) . ' گیگابایت',
                default => Fmt::plain(self::display($field, $draft, null)),
            }, $field !== 'emoji_id');
        } elseif (!$asking) {
            // An edit's field with nothing in it: «—», not a word to copy back.
            $prompt->current(null);
        }
        $prompt->example(self::EXAMPLES[$field] ?? '')->limits($field === 'traffic_gb' && $agentShop ? self::AGENT_TRAFFIC : (self::LIMITS[$field] ?? ''));
        if (in_array($field, self::OPTIONAL, true)) {
            if ($asking) {
                $prompt->ways(Button::to(Words::SKIP, self::ID, 'skip', $field));
                $choices[] = Button::to(self::TO_SUMMARY, self::ID, 'sum');
            }
            if ($set) {
                $prompt->clearable(self::ID, 'x', $field);
            }
        }

        return $admin->ask($prompt->choices(...$choices));
    }

    /**
     * A typed field's question, its hint (plain text, but the premium emoji's: HTML) and its quick picks — an agent's shop
     * (`$agentShop`) sells no unlimited traffic, and has no agents to pay its agent price.
     *
     * @return array{0: string, 1: string, 2: list<Button>}
     */
    private static function question(string $field, bool $agentShop): array
    {
        return match ($field) {
            'name' => ['نام پلن', 'همان‌طور که مشتری در ربات می‌بیند؛ مثلا «یک‌ماهه ۳۰ گیگ». نامی که با ایموجی پرمیوم شروع شود، در ربات پرمیوم دیده می‌شود.', []],
            'emoji_id' => ['ایموجی پرمیوم نام', 'یک ایموجی پرمیوم بفرستید: جای ایموجی اول نام می‌نشیند و ربات آن را پرمیوم نشان می‌دهد؛ روی دکمه به شکل آیکون. فقط وقتی دیده می‌شود که حسابی که ربات را در ' . Fmt::ltr('@BotFather') . ' ساخته تلگرام پرمیوم داشته باشد؛ مینی‌اپ و وب‌سایت همان ایموجی معمولی را نشان می‌دهند.', []],
            'description' => ['توضیحات', 'زیر نام پلن نمایش داده می‌شود؛ مثلا برای چه کسی مناسب است.', []],
            'checkout_note' => ['یادداشت پیش‌فاکتور', 'زیر پیش‌فاکتور خرید و تمدید این پلن در ربات نشان داده می‌شود.', []],
            'price' => ['قیمت (تومان)', 'قیمت عادی پلن، برای هر خرید و تمدید؛ ۰ یعنی رایگان.', [Button::to('🆓 رایگان', self::ID, 'v', 'price', '0')]],
            'first_purchase_price' => ['قیمت خرید اول (تومان)', 'مشتری‌ای که هنوز سرویسی از فروشگاه نخریده، اولین بار این پلن را با این قیمت می‌خرد؛ ۰ یعنی خرید اول رایگان. تمدید همیشه با قیمت عادی است.', []],
            'agent_price' => ['قیمت نماینده (تومان)', ($agentShop ? 'مشتری‌های گروه‌های همکار' : 'نماینده‌ها و مشتری‌های گروه‌های همکار') . ' این قیمت را می‌پردازند، در خرید و تمدید. خالی یعنی ندارد.', []],
            'traffic_gb' => ['حجم (گیگابایت)', $agentShop ? 'الزامی؛ هر فروش و تمدید این پلن همین حجم را از حجم نمایندگی کم می‌کند.' : 'حجم و مدت روی پنل اعمال می‌شوند و با پایان هر کدام اشتراک منقضی می‌شود.', [
                ...array_map(static fn(int $gb): Button => Button::to(Persian::number($gb) . ' گیگ', self::ID, 'v', 'traffic_gb', (string) $gb), [10, 30, 50, 100]),
                ...($agentShop ? [] : [Button::to('♾ نامحدود', self::ID, 'v', 'traffic_gb', '0')]),
            ]],
            'duration_hours' => ['مدت اعتبار', 'به روز بنویسید، یا برای پلن ساعتی با «ساعت» (مثل «۱۲ ساعت»). روزها از اولین اتصال مشتری شمرده می‌شوند.', [
                ...array_map(static fn(int $days): Button => Button::to(Persian::number($days) . ' روز', self::ID, 'v', 'duration_hours', (string) ($days * 24)), [7, 30, 60, 90]),
                Button::to('♾ نامحدود', self::ID, 'v', 'duration_hours', '0'),
            ]],
            'ip_limit' => ['تعداد کاربر', 'چند اتصال هم‌زمان مجاز است.', [
                ...array_map(static fn(int $count): Button => Button::to(Persian::number($count) . ' کاربر', self::ID, 'v', 'ip_limit', (string) $count), [1, 2, 3, 5]),
                Button::to('♾ نامحدود', self::ID, 'v', 'ip_limit', '0'),
            ]],
            default => [PlanDraft::LABELS[$field], '', []],
        };
    }

    /**
     * A field picked among its choices: the category (many go by pages), the button's colour and width, the badge.
     *
     * @param array<string, mixed> $draft
     */
    private function choose(Admin $admin, string $field, array $draft, int $page): View
    {
        $current = $draft[$field] ?? null;
        $view = View::make(self::ICONS[$field] . ' ' . PlanDraft::LABELS[$field], ...self::under());
        $options = [];
        switch ($field) {
            case 'category_id':
                $categories = self::options($admin)['categories'];
                $view->line($categories === []
                    ? 'هنوز دسته‌ای ندارید؛ از بخش «دسته‌بندی‌ها» بسازید.'
                    : 'تا وقتی دسته فعالی هست، مشتری در ربات اول دسته را انتخاب می‌کند؛ پلن بی‌دسته زیر «سایر پلن‌ها» می‌آید.');
                $options[0] = 'بدون دسته';
                foreach ($categories as $category) {
                    $options[(int) $category['id']] = ((bool) ($category['is_active'] ?? true) ? '' : CatalogFmt::emoji(Words::INACTIVE) . ' ') . CatalogFmt::name((string) $category['name'], 40);
                }
                $current = (int) ($current ?? 0);
                break;
            case 'button_style':
                $view->line('رنگ دکمه پلن در لیست پلن‌های ربات. دکمه پلن‌های پشت سر هم با پهنای یکسان، در یک ردیف کنار هم می‌آیند.');
                foreach (CatalogFmt::STYLES as $style => $label) {
                    $options[$style === '' ? self::NONE : $style] = $label;
                }
                $current ??= self::NONE;
                break;
            case 'button_row':
                $view->line('چند دکمه در ردیف دکمه این پلن در لیست پلن‌های ربات می‌آیند. دکمه پلن‌های پشت سر هم با پهنای یکسان، در یک ردیف کنار هم می‌آیند.');
                $options = CatalogFmt::ROWS;
                $current = (int) ($current ?? 1);
                break;
            case 'badge':
                $view->line('روی کارت پلن در مینی‌اپ و وب‌سایت؛ مثلا پلنی که بیشتر از همه فروخته می‌شود.');
                $options = [self::NONE => 'بدون برچسب'] + CatalogFmt::BADGES;
                $current ??= self::NONE;
                break;
        }
        $buttons = [];
        foreach ($options as $value => $label) {
            $buttons[] = Button::to(((string) $value === (string) $current ? Words::PICKED : '') . $label, self::ID, 'v', $field, (string) $value);
        }
        $view->paged(count($buttons) > 4 ? 2 : 1, $buttons, $page, static fn(int $at): array => [self::ID, 'f', [$field, $at]]);
        if (self::asking($admin)) {
            $view->row(Button::to(self::TO_SUMMARY, self::ID, 'sum'));
        }

        return $view->transient()->back(self::ID, 'sum');
    }

    /** The summary: every field in the form's tabs, the shown tab's fields to edit, and the one save. */
    private function summary(Admin $admin): View
    {
        $state = $admin->state(self::ID);
        $draft = self::draft($admin) ?? PlanDraft::fresh();
        $id = (int) ($state['id'] ?? 0);
        $tab = isset(PlanDraft::TABS[(string) ($state['tab'] ?? '')]) ? (string) $state['tab'] : 'details';
        $errors = Json::part($state, 'err');
        $options = self::options($admin);

        $view = View::make($id > 0 ? Words::EDIT . ' «' . CatalogFmt::name((string) ($state['title'] ?? '')) . '»' : Icons::PLANS . ' پلن تازه', ...self::under());
        foreach ($errors as $field => $messages) {
            foreach (is_array($messages) ? $messages : [] as $message) {
                $view->line('⚠️ ' . Fmt::e((PlanDraft::LABELS[explode('.', (string) $field)[0]] ?? (string) $field) . ': ' . (is_string($message) ? $message : '')));
            }
        }
        // Every field, a tab a section — the tab open marked —, said once: the buttons only say what they edit.
        foreach (self::FIELDS as $section => $fields) {
            $view->section(PlanDraft::TABS[$section] . ($section === $tab ? ' ✏️' : ''));
            if ($section === 'servers') {
                $view->lines(...PlanServersScreen::lines($admin, $draft, $options['servers']));
                continue;
            }
            $facts = [];
            foreach ($fields as $field) {
                $facts[PlanDraft::LABELS[$field]] = self::display($field, $draft, $options);
            }
            $view->card($facts);
        }

        $chips = [];
        foreach (PlanDraft::TABS as $section => $label) {
            $refused = array_filter(array_keys($errors), static fn(int|string $field): bool => PlanDraft::tab((string) $field) === $section) !== [];
            $chips[] = Button::to(($section === $tab ? Words::CHIP : '') . $label . ($refused ? ' ⚠️' : ''), self::ID, 'sum', $section);
        }
        $buttons = [];
        $on = (bool) ($draft['is_active'] ?? true);
        foreach (self::FIELDS[$tab] as $field) {
            // The switch carries what it sets: a tap twice, or on a stale window, sets it the same.
            $buttons[] = $field === 'is_active'
                ? Button::to(Words::turn(!$on, PlanDraft::LABELS[$field]), self::ID, 'tog', $on ? 0 : 1)
                : Button::to(Words::edit(PlanDraft::LABELS[$field]), self::ID, 'f', $field);
        }
        $view->tiles(...$buttons)
            ->grid(2, ...$chips)
            ->row(Button::to($id > 0 ? Words::SAVE : Words::CREATE, self::ID, 'save')->success(), Button::to('🗑 کنار گذاشتن', self::ID, 'drop')->danger())
            ->help($id > 0
                ? 'تا «' . Words::SAVE . '» را نزنید چیزی ذخیره نمی‌شود. تغییرات روی خریدهای بعدی و تمدیدها اثر می‌گذارد؛ اشتراک‌های فعلی تا تمدید بعدی با شرایط قبلی ادامه می‌دهند.'
                : 'بسته‌ای که مشتری می‌خرد: حجم، مدت، تعداد کاربر و قیمت. تا «' . Words::CREATE . '» را نزنید چیزی ذخیره نمی‌شود.');

        return $id > 0 ? $view->back(PlanScreen::ID, Nav::SHOW, $id) : $view->back(PlansScreen::ID);
    }

    /**
     * Save the whole draft in one request; refused, the summary on the first tab with something to fix.
     *
     * @param array<string, mixed> $draft
     */
    private function save(Admin $admin, array $draft): View
    {
        $id = (int) ($admin->state(self::ID)['id'] ?? 0);
        try {
            $answer = $id > 0 ? $admin->api->put("/plans/{$id}", PlanDraft::request($draft)) : $admin->api->post('/plans', PlanDraft::request($draft));
        } catch (ApiRefusal $refusal) {
            if ($refusal->status !== 422 || $refusal->errors === []) {
                throw $refusal;
            }
            $refused = array_map(static fn(int|string $field): string => PlanDraft::tab((string) $field), array_keys($refusal->errors));
            $first = array_values(array_filter(array_keys(PlanDraft::TABS), static fn(string $tab): bool => in_array($tab, $refused, true)))[0] ?? 'details';
            $admin->remember(self::ID, ['err' => $refusal->errors, 'tab' => $first, 'seq' => null]);
            $admin->alert('ذخیره نشد؛ موارد ⚠️ را درست کنید.');

            return $this->summary($admin);
        }
        $saved = (array) ($answer['plan'] ?? []);
        $admin->forget(self::ID);
        $admin->notice($id > 0 ? '✅ پلن ذخیره شد' : '✅ پلن اضافه شد');

        return $admin->open(PlanScreen::ID, Nav::SHOW, [(int) ($saved['id'] ?? $id)]);
    }

    /**
     * A field's value as the summary says it (HTML).
     *
     * @param array<string, mixed> $draft
     * @param array{categories: list<array<string, mixed>>, servers: list<array<string, mixed>>}|null $options
     */
    private static function display(string $field, array $draft, ?array $options): string
    {
        $value = $draft[$field] ?? null;
        $text = is_scalar($value) ? (string) $value : '';

        return match ($field) {
            'name' => $text === '' ? Fmt::NONE : Fmt::e(CatalogFmt::name($text, 80)),
            'description', 'checkout_note' => $text === '' ? Fmt::NONE : Fmt::e(Fmt::cut($text, 80)),
            'emoji_id' => CatalogFmt::hasPremium($text !== ''),
            'extras' => CatalogFmt::extras(is_array($value)),
            'category_id' => (int) $value === 0 ? 'بدون دسته' : Fmt::e(self::categoryName((int) $value, $options)),
            'button_style' => Fmt::e(CatalogFmt::STYLES[$text] ?? CatalogFmt::STYLES['']),
            'button_row' => Fmt::e(CatalogFmt::ROWS[(int) $value] ?? CatalogFmt::ROWS[1]),
            'badge' => Fmt::e(CatalogFmt::BADGES[$text] ?? 'بدون برچسب'),
            'is_active' => Fmt::onOff((bool) ($value ?? true)),
            'price' => CatalogFmt::price($value === null ? null : $text),
            'first_purchase_price', 'agent_price' => $value === null ? 'ندارد' : CatalogFmt::price($text),
            'traffic_gb' => $value === null ? Fmt::NONE : CatalogFmt::traffic($text),
            'duration_hours' => Fmt::hours((int) $value),
            'ip_limit' => CatalogFmt::devices((int) $value),
            default => Fmt::e($text),
        };
    }

    /** @param array{categories: list<array<string, mixed>>, servers: list<array<string, mixed>>}|null $options */
    private static function categoryName(int $id, ?array $options): string
    {
        $category = CatalogFmt::find($options['categories'] ?? [], $id);

        return $category === null ? 'دسته ' . Persian::digits((string) $id) : CatalogFmt::category($category);
    }

    /** A value picked at a tap, as the draft keeps it; false for one that is none of the field's. */
    private static function picked(string $field, string $value): mixed
    {
        return match ($field) {
            'category_id', 'duration_hours', 'ip_limit' => ctype_digit($value) ? (int) $value : false,
            'button_row' => isset(CatalogFmt::ROWS[(int) $value]) ? (int) $value : false,
            'button_style' => $value === self::NONE ? null : (isset(CatalogFmt::STYLES[$value]) ? $value : false),
            'badge' => $value === self::NONE ? null : (isset(CatalogFmt::BADGES[$value]) ? $value : false),
            'price', 'traffic_gb' => ctype_digit($value) ? $value : false,
            default => false,
        };
    }

    /**
     * The premium emoji sent, as the name's leading one.
     *
     * @return array{name: string, emoji_id: string}
     */
    private static function premium(Answer $answer, string $name): array
    {
        $premium = CatalogFmt::premium($answer) ?? throw ApiRefusal::typed('emoji_id', 'یک ایموجی پرمیوم بفرستید؛ ایموجی معمولی پرمیوم نیست.');

        return ['name' => trim(CatalogFmt::withLeading($name, $premium['emoji'])), 'emoji_id' => $premium['id']];
    }

    /**
     * Gigabytes typed: «۳۰», «۳۰ گیگ», «۰.۵», a fraction with its unit as the summary says it («۱٫۵ گیگابایت»),
     * «نامحدود» (0); null for anything else.
     */
    private static function gigabytes(Answer $answer): ?string
    {
        $unlimited = self::unlimited($answer);

        return $unlimited !== null ? (string) $unlimited : $answer->fraction(Unit::Gigabyte);
    }

    /**
     * A term typed in days («۳۰», «۳۰ روز»), hours («۱۲ ساعت») or both as the summary says them («۱ روز و ۶ ساعت»), as
     * hours; «نامحدود» is 0; null for anything else.
     */
    private static function hours(Answer $answer): ?int
    {
        if (preg_match('/^(\d{1,6})\s*(?:ساعته|ساعت|h|hours?)$/iu', $answer->latin(), $match) === 1) {
            return (int) $match[1];
        }
        if (preg_match('/^(\d{1,4})\s*روز\s*و\s*(\d{1,2})\s*ساعت$/u', $answer->latin(), $match) === 1) {
            return (int) $match[1] * 24 + (int) $match[2];
        }
        $days = self::unlimited($answer) ?? $answer->amount(Unit::Day);

        return $days === null ? null : $days * 24;
    }

    /** 0 for «نامحدود» typed (a quota as the summary says none); null otherwise. */
    private static function unlimited(Answer $answer): ?int
    {
        return $answer->text() === Messages::UNLIMITED ? 0 : null;
    }

    /** 0 for «رایگان» typed (a price as the summary says 0); null otherwise. */
    private static function free(Answer $answer): ?int
    {
        return $answer->text() === CatalogFmt::FREE ? 0 : null;
    }
}
