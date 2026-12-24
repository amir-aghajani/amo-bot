<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Catalog;

use App\Modules\Catalog\Enums\PlanBadge;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Catalog\Support\Amounts;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Owner\Payments\Methods;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\NameEmoji;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\Settings\BotGroupSource;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Messages;
use App\Support\Input;
use App\Support\Persian;
use App\Support\Unit;

/**
 * The plan form (the panel's «افزودن پلن» / «ویرایش» dialog) as a wizard: a new plan asks what it must have field by
 * field — name, category, «ارز قیمت» (while a currency besides Toman may be picked: PlanCurrencyScreen), price,
 * traffic, term, devices, servers — then the optional description and the first-purchase
 * and agent prices («⏭ رد شدن»), each question saying the value now, an example and the limits; then, and for an edit at
 * once, a summary: every field once, in the form's four tabs as cards, and «✏️ {field}» for the tab open — the checkout
 * note, the bot button's colour and width, the badge, the premium emoji, the switches (each saying the state a tap
 * sets): «فعال», and where it is sold, «در خرید» and «در تمدید» (one of them at least, the save's refusal says), the
 * servers (PlanServersScreen), the extras prices (PlanExtrasScreen), «ارز قیمت» and «قیمت ثابت ارزی»
 * (PlanCurrencyScreen) —, the tabs as chips, and one save of the whole
 * draft. A save the panel refuses keeps the draft and opens the first tab with something to fix, each refusal over its
 * field.
 *
 * «نوع پلن» (`billing`): «زمانی», or «پرداخت به ازای مصرف» — a new plan is asked it after its name while the shop sells
 * them (the `payg` settings); the summary changes it while no order or service points at the plan, and says why not
 * once one does (PlanService::BILLING_FIXED). A usage plan's form has no term, traffic, «در تمدید» nor extras tab: its
 * price is its creation fee («هزینه ساخت», 0 free) and «قیمت هر گیگابایت» (above 0) is asked beside it, in the plan's
 * currency — the Toman it comes to shown, at whole Toman.
 *
 * The draft (PlanDraft) is the chat's: `id` (0: new), `d`, `seq` (the step of a new plan's questions, null after),
 * `tab`, `err` (the last refusal's messages by field), `title` (the name the plan had), `shop` (the shop it is made in:
 * in any other it is none, draft()).
 *
 * An edit starts from the plan as the panel lists it at that tap (it has no route for one plan), never from a list read
 * before; saved by someone else since, the draft is refused (OpenedRow) and «🔄 دیدن نسخه تازه» begins it anew.
 *
 * Actions: `new`, `edit` (id), `sum` (tab), `f` (field, page of its choices: edit it), `v` (field, value: a picked one),
 * `x` (field: emptied), `skip` / `next` (the field asked: on to the next question), `tog` (1|0: «فعال» set), `sw` (`for_purchase`|`for_renewal`, 1|0: that
 * switch set), `save`, `drop` (asks), `gone` (drops the draft).
 *
 * @phpstan-import-type Catalog from Currencies
 */
final class PlanEditScreen extends BaseScreen
{
    public const ID = 'ple';

    /** What a new plan is asked, in order — of its kind's fields (sequence()); the summary has the rest. */
    private const SEQUENCE = ['name', 'billing', 'category_id', 'price_currency', 'price', 'gb_price', 'traffic_gb', 'duration_hours', 'ip_limit', 'servers', 'description', 'first_purchase_price', 'agent_price'];

    /** What a usage plan has none of («پرداخت به ازای مصرف»): its form neither asks nor shows them. */
    private const NOT_USAGE = ['traffic_gb', 'duration_hours', 'for_renewal', 'extras'];

    /** What only a usage plan has. */
    private const ONLY_USAGE = ['gb_price'];

    /** The prices typed in the plan's currency, its question carrying that currency. */
    private const PRICES = ['price', 'first_purchase_price', 'agent_price', 'gb_price'];

    /** «نوع پلن»'s choices, by PlanBilling's value: the panel's words. */
    private const KINDS = ['term' => '⏱ زمانی', 'usage' => '📊 پرداخت به ازای مصرف'];

    /** The fields that may be left blank. */
    private const OPTIONAL = ['description', 'checkout_note', 'first_purchase_price', 'agent_price', 'emoji_id'];

    /** Each tab's fields as the summary offers them. */
    private const FIELDS = [
        'details' => [
            'name', 'billing', 'emoji_id', 'category_id', 'description', 'checkout_note', 'button_style', 'button_row', 'badge', 'is_active', 'for_purchase',
            'for_renewal',
        ],
        'quota' => ['price_currency', 'price', 'gb_price', 'first_purchase_price', 'agent_price', 'fixed_prices', 'traffic_gb', 'duration_hours', 'ip_limit'],
        'servers' => ['servers'],
        'extras' => ['extras'],
    ];

    /** The switches of where the plan is sold, beside «فعال» (`tog`): each set by `sw`. */
    private const SOLD_IN = ['for_purchase', 'for_renewal'];

    /** The emoji of each field picked among buttons (choose()), over its picker. */
    private const ICONS = ['billing' => '🧮', 'category_id' => Icons::CATEGORIES, 'button_style' => '🎨', 'button_row' => '↔️', 'badge' => '🏷'];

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
        'gb_price' => '۲۰۰۰',
        'first_purchase_price' => '۹۰۰۰۰',
        'agent_price' => '۱۰۰۰۰۰',
        'traffic_gb' => '۳۰',
        'duration_hours' => '۳۰',
        'ip_limit' => '۲',
    ];

    /** What an answer to a typed field may be (Prompt::limits()): its least and its most, as PlanService takes them. */
    private const LIMITS = [
        'name' => 'حداکثر ۱۲۸ کاراکتر',
        'description' => 'حداکثر ۲٬۰۰۰ کاراکتر',
        'checkout_note' => 'حداکثر ۵۰۰ کاراکتر',
        'gb_price' => 'بیشتر از ۰',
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
                if ($value === false || !self::ofKind($field, $draft)) {
                    break;
                }
                if ($field === 'billing') {
                    return $this->kind($admin, $draft, PlanBilling::from((string) $value));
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
                return $this->after($admin, $field);
            case 'tog':
                if (in_array($field, ['1', '0'], true)) {
                    self::put($admin, ['is_active' => $field === '1'], 'is_active');
                }

                return $this->summary($admin);
            case 'sw':
                // The state it sets rides on the button: a tap twice, or on a stale window, sets it the same.
                // A usage plan's are none of its to set (an older button): sold in purchases alone.
                if (in_array($field, self::SOLD_IN, true) && in_array($args[1] ?? null, ['1', '0'], true) && !PlanDraft::usage($draft)) {
                    // Either switch fixes a refusal of both off, which the server says under `for_purchase`.
                    self::put($admin, [$field => $args[1] === '1'], 'for_purchase');
                }

                return $this->summary($admin);
            case 'save':
                return $this->save($admin, $draft);
            case 'drop':
                return $admin->confirm(
                    'این پیش‌نویس کنار گذاشته شود؟',
                    Button::to(Words::yes('کنار گذاشته شود', CatalogFmt::emoji(Words::DELETE)), self::ID, 'gone'),
                    Button::to(Words::CANCEL, self::ID, 'sum'),
                    'آنچه اینجا نوشته شده ذخیره نمی‌شود.',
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
        if ($action !== 'f' || $draft === null || !self::ofKind($field, $draft)) {
            return $this->show($admin, []);
        }
        $asked = isset($args[1]) ? Currency::tryFrom($args[1]) : null;
        if ($asked !== null && $asked !== self::currencyOf($draft)) {
            $admin->alert(self::askedInAnother($asked, self::currencyOf($draft)));

            return $this->summary($admin);
        }
        $changes = match ($field) {
            'name' => ['name' => $answer->text(), 'emoji_id' => NameEmoji::of($answer, $answer->text(), is_string($draft['emoji_id'] ?? null) ? $draft['emoji_id'] : null)],
            'emoji_id' => array_combine(['name', 'emoji_id'], NameEmoji::read($answer, (string) ($draft['name'] ?? ''))),
            'description', 'checkout_note' => [$field => $answer->text()],
            'price', 'first_purchase_price', 'agent_price' => [$field => self::priceTyped($answer, $field, self::currencyOf($draft))],
            'gb_price' => ['gb_price' => self::gbTyped($answer, self::currencyOf($draft))],
            'traffic_gb' => ['traffic_gb' => self::gigabytes($answer) ?? throw ApiRefusal::typed($field, 'حجم را به گیگابایت بنویسید، مثل ۳۰ یا ۰٫۵؛ ۰ یعنی نامحدود.')],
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

    /**
     * What a new plan of the draft's kind is asked, in order: a usage plan's price per GB, else its traffic and term.
     *
     * @param array<string, mixed> $draft
     * @return list<string>
     */
    private static function sequence(array $draft): array
    {
        return array_values(array_filter(self::SEQUENCE, static fn(string $field): bool => self::ofKind($field, $draft)));
    }

    /**
     * Whether the draft's kind has `$field`: a usage plan has no term, traffic, renewals nor extras of its own, and only
     * it has a price per GB.
     *
     * @param array<string, mixed> $draft
     */
    private static function ofKind(string $field, array $draft): bool
    {
        return !in_array($field, PlanDraft::usage($draft) ? self::NOT_USAGE : self::ONLY_USAGE, true);
    }

    /**
     * «نوع پلن» picked: the draft turned to `$to` (PlanDraft::asKind()) — a usage plan also off the servers that sell
     * packages, which sell none —, the refusals of what that changes gone; refused, the summary saying why, once an order
     * or a service points at the plan.
     *
     * @param array<string, mixed> $draft
     */
    private function kind(Admin $admin, array $draft, PlanBilling $to): View
    {
        $changes = PlanDraft::asKind($draft, $to);
        if ($changes !== [] && (bool) ($draft['billing_fixed'] ?? false)) {
            $admin->alert(PlanService::BILLING_FIXED);

            return $this->summary($admin);
        }
        if ($to === PlanBilling::Usage && $changes !== []) {
            $packages = array_map(intval(...), array_column(array_filter(self::options($admin)['servers'], static fn(array $server): bool => ($server['sells_packages'] ?? false) === true), 'id'));
            $entries = Json::part($draft, 'servers');
            $changes['servers'] = array_values(array_filter($entries, static fn(mixed $entry): bool => is_array($entry) && !in_array((int) ($entry['server_id'] ?? 0), $packages, true)));
            if (count($changes['servers']) < count($entries)) {
                $admin->notice('سرورهای پکیجی از پلن برداشته شدند؛ پلن «پرداخت به ازای مصرف» روی آن‌ها فروخته نمی‌شود.');
            }
        }
        self::put($admin, $changes, 'billing');
        foreach (array_keys($changes) as $changed) {
            self::put($admin, [], (string) $changed);
        }

        return $this->after($admin, 'billing');
    }

    /** Whether the shop on screen has the sale of «پرداخت به ازای مصرف» plans on (its `payg` settings). */
    private static function usageSold(Admin $admin): bool
    {
        return (BotGroupSource::settings($admin)['payg_enabled'] ?? false) === true;
    }

    /** Why the shop on screen sells no «پرداخت به ازای مصرف» plan now: their sale off, or the wallet that pays for them; null while it does. */
    private static function usageStop(Admin $admin): ?string
    {
        return match (true) {
            !self::usageSold($admin) => '«پرداخت به ازای مصرف» در «تنظیمات ربات» خاموش است؛ تا روشن نشود، پلن این نوع به مشتری‌ها فروخته نمی‌شود.',
            Methods::walletOff($admin) => ServerSelector::USAGE_WALLET_OFF,
            default => null,
        };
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

    /**
     * After a field is set, or passed over: a new plan's next question, else the summary on the field's tab. A field that
     * is not the one asked now — a button tapped twice, the first tap having gone on — moves nothing on: the question
     * asked, again, so none is passed over unseen.
     */
    private function after(Admin $admin, string $field): View
    {
        $seq = $admin->state(self::ID)['seq'] ?? null;
        if ($seq !== null) {
            $asked = self::sequence(self::draft($admin) ?? PlanDraft::fresh())[(int) $seq] ?? null;

            return $this->step($admin, (int) $seq + ($field === $asked ? 1 : 0));
        }
        $admin->remember(self::ID, ['tab' => PlanDraft::tab($field)]);

        return $this->summary($admin);
    }

    /** A new plan's question `$index`; past the last, the summary. */
    private function step(Admin $admin, int $index): View
    {
        $field = self::sequence(self::draft($admin) ?? PlanDraft::fresh())[$index] ?? null;
        if ($field === null) {
            $admin->remember(self::ID, ['seq' => null, 'tab' => 'details']);

            return $this->summary($admin);
        }
        $admin->remember(self::ID, ['seq' => $index]);
        if ($field === 'category_id' && self::options($admin)['categories'] === []) {
            return $this->step($admin, $index + 1);
        }
        // «نوع پلن» asked only while the shop sells usage plans: «زمانی», else — the summary still changes it.
        if ($field === 'billing' && !PlanDraft::usage(self::draft($admin) ?? []) && !self::usageSold($admin)) {
            return $this->step($admin, $index + 1);
        }
        // «ارز قیمت» asked only while a currency besides Toman may be picked (its rate usable): Toman, else.
        if ($field === 'price_currency' && self::currencyOf(self::draft($admin) ?? []) === Currency::IRT && !self::foreignUsable($admin)) {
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
        if (!self::ofKind($field, $draft)) {
            // An older button of the other kind's: a usage plan has no term, traffic, renewals nor extras of its own.
            return $this->summary($admin);
        }
        switch ($field) {
            case 'servers':
                return $admin->open(PlanServersScreen::ID);
            case 'extras':
                return $admin->open(PlanExtrasScreen::ID);
            case 'price_currency':
                return $admin->open(PlanCurrencyScreen::ID);
            case 'fixed_prices':
                return $admin->open(PlanCurrencyScreen::ID, 'fp');
            case 'is_active':
            case 'for_purchase':
            case 'for_renewal':
                return $this->summary($admin);
            case 'billing':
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
        [$question, $hint, $choices] = self::question($field, $agentShop, self::currencyOf($draft), PlanDraft::usage($draft));

        // The premium emoji's hint carries its own markup (an isolated @BotFather).
        $lines = [$field === 'emoji_id' ? $hint : Fmt::e($hint)];
        $current = $draft[$field] ?? null;
        $set = $current !== null && $current !== '';
        $sequence = self::sequence($draft);
        $index = array_search($field, $sequence, true);
        if ($asking && $index !== false) {
            $lines[] = '<i>' . Words::step($index + 1, count($sequence)) . '</i>';
        }
        $cancel = Button::to(Words::CANCEL, self::ID, $asking && $new && $field === $sequence[0] ? 'gone' : 'sum');
        // A price's question carries the currency it asks in: an answer after the plan's currency changed is read in no other.
        $prices = in_array($field, self::PRICES, true);
        $prompt = new Prompt($question, self::ID, 'f', $prices ? [$field, self::currencyOf($draft)->value] : [$field], implode("\n", $lines), $cancel);
        if ($set) {
            // The value to copy in the form an answer takes: a text whole, as typed; the traffic in gigabytes, as the
            // draft keeps it (the summary says less than one in megabytes); any other amount as the summary says it (the
            // answer's reader takes that too); the premium emoji only whether it has one.
            $text = is_scalar($current) ? (string) $current : '';
            $prompt->current(match (true) {
                in_array($field, ['name', 'description', 'checkout_note'], true) => $text,
                // A price in another currency as written, in Latin: the answer's reader takes it back.
                $prices && !self::currencyOf($draft)->isBase() => $text,
                $field === 'traffic_gb' && (float) $text > 0 => Persian::digits(strtr($text, ['.' => '٫'])) . ' گیگابایت',
                default => Fmt::plain(self::display($field, $draft, null)),
            }, $field !== 'emoji_id');
        } elseif (!$asking) {
            // An edit's field with nothing in it: «—», not a word to copy back.
            $prompt->current(null);
        }
        // A price in another currency: an amount of it for an example, its decimals among the limits.
        $foreign = $prices && !self::currencyOf($draft)->isBase() ? self::currencyOf($draft) : null;
        $limits = match (true) {
            $field === 'traffic_gb' && $agentShop => self::AGENT_TRAFFIC,
            in_array($field, ['first_purchase_price', 'agent_price'], true) && PlanDraft::usage($draft) => 'کمتر از ' . PlanDraft::FEE,
            default => self::LIMITS[$field] ?? '',
        };
        // A price per GB takes more of them, and is a small sum.
        $perGb = $field === 'gb_price';
        $prompt->example($foreign !== null ? ($perGb ? '0.025' : Currencies::example($foreign)) : self::EXAMPLES[$field] ?? '')
            ->limits($foreign === null ? $limits : implode('؛ ', array_filter([$limits, Currencies::howTyped($foreign, $perGb ? Amounts::perGbScale($foreign) : null)])));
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
     * (`$agentShop`) sells no unlimited traffic, and has no agents to pay its agent price; the prices in the plan's
     * currency (`$currency`); a usage plan's (`$usage`) price its creation fee, its special prices of that fee.
     *
     * @return array{0: string, 1: string, 2: list<Button>}
     */
    private static function question(string $field, bool $agentShop, Currency $currency, bool $usage = false): array
    {
        $rate = $currency->isBase() ? '' : " قیمت تومانی آن با «نرخ فعلی» {$currency->title()} حساب می‌شود و با تغییر نرخ خودکار عوض می‌شود.";
        $usageQuestion = !$usage ? null : match ($field) {
            'price' => [PlanDraft::FEE . " ({$currency->title()})", 'یک بار، هنگام ساختن سرویس، پرداخت می‌شود؛ ۰ یعنی رایگان. مصرف سرویس جدا، با «قیمت هر گیگابایت»، از کیف پول برداشته می‌شود.' . $rate, [Button::to('🆓 رایگان', self::ID, 'v', 'price', '0')]],
            'gb_price' => ["قیمت هر گیگابایت ({$currency->title()})", 'آنچه کیف پول مشتری برای هر گیگابایت مصرف سرویس می‌پردازد؛ بیشتر از ۰. برای همه مشتری‌ها یکی است و تغییرش از همان لحظه روی مصرف سرویس‌های فعلی هم اعمال می‌شود.' . ($currency->isBase() ? '' : " به تومان گرد می‌شود و با تغییر نرخ {$currency->title()} خودکار عوض می‌شود."), []],
            'first_purchase_price' => ["هزینه ساخت خرید اول ({$currency->title()})", 'مشتری‌ای که هنوز سرویسی از فروشگاه نخریده، اولین بار هزینه ساخت را این مبلغ می‌پردازد؛ ۰ یعنی رایگان. قیمت هر گیگابایت برای او هم همان است.', []],
            'agent_price' => ["هزینه ساخت نماینده ({$currency->title()})", ($agentShop ? 'مشتری‌های گروه‌های همکار' : 'نماینده‌ها و مشتری‌های گروه‌های همکار') . ' هزینه ساخت را این مبلغ می‌پردازند؛ قیمت هر گیگابایت برای آن‌ها هم همان است. خالی یعنی ندارد.', []],
            default => null,
        };
        if ($usageQuestion !== null) {
            return $usageQuestion;
        }

        return match ($field) {
            'name' => ['نام پلن', 'همان‌طور که مشتری در ربات می‌بیند؛ مثلا «یک‌ماهه ۳۰ گیگ». نامی که با ایموجی پرمیوم شروع شود، در ربات پرمیوم دیده می‌شود.', []],
            'emoji_id' => ['ایموجی پرمیوم نام', NameEmoji::hint('نام', '؛ مینی‌اپ و وب‌سایت همان ایموجی معمولی را نشان می‌دهند'), []],
            'description' => ['توضیحات', 'زیر نام پلن نمایش داده می‌شود؛ مثلا برای چه کسی مناسب است.', []],
            'checkout_note' => ['یادداشت پیش‌فاکتور', 'زیر پیش‌فاکتور خرید و تمدید این پلن در ربات نشان داده می‌شود.', []],
            'price' => ["قیمت ({$currency->title()})", 'قیمت عادی پلن، برای هر خرید و تمدید؛ ۰ یعنی رایگان.' . $rate, [Button::to('🆓 رایگان', self::ID, 'v', 'price', '0')]],
            'first_purchase_price' => ["قیمت خرید اول ({$currency->title()})", 'مشتری‌ای که هنوز سرویسی از فروشگاه نخریده، اولین بار این پلن را با این قیمت می‌خرد؛ ۰ یعنی خرید اول رایگان. تمدید همیشه با قیمت عادی است.', []],
            'agent_price' => ["قیمت نماینده ({$currency->title()})", ($agentShop ? 'مشتری‌های گروه‌های همکار' : 'نماینده‌ها و مشتری‌های گروه‌های همکار') . ' این قیمت را می‌پردازند، در خرید و تمدید. خالی یعنی ندارد.', []],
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
            case 'billing':
                $view->line('• <b>زمانی</b>: قیمت پلن یک دوره با حجم و مدت مشخص می‌خرد؛ تمدید و خرید اضافه دارد.')
                    ->line('• <b>پرداخت به ازای مصرف</b>: سرویس سقف حجم و تاریخ پایان ندارد. هر گیگابایتی که مصرف کند با «قیمت هر گیگابایت» از کیف پول مشتری برداشته می‌شود؛ وقتی موجودی تمام شود سرویس روی پنل خاموش و بعد از شارژ کیف پول دوباره روشن می‌شود. قیمت پلن «' . PlanDraft::FEE . '» است و یک بار پرداخت می‌شود.' . ($admin->seat->shop()->isMain() ? '' : ' مصرف سرویس از حجم نمایندگی هم کم می‌شود؛ وقتی حجم نمایندگی تمام شود، سرویس تا خرید حجم خاموش می‌ماند.'));
                if ((bool) ($draft['billing_fixed'] ?? false)) {
                    // Fixed: said, never offered — the save would refuse it.
                    return $view->line()->line('🔒 ' . Fmt::e(PlanService::BILLING_FIXED))->transient()->back(self::ID, 'sum');
                }
                $stop = self::usageStop($admin);
                if ($stop !== null) {
                    $view->line()->line('⚠️ ' . Fmt::e($stop));
                }
                $view->note('نوع پلن بعد از اولین سفارش یا سرویسی که با آن ثبت شود دیگر عوض نمی‌شود.');
                $options = self::KINDS;
                $current ??= PlanBilling::Term->value;
                break;
            case 'category_id':
                $categories = self::options($admin)['categories'];
                $view->line($categories === []
                    ? 'هنوز دسته‌ای ندارید؛ از بخش «دسته‌بندی‌ها» بسازید.'
                    : 'تا وقتی دسته فعالی هست، مشتری در ربات اول دسته را انتخاب می‌کند؛ پلن بی‌دسته زیر «سایر پلن‌ها» می‌آید.');
                $options[0] = 'بدون دسته';
                foreach ($categories as $category) {
                    $options[(int) $category['id']] = ((bool) ($category['is_active'] ?? true) ? '' : CatalogFmt::emoji(Words::INACTIVE) . ' ') . Fmt::name((string) $category['name'], 40);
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
                $view->line('دکمه این پلن در لیست پلن‌های ربات چه پهنایی داشته باشد. دکمه پلن‌های پشت سر هم با پهنای یکسان، در یک ردیف کنار هم می‌آیند.');
                $options = CatalogFmt::ROWS;
                $current = (int) ($current ?? 1);
                break;
            case 'badge':
                $view->line('روی کارت پلن در مینی‌اپ و وب‌سایت؛ مثلا پلنی که بیشتر از همه فروخته می‌شود.');
                $options = [self::NONE => 'بدون برچسب'] + CatalogFmt::badges();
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
        // The rates now, for what a price in another currency comes to: read only for one.
        $catalog = !self::currencyOf($draft)->isBase() || PlanDraft::fixed($draft) !== [] ? Currencies::read($admin) : null;

        $usage = PlanDraft::usage($draft);
        $tabs = self::tabs($draft);
        $tab = isset($tabs[$tab]) ? $tab : 'details';
        $view = View::make($id > 0 ? Words::EDIT . ' «' . Fmt::name((string) ($state['title'] ?? '')) . '»' : Icons::PLANS . ' پلن تازه', ...self::under());
        foreach ($errors as $field => $messages) {
            foreach (is_array($messages) ? $messages : [] as $message) {
                $head = explode('.', (string) $field)[0];
                $label = $field === 'updated_at' ? '' : (isset(PlanDraft::LABELS[$head]) ? PlanDraft::label($head, $draft) : (string) $field) . ': ';
                $view->line('⚠️ ' . Fmt::e($label . (is_string($message) ? $message : '')));
            }
        }
        // Every field, a tab a section — the tab open marked —, said once: the buttons only say what they edit.
        foreach (array_keys(self::FIELDS) as $section) {
            if (!isset($tabs[$section])) {
                continue;
            }
            $view->section($tabs[$section] . ($section === $tab ? ' ✏️' : ''));
            if ($section === 'servers') {
                $view->lines(...PlanServersScreen::lines($admin, $draft, $options['servers']));
                continue;
            }
            $facts = [];
            foreach (self::shown($section, $draft) as $field) {
                $facts[PlanDraft::label($field, $draft)] = self::display($field, $draft, $options, $catalog);
            }
            $view->card($facts);
        }

        $chips = [];
        foreach ($tabs as $section => $label) {
            $refused = array_filter(array_keys($errors), static fn(int|string $field): bool => $field !== 'updated_at' && PlanDraft::tab((string) $field) === $section) !== [];
            $chips[] = Button::to(($section === $tab ? Words::CHIP : '') . $label . ($refused ? ' ⚠️' : ''), self::ID, 'sum', $section);
        }
        $buttons = [];
        foreach (self::shown($tab, $draft) as $field) {
            // A switch carries what it sets: a tap twice, or on a stale window, sets it the same.
            $on = (bool) ($draft[$field] ?? true);
            $buttons[] = match (true) {
                $field === 'is_active' => Button::to(Words::turn(!$on, PlanDraft::LABELS[$field]), self::ID, 'tog', $on ? 0 : 1),
                // A usage plan is sold in purchases alone: no switch that would leave it sold nowhere.
                $field === 'for_purchase' && $usage => null,
                in_array($field, self::SOLD_IN, true) => Button::to(Words::turn(!$on, PlanDraft::LABELS[$field]), self::ID, 'sw', $field, $on ? 0 : 1),
                // Its kind fixed: its screen says why.
                $field === 'billing' && (bool) ($draft['billing_fixed'] ?? false) => Button::to('🔒 ' . PlanDraft::LABELS[$field], self::ID, 'f', $field),
                default => Button::to(Words::edit(PlanDraft::label($field, $draft)), self::ID, 'f', $field),
            };
        }
        $view->tiles(...$buttons)
            ->grid(2, ...$chips)
            ->row(
                // Someone else saved the plan since: this draft is never saved over theirs.
                isset($errors['updated_at']) ? Button::to(Words::SEE_FRESH, self::ID, 'edit', $id) : Button::to($id > 0 ? Words::SAVE : Words::CREATE, self::ID, 'save')->success(),
                Button::to('🗑 کنار گذاشتن', self::ID, 'drop')->danger(),
            )
            ->help(match (true) {
                $usage && $id > 0 => 'تا «' . Words::SAVE . '» را نزنید چیزی ذخیره نمی‌شود. «قیمت هر گیگابایت» از همان لحظه برای مصرف سرویس‌های فعلی این پلن هم حساب می‌شود؛ هزینه ساخت فقط برای خریدهای بعدی است.',
                $usage => 'سرویسی که مشتری می‌سازد: هزینه ساخت یک بار، و هر گیگابایت مصرف با «قیمت هر گیگابایت» از کیف پولش. تا «' . Words::CREATE . '» را نزنید چیزی ذخیره نمی‌شود.',
                $id > 0 => 'تا «' . Words::SAVE . '» را نزنید چیزی ذخیره نمی‌شود. تغییرات روی خریدهای بعدی و تمدیدها اثر می‌گذارد؛ اشتراک‌های فعلی تا تمدید بعدی با شرایط قبلی ادامه می‌دهند.',
                default => 'بسته‌ای که مشتری می‌خرد: حجم، مدت، تعداد کاربر و قیمت. تا «' . Words::CREATE . '» را نزنید چیزی ذخیره نمی‌شود.',
            });

        return $id > 0 ? $view->back(PlanScreen::ID, Nav::SHOW, $id) : $view->back(PlansScreen::ID);
    }

    /**
     * The form's tabs for the draft's kind: a usage plan has no extras tab.
     *
     * @param array<string, mixed> $draft
     * @return array<string, string>
     */
    private static function tabs(array $draft): array
    {
        return PlanDraft::usage($draft) ? array_diff_key(PlanDraft::TABS, ['extras' => true]) : PlanDraft::TABS;
    }

    /**
     * A tab's fields the draft's kind has (ofKind()).
     *
     * @param array<string, mixed> $draft
     * @return list<string>
     */
    private static function shown(string $tab, array $draft): array
    {
        return array_values(array_filter(self::FIELDS[$tab] ?? [], static fn(string $field): bool => self::ofKind($field, $draft)));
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
            $admin->alert($refusal->field('updated_at') ?? 'ذخیره نشد؛ موارد ⚠️ را درست کنید.');

            return $this->summary($admin);
        }
        $saved = (array) ($answer['plan'] ?? []);
        $admin->forget(self::ID);
        $admin->notice($id > 0 ? '✅ پلن ذخیره شد' : '✅ پلن اضافه شد');

        return $admin->open(PlanScreen::ID, Nav::SHOW, [(int) ($saved['id'] ?? $id)]);
    }

    /**
     * A field's value as the summary says it (HTML): a price in another currency as written in it, in Latin, with what it
     * comes to in Toman at the rate now (`$catalog`, Currencies::read(); left out — a question's value now —, as written).
     *
     * @param array<string, mixed> $draft
     * @param array{categories: list<array<string, mixed>>, servers: list<array<string, mixed>>}|null $options
     * @param Catalog|null $catalog
     */
    private static function display(string $field, array $draft, ?array $options, ?array $catalog = null): string
    {
        $currency = self::currencyOf($draft);
        $value = $draft[$field] ?? null;
        $text = is_scalar($value) ? (string) $value : '';

        return match ($field) {
            'name' => $text === '' ? Fmt::NONE : Fmt::e(Fmt::name($text, 80)),
            'billing' => Fmt::e(self::KINDS[$text] ?? self::KINDS['term']) . ((bool) ($draft['billing_fixed'] ?? false) ? ' · 🔒 ثابت' : ''),
            // Above 0 always: in another currency as written, in Latin, and the whole Toman it comes to now.
            'gb_price' => match (true) {
                $text === '' => Fmt::NONE,
                !$currency->isBase() && $catalog !== null => Currencies::withToman($text, $currency, $catalog, plan: false),
                !$currency->isBase() => Currencies::amount($text, $currency),
                default => Fmt::money($text),
            },
            'description', 'checkout_note' => $text === '' ? Fmt::NONE : Fmt::e(Fmt::cut($text, 80)),
            'emoji_id' => NameEmoji::has($text !== ''),
            'extras' => CatalogFmt::extras(is_array($value)),
            'category_id' => (int) $value === 0 ? 'بدون دسته' : Fmt::e(self::categoryName((int) $value, $options)),
            'button_style' => Fmt::e(CatalogFmt::STYLES[$text] ?? CatalogFmt::STYLES['']),
            'button_row' => Fmt::e(CatalogFmt::ROWS[(int) $value] ?? CatalogFmt::ROWS[1]),
            'badge' => Fmt::e(CatalogFmt::badges()[$text] ?? 'بدون برچسب'),
            'is_active', 'for_purchase', 'for_renewal' => Fmt::onOff((bool) ($value ?? true)),
            'price', 'first_purchase_price', 'agent_price' => match (true) {
                $value === null => $field === 'price' ? CatalogFmt::price(null) : 'ندارد',
                // Nothing to pay, in any currency: «رایگان».
                Amounts::isNothing($text) => CatalogFmt::FREE,
                // A price in another currency as written in it, in Latin: never read as Toman.
                !$currency->isBase() && $catalog !== null => Currencies::withToman($text, $currency, $catalog, plan: true),
                !$currency->isBase() => Currencies::amount($text, $currency),
                default => CatalogFmt::price($text),
            },
            'price_currency' => Fmt::e($currency->title()) . (($catalog['currencies'][$currency->value]['usable'] ?? true) ? '' : ' · ' . Currencies::UNUSABLE . ' ' . Fmt::e($catalog['currencies'][$currency->value]['reason'] ?? 'نرخ آن الان آماده نیست.')),
            'fixed_prices' => PlanDraft::fixed($draft) === [] ? 'ندارد' : implode('، ', array_map(static fn(string $code, string $amount): string => Currencies::amount($amount, Currency::from($code)), array_keys(PlanDraft::fixed($draft)), PlanDraft::fixed($draft))),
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
            'billing' => PlanBilling::tryFrom($value) !== null ? $value : false,
            'category_id', 'duration_hours', 'ip_limit' => ctype_digit($value) ? (int) $value : false,
            'button_row' => isset(CatalogFmt::ROWS[(int) $value]) ? (int) $value : false,
            'button_style' => $value === self::NONE ? null : (isset(CatalogFmt::STYLES[$value]) ? $value : false),
            'badge' => $value === self::NONE ? null : (PlanBadge::tryFrom($value) !== null ? $value : false),
            'price', 'traffic_gb' => ctype_digit($value) ? $value : false,
            default => false,
        };
    }

    /**
     * Gigabytes typed: «۳۰», «۳۰ گیگ», «۰٫۵», a fraction with its unit as the summary says it («۱٫۵ گیگابایت»),
     * «نامحدود» (0); null for anything else.
     */
    private static function gigabytes(Answer $answer): ?string
    {
        $unlimited = self::unlimited($answer);

        return $unlimited !== null ? (string) $unlimited : $answer->fraction(Unit::Gigabyte);
    }

    /**
     * A term typed in days («۳۰», «۳۰ روز»), hours («۱۲ ساعت») or both as the summary says them («۱ روز و ۶ ساعت»), as
     * hours; «نامحدود» is 0; null for anything else («۱٬۵ ساعت» is no 15).
     */
    private static function hours(Answer $answer): ?int
    {
        $typed = Input::numberOf($answer->text());
        if (preg_match('/^(\d{1,6})\s*(?:ساعته|ساعت|h|hours?)$/iuD', $typed, $match) === 1) {
            return (int) $match[1];
        }
        if (preg_match('/^(\d{1,4})\s*روز\s*و\s*(\d{1,2})\s*ساعت$/uD', $typed, $match) === 1) {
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

    /**
     * The currency the draft's prices are written in (`price_currency`): Toman for a draft that names none.
     *
     * @param array<string, mixed> $draft
     */
    public static function currencyOf(array $draft): Currency
    {
        return Currency::tryFrom(is_string($draft['price_currency'] ?? null) ? $draft['price_currency'] : '') ?? Currency::IRT;
    }

    /** Why an answer asked in currency `$asked` is not taken, the plan's prices being in `$now` since (plain text). */
    public static function askedInAnother(Currency $asked, Currency $now): string
    {
        return "ارز قیمت پلن همین حالا {$now->title()} شد و پاسخ به {$asked->title()} نوشته نشد؛ قیمت را دوباره، به {$now->title()}، بنویسید.";
    }

    /** Whether a currency besides Toman may be picked for a price now: one whose rate is usable. */
    private static function foreignUsable(Admin $admin): bool
    {
        foreach (Currencies::read($admin)['currencies'] as $currency) {
            if (!$currency['code']->isBase() && $currency['usable']) {
                return true;
            }
        }

        return false;
    }

    /**
     * A price typed for `$field` in the plan's currency: whole Toman as before («۱۲۰ هزار تومان» too); another currency at
     * most its decimals; «رایگان» or 0 free.
     */
    private static function priceTyped(Answer $answer, string $field, Currency $currency): string
    {
        $free = self::free($answer);
        if ($free !== null) {
            return (string) $free;
        }
        if ($currency->isBase()) {
            return (string) ($answer->amount(Unit::Toman) ?? throw ApiRefusal::typed($field, 'مبلغ را به تومان و بدون اعشار بنویسید، مثل ۱۲۰۰۰۰ یا «۱۲۰ هزار تومان»؛ برای رایگان ۰.'));
        }

        return Amounts::typed($answer->text(), $currency, zero: true) ?? throw ApiRefusal::typed($field, sprintf('مبلغ را به %s بنویسید، حداکثر با %s رقم اعشار، مثل ۵٫۲۵؛ برای رایگان ۰.', $currency->title(), Persian::digits($currency->scale())));
    }

    /**
     * «قیمت هر گیگابایت» typed in the plan's currency: whole Toman above 0 («۲ هزار تومان» too); another currency above 0
     * at most the decimals of a price per GB (Amounts::perGbScale(): 0.025 dollars) — never free.
     */
    private static function gbTyped(Answer $answer, Currency $currency): string
    {
        if ($currency->isBase()) {
            $amount = $answer->amount(Unit::Toman);

            return $amount !== null && $amount > 0 ? (string) $amount : throw ApiRefusal::typed('gb_price', 'قیمت هر گیگابایت را به تومان و بدون اعشار بنویسید، بیشتر از ۰؛ مثل ۲۰۰۰ یا «۲ هزار تومان».');
        }

        return Amounts::typedPerGb($answer->text(), $currency) ?? throw ApiRefusal::typed('gb_price', sprintf('قیمت هر گیگابایت را به %s بنویسید، بیشتر از ۰ و حداکثر با %s رقم اعشار، مثل ۰٫۰۲۵.', $currency->title(), Persian::digits(Amounts::perGbScale($currency))));
    }

    /** 0 for «رایگان» typed (a price as the summary says 0); null otherwise. */
    private static function free(Answer $answer): ?int
    {
        return $answer->text() === CatalogFmt::FREE ? 0 : null;
    }
}
