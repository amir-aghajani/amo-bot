<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Reports;

use App\Core\Database\Lease;
use App\Core\Http\AfterResponse;
use App\Modules\Accounts\Models\AccountMerge;
use App\Modules\Agency\Enums\AgencyRequestStatus;
use App\Modules\Agency\Models\AgencyRequest;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Enums\SellingSuspension;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Deposits\Services\Deposits;
use App\Modules\Payments\Drivers\Manual\ManualGateway;
use App\Modules\Payments\DTO\CoinTransfer;
use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Enums\MoneyPlace;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Deposit;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\Receipts;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Support\Decimal;
use App\Modules\Referrals\Models\ReferralAlert;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Reviews\Models\Review;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Enums\PrizeState;
use App\Modules\Rewards\Models\LotteryDraw;
use App\Modules\Rewards\Models\LotteryWinner;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\MigrationMode;
use App\Modules\Subscriptions\Enums\MigrationStatus;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\ServerMigration;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Support\Enums\TicketAuthor;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Texts\ForeignAmount;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Users\Enums\PictureFolder;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransfer;
use App\Modules\Users\Services\CustomerPictures;
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Text;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * Queues what the shop tells its admins' report group (report_messages, sent by ReportSender) — what each topic carries
 * is Topic::about() — and words it. Each goes to the group of the bot it happened in (servers, rates and the agency to
 * the main bot's), only while a group is connected and the admin wants the topic. Who of support did something is named
 * as anyone but the owner reads it (bySupport()). Every report about a customer carries «⚙️ مدیریت کاربر», their card
 * (managing()). Nothing here talks to Telegram.
 *
 * A report is written in a savepoint of the caller's transaction, so it stands or falls with what it reports. Words
 * that cannot be composed are logged and dropped; a database error goes up to the caller. The wording is fixed here (the
 * admins read it, not customers). A row's number after Persian words has a left-to-right mark (U+200E) before it: bare,
 * «سفارش #12» reads «12# سفارش».
 */
final class ShopReports
{
    /** A customer's note, a reason, a panel's error: at most this many characters of it in a report. */
    private const FIELD_MAX = 300;

    /** A name in a report — a customer's, a plan's, a server's. */
    private const NAME_MAX = 64;

    /** A name in the daily report's lists (DailyReport caps how many), so the whole stays inside one message. */
    private const DAILY_NAME_MAX = 40;

    /**
     * The embeddings, overrides and isolates (U+202A–U+202E, U+2066–U+2069), dropped from a name: in one a customer
     * chose (theirs, an agent's bot's), one left open turns the rest of its line around, numbers and all. The marks
     * (U+200E, U+200F) the reports set themselves stay.
     */
    private const DIRECTION_CONTROLS = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** The daily report's sales lines (DailyReport::LINES), in words. */
    private const DAILY_LINES = [
        'purchase' => '🛒 خرید سرویس',
        'renewal' => '🔄 تمدید',
        'extras' => '➕ حجم، زمان و کاربر اضافه',
        'topup' => '💰 شارژ کیف پول',
        'traffic' => '💾 حجم نمایندگی',
    ];

    /** What `ref` a receipt's report carries, so its verdict replies to it. */
    private const RECEIPT_REF = 'receipt:';

    /** What `ref` a failed delivery's report carries, so a later failure or the delivery answers it. */
    private const DELIVERY_REF = 'delivery:';

    /** What `ref` an agency request's report carries, so its verdict replies to it. */
    private const AGENCY_REF = 'agency:';

    /**
     * What `ref` every report of a ticket carries: each replies to the last and takes over its «بستن تیکت». Each also
     * names its ticket (`ticket_id`), so a reply to any of them answers the ticket (TicketReplies).
     */
    private const TICKET_REF = 'ticket:';

    /** Under a new ticket's report: how support answers it — here, or on the panel's «پشتیبانی» page. */
    private const TICKET_REPLY = "\n\n↩️ با ریپلای روی همین پیام (یا هر پیام بعدی این تیکت) پاسخ دهید — یا در صفحه «پشتیبانی» در پنل.";

    /** Under a review's report: where support decides it, and that the website shows it only then. */
    private const REVIEW_PENDING = "\n\n⏳ در انتظار بررسی؛ تا در صفحه «نظرات» پنل تایید نشود، در وب‌سایت دیده نمی‌شود.";

    /** A margin under Telegram's limit when a customer's words are cut to fit a report (a ticket's message, a review). */
    private const ROOM = 64;

    /** Whose words follow: the customer's (a receipt's caption, an agency request), support's (a verdict's reason). */
    private const CUSTOMER_NOTE = '📝 توضیح مشتری: ';
    private const SUPPORT_NOTE = '📝 توضیح پشتیبانی: ';

    /**
     * A held online payment opened under a merchant code or key its method no longer has (Payments\Services\
     * OnlinePayments::foundMoved()): the shop never asked its gateway, so support looks in the old credential's panel.
     */
    private const OLD_CREDENTIAL = 'این پرداخت با کد یا کلید قبلی درگاه باز شده بود که فروشگاه با آن از درگاه نمی‌پرسد؛ شاید مشتری با آن پرداخت کرده باشد. آن را در پنل درگاه با همان کد یا کلید قبلی بررسی کنید';

    /** OLD_CREDENTIAL of a payment in Telegram Stars: the shop's bot is another now, and only the old one has it. */
    private const OLD_BOT = 'این پرداخت را ربات قبلی فروشگاه باز کرده بود که فروشگاه دیگر با آن از تلگرام نمی‌پرسد؛ شاید مشتری ستاره‌هایش را پرداخت کرده باشد. آن را در تراکنش‌های ستاره همان ربات در تلگرام بررسی کنید';

    /**
     * Under a report of a payment held for a transfer that is no payment's (PaymentService::NOTE_HELD_UNCLAIMED) — after
     * it, when the same transfer held another payment first, HELD_FIRST (%d: that payment, a left-to-right mark before it),
     * the bot's payment card's words too.
     */
    private const UNCLAIMED = 'این واریز واقعی است و در کیف پول فروشگاه است، ولی معلوم نیست مال چه کسی است: هش فقط نشان می‌دهد واریزی انجام شده است، نه اینکه چه کسی آن را فرستاده است. پیش از دادن هر چیزی، مبلغ خواسته‌شده را با آنچه رسیده است مقایسه کنید و از مشتری مدرکی بخواهید که نشان دهد خودش فرستاده است.';
    public const HELD_FIRST = "⛔️ همین واریز پیش‌تر پرداخت \u{200E}#%d را هم نگه داشته است (اگر آن را در این فروشگاه نمی‌بینید، در فروشگاه دیگری با همین کیف پول است)؛ حق این واریز را فقط یک بار بدهید.";

    /**
     * Under the last report of small transfers that keep coming for a payment made straight on a blockchain
     * (paidBesides(), heldMoneyCame()).
     */
    private const NO_MORE_SMALL = '🔕 برای این پرداخت پشت سر هم واریزهایی کمتر از مبلغ آن می‌رسد. همه در کیف پول فروشگاه است؛ فروشگاه واریزهای کوچک بعدی این پرداخت را دیگر گزارش نمی‌کند و اگر لازم شد، آن‌ها را در خود کیف پول ببینید. واریزی به اندازه کل مبلغ همچنان گزارش می‌شود.';

    /**
     * Money of a held payment's own (heldMoneyCame()): of its whole sum, or less with its comment; what support does; and
     * that it waits for them again, had they cancelled it.
     */
    private const OWN_MONEY = 'فروشگاه این پرداخت را برای بررسی پشتیبانی نگه داشته بود و حالا واریزی به اندازه کل مبلغ آن رسیده است که از روی مقدار یا کامنتش مال همین پرداخت است.';
    private const OWN_MONEY_SMALL = 'فروشگاه این پرداخت را برای بررسی پشتیبانی نگه داشته بود و حالا واریزی با کامنت همین پرداخت رسیده است که از مبلغ آن کمتر است.';
    private const LOOK_AGAIN = 'فروشگاه این واریز را خودکار به حساب نمی‌گذارد و به مشتری هم خبری نداده است. پیش از دادن یا رد کردن هر چیزی، پرداخت را دوباره بررسی کنید: هش واریز را در شبکه یا کیف پول فروشگاه ببینید و اگر حق مشتری را پیش‌تر نداده‌اید، دستی بدهید (کیف پول یا سفارش دستی).';
    private const OWN_MONEY_LATE = 'این واریز پس از پایان مهلت پرداخت فرستاده شده است؛ ارزش امروز آن را ببینید (' . self::WORTH_TODAY . ') و اگر مال همین مشتری است و ارزش امروزش از مبلغ پرداخت کمتر است، حق او به همان اندازه است.';
    private const HELD_ANEW = 'پشتیبانی این پرداخت را پیش‌تر لغو کرده بود و حالا دوباره در فهرست «نگه داشته شده» است. پس از بررسی، در صفحه «پرداخت‌ها» پنل «لغو پرداخت» را بزنید تا از آن فهرست بیرون برود.';

    /**
     * Under a report of what its gateway says since of a held payment support cancelled (paidBesides()). %1$s: who says it,
     * %2$s: where support looks.
     */
    private const AFTER_CANCEL = 'این پرداخت برای بررسی پشتیبانی نگه داشته شده بود و پشتیبانی آن را لغو کرد، ولی %1$s حالا چیز تازه‌ای درباره پول آن می‌گوید. لغو شما سر جایش است: فروشگاه این پول را به حساب نگذاشته و به مشتری هم خبری نداده است. آن را در %2$s بررسی کنید؛ اگر پولش پیش شماست، مال همین مشتری است و حقش را پیش‌تر نداده‌اید، دستی بدهید (کیف پول یا سفارش دستی).';

    /**
     * Under a report of a payment held since its money was sent after its time and is worth less by now, or nobody can say
     * what (PaymentService::NOTE_HELD_CAME_LATE): its customer's due is what it is worth today.
     */
    private const CAME_LATE = 'این واریز از روی مقدار یا کامنتش مال همین پرداخت است، ولی پس از پایان مهلت آن فرستاده شده است و فروشگاه آن را با ارزش روز باز شدن پرداخت به حساب نگذاشت. ارزش امروز آن را ببینید (' . self::WORTH_TODAY . ') و حق مشتری را به همان اندازه دستی بدهید (کیف پول یا سفارش دستی)، نه به اندازه مبلغ پرداخت.';

    /** How support finds what a transfer is worth today: one that came late (OWN_MONEY_LATE, CAME_LATE), or beside what paid (paidBesides()). */
    private const WORTH_TODAY = 'مقداری که رسیده است ضرب در «نرخ خوانده‌شده» همان ارز در «نرخ ارز»؛ اگر آنجا نرخ پایین‌تری نگه داشته شده است، با همان نرخ پایین‌تر، و اگر آنجا نرخ به‌روزی نمی‌بینید، با قیمت روز آن در یک صرافی';

    /** Under a report of a transfer on a blockchain support may give its customer their due for: anybody can name one. */
    private const HASH_IS_PUBLIC = 'هش فقط نشان می‌دهد واریزی انجام شده است، نه اینکه چه کسی آن را فرستاده است؛ پیش از دادن حق مشتری مطمئن شوید واریز از خود اوست.';

    /** @var array<int, true> The shops this process queued a report in since takeQueued() (SendQueuedReports) */
    private array $queued = [];

    public function __construct(
        private readonly ReportGroupState $group,
        private readonly ReportSettings $settings,
        private readonly GatewayRegistry $gateways,
        private readonly Reviewers $reviewers,
        private readonly AfterResponse $after,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return list<int> The shops a report was queued in since the last call (SendQueuedReports sends theirs) */
    public function takeQueued(): array
    {
        $bots = array_keys($this->queued);
        $this->queued = [];

        return $bots;
    }

    /** Someone started the bot for the first time — with the customer whose link brought them, if one did. */
    public function newCustomer(User $user, ?User $referrer): void
    {
        $this->report($user->shop(), Topic::Users, static function () use ($user, $referrer): array {
            $lines = ['👤 <b>کاربر جدید</b>', self::customer($user)];
            if ($referrer !== null) {
                $lines[] = '👥 معرف: ' . self::customer($referrer);
            }

            return ['text' => implode("\n", $lines), 'keyboard' => self::managing($user)];
        });
    }

    /** A referrer whose referrals look made up (ReferralAlerts): who, why, and what is held back until support clears it. */
    public function referralAlert(ReferralAlert $alert, int $minutes): void
    {
        $this->report($alert->shop(), Topic::Users, static fn(): array => ['text' => implode("\n", [
            '⚠️ <b>هشدار زیرمجموعه‌گیری</b>',
            '👥 معرف: ' . self::customer($alert->referrer),
            '🔎 ' . $alert->reason->words(Persian::number($alert->count), Persian::number($minutes)),
            'تا این هشدار در صفحه «زیرمجموعه‌گیری» پنل رفع نشود، هدیه شروع و جایزه دعوت به این معرف داده نمی‌شود؛ پورسانت‌ها مثل قبل پرداخت می‌شود.',
        ]), 'keyboard' => self::managing($alert->referrer)]);
    }

    /**
     * A customer asked to become an agent — what they wrote —, or an agent for their agency's end to be moved on — their
     * bot and its end —, with the bot admins' «تایید» / «رد» buttons (AgencyReview).
     */
    public function agencyRequested(AgencyRequest $request): void
    {
        $this->report(Bot::MAIN, Topic::Agency, static function () use ($request): array {
            $bot = $request->isRenewal() ? $request->user->ownBot : null;
            $lines = $bot === null ? [
                sprintf("🤝 <b>درخواست نمایندگی</b> · \u{200E}#%d", $request->id),
                '👤 ' . self::customer($request->user),
                ...self::note(self::CUSTOMER_NOTE, $request->note),
                '⏳ در انتظار بررسی — همین‌جا، یا در صفحه «نمایندگان» پنل',
            ] : [
                sprintf("🔄 <b>درخواست تمدید نمایندگی</b> · \u{200E}#%d", $request->id),
                ...self::agentLines($bot),
                '📅 پایان نمایندگی: ' . ($bot->agency_expires_at === null ? 'ندارد' : Persian::date($bot->agency_expires_at, withTime: true)) . ($bot->agency_expires_at?->isPast() ? ' (گذشته است)' : ''),
                '⏳ در انتظار بررسی — «تایید» همین‌جا نمایندگی را به اندازه «مدت نمایندگی» (در تنظیمات نمایندگی) تمدید می‌کند؛ برای تاریخ دیگری، از «نمایندگان» پنل یا «⚙️ مدیریت» ربات تمدید کنید',
            ];

            return [
                'text' => implode("\n", $lines),
                'keyboard' => self::managing($request->user, AgencyReview::buttons($request->id)),
                'ref' => self::AGENCY_REF . $request->id,
            ];
        });
    }

    /** The request was decided — here or on the screen: a reply to its report, which loses its buttons. */
    public function agencyDecided(AgencyRequest $request): void
    {
        $this->report(Bot::MAIN, Topic::Agency, static function () use ($request): array {
            $level = $request->level;
            $approved = $request->status === AgencyRequestStatus::Approved;
            $text = match (true) {
                $request->isRenewal() && $approved => sprintf("✅ درخواست تمدید نمایندگی \u{200E}#%d تایید شد: %s.", $request->id, $request->extended_to === null ? 'نمایندگی دیگر پایانی ندارد' : 'پایان نمایندگی ' . Persian::date($request->extended_to, withTime: true)),
                $request->isRenewal() => sprintf("❌ درخواست تمدید نمایندگی \u{200E}#%d رد شد.", $request->id),
                $approved => sprintf("✅ درخواست نمایندگی \u{200E}#%d تایید شد: سطح «%s»، هر گیگابایت %s.", $request->id, self::inLine($level->name ?? '—'), Money::format($level->price_per_gb ?? '0')),
                default => sprintf("❌ درخواست نمایندگی \u{200E}#%d رد شد.", $request->id),
            };

            return [
                'text' => implode("\n", [$text, ...self::note(self::SUPPORT_NOTE, $request->reason)]),
                'reply_ref' => self::AGENCY_REF . $request->id,
                'clears_buttons' => true,
            ];
        });
    }

    /** An agent's bot sells nothing new now (Agency\Services\AgencyStanding): who, which bot, why and what lifts it. */
    public function agencySuspended(Bot $bot, SellingSuspension $reason): void
    {
        $this->report(Bot::MAIN, Topic::Agency, static fn(): array => ['text' => implode("\n", [
            '⛔️ <b>فروش نماینده متوقف شد</b>',
            ...self::agentLines($bot),
            sprintf('📌 %s؛ %s.', $reason->words(), $reason->remedy()),
            'ربات، پنل و سرویس‌های فعلی مشتری‌هایش کار می‌کنند.',
        ]), 'keyboard' => self::managing($bot->agent)]);
    }

    /** An agent's bot sells again. */
    public function agencyResumed(Bot $bot): void
    {
        $this->report(Bot::MAIN, Topic::Agency, static fn(): array => ['text' => implode("\n", ['✅ <b>فروش نماینده دوباره باز شد</b>', ...self::agentLines($bot)]), 'keyboard' => self::managing($bot->agent)]);
    }

    /** @return list<string> An agent's lines in an agency report: the agent as the group reads a customer, and their bot. */
    private static function agentLines(Bot $bot): array
    {
        return [
            '👤 ' . self::customer($bot->agent),
            '🤖 ' . (($bot->username ?? '') !== '' ? '@' . htmlspecialchars((string) $bot->username) : 'ربات هنوز وصل نشده'),
        ];
    }

    /**
     * A card-to-card receipt: the customer's picture (copied from the bot, or the website's upload) captioned with what
     * it pays for, with «تایید» / «رد» (ReceiptReview); its verdict will reply to it. The customer's note is cut to the
     * room the caption leaves (Limits::CAPTION, less ROOM): a caption too long would cost the group the picture.
     */
    public function receiptSubmitted(Payment $payment): void
    {
        $this->report($payment->shop(), Topic::Receipts, function () use ($payment): array {
            $method = $payment->method;
            $customer = $payment->order->user;
            $lines = [
                sprintf("🧾 <b>رسید جدید</b> · پرداخت \u{200E}#%d", $payment->id),
                '👤 ' . self::customer($customer),
                self::purpose($payment->order),
                ...self::gifts($payment->order),
                sprintf('💳 مبلغ: %s · %s', Money::format($payment->amount), self::inLine($method->label)),
                // Which of the method's cards it was shown, or support's private chat: where to look for the money. The
                // card after a left-to-right mark: after the Persian words its masked number would read backwards.
                ...match (true) {
                    $payment->card !== null => ["🏦 کارت: \u{200E}" . self::field($payment->card->summary())],
                    $this->gateways->isManual($method) => ['🏦 ' . Payment::TO_SUPPORT],
                    default => [],
                },
            ];
            $same = $payment->samePicture();
            if ($same !== null) {
                $lines[] = '⚠️ ' . sprintf(Receipts::SAME_PICTURE, "\u{200E}#{$same}");
            }
            // Approved on a timer only when sent in the bot or by a Telegram account, its picture for this payment alone
            // (Payment::selfApproving()).
            $window = $this->gateways->isManual($method) ? ManualGateway::reviewWindow($method) : 0;
            $waits = match (true) {
                $window > 0 && $payment->receipt_file_id === null && $customer->telegram_id === null => '⏳ در انتظار بررسی؛ حساب این مشتری به تلگرام وصل نیست، پس رسیدش خودکار تایید نمی‌شود.',
                $window === 0 || !$payment->selfApproving() => '⏳ در انتظار بررسی در پنل مدیریت',
                default => sprintf('⏳ در انتظار بررسی؛ اگر تا %s بررسی نشود، خودکار تایید می‌شود.', Persian::minutes($window)),
            };
            $note = Text::fit(trim((string) $payment->receipt_note), self::FIELD_MAX);
            if ($note !== '') {
                $room = Limits::CAPTION - self::ROOM - TelegramHtml::visibleLength(implode("\n", [...$lines, self::CUSTOMER_NOTE, $waits]));
                $lines[] = self::CUSTOMER_NOTE . htmlspecialchars(Limits::fit($note, max(1, $room)));
            }

            return [
                'text' => implode("\n", [...$lines, $waits]),
                'copy_chat_id' => $payment->receipt_message_id !== null ? $customer->telegram_id : null,
                'copy_message_id' => $payment->receipt_message_id,
                'photo_path' => $payment->receipt_path !== null ? CustomerPictures::reference(PictureFolder::Receipts, $payment->receipt_path) : null,
                'keyboard' => self::managing($customer, ReceiptReview::buttons($payment->id)),
                'ref' => self::RECEIPT_REF . $payment->id,
            ];
        });
    }

    /**
     * An online gateway took the money of a payment whose order had closed meanwhile (paid another way, cancelled, or
     * expired): it went to the customer's wallet (Payments\Services\PaymentService::settleOnline()) — what it was worth
     * (Payment::worth()), its sum in another currency beside it when it was asked in one (worth()).
     */
    public function latePayment(Payment $payment): void
    {
        $this->report($payment->shop(), Topic::Wallet, static fn(): array => ['text' => implode("\n", [
            sprintf("💳 <b>پرداخت آنلاین پس از بسته شدن سفارش</b> · پرداخت \u{200E}#%d", $payment->id),
            '👤 ' . self::customer($payment->order->user),
            sprintf('💰 %s · %s', self::worth($payment), self::inLine($payment->method->label)),
            sprintf("سفارش \u{200E}#%d پیش از رسیدن این پرداخت بسته شده بود؛ مبلغ به کیف پول مشتری رفت.", $payment->order_id),
            '👛 موجودی: ' . Messages::balance($payment->order->user->balance()),
        ]), 'keyboard' => self::managing($payment->order->user)]);
    }

    /**
     * A paid renewal not delivered: another renewal of its service delivered before it was not in its checkout, so its
     * money went to the customer's wallet (Orders\Services\OrderService, Subscriptions\Exceptions\
     * RenewalAheadUnseenException) — as latePayment() reports a payment that went there, at what it was worth. A free
     * one (no amount) moved no money: only that it was cancelled, not a word of money or the wallet.
     */
    public function renewalNotDelivered(Order $order, Payment $payment): void
    {
        $free = !Money::isPositive($order->amount);
        $this->report($order->shop(), Topic::Wallet, static fn(): array => ['text' => implode("\n", [
            sprintf($free ? "♻️ <b>تمدید رایگان انجام نشد</b> · سفارش \u{200E}#%d" : "♻️ <b>تمدید انجام نشد؛ مبلغ به کیف پول رفت</b> · سفارش \u{200E}#%d", $order->id),
            '👤 ' . self::customer($order->user),
            ...($free ? [] : [sprintf('💰 %s · %s', self::worth($payment), self::inLine($payment->method->label))]),
            ...($order->subscription !== null ? [self::service($order->subscription)] : []),
            'پیش از تحویل این تمدید، تمدید دیگری برای این سرویس ثبت شد که در پیش‌فاکتور آن نبود؛ سفارش لغو شد' . ($free ? '.' : ' و مبلغ به کیف پول مشتری رفت.'),
            ...($free ? [] : ['👛 موجودی: ' . Messages::balance($order->user->balance())]),
        ]), 'keyboard' => self::managing($order->user)]);
    }

    /**
     * A paid order the shop's own rule refused at its delivery (Orders\Services\OrderService: no longer its customer's
     * first purchase, or its service no longer theirs), why — its notes — and what it was worth, in the customer's wallet
     * now; no word of the wallet for a free one, but in its notes.
     */
    public function orderNotDelivered(Order $order, Payment $payment): void
    {
        $free = !Money::isPositive($payment->worth());
        $this->report($order->shop(), Topic::Wallet, static fn(): array => ['text' => implode("\n", [
            sprintf($free ? "↩️ <b>سفارش رایگان انجام نشد</b> · سفارش \u{200E}#%d" : "↩️ <b>سفارش انجام نشد؛ مبلغ به کیف پول رفت</b> · سفارش \u{200E}#%d", $order->id),
            '👤 ' . self::customer($order->user),
            ...($free ? [] : [sprintf('💰 %s · %s', self::worth($payment), self::inLine($payment->method->label))]),
            self::field((string) $order->notes),
            ...($free ? [] : ['👛 موجودی: ' . Messages::balance($order->user->balance())]),
        ]), 'keyboard' => self::managing($order->user)]);
    }

    /**
     * An online payment held for support (Payments\Services\OnlinePayments; its note one of PaymentService::HELD_NOTES):
     * its gateway answered what does not fit it (confirmed, or never verified — money it hands back among them), kept
     * money on it unsettled too long, or closed it after saying money had come in on it. Who, for what, how much on which
     * method, its id at the gateway (`$gatewayId`), why — its note, then what the gateway said (`$detail`, no secret in
     * it) — and who of support asked, when it was their «استعلام از درگاه» (`$by`); one opened under a merchant code or key
     * its method no longer has says so, whatever its order's state (OLD_CREDENTIAL). One made straight on a blockchain has
     * no gateway: what it asked, the hashes given on it and what came of the one it is held for (`$seen`) are said before
     * `$detail`, and that a hash shows a transfer, not who made it — of a transfer that is no payment's, what to look at
     * before anything is given (UNCLAIMED), and of one sent late what its customer is due (CAME_LATE; OWN_MONEY_LATE of one
     * held for another reason). Where support looks is said by where the money is seen (Enums\MoneyPlace). While its order
     * is still open: that it waits, and how support ends that, their customer given their due first.
     */
    public function heldPayment(Payment $payment, string $gatewayId, string $detail, ?string $by, ?SeenTransfer $seen = null): void
    {
        $this->report($payment->shop(), Topic::Errors, function () use ($payment, $gatewayId, $detail, $by, $seen): array {
            $coin = $this->coin($payment);
            $onChain = $coin !== null;
            $place = $this->place($payment);

            return ['text' => implode("\n", [
                sprintf("⚠️ <b>پرداخت آنلاین برای بررسی پشتیبانی نگه داشته شد</b> · پرداخت \u{200E}#%d", $payment->id),
                ...self::onlinePayment($payment, $gatewayId, $coin, $place),
                '❗️ علت: ' . self::field((string) PaymentService::noteWords($payment->note, $place)),
                ...array_map(static fn(string $hash): string => '🔢 هش ثبت‌شده: <code>' . self::field($hash) . '</code>', $onChain ? OnlinePayments::named($payment) : []),
                ...self::seen($seen),
                self::answer($place) . self::field($detail),
                ...($by === null ? [] : [$this->bySupport($by, 'استعلام توسط پشتیبانی')]),
                // Opened under a code or key its method no longer has, still waiting: the old credential's panel shows it.
                ...(OnlinePayments::awaitsSupport($payment) && OnlinePayments::foundMoved($payment) ? [self::oldCredential($place) . '.'] : []),
                ...match (true) {
                    $payment->note === PaymentService::NOTE_HELD_UNCLAIMED => [self::UNCLAIMED],
                    $payment->note === PaymentService::NOTE_HELD_CAME_LATE => [self::CAME_LATE],
                    $onChain => [self::HASH_IS_PUBLIC],
                    default => [],
                },
                ...($payment->note !== PaymentService::NOTE_HELD_CAME_LATE && self::sentLate($payment, $seen) ? [self::OWN_MONEY_LATE] : []),
                ...($seen?->heldFirst === null ? [] : [sprintf(self::HELD_FIRST, $seen->heldFirst)]),
                // Its order, still open, waits for support (Payments\Services\Checkout, PaymentService::expire()).
                ...(OnlinePayments::awaitsSupport($payment) ? [self::heldWhileOpen($payment, $place)] : []),
                ...(!OnlinePayments::awaitsSupport($payment) && OnlinePayments::awaitsDecision($payment) ? [self::heldAfterClosing($payment, $place)] : []),
            ]), 'keyboard' => self::managing($payment->order->user)];
        });
    }

    /** Where support sees the payment's money (Enums\MoneyPlace). */
    private function place(Payment $payment): MoneyPlace
    {
        return MoneyPlace::of($payment->method->driver, $this->gateways);
    }

    /** What a report says before the words of whoever answered about the payment. */
    private static function answer(MoneyPlace $place): string
    {
        return match ($place) {
            MoneyPlace::Panel => '🔎 پاسخ درگاه: ',
            MoneyPlace::Network => '🔎 جزئیات: ',
            MoneyPlace::Telegram => '🔎 پاسخ تلگرام: ',
        };
    }

    /** OLD_CREDENTIAL — of Telegram Stars, whose only credential is the bot itself, OLD_BOT. */
    private static function oldCredential(MoneyPlace $place): string
    {
        return $place === MoneyPlace::Telegram ? self::OLD_BOT : self::OLD_CREDENTIAL;
    }

    /**
     * The transfer a payment made straight on a blockchain is held for, as its network counts it: how much came, what that
     * is worth now where the shop can say, when, and its hash — and, of one held since it came late, what the payment was
     * worth as it was opened beside what came is worth now.
     *
     * @return list<string>
     */
    private static function seen(?SeenTransfer $seen): array
    {
        return $seen === null ? [] : [
            sprintf('📦 آنچه رسیده است: <code>%s</code> %s', self::field($seen->amount), Text::isolated($seen->coin->unit()))
                . ($seen->worthThen !== null || $seen->worthNow === null ? '' : ' · ارزش امروز: ' . Money::format($seen->worthNow))
                . ' · ' . Persian::date($seen->at, withTime: true),
            '🔗 هش این واریز: <code>' . self::field($seen->transaction) . '</code>',
            ...($seen->worthThen === null ? [] : [sprintf(
                '💱 ارزش آن: هنگام باز شدن پرداخت %s · حالا %s',
                Money::format($seen->worthThen),
                $seen->worthNow === null ? 'معلوم نیست (نرخ این ارز در «نرخ ارز» الان قابل استفاده نیست یا نرخ پایین‌تری نگه داشته شده است)' : Money::format($seen->worthNow),
            )]),
        ];
    }

    /** Whether a transfer was sent after its payment's time: its coin may have fallen since the payment was opened. */
    private static function sentLate(Payment $payment, ?SeenTransfer $seen): bool
    {
        return $seen !== null && OnlinePaymentsTask::askedUntil($payment)?->lessThan($seen->at) === true;
    }

    /**
     * What support does about a held payment whose order is still open: it waits for them, and «لغو پرداخت» ends both. Its
     * customer's due is given first — not of money its gateway hands back, nor said twice of money that came late (CAME_LATE).
     */
    private static function heldWhileOpen(Payment $payment, MoneyPlace $place): string
    {
        $due = in_array($payment->note, [PaymentService::NOTE_HELD_MONEY_BACK, PaymentService::NOTE_HELD_CAME_LATE], true)
            ? '،'
            : '، اگر پول پیش شماست و مال همین مشتری است، حقش را دستی بدهید (کیف پول یا سفارش دستی)؛ بعد';

        return sprintf('تا پشتیبانی آن را در %s بررسی نکند، سفارشش پرداخت دیگری نمی‌گیرد و خودکار لغو نمی‌شود. پس از بررسی%s در صفحه «پرداخت‌ها» پنل «لغو پرداخت» را بزنید که سفارش را هم می‌بندد.', $place->name(), $due);
    }

    /**
     * What support does about a payment held once its order had closed (dropped unpaid, paid another way, or cancelled by
     * support themselves): its money may be the customer's, to give by hand — unless its gateway hands it back
     * (PaymentService::NOTE_HELD_MONEY_BACK), and only once seen where it would be (`$place`) when nobody confirmed it
     * (NOTE_HELD_UNCONFIRMED) or what was named on it was never answered about (NOTE_UNFOLLOWED, its returns' too). One
     * opened under a merchant code or key changed since may carry those notes too, and was never asked: no gateway's word
     * of money, so its own words come first. A transfer that may be anyone's (NOTE_HELD_UNCLAIMED) is given to nobody
     * before that is known; what is due of one that came late is said above (CAME_LATE).
     */
    private static function heldAfterClosing(Payment $payment, MoneyPlace $place): string
    {
        $who = $place->teller();
        $unseen = sprintf('مشتری اگر پیگیری کند می‌شنود که پرداختش به بررسی پشتیبانی رسیده است. تا پولش را در %s ندیده‌اید چیزی به مشتری ندهید؛ اگر رسیده بود، حقش را دستی بدهید (کیف پول یا سفارش دستی). پس از بررسی،', $place->name());

        return sprintf("سفارش \u{200E}#%d پیش‌تر بسته شده بود (مهلت پرداختش تمام شده، لغو شده یا با روش دیگری پرداخت شده)", $payment->order_id) . match (true) {
            $payment->note === PaymentService::NOTE_HELD_UNCLAIMED => '؛ مشتری اگر پیگیری کند می‌شنود که پرداختش به بررسی پشتیبانی رسیده است. اگر مطمئن شدید واریز از همین مشتری است، حقش را دستی بدهید (کیف پول یا سفارش دستی)؛ وگرنه چیزی ندهید. پس از بررسی،',
            $payment->note === PaymentService::NOTE_HELD_CAME_LATE => '؛ مشتری اگر پیگیری کند می‌شنود که پرداختش به بررسی پشتیبانی رسیده است. پس از بررسی،',
            $place === MoneyPlace::Network => '؛ مشتری اگر پیگیری کند می‌شنود که پرداختش به بررسی پشتیبانی رسیده است. واریز را در شبکه یا کیف پول فروشگاه بررسی کنید؛ اگر رسیده و از همین مشتری است، حقش را دستی بدهید (کیف پول یا سفارش دستی). پس از بررسی،',
            $payment->note === PaymentService::NOTE_HELD_MONEY_BACK => ' و درگاه پول این پرداخت را به مشتری برمی‌گرداند. آن را در پنل درگاه بررسی کنید و',
            OnlinePayments::foundMoved($payment) => ' و ' . self::oldCredential($place) . '، اگر پرداخت شده است حق مشتری را دستی بدهید (کیف پول یا سفارش دستی) و',
            $payment->note === PaymentService::NOTE_HELD_UNCONFIRMED => sprintf('، ولی %s این پرداخت را تایید نکرده یا روشن نگفته است که تایید کرده است؛ ', $who) . $unseen,
            in_array($payment->note, [PaymentService::NOTE_UNFOLLOWED, PaymentService::NOTE_UNFOLLOWED_RETURNS], true) => sprintf('، ولی فروشگاه نتوانست نتیجه آن را از %s بگیرد؛ ', $who) . $unseen,
            default => sprintf('، ولی %s برای این پرداخت از پولی خبر داده است؛ مشتری اگر پیگیری کند می‌شنود که پرداختش به بررسی پشتیبانی رسیده است. آن را در %s بررسی کنید، حق مشتری را دستی بدهید (کیف پول یا سفارش دستی) و', $who, $place->name()),
        } . ' در صفحه «پرداخت‌ها» پنل «لغو پرداخت» را بزنید تا از فهرست «نگه داشته شده» بیرون برود.';
    }

    /**
     * An online payment settled already whose gateway has more money on it (Payments\Services\OnlinePayments): another of
     * the gateway's payments on its invoice paid, to hold or with money in when it was settled, or paid or held after —
     * never settled nor held by the shop, the customer told nothing. Who, for what, how much on which method, its id at
     * the gateway (`$gatewayId`) and what the gateway said (`$detail`, no secret in it); for one made straight on a
     * blockchain, more than its sum in the very transfer that paid it, or another transfer (`$seen`, when it came short) —
     * of which this may be the `$last` report of a small one, with more still coming (NO_MORE_SMALL). Or one held for
     * support that they cancelled, whose gateway says something else of its money since: their decision stands, and what
     * they do about it is theirs (AFTER_CANCEL).
     */
    public function paidBesides(Payment $payment, string $gatewayId, string $detail, ?SeenTransfer $seen = null, bool $last = false): void
    {
        $this->report($payment->shop(), Topic::Errors, function () use ($payment, $gatewayId, $detail, $seen, $last): array {
            $coin = $this->coin($payment);
            $place = $this->place($payment);
            $cancelled = $payment->status === PaymentStatus::Cancelled;

            return ['text' => implode("\n", [
                sprintf(match (true) {
                    $cancelled => "⚠️ <b>خبر تازه از پول پرداختی که پشتیبانی لغو کرده بود</b> · پرداخت \u{200E}#%d",
                    // More in the very transfer that paid it, maybe.
                    $place === MoneyPlace::Network => "⚠️ <b>پول بیشتری روی پرداخت آنلاین تسویه‌شده</b> · پرداخت \u{200E}#%d",
                    default => "⚠️ <b>پول دیگری روی پرداخت آنلاین تسویه‌شده</b> · پرداخت \u{200E}#%d",
                }, $payment->id),
                ...self::onlinePayment($payment, $gatewayId, $coin, $place),
                ...self::seen($seen),
                self::answer($place) . self::field($detail),
                ...match (true) {
                    $cancelled => [sprintf(self::AFTER_CANCEL, $place->teller(), $place->name())],
                    $place !== MoneyPlace::Network => [
                        sprintf('این پرداخت پیش‌تر تایید و تسویه شده است، ولی %s از پول دیگری روی همان پرداخت خبر می‌دهد که فروشگاه خودکار به حساب نمی‌گذارد. آن را در %s بررسی کنید و اگر حق مشتری است، دستی بدهید (کیف پول یا سفارش دستی).', $place->teller(), $place->name()),
                    ],
                    default => [
                        self::HASH_IS_PUBLIC,
                        'این پرداخت تایید و تسویه شده است، ولی بیشتر از مبلغ آن به کیف پول فروشگاه رسیده است: در همان واریز یا با واریز دیگری. فروشگاه مقدار بیشتر را خودکار به حساب نمی‌گذارد؛ آن را در شبکه یا کیف پول فروشگاه ببینید و اگر از همین مشتری است، دستی بدهید (کیف پول یا سفارش دستی). حقش به اندازه ارزش امروز همان مقدار بیشتر است (' . self::WORTH_TODAY . ')، نه به اندازه ارزش پرداخت.',
                    ],
                },
                ...($last ? [self::NO_MORE_SMALL] : []),
            ]), 'keyboard' => self::managing($payment->order->user)];
        });
    }

    /**
     * Money that is a held payment's own by its amount or its comment came after it was held (Payments\Services\
     * OnlinePayments::moneyCame()), made straight on a blockchain: the shop settles nothing on it and lifts no hold —
     * support may have given its customer their due by hand —, so what came is for support to weigh. Who, for what, what it
     * asked, why it is held — while its note is still the hold's —, and the transfer (`$seen`) — `$small`: less than it
     * asked — as its wallet's list has it, to be looked up before anything is given, and what is due of one sent after the
     * payment's time (OWN_MONEY_LATE: its coin may have fallen since); that support had cancelled the payment, which waits
     * for their word anew (`$anew`); `$last` as paidBesides()'s.
     */
    public function heldMoneyCame(Payment $payment, string $gatewayId, SeenTransfer $seen, bool $small, bool $anew, bool $last): void
    {
        $this->report($payment->shop(), Topic::Errors, function () use ($payment, $gatewayId, $seen, $small, $anew, $last): array {
            $place = $this->place($payment);

            return ['text' => implode("\n", [
                sprintf("⚠️ <b>واریز پرداخت نگه‌داشته‌شده رسید</b> · پرداخت \u{200E}#%d", $payment->id),
                ...self::onlinePayment($payment, $gatewayId, $this->coin($payment), $place),
                // Support's cancel wrote its own note over the hold's: what stands there then is no reason for the hold.
                ...(in_array($payment->note, PaymentService::HELD_NOTES, true) ? ['❗️ علت نگه داشتن: ' . self::field((string) PaymentService::noteWords($payment->note, $place))] : []),
                ...self::seen($seen),
                $small ? self::OWN_MONEY_SMALL : self::OWN_MONEY,
                self::LOOK_AGAIN,
                ...(self::sentLate($payment, $seen) ? [self::OWN_MONEY_LATE] : []),
                ...($seen->heldFirst === null ? [] : [sprintf(self::HELD_FIRST, $seen->heldFirst)]),
                ...($anew ? [self::HELD_ANEW] : []),
                ...($last ? [self::NO_MORE_SMALL] : []),
            ]), 'keyboard' => self::managing($payment->order->user)];
        });
    }

    /**
     * A transaction an online payment's return named, or support gave (`$named`: the gateway's id of it), that nothing will
     * ask its gateway about again (Payments\Services\OnlinePayments): dropped for newer ones, not kept, or its gateway out
     * of reach as it was asked about once more. Who, for what, how much on which method, its id at the gateway
     * (`$gatewayId`), what was named, why and where it came from (`$detail`, no secret in it) — and, where support may give
     * it by hand (`$byHand`), that they may («ثبت شماره تراکنش»); for one made straight on a blockchain, the transfer's hash
     * («ثبت هش تراکنش»).
     */
    public function unaskedReturn(Payment $payment, string $gatewayId, string $named, string $detail, bool $byHand): void
    {
        $this->report($payment->shop(), Topic::Errors, function () use ($payment, $gatewayId, $named, $detail, $byHand): array {
            $coin = $this->coin($payment);

            return ['text' => implode("\n", [
                sprintf($coin === null ? "⚠️ <b>شماره تراکنش پرداخت آنلاین از درگاه پرسیده نشد</b> · پرداخت \u{200E}#%d" : "⚠️ <b>هش تراکنش پرداخت آنلاین از شبکه پرسیده نشد</b> · پرداخت \u{200E}#%d", $payment->id),
                ...self::onlinePayment($payment, $gatewayId, $coin, $this->place($payment)),
                ($coin === null ? '🔢 شماره تراکنش: ' : '🔢 هش تراکنش: ') . '<code>' . self::field($named) . '</code>',
                '🔎 علت: ' . self::field($detail),
                $coin === null
                    ? 'فروشگاه این شماره را دیگر از درگاه نمی‌پرسد. اگر این پرداخت هنوز تایید نشده است، '
                        . ($byHand ? 'شماره را در پنل درگاه بررسی کنید و در صفحه «پرداخت‌ها» پنل با «ثبت شماره تراکنش» ثبت کنید.' : 'آن را در پنل درگاه بررسی کنید.')
                    : 'فروشگاه این هش را دیگر از شبکه نمی‌پرسد. اگر این پرداخت هنوز تایید نشده است، هش را در شبکه بررسی کنید و در صفحه «پرداخت‌ها» پنل با «ثبت هش تراکنش» ثبت کنید.',
            ]), 'keyboard' => self::managing($payment->order->user)];
        });
    }

    /**
     * An online payment the shop gave up on while its gateway could not say what came of it (Payments\Services\
     * OnlinePayments::close(); its note PaymentService::NOTE_UNANSWERED): closed, its customer free to pay again, though its
     * money may be at the gateway. Who, for what, how much on which method, its id at the gateway (`$gatewayId`) and what
     * went wrong as it was asked last (`$detail`, no secret in it). One made straight on a blockchain is settled by its
     * transfer's hash, once support has it.
     */
    public function unansweredPayment(Payment $payment, string $gatewayId, string $detail): void
    {
        $this->report($payment->shop(), Topic::Errors, function () use ($payment, $gatewayId, $detail): array {
            $coin = $this->coin($payment);
            $place = $this->place($payment);

            return ['text' => implode("\n", [
                sprintf(match ($place) {
                    MoneyPlace::Panel => "⚠️ <b>درگاه نتیجه پرداخت آنلاین را نگفت</b> · پرداخت \u{200E}#%d",
                    MoneyPlace::Network => "⚠️ <b>نتیجه پرداخت آنلاین از شبکه گرفته نشد</b> · پرداخت \u{200E}#%d",
                    MoneyPlace::Telegram => "⚠️ <b>تلگرام نتیجه پرداخت با ستاره را نگفت</b> · پرداخت \u{200E}#%d",
                }, $payment->id),
                ...self::onlinePayment($payment, $gatewayId, $coin, $place),
                '🔎 آخرین خطا: ' . self::field($detail),
                $place !== MoneyPlace::Network
                    ? sprintf('مهلت این پرداخت تمام شد و فروشگاه آن را بست، ولی شاید مشتری پولش را داده باشد. آن را در %1$s بررسی کنید؛ اگر پرداخت شده است، وقتی %2$s جواب داد در صفحه «پرداخت‌ها» پنل «استعلام از %2$s» را بزنید تا ثبت شود.', $place->name(), $place->teller())
                    : 'مهلت این پرداخت تمام شد و فروشگاه آن را بست، ولی شاید مشتری پولش را فرستاده باشد. واریزها را در شبکه یا کیف پول فروشگاه ببینید؛ اگر رسیده است، هش آن را در صفحه «پرداخت‌ها» پنل با «ثبت هش تراکنش» ثبت کنید.',
                'از هر روش پرداخت، روزی چند مورد اول گزارش می‌شود؛ بقیه با همین توضیح در صفحه «پرداخت‌ها» هستند.',
            ]), 'keyboard' => self::managing($payment->order->user)];
        });
    }

    /**
     * What a report about an online payment opens with: whose, for what, how much on which method, and its id at the
     * gateway — for one made straight on a blockchain (`$coin`), whose id is the shop's own until it is paid, what it asked
     * to be sent, exactly, and where, and the hash that paid it, if any.
     *
     * @return list<string>
     */
    private static function onlinePayment(Payment $payment, string $gatewayId, ?CoinTransfer $coin, MoneyPlace $place): array
    {
        return [
            '👤 ' . self::customer($payment->order->user),
            self::purpose($payment->order),
            sprintf('💳 مبلغ: %s · %s', ForeignAmount::paymentSum($payment), self::inLine($payment->method->label)),
            ...($coin === null ? ['🔖 شناسه در ' . $place->teller() . ': <code>' . self::field($gatewayId) . '</code>'] : [
                sprintf('🪙 مقدار دقیقی که باید می‌رسید: <code>%s</code> %s · شبکه %s', self::field($coin->amount), Text::isolated($coin->coin->unit()), Text::isolated(self::field($coin->network))),
                '📥 آدرس: <code>' . self::field($coin->address) . '</code>',
                ...($coin->memo === null ? [] : ['📝 کامنت: <code>' . self::field($coin->memo) . '</code>']),
                ...($payment->reference === null ? [] : ['🔖 هش واریز تاییدشده: <code>' . self::field($payment->reference) . '</code>']),
            ]),
        ];
    }

    /**
     * What a payment made straight on a blockchain asked (Payments\Services\CoinTransfers::of(), which needs these reports
     * made before it): null for any other, and for one whose driver is no longer installed.
     */
    private function coin(Payment $payment): ?CoinTransfer
    {
        return $this->gateways->namedByPayer($payment->method->driver) ? $this->gateways->forPayment($payment)->initiate($payment)->link?->coin : null;
    }

    /** The receipt was accepted — by the admin, or by the timer when nobody looked inside the method's window. */
    public function receiptApproved(Payment $payment): void
    {
        $this->verdict($payment, match (true) {
            $payment->reviewer === Deposits::REVIEWER => sprintf("✅ رسید پرداخت \u{200E}#%d با پیامک واریز بانک خودکار تایید شد.", $payment->id),
            $payment->wasAutoApproved() => sprintf("✅ رسید پرداخت \u{200E}#%d خودکار تایید شد؛ در مهلت بررسی کسی آن را تایید یا رد نکرد.", $payment->id),
            default => sprintf("✅ رسید پرداخت \u{200E}#%d تایید شد.", $payment->id),
        });
    }

    /**
     * A bank SMS forwarded to the shop (Payments\Deposits) whose sum no open card payment asks: the money is in, nothing
     * was approved — support matches it to a receipt, or to the customer who asks.
     */
    public function depositUnmatched(Deposit $deposit): void
    {
        $this->report(CurrentBot::id(), Topic::Receipts, static fn(): array => ['text' => implode("\n", [
            '💰 <b>واریز بدون پرداخت</b> · ' . self::depositSum($deposit),
            ...self::depositLines($deposit),
            '❔ ' . self::field((string) $deposit->note) . ' اگر مشتری رسیدش را فرستاد یا پیگیری کرد، دستی بررسی کنید؛ این واریز در صفحه «واریزها» پنل هم هست.',
        ])]);
    }

    /**
     * A bank SMS whose sum more than one open card payment asks: none approved, the payments named, for support to decide.
     *
     * @param list<int> $paymentIds
     */
    public function depositAmbiguous(Deposit $deposit, array $paymentIds): void
    {
        $this->report(CurrentBot::id(), Topic::Receipts, static fn(): array => ['text' => implode("\n", [
            '⚠️ <b>واریز با چند پرداخت هم‌مبلغ</b> · ' . self::depositSum($deposit),
            ...self::depositLines($deposit),
            '❔ پرداخت‌های ' . implode('، ', array_map(static fn(int $id): string => "\u{200E}#{$id}", $paymentIds)) . ' همین مبلغ را می‌خواهند؛ هیچ‌کدام خودکار تایید نشد. رسیدها را ببینید و پرداخت درست را دستی تایید کنید.',
        ])]);
    }

    /** A deposit's sum, in Toman as the shop's prices are, and in Rial as the bank wrote it. */
    private static function depositSum(Deposit $deposit): string
    {
        $toman = $deposit->toman();

        return $toman === null ? 'مبلغ خوانده نشد' : Money::format($toman) . ' (' . Persian::number((int) $deposit->amount_rial) . ' ریال)';
    }

    /**
     * What a deposit's report says of the SMS: the bank, when it came, and its words cut short.
     *
     * @return list<string>
     */
    private static function depositLines(Deposit $deposit): array
    {
        return [
            '🏦 ' . self::name($deposit->bank ?? $deposit->sender ?? '—') . ($deposit->received_at === null ? '' : ' · 🕒 ' . Persian::date($deposit->received_at, withTime: true)),
            '📩 ' . self::field((string) $deposit->body),
        ];
    }

    /** The receipt was rejected, with support's reason. */
    public function receiptRejected(Payment $payment, ?string $reason): void
    {
        $this->verdict($payment, sprintf("❌ رسید پرداخت \u{200E}#%d رد شد.", $payment->id), $reason);
    }

    /** The payment was cancelled, with support's note. */
    public function receiptCancelled(Payment $payment, ?string $note): void
    {
        $this->verdict($payment, sprintf("🚫 پرداخت \u{200E}#%d لغو شد.", $payment->id), $note);
    }

    /**
     * Support dismissed `$count` receipts waiting for review at once (Payments\Services\ReceiptDismissals), each
     * refused under its own report already: one line saying how many and who, with their note.
     */
    public function receiptsDismissed(int $count, Actor $by, ?string $note): void
    {
        $this->report(CurrentBot::id(), Topic::Receipts, fn(): array => ['text' => implode("\n", [
            sprintf('🗑 <b>%s رسید در انتظار بررسی یکجا رد شد</b>', Persian::number($count)),
            $this->bySupport($by->reviewer),
            ...self::note(self::SUPPORT_NOTE, $note),
        ])]);
    }

    /**
     * An order was delivered: reported in its topic and, when its delivery had failed before, a word under the failure's
     * report, whose retry button goes.
     */
    public function orderDelivered(Order $order): void
    {
        $manage = static fn(): array => ['keyboard' => self::managing($order->user)];
        match ($order->type) {
            OrderType::Purchase => $this->report($order->shop(), Topic::Purchases, fn(): array => ['text' => $this->purchaseText($order)] + $manage()),
            OrderType::Renewal => $this->report($order->shop(), Topic::Renewals, static fn(): array => ['text' => self::renewalText($order)] + $manage()),
            OrderType::ExtraTraffic, OrderType::ExtraTime, OrderType::ExtraDevices => $this->report($order->shop(), Topic::Renewals, static fn(): array => ['text' => self::extraText($order)] + $manage()),
            OrderType::WalletTopUp => $this->report($order->shop(), Topic::Wallet, static fn(): array => ['text' => self::topUpText($order)] + $manage()),
            // An agent bought traffic for their bot: the main bot's group, under the agency.
            OrderType::Traffic => $this->report(Bot::MAIN, Topic::Agency, static fn(): array => ['text' => self::trafficText($order)] + $manage()),
            // A month's usage is charged as it is used, and no charge is reported.
            OrderType::Usage => null,
        };

        $this->report($order->shop(), Topic::Errors, static fn(): ?array => ReportMessage::query()->where('ref', self::DELIVERY_REF . $order->id)->exists() ? [
            'text' => sprintf("✅ سفارش \u{200E}#%d با تلاش دوباره تحویل شد.", $order->id),
            'reply_ref' => self::DELIVERY_REF . $order->id,
            'clears_buttons' => true,
        ] : null);
    }

    /**
     * A customer added a service to their account by sending its link (ServiceClaims): who, which client and where — so
     * a service claimed by the wrong customer is noticed, and support removes it from the shop for the right one.
     */
    public function serviceClaimed(Subscription $subscription): void
    {
        $this->report($subscription->shop(), Topic::Purchases, static fn(): array => ['text' => implode("\n", [
            sprintf("🔗 <b>سرویس با لینک به حساب مشتری اضافه شد</b> · اشتراک \u{200E}#%d", $subscription->id),
            '👤 ' . self::customer($subscription->user),
            ...self::heldService($subscription),
        ]), 'keyboard' => self::managing($subscription->user)]);
    }

    /**
     * A service changed hands (ServiceTransfers): from whom to whom, which client and where, and who did it — its customer,
     * or support (bySupport()) — in «خریدها», the topic of who holds which service, so a transfer nobody expected is noticed.
     */
    public function serviceTransferred(Subscription $subscription, User $from, Actor $by): void
    {
        $this->report($subscription->shop(), Topic::Purchases, fn(): array => ['text' => implode("\n", [
            sprintf("🔁 <b>سرویس به مشتری دیگری منتقل شد</b> · اشتراک \u{200E}#%d", $subscription->id),
            '👤 از: ' . self::customer($from),
            '👤 به: ' . self::customer($subscription->user),
            ...self::heldService($subscription),
            $by->isCustomer() ? '✋ به درخواست خود مشتری' : $this->bySupport($by->reviewer),
        ]), 'keyboard' => self::managingBoth($from, '⚙️ مدیریت مالک قبلی', $subscription->user, '⚙️ مدیریت مالک جدید')]);
    }

    /**
     * «انتقال موجودی» (Users\Services\WalletTransfers): who sent how much to whom, and both balances after it, in «شارژ کیف
     * پول» beside the top-ups — money moved between customers is noticed where money comes in.
     */
    public function walletTransferred(WalletTransfer $transfer): void
    {
        $this->report($transfer->shop(), Topic::Wallet, static fn(): array => ['text' => implode("\n", [
            sprintf("💸 <b>انتقال موجودی بین مشتری‌ها</b> · انتقال \u{200E}#%d", $transfer->id),
            '👤 از: ' . self::customer($transfer->sender),
            '👤 به: ' . self::customer($transfer->recipient),
            '💳 مبلغ: ' . Money::format($transfer->amount),
            sprintf('👛 موجودی فرستنده: %s · گیرنده: %s', Messages::balance($transfer->sender->balance()), Messages::balance($transfer->recipient->balance())),
        ]), 'keyboard' => self::managingBoth($transfer->sender, '⚙️ مدیریت فرستنده', $transfer->recipient, '⚙️ مدیریت گیرنده')]);
    }

    /**
     * A free test taken (Subscriptions\Services\TestAccounts) — from the bot, the website or the mini app: whose, which
     * client and where, its traffic and term, and how many tests the customer has taken in the shop with it, so one taking
     * test after test is noticed.
     */
    public function testTaken(Subscription $subscription): void
    {
        $this->report($subscription->shop(), Topic::Tests, static fn(): array => ['text' => implode("\n", [
            sprintf("🧪 <b>اکانت تست ساخته شد</b> · اشتراک \u{200E}#%d", $subscription->id),
            '👤 ' . self::customer($subscription->user),
            ...self::heldService($subscription),
            '📦 حجم: ' . Messages::traffic($subscription->traffic_limit_bytes) . ' · 📅 پایان: ' . self::ends($subscription),
            '🔢 تست‌های این مشتری تا حالا: ' . Persian::number(TestAccount::query()->where('user_id', $subscription->user_id)->whereNotNull('issued_at')->count()),
        ]), 'keyboard' => self::managing($subscription->user)]);
    }

    /**
     * Support deleted a service (SubscriptionActions::delete()), or a refund of its purchase took it back (`$refunded`) —
     * or its customer did, one the wallet paid as it was used (SubscriptionActions::deleteOwn(): `$by` the customer, no
     * support line): whose, which client and where, what it still had — one the wallet paid as used, what it used and cost
     * in all —, what support gave back to the customer's wallet with it (`$givenBack`, RefundQuotes), who of support
     * (bySupport()) and their note — and a client left on its panel (`$leftOnPanel`), for support to remove there.
     *
     * @param numeric-string|null $givenBack
     */
    public function serviceDeleted(Subscription $subscription, Actor $by, ?string $note, ?Order $refunded, bool $leftOnPanel, ?string $givenBack = null): void
    {
        $title = match (true) {
            $by->isCustomer() => 'مشتری سرویسش را حذف کرد',
            $refunded !== null => 'سرویس خرید برگشتی حذف شد',
            default => 'سرویس حذف شد',
        };
        $this->report($subscription->shop(), Topic::Deletions, fn(): array => ['text' => implode("\n", [
            sprintf("🗑 <b>%s</b> · اشتراک \u{200E}#%d", $title, $subscription->id),
            '👤 ' . self::customer(self::lastCustomer($subscription)),
            self::service($subscription, self::inLine($subscription->is_test ? 'اکانت تست' : $subscription->plan->name ?? '—')),
            self::location($subscription->server),
            $subscription->isMetered() ? self::metered($subscription) : self::leftover($subscription),
            // Before its money goes back (Payments\Services\PaymentActions::refund()): «for», not «refunded».
            ...($refunded === null ? [] : [sprintf("💸 برای برگشت مبلغ سفارش \u{200E}#%d", $refunded->id)]),
            ...($givenBack !== null && Money::isPositive($givenBack) ? ['💰 بازگشت به کیف پول مشتری: ' . Money::format($givenBack)] : []),
            ...($by->isCustomer() ? [] : [$this->bySupport($by->reviewer)]),
            ...self::note(self::SUPPORT_NOTE, $note),
            ...($leftOnPanel ? ['⚠️ کلاینتش روی پنل سرور ماند؛ آن را از خود پنل حذف کنید.'] : []),
        ]), 'keyboard' => self::managing(self::lastCustomer($subscription))]);
    }

    /**
     * The ended services the current shop's clean-up removed in one run (Subscriptions\Tasks\CleanupServicesTask, «حذف
     * خودکار سرویس‌های منقضی‌شده»), in one report: each by its client, customer and location, as many as fit a message,
     * then how many more. Free tests are left out: their taking was reported, their end is no news.
     *
     * @param list<Subscription> $services
     */
    public function servicesCleanedUp(array $services): void
    {
        $this->cleanedUp($services, '🧹 <b>%s سرویس منقضی‌شده خودکار حذف شد</b>');
    }

    /**
     * The «پرداخت به ازای مصرف» services the current shop's clean-up removed in one run, their clients gone from their
     * panels already: a metered service never ends, so only that removes one there.
     *
     * @param list<Subscription> $services
     */
    public function meteredCleanedUp(array $services): void
    {
        $this->cleanedUp($services, '🧹 <b>%s سرویس پرداخت به ازای مصرف که کلاینتش روی پنل نبود خودکار حذف شد</b>');
    }

    /**
     * One report of services a clean-up removed: `$head` with their count, then as many of them as fit a message, then
     * how many more.
     *
     * @param list<Subscription> $services
     */
    private function cleanedUp(array $services, string $head): void
    {
        if ($services === []) {
            return;
        }

        $this->report(CurrentBot::id(), Topic::Deletions, static function () use ($services, $head): array {
            (new Collection($services))->load(['user', 'server']);
            $head = sprintf($head, Persian::number(count($services)));
            $more = static fn(int $left): string => sprintf('… و %s سرویس دیگر', Persian::number($left));
            $room = Limits::MESSAGE - self::ROOM - TelegramHtml::visibleLength($head . "\n" . $more(count($services)));
            $lines = [];
            foreach ($services as $service) {
                $line = sprintf('🔖 <code>%s</code> · %s · %s', htmlspecialchars($service->remote_name), self::who(self::lastCustomer($service)), self::inLine($service->server->name ?? '—'));
                $room -= TelegramHtml::visibleLength($line) + 1;
                if ($room < 0) {
                    break;
                }
                $lines[] = $line;
            }
            $left = count($services) - count($lines);

            return ['text' => implode("\n", [$head, ...$lines, ...($left > 0 ? [$more($left)] : [])])];
        });
    }

    /**
     * The current shop deleted a metered service by itself (Metering\Tasks\RollupUsageTask): off for its customer's wallet
     * since `$offSince`, longer than the `$days` of «حذف سرویس خاموش‌شده».
     */
    public function meteredRemoved(Subscription $subscription, int $days, ?Carbon $offSince): void
    {
        $this->report($subscription->shop(), Topic::Deletions, fn(): array => ['text' => implode("\n", [
            sprintf("🗑 <b>سرویس خاموش‌مانده به‌خاطر موجودی حذف شد</b> · اشتراک \u{200E}#%d", $subscription->id),
            '👤 ' . self::customer(self::lastCustomer($subscription)),
            self::service($subscription, self::inLine($subscription->plan->name ?? '—')),
            self::location($subscription->server),
            self::metered($subscription),
            sprintf('⏳ خاموش به‌خاطر موجودی کیف پول از %s؛ «حذف سرویس خاموش‌شده»: %s روز', Persian::date($offSince, withTime: true), Persian::number($days)),
        ]), 'keyboard' => self::managing(self::lastCustomer($subscription))]);
    }

    /** What a deleted service still had: its traffic left and its end — or that its panel had lost its client already. */
    private static function leftover(Subscription $subscription): string
    {
        if ($subscription->status === SubscriptionStatus::Deleted) {
            return '🔎 کلاینتش از قبل روی پنل نبود.';
        }

        return self::trafficLeft($subscription) . ' · 📅 پایان: ' . self::ends($subscription);
    }

    /** «📥 حجم باقی‌مانده: ۱۲٫۵ گیگابایت». */
    private static function trafficLeft(Subscription $subscription): string
    {
        $remaining = $subscription->remainingBytes();

        return '📥 حجم باقی‌مانده: ' . ($remaining === null ? Messages::UNLIMITED : Messages::bytes($remaining));
    }

    /** A service's end, as the bot writes it to its customer. */
    private static function ends(Subscription $subscription): string
    {
        return Messages::expiry($subscription->expires_at, $subscription->duration_hours, $subscription->isExpiredByTraffic());
    }

    /**
     * What a service the wallet paid as it was used («پرداخت به ازای مصرف») used and cost in all, as its last reading was
     * charged: «📊 مصرف: ۱۲٫۵ گیگابایت · 💳 هزینه: ۶۲٬۵۰۰ تومان».
     */
    private static function metered(Subscription $subscription): string
    {
        return '📊 مصرف: ' . Messages::bytes($subscription->meteredBytes()) . ' · 💳 هزینه: ' . Money::format($subscription->meter_spent);
    }

    /**
     * Which service a report of its new owner is about (serviceClaimed(), serviceTransferred()): its client's name and its
     * location.
     *
     * @return list<string>
     */
    private static function heldService(Subscription $subscription): array
    {
        return [self::service($subscription), self::location($subscription->server)];
    }

    /** The line naming a service — «🔖 سرویس: <code>amir_1</code>» —, with `$more` after it («· یک‌ماهه · آلمان»). */
    private static function service(Subscription $subscription, string ...$more): string
    {
        return implode(' · ', ['🔖 سرویس: <code>' . htmlspecialchars($subscription->remote_name) . '</code>', ...$more]);
    }

    /** The line naming where a service is: «📍 لوکیشن: آلمان». */
    private static function location(?Server $server): string
    {
        return '📍 لوکیشن: ' . self::inLine($server->name ?? '—');
    }

    /**
     * A paid order's delivery failed: why (failure()), with the retry button (DeliveryRetry). A repeated failure replies
     * to the earlier report, which loses its button.
     */
    public function orderFailed(Order $order): void
    {
        $this->report($order->shop(), Topic::Errors, static function () use ($order): array {
            $lines = [
                sprintf("⚠️ <b>تحویل سفارش \u{200E}#%d ناموفق بود</b> (%s)", $order->id, $order->type->label()),
                '👤 ' . self::customer($order->user),
            ];
            $server = $order->type->forService() ? self::subscriptionOf($order)?->server : $order->server;
            if ($server !== null) {
                $lines[] = '📍 سرور: ' . self::inLine($server->name);
            }
            $lines[] = '❗️ علت: ' . self::field(self::failure($order) ?? 'نامشخص');
            $lines[] = 'پول این سفارش پرداخت شده است؛ وقتی مشکل برطرف شد، «تلاش دوباره برای تحویل» را بزنید — همین‌جا یا در صفحه «سفارش‌ها» در پنل.';

            return [
                'text' => implode("\n", $lines),
                'keyboard' => self::managing($order->user, DeliveryRetry::buttons($order->id)),
                'ref' => self::DELIVERY_REF . $order->id,
                'reply_ref' => self::DELIVERY_REF . $order->id,
                'clears_buttons' => true,
            ];
        });
    }

    /**
     * A gift an order came with that could not be given in days of trying (Rewards\Services\GiftGiving): what, whose and
     * with which order — support gives it by hand from the order's page, once what kept it is put right.
     */
    public function giftGivenUp(OrderGift $gift, Order $order): void
    {
        $this->report($order->shop(), Topic::Errors, static fn(): array => ['text' => implode("\n", [
            sprintf("🎁 <b>هدیه سفارش \u{200E}#%d داده نشد</b>", $order->id),
            '👤 ' . self::customer($order->user),
            '🎁 ' . self::field($gift->line()?->words() ?? $gift->offer_name) . ' · ' . self::inLine($gift->offer_name),
            sprintf('ربات دست‌کم %s روز تلاش کرد و نتوانست هدیه را بدهد (سروری برای تحویلش در دسترس نبود یا فروش متوقف بود). برای امتحان دوباره، در صفحه همین سفارش «دوباره بده» را بزنید.', Persian::number(GiftGiving::GIVE_UP_DAYS)),
        ]), 'keyboard' => self::managing($order->user)]);
    }

    /**
     * Why an order's delivery failed, as its group may read it: the main bot's group is the owner's and gets the panel's
     * diagnosis; an agent's group gets the plain summary.
     */
    public static function failure(Order $order): ?string
    {
        return $order->shop()->isMain() ? $order->diagnosis ?? $order->notes : $order->notes;
    }

    /** A ticket opened: who, its subject and service, where from, and its first message, with «بستن تیکت» (TicketClose). */
    public function ticketOpened(Ticket $ticket, TicketMessage $message): void
    {
        $this->report($ticket->shop(), Topic::Tickets, static function () use ($ticket, $message): array {
            $lines = [
                sprintf("🎫 <b>تیکت جدید</b> · \u{200E}#%d", $ticket->id),
                '👤 ' . self::customer($ticket->user),
                '📌 موضوع: ' . self::field($ticket->subject),
            ];
            if ($ticket->subscription !== null) {
                $lines[] = self::service($ticket->subscription);
            }
            $lines[] = '📨 ' . $message->channel->source();

            return self::ticketReport($ticket, $message, $lines, self::TICKET_REPLY) + ['keyboard' => self::managing($ticket->user, TicketClose::buttons($ticket->id))];
        });
    }

    /**
     * Another message of a ticket (the customer's, or support's from elsewhere than the group) as a reply to its last
     * report — or folded into that report while it still waits in the queue (folded()).
     */
    public function ticketMessage(Ticket $ticket, TicketMessage $message, bool $reopened): void
    {
        $this->report($ticket->shop(), Topic::Tickets, static function () use ($ticket, $message, $reopened): array {
            $lines = [$message->author === TicketAuthor::Customer
                ? sprintf("💬 <b>پیام مشتری</b> · تیکت \u{200E}#%d · %s", $ticket->id, $message->channel->source())
                : sprintf("↩️ <b>پاسخ پشتیبانی</b> · تیکت \u{200E}#%d · %s", $ticket->id, $message->channel->source())];
            if ($reopened) {
                $lines[] = '🔓 تیکت دوباره باز شد.';
            }

            return self::ticketReport($ticket, $message, $lines, '') + ['keyboard' => self::managing($ticket->user, TicketClose::buttons($ticket->id)), 'reply_ref' => self::TICKET_REF . $ticket->id, 'clears_buttons' => true];
        }, fold: true);
    }

    /** The ticket was closed (by the customer or by support), under its last report, which loses its button. */
    public function ticketClosed(Ticket $ticket, bool $byCustomer): void
    {
        $this->ticketNews($ticket, sprintf("🔒 تیکت \u{200E}#%d بسته شد — %s.", $ticket->id, $byCustomer ? 'مشتری آن را بست' : 'پشتیبانی آن را بست'), false);
    }

    /** Support opened the closed ticket again: under its last report, «بستن تیکت» back under this one. */
    public function ticketReopened(Ticket $ticket): void
    {
        $this->ticketNews($ticket, sprintf("🔓 تیکت \u{200E}#%d دوباره باز شد.", $ticket->id), true);
    }

    /** The customer rated their closed ticket (a first rating, or a changed one), under its last report. */
    public function ticketRated(Ticket $ticket): void
    {
        $this->ticketNews($ticket, implode("\n", [
            sprintf("⭐️ امتیاز مشتری به تیکت \u{200E}#%d: %s از ۵", $ticket->id, Persian::digits((int) $ticket->rating)),
            ...self::note(self::CUSTOMER_NOTE, $ticket->rating_note),
        ]), false);
    }

    /** A review written on the website, waiting on support (decided on the panel's «نظرات» page, so no buttons). */
    public function reviewWritten(Review $review): void
    {
        $this->report($review->shop(), Topic::Reviews, static function () use ($review): array {
            $lines = [
                sprintf("⭐️ <b>نظر جدید</b> · \u{200E}#%d", $review->id),
                '✍️ ' . self::name($review->name),
                sprintf('%s%s (%s از ۵)', str_repeat('★', $review->rating), str_repeat('☆', 5 - $review->rating), Persian::digits($review->rating)),
            ];
            if ($review->context !== null) {
                $lines[] = '📱 ' . self::field($review->context);
            }
            $lines[] = '👤 ' . ($review->user !== null ? self::customer($review->user) : 'مهمان، بدون ورود به حساب');
            $lines[] = '📨 از وب‌سایت';
            $head = implode("\n", $lines) . "\n\n";
            $room = Limits::MESSAGE - self::ROOM - TelegramHtml::visibleLength($head . self::REVIEW_PENDING);

            return ['text' => $head . htmlspecialchars(Limits::fit($review->body, $room)) . self::REVIEW_PENDING, 'keyboard' => self::managing($review->user)];
        });
    }

    /**
     * The nightly draw among buyers («قرعه‌کشی شبانه»), under «خریدها»: the day it is of (one late in it may be drawn past
     * midnight), its entries, its prize and its winners.
     *
     * @param list<LotteryWinner> $winners Their customers loaded
     */
    public function lotteryDrawn(LotteryDraw $draw, array $winners): void
    {
        $this->report($draw->shop(), Topic::Purchases, static function () use ($draw, $winners): array {
            $lines = [
                '🎲 <b>قرعه‌کشی شبانه</b> · ' . Persian::date(LocalTime::dayStart($draw->day)),
                '🎟 شانس‌ها: ' . Persian::number($draw->entries),
                '🎁 جایزه: ' . self::name($draw->reward()?->words() ?? $draw->prize_kind->label()),
            ];
            if ($winners === []) {
                $lines[] = '⚠️ جایزه به هیچ‌کدام از شرکت‌کننده‌ها داده نشد؛ جزئیات در لاگ برنامه است.';
            } else {
                $lines[] = '🏆 برنده‌ها:';
                foreach ($winners as $winner) {
                    $lines[] = '• ' . self::customer($winner->user) . ($winner->state() === PrizeState::Unsure ? "\n  ⏳ هنوز معلوم نیست جایزه‌اش رسیده باشد." : '');
                }
            }

            return ['text' => implode("\n", $lines)];
        });
    }

    /**
     * A prize of traffic or days (`$words`; `$of`: the wheel's, the draw's) whose panel did not say whether it took it: not
     * given again nor given back until it is known (Rewards\Services\HeldPrizes) — on a panel that sells packages, by
     * support alone, its service maybe gone by then (`$service` null).
     */
    public function prizeUnsure(User $customer, string $of, string $words, ?Subscription $service): void
    {
        $this->report($customer->shop(), Topic::Purchases, static fn(): array => ['text' => implode("\n", [
            "⏳ <b>معلوم نیست جایزه {$of} رسیده باشد</b>",
            '👤 ' . self::customer($customer),
            '🎁 جایزه: ' . self::name($words),
            ...($service === null
                ? ['پنل سرور جواب نداد و خود سرویس هم بعد از آن حذف شد؛ اگر لازم است، جایزه را خودتان جبران کنید.']
                : [...self::heldService($service), 'پنل سرور جواب نداد. اگر تا یک ساعت دیگر نتیجه‌اش اینجا نیامد، سرویس را روی پنل ببینید.']),
        ]), 'keyboard' => self::managing($customer)]);
    }

    /** What became of such a prize, once its panel was asked: added to the service, or not (`$service` null: gone since). */
    public function prizeSettled(User $customer, string $of, string $words, ?Subscription $service, bool $given): void
    {
        $this->report($customer->shop(), Topic::Purchases, static fn(): array => ['text' => implode("\n", [
            $given ? "✅ <b>جایزه {$of} رسیده بود</b>" : "⚠️ <b>جایزه {$of} نرسیده بود</b>",
            '👤 ' . self::customer($customer),
            '🎁 جایزه: ' . self::name($words),
            ...($service === null ? [] : self::heldService($service)),
        ]), 'keyboard' => self::managing($customer)]);
    }

    /** A prize of Toman or a free service given later: the process that was giving it died (`$service`: the one it made). */
    public function prizeGivenLate(User $customer, string $of, string $words, ?Subscription $service): void
    {
        $this->report($customer->shop(), Topic::Purchases, static fn(): array => ['text' => implode("\n", [
            "✅ <b>جایزه {$of} با تاخیر داده شد</b>",
            '👤 ' . self::customer($customer),
            '🎁 جایزه: ' . self::name($words),
            ...($service === null ? [] : self::heldService($service)),
        ]), 'keyboard' => self::managing($customer)]);
    }

    /** The shop's day before in figures (DailyReport), its row carrying `$ref` — the day — so it goes once. */
    public function daily(DailyFigures $figures, string $ref): void
    {
        $this->report(CurrentBot::get(), Topic::Daily, static fn(): array => ['text' => self::dailyText($figures), 'ref' => $ref]);
    }

    /** A server's panel that answered stopped answering. */
    public function serverDown(Server $server, string $reason): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => [
            'text' => sprintf("🔴 <b>پنل سرور «%s» جواب نمی‌دهد</b>\n❗️ علت: %s", self::inLine($server->name), self::field($reason)),
        ]);
    }

    /** …and answers again. */
    public function serverUp(Server $server): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => [
            'text' => sprintf('🟢 <b>پنل سرور «%s» دوباره جواب می‌دهد</b>', self::inLine($server->name)),
        ]);
    }

    /**
     * A client the panel may have been left with by a sale, a free test or a move — made and never recorded, not taken
     * back, or another by its name —: the shop keeps no such client, so whoever runs the panel looks for it there, or the
     * order's next try does (`$retried`). To the owner, whichever shop sold it.
     */
    public function clientMaybeLeft(Server $server, string $client, bool $retried = false): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => ['text' => implode("\n", [
            sprintf('🧹 <b>شاید کلاینتی روی پنل سرور «%s» مانده باشد</b>', self::inLine($server->name)),
            '❗️ ' . self::field(ProviderErrorPresenter::leftClient($client, $retried)),
        ])]);
    }

    /**
     * A move cut short left the service (`$client`) without a client on either server: its customer has nothing that works,
     * and only the owner can say what becomes of it. `$to`: the server it was moving to, null once deleted.
     */
    public function serviceLost(string $client, Server $from, ?Server $to): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => ['text' => implode("\n", [
            sprintf('⚠️ <b>کلاینت سرویس %s پیدا نمی‌شود</b>', self::inLine($client)),
            sprintf('❗️ انتقالش از سرور «%s» به سرور «%s» نیمه‌کاره ماند و حالا روی پنل هیچ‌کدام نیست؛ سرویس مشتری قطع است. سرویس را در «اشتراک‌ها» باز کنید و با «انتقال به سرور دیگر» و بعد «انتقال بدون حذف از سرور قبلی» دوباره بسازیدش، یا پولش را برگردانید.', self::inLine($from->name), self::inLine($to->name ?? '—')),
        ])]);
    }

    /**
     * The owner began moving a server's services to another («انتقال سرویس‌ها», ServerMigrations): from where to where,
     * how, how many, and by whom.
     */
    public function migrationStarted(ServerMigration $job): void
    {
        $this->report(Bot::MAIN, Topic::Errors, fn(): array => ['text' => implode("\n", [
            sprintf('🚚 <b>انتقال سرویس‌های سرور «%s» به سرور «%s» شروع شد</b>', self::inLine($job->source->name ?? '—'), self::inLine($job->target->name ?? '—')),
            '🧭 حالت: ' . $job->mode->label() . ($job->mode === MigrationMode::Rescue ? ' (بدون تماس با پنل سرور مبدا)' : ''),
            '📦 سرویس‌ها: ' . Persian::number($job->total),
            $this->bySupport($job->reviewer),
        ])]);
    }

    /**
     * …and it ended: through every service, left unfinished because the target could take no more (and why), or
     * cancelled — with how many moved, failed and were passed by, and the clients it left on a panel still there (as
     * the server's card counts them).
     */
    public function migrationEnded(ServerMigration $job): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static function () use ($job): array {
            $left = $job->leftovers()->count();
            [$icon, $end] = match ($job->status) {
                MigrationStatus::Done => ['✅', 'تمام شد'],
                MigrationStatus::Failed => ['⛔️', 'ناتمام ماند'],
                default => ['⏹', 'لغو شد'],
            };

            return ['text' => implode("\n", [
                sprintf('%s <b>انتقال سرویس‌های سرور «%s» به سرور «%s» %s</b>', $icon, self::inLine($job->source->name ?? '—'), self::inLine($job->target->name ?? '—'), $end),
                sprintf('📊 منتقل‌شده: %s · ناموفق: %s · ردشده: %s', Persian::number($job->moved), Persian::number($job->failed), Persian::number($job->skipped)),
                ...($job->status === MigrationStatus::Failed ? ['❗️ علت: ' . self::field((string) $job->reason)] : []),
                ...($left > 0 ? [sprintf('🧹 %s کلاینت روی پنل مانده است؛ وقتی پنل جواب بدهد، خودکار حذف می‌شوند.', Persian::number($left))] : []),
            ])];
        });
    }

    /** «نرخ ارز»: a currency's rate grew older than the owner's limit — what is priced or paid in it waits. */
    public function rateStale(Currency $currency, ?\DateTimeInterface $since, ?string $why): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => ['text' => implode("\n", [
            sprintf('🔴 <b>نرخ «%s» به‌روز نیست</b>', $currency->title()),
            sprintf('⏸ هر چه به %s قیمت دارد یا با آن پرداخت می‌شود، تا خواندن نرخ تازه فروخته نمی‌شود.', $currency->title()),
            '🕒 آخرین نرخ: ' . Persian::date($since, withTime: true),
            ...self::note('❗️ علت: ', $why),
        ])]);
    }

    /** …and is fresh again. */
    public function rateFresh(Currency $currency): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => [
            'text' => sprintf('🟢 <b>نرخ «%s» دوباره به‌روز است</b>', $currency->title()),
        ]);
    }

    /**
     * A new rate further from the accepted one than the owner's spike bound, held (`$apart`: how far, in percent): the
     * accepted one stands until the owner accepts it, or the rate comes back.
     */
    public function rateHeld(Currency $currency, string $held, string $source, string $accepted, string $apart): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => ['text' => implode("\n", [
            sprintf('⚠️ <b>نرخ تازه «%s» نگه داشته شد</b>', $currency->title()),
            sprintf('📈 نرخ تازه: %s (منبع %s)', self::rate($held), self::inLine($source)),
            sprintf('💱 نرخ پذیرفته‌شده: %s — فاصله: %s درصد', self::rate($accepted), self::percent($apart)),
            'تا نرخ تازه را در «نرخ ارز» پنل یا ربات نپذیرید یا نرخ به محدوده برنگردد، با نرخ پذیرفته‌شده فروخته می‌شود؛ وقتی آن هم از «حداکثر عمر نرخ» گذشت، فروش به این ارز متوقف می‌شود.',
        ])]);
    }

    /** A currency's first rate its sources did not agree on: nothing priced in it sells until the owner accepts one. */
    public function rateWaiting(Currency $currency, string $rate, string $source, string $why): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => ['text' => implode("\n", [
            sprintf('🆕 <b>اولین نرخ «%s» منتظر تایید شماست</b>', $currency->title()),
            sprintf('💱 نرخ: %s (منبع %s)', self::rate($rate), self::inLine($source)),
            '❔ ' . self::field($why),
            sprintf('تا آن را در «نرخ ارز» پنل یا ربات نپذیرید، هر چه به %s قیمت دارد فروخته نمی‌شود.', $currency->title()),
        ])]);
    }

    /** A rate source gave nothing `$runs` runs in a row. */
    public function rateSourceDown(string $source, string $why, int $runs): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => ['text' => implode("\n", [
            sprintf('🔴 <b>منبع نرخ «%s» جواب نمی‌دهد</b>', self::inLine($source)),
            '🔁 ' . Persian::digits($runs) . ' بار پشت سر هم',
            '❗️ علت: ' . self::field($why),
        ])]);
    }

    /** …and answers again. */
    public function rateSourceUp(string $source): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => [
            'text' => sprintf('🟢 <b>منبع نرخ «%s» دوباره جواب می‌دهد</b>', self::inLine($source)),
        ]);
    }

    /** A scheduled task that ran clean broke (TaskOutcomes): what broke it may hold a secret, so only the log has it. */
    public function taskBroke(string $task): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => [
            'text' => sprintf("🔴 <b>کار زمان‌بندی‌شده «%s» با خطا روبه‌رو شد</b>\nجزئیات خطا در لاگ فروشگاه است. وقتی دوباره درست اجرا شود، همین‌جا خبر می‌دهیم.", self::inLine($task)),
        ]);
    }

    /** …and runs clean again. */
    public function taskMended(string $task): void
    {
        $this->report(Bot::MAIN, Topic::Errors, static fn(): array => [
            'text' => sprintf('🟢 <b>کار زمان‌بندی‌شده «%s» دوباره درست اجرا شد</b>', self::inLine($task)),
        ]);
    }

    /**
     * A message of the group's own (a topic's introduction, the screen's test), queued whatever the topic's switch says —
     * and, from the panel, sent once its answer is out, as every report is (noteQueued()).
     */
    public function notice(Topic $topic, string $text): void
    {
        if ($this->group->chatId() === null) {
            return;
        }

        ReportMessage::query()->create(['topic' => $topic, 'priority' => $topic->priority(), 'text' => $text]);
        $this->noteQueued();
    }

    /** The current shop has a report waiting: a web request's (the mini app's receipt, the panel's verdict) goes out once its answer is (AfterResponse). */
    private function noteQueued(): void
    {
        $this->queued[CurrentBot::id()] = true;
        $this->after->defer(SendQueuedReports::class);
    }

    /** A receipt's verdict, replying to its report and taking its buttons off; nothing for a payment without a receipt. */
    private function verdict(Payment $payment, string $text, ?string $note = null): void
    {
        if ($payment->receipt_at === null) {
            return;
        }

        $this->report($payment->shop(), Topic::Receipts, static fn(): array => [
            'text' => implode("\n", [$text, ...self::note(self::SUPPORT_NOTE, $note)]),
            'reply_ref' => self::RECEIPT_REF . $payment->id,
            'clears_buttons' => true,
        ]);
    }

    /** A word about a ticket under its last report, carrying «بستن تیکت» on when `$closable` (the ticket is open). */
    private function ticketNews(Ticket $ticket, string $text, bool $closable): void
    {
        $this->report($ticket->shop(), Topic::Tickets, static fn(): array => [
            'text' => $text,
            'ref' => self::TICKET_REF . $ticket->id,
            'ticket_id' => $ticket->id,
            'reply_ref' => self::TICKET_REF . $ticket->id,
            'clears_buttons' => true,
            'keyboard' => self::managing($ticket->user, $closable ? TicketClose::buttons($ticket->id) : []),
        ]);
    }

    /**
     * A report of one ticket message: `$lines`, then its text cut to the room left (a caption holds a quarter of a
     * message), then `$footer`; an uploaded picture goes as the report's photo.
     *
     * @param list<string> $lines
     * @return array<string, mixed>
     */
    private static function ticketReport(Ticket $ticket, TicketMessage $message, array $lines, string $footer): array
    {
        $photo = $message->attachment_path !== null ? CustomerPictures::reference(PictureFolder::Tickets, $message->attachment_path) : null;
        if ($message->attachment_file_id !== null) {
            $lines[] = '🖼 همراه یک تصویر؛ در پنل دیده می‌شود.';
        }
        $head = implode("\n", $lines) . "\n\n";
        $room = ($photo !== null ? Limits::CAPTION : Limits::MESSAGE) - self::ROOM - TelegramHtml::visibleLength($head . $footer);

        return [
            'text' => $head . htmlspecialchars(Limits::fit(trim($message->body), $room)) . $footer,
            'photo_path' => $photo,
            'ref' => self::TICKET_REF . $ticket->id,
            'ticket_id' => $ticket->id,
        ];
    }

    /**
     * Queue one report in `$bot`'s group, unless none is connected or the topic is switched off. Words that cannot be
     * composed are logged and the report dropped — never what it reports. The row goes in a savepoint of the caller's
     * transaction; a database error goes up to the caller, whose transaction it is. A web request's queue is sent once
     * its answer is out (SendQueuedReports); the bot sends after each update, the scheduler every minute.
     *
     * @param \Closure(): (array<string, mixed>|null) $compose The row's attributes (text, copy_*, keyboard, ref, reply_ref,
     *                                                         clears_buttons), or null when there is nothing to say after all
     * @param bool $fold A ticket's message: folded into the ticket's last report while that one still waits (folded())
     * @throws QueryException
     */
    private function report(Bot|int $bot, Topic $topic, \Closure $compose, bool $fold = false): void
    {
        CurrentBot::run($bot, function () use ($topic, $compose, $fold): void {
            if ($this->group->chatId() === null || !$this->settings->enabled($topic)) {
                return;
            }

            try {
                $attributes = $compose();
            } catch (QueryException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $this->logger->error('A report for the {topic} topic was not queued: {message}', ['topic' => $topic->value, 'message' => $e->getMessage(), 'exception' => $e]);

                return;
            }
            if ($attributes === null) {
                return;
            }
            if (($attributes['keyboard'] ?? null) === []) {
                $attributes['keyboard'] = null;
            }

            $this->db->transaction(static function () use ($topic, $attributes, $fold): void {
                if (!$fold || !self::folded($attributes)) {
                    ReportMessage::query()->create(['topic' => $topic, 'priority' => $topic->priority()] + $attributes);
                }
            });
            $this->noteQueued();
        });
    }

    /**
     * Fold a ticket message's report into the ticket's last report while that one still waits unsent and unheld, has no
     * picture, the same buttons, and room — so a burst of messages is one report, not a queue crowding out the rest.
     * One conditional update of the report as read: one taken or changed meanwhile is left, and false is returned.
     *
     * @param array<string, mixed> $attributes
     */
    private static function folded(array $attributes): bool
    {
        if ($attributes['photo_path'] !== null) {
            return false;
        }

        $last = ReportMessage::query()->where('ticket_id', $attributes['ticket_id'])->latest('id')->first();
        if ($last === null || $last->sent_at !== null || $last->failed_at !== null || $last->lease_token !== null || $last->photo_path !== null || $last->keyboard !== $attributes['keyboard']) {
            return false;
        }
        $text = $last->text . "\n\n" . $attributes['text'];
        if (TelegramHtml::visibleLength($text) > Limits::MESSAGE - self::ROOM) {
            return false;
        }

        return ReportMessage::waiting()->whereKey($last->id)->whereNull(Lease::TOKEN)->where('text', $last->text)->update(['text' => $text]) === 1;
    }

    /**
     * The daily report's words (dailyLines()), its lists shortened (DailyFigures::shorter()) while they would pass what
     * Telegram takes in a message, less ROOM: many agents with long names of emoji (two of its units each) can, and a
     * report it refused would be lost — its row marks the day as reported.
     */
    private static function dailyText(DailyFigures $figures): string
    {
        $text = self::dailyLines($figures);
        while (TelegramHtml::visibleLength($text) > Limits::MESSAGE - self::ROOM && ($shorter = $figures->shorter()) !== null) {
            $figures = $shorter;
            $text = self::dailyLines($figures);
        }

        return $text;
    }

    /**
     * The daily report: the day, its income (against the day before, and by method) — said apart from its sales, which
     * count wallet-paid orders too —, its sales by line (none: «💤», whatever money came in), the plans and servers sold
     * most, its customers, the services running and what waits on support; the agents' bots' sales in the main shop's,
     * the traffic left in an agent's.
     * Beside a number, things are set apart by «،», never «·»: in Persian the zero is a dot, so «۱۲ · ۴۰» reads «۱۲۰۴۰».
     * A list's line starts with a right-to-left mark, and each name ends with one (short()), so a Latin name («VIP 30GB»,
     * «NOWPayments», a bot's @username) neither turns its line left to right nor takes the numbers after it with it.
     */
    private static function dailyLines(DailyFigures $figures): string
    {
        $lines = ['📊 <b>گزارش روزانه</b> — ' . Persian::date($figures->day), ''];

        $lines[] = '💰 <b>درآمد: ' . Money::format($figures->income) . '</b>';
        $change = self::change($figures->income, $figures->incomeBefore);
        if ($change !== null) {
            $lines[] = $change;
        }
        if ($figures->methods !== []) {
            $lines[] = '💳 به تفکیک روش: ' . implode('، ', array_map(static fn(array $method): string => self::short($method['name']) . ': ' . Money::format($method['total']), $figures->methods));
        }
        $lines[] = '<i>پولی که واریز شد، شارژ کیف پول هم؛ خرید با موجودی کیف پول در فروش آمده است، نه اینجا.</i>';
        $lines[] = '';

        if ($figures->quiet()) {
            $lines[] = '💤 در این روز فروشی ثبت نشد.';
        } else {
            $lines[] = '🛍 <b>فروش</b> (سفارش‌های پرداخت‌شده)';
            foreach ($figures->sales as $line => $sold) {
                $lines[] = sprintf(
                    '%s: %s سفارش%s، %s',
                    self::DAILY_LINES[$line] ?? $line,
                    Persian::number($sold['count']),
                    $line === 'traffic' && $sold['bytes'] > 0 ? '، ' . Messages::bytes($sold['bytes']) : '',
                    Money::format($sold['amount']),
                );
            }
            if ($figures->plans !== []) {
                $lines[] = '';
                $lines[] = '🏆 <b>پرفروش‌ترین پلن‌ها</b>';
                foreach ($figures->plans as $rank => $plan) {
                    $lines[] = sprintf("\u{200F}%s. %s — %s فروش، %s", Persian::number($rank + 1), self::short($plan['name']), Persian::number($plan['count']), Money::format($plan['amount']));
                }
            }
            if ($figures->servers !== []) {
                $lines[] = '🌍 سرورهای پرفروش: ' . implode('، ', array_map(static fn(array $server): string => self::short($server['name']) . ' (' . Persian::number($server['count']) . ')', $figures->servers));
            }
        }
        // A day that only drew an agent's traffic charged no customer: its bytes are said beside the traffic left.
        if ($figures->usage !== null && $figures->usage['customers'] > 0) {
            $lines[] = '';
            $lines[] = '📶 <b>پرداخت به ازای مصرف</b>: ' . self::usageLine($figures->usage);
        }

        $lines[] = '';
        $lines[] = sprintf('👥 کاربران تازه: %s، خریداران: %s، اکانت تست: %s', Persian::number($figures->newUsers), Persian::number($figures->buyers), Persian::number($figures->tests));
        $lines[] = '📦 سرویس‌های فعال: ' . Persian::number($figures->activeServices);
        if ($figures->trafficLeft !== null) {
            $lines[] = '🗄 حجم باقی‌مانده نمایندگی: ' . Messages::trafficBalance($figures->trafficLeft);
            if (($figures->usage['pool'] ?? 0) > 0) {
                $lines[] = '📉 کم‌شده از آن با پرداخت به ازای مصرف: ' . Messages::bytes($figures->usage['pool'] ?? 0);
            }
        }

        if ($figures->agents !== null) {
            $lines[] = '';
            $lines[] = sprintf('🤝 <b>فروش نماینده‌ها</b>: %s سفارش، %s', Persian::number($figures->agents['count']), Money::format($figures->agents['amount']));
            foreach ($figures->agents['rows'] as $agent) {
                $lines[] = sprintf("\u{200F}• \u{200E}%s\u{200F} (%s): %s سفارش، %s", self::name($agent['bot']), self::short($agent['agent']), Persian::number($agent['count']), Money::format($agent['amount']));
            }
            if ($figures->agents['more'] > 0) {
                $lines[] = '• و ' . Persian::number($figures->agents['more']) . ' نماینده دیگر';
            }
        }
        if ($figures->agentsUsage !== null && $figures->agentsUsage['customers'] > 0) {
            if ($figures->agents === null) {
                $lines[] = '';
            }
            $lines[] = '📶 پرداخت به ازای مصرف نماینده‌ها: ' . self::usageLine($figures->agentsUsage);
        }

        $waiting = array_filter([
            'payments_to_review' => 'رسید برای بررسی',
            'stuck_orders' => 'سفارش گیرکرده',
            'open_tickets' => 'تیکت باز',
            'pending_reviews' => 'نظر برای بررسی',
        ], static fn(string $words, string $key): bool => ($figures->waiting[$key] ?? 0) > 0, ARRAY_FILTER_USE_BOTH);
        if ($waiting !== []) {
            $lines[] = '';
            $lines[] = '⏳ منتظر شما: ' . implode('، ', array_map(static fn(string $key, string $words): string => Persian::number($figures->waiting[$key]) . ' ' . $words, array_keys($waiting), $waiting));
        }

        return implode("\n", $lines);
    }

    /**
     * A day's «پرداخت به ازای مصرف» in a line: the traffic used, what it took from wallets, how many customers.
     *
     * @param array{bytes: int, amount: string, customers: int, pool: int} $usage
     */
    private static function usageLine(array $usage): string
    {
        return sprintf('%s، %s از کیف پول، %s مشتری', Messages::bytes($usage['bytes']), Money::format($usage['amount']), Persian::number($usage['customers']));
    }

    /**
     * The day's income against the day before's: «📈 ۱۸٪ بیشتر از روز قبل (…)» — «کمتر از ۱٪» for a change that rounds to
     * none, «➖ هم‌اندازه» for the same amount alone —; null when neither had any.
     */
    private static function change(string $now, string $before): ?string
    {
        if (!Money::isPositive($before)) {
            return Money::isPositive($now) ? '↗️ روز قبل: ' . Money::format('0') : null;
        }
        $direction = Money::compare($now, $before);
        $percent = (int) Decimal::round(Decimal::percentApart($now, $before), 0);
        $much = $percent === 0 ? 'کمتر از ۱٪' : Persian::percent($percent);
        $said = match (true) {
            $direction > 0 => '📈 ' . $much . ' بیشتر از روز قبل',
            $direction < 0 => '📉 ' . $much . ' کمتر از روز قبل',
            default => '➖ هم‌اندازه روز قبل',
        };

        return $said . ' (' . Money::format($before) . ')';
    }

    /**
     * A name in the daily report (name()), shorter than elsewhere so its lists stay inside one message, and ended by a
     * right-to-left mark (dailyLines()).
     */
    private static function short(string $name): string
    {
        return self::name($name, self::DAILY_NAME_MAX) . "\u{200F}";
    }

    private function purchaseText(Order $order): string
    {
        $subscription = self::subscriptionOf($order);
        // A free service another order came with («هدیه همراه خرید») is no sale of its own.
        $with = $order->pricing === OrderPricing::Gift ? OrderGift::query()->where('gift_order_id', $order->id)->value('order_id') : null;
        $lines = [
            $with === null
                ? sprintf("🛍️ <b>خرید جدید</b> · سفارش \u{200E}#%d", $order->id)
                : sprintf("🎁 <b>سرویس هدیه سفارش \u{200E}#%d</b> · سفارش \u{200E}#%d", $with, $order->id),
            '👤 ' . self::customer($order->user),
            // A service the customer built has no plan: its GB and days say what it is.
            ($order->isBuilt() ? '📦 ' : '📦 پلن: ') . self::inLine($order->packageName() ?? '—'),
            self::location($subscription->server ?? $order->server),
        ];
        if ($subscription !== null) {
            $lines[] = self::service($subscription);
        }
        // Delivered without something (configs a panel did not give beside the link): the owner's group alone reads why.
        if ($order->shop()->isMain() && $order->diagnosis !== null) {
            $lines[] = '⚠️ ' . self::field($order->diagnosis);
        }

        return implode("\n", [...$lines, ...self::gifts($order), ...self::takings($order), ...$this->madeBySupport($order)]);
    }

    /**
     * @return list<string> «🎁 هدیه: …» — what a plan's order comes with («هدیه همراه خرید»), in full Toman, a lucky box not
     *                      drawn yet by what it may give; nothing for an order without gifts, nor of a gift it will not get
     */
    private static function gifts(Order $order): array
    {
        if ($order->plan_id === null || ($order->relationLoaded('gifts') && $order->gifts->isEmpty())) {
            return [];
        }
        // Read as they stand: the delivery that reports the order gives some of them in the same transaction.
        $gifts = $order->gifts()
            ->whereNotIn('status', [OrderGiftStatus::Void->value, OrderGiftStatus::TakenBack->value])
            ->get()
            ->map(static fn(OrderGift $gift): string => $gift->line()?->words() ?? 'جعبه شانس (' . Persian::either(array_map(static fn(GiftLine $line): string => $line->words(), $gift->boxLines())) . ')');

        return $gifts->isEmpty() ? [] : ['🎁 هدیه: ' . self::field($gifts->implode('، '))];
    }

    /**
     * @return list<string> Under an order support made by hand for its customer (Orders\Services\ManualOrders): who made it
     *                      (bySupport()) and how it was paid, then their note; nothing for an order the customer made
     */
    private function madeBySupport(Order $order): array
    {
        $payment = $order->manualPayment();
        if ($payment === null) {
            return [];
        }

        return [
            $this->bySupport($order->created_by, 'ثبت دستی توسط پشتیبانی') . ' · ' . $payment->label(),
            ...self::note(self::SUPPORT_NOTE, $order->support_note),
        ];
    }

    /**
     * «🎧 توسط پشتیبانی» — what support did, and who of them: an admin or an agent by name, the owner (or nobody's name)
     * as plain «پشتیبانی» (Reviewers::shared()), so the owner's panel login reaches no group. The admin («@sara»,
     * «tg:…», «user#…», «agent#…») comes after a left-to-right mark: after the Persian words a handle would read «sara@».
     */
    private function bySupport(?string $reviewer, string $did = 'توسط پشتیبانی'): string
    {
        $by = $this->reviewers->shared($reviewer) ?? Reviewers::SUPPORT;

        return '🎧 ' . $did . ($by === Reviewers::SUPPORT ? '' : ": \u{200E}" . self::name($by));
    }

    /**
     * A renewal: the service renewed, its new end — and its method, unless the usual «افزایش روز و حجم» —, the plan it moved
     * the service from («پلن: A ← B», `plan_was`), and each renewal ahead it replaced (`replaced_by`): its plan and term,
     * its money kept (renewalChanges()).
     */
    private static function renewalText(Order $order): string
    {
        $subscription = self::subscriptionOf($order);
        $method = $order->renewal_method;
        $lines = [
            sprintf("♻️ <b>تمدید سرویس</b> · سفارش \u{200E}#%d", $order->id) . ($method === null || $method === RenewalMethod::Extend ? '' : ' · ' . $method->label()),
            '👤 ' . self::customer($order->user),
        ];
        if ($subscription !== null) {
            $lines[] = self::service($subscription, self::inLine($order->packageName() ?? $subscription->plan->name ?? '—'), self::inLine($subscription->server->name));
            $lines[] = '📅 پایان: ' . self::ends($subscription);
        }

        return implode("\n", [...$lines, ...self::renewalChanges($order), ...self::gifts($order), ...self::takings($order)]);
    }

    /**
     * @return list<string> What a renewal changed besides its term: «🔀 پلن: A ← B» for one onto another plan, and «↪️
     *                      جایگزین تمدید #12 · plan · term — مبلغش برنگشت» for each renewal ahead it replaced — its id
     *                      closed by a right-to-left mark, so the Persian digits after it keep the line right to left; a
     *                      package built by its name alone, which says its days; its money kept unless it had none —,
     *                      each name set apart as the bot's lines set it (inLine()), so the arrow points from the plan
     *                      before to the plan after whatever their letters
     */
    private static function renewalChanges(Order $order): array
    {
        $lines = [];
        // Read as it stands: the delivery records the plan before in the transaction that reports it.
        $was = $order->plan_was ?? Order::query()->whereKey($order->id)->value('plan_was');
        if ($was !== null) {
            $plan = Plan::query()->find((int) $was);
            $lines[] = '🔀 پلن: ' . self::inLine($plan->name ?? '—') . ' ← ' . self::inLine($order->packageName() ?? '—');
        }
        foreach (Order::query()->where('replaced_by', $order->id)->with('plan')->orderBy('id')->get() as $replaced) {
            $hours = $replaced->isBuilt() ? 0 : $replaced->renewedHours();
            $lines[] = sprintf("↪️ جایگزین تمدید \u{200E}#%d\u{200F} · %s", $replaced->id, self::inLine($replaced->packageName() ?? '—'))
                . ($hours > 0 ? ' · ' . Messages::duration($hours) : '') . (Money::isPositive($replaced->amount) ? ' — مبلغش برنگشت' : '');
        }

        return $lines;
    }

    /**
     * A name (name(): its direction controls dropped, at most NAME_MAX characters) set apart for a Persian line as the
     * bot's texts set one (PremiumText::inLine()): a leading emoji or flag behind a right-to-left mark, Latin words in an
     * isolate — set apart before it is escaped, so an entity's letters are never taken for Latin ones.
     */
    private static function inLine(string $name): string
    {
        $plain = mb_substr(trim(preg_replace(self::DIRECTION_CONTROLS, '', $name) ?? $name), 0, self::NAME_MAX);

        return htmlspecialchars(PremiumText::name($plain, null)->inLine());
    }

    /** Extra traffic, time or devices bought for a service: what, onto which service, and the service now. */
    private static function extraText(Order $order): string
    {
        $subscription = self::subscriptionOf($order);
        $lines = [
            sprintf("%s <b>%s</b> · سفارش \u{200E}#%d", self::extraIcon($order), $order->type->label(), $order->id),
            '👤 ' . self::customer($order->user),
        ];
        if ($subscription !== null) {
            $lines[] = self::service($subscription, self::inLine($subscription->server->name));
        }
        $lines[] = '➕ ' . self::quantity($order);
        if ($subscription !== null) {
            $lines[] = self::trafficLeft($subscription);
            $lines[] = '📅 پایان: ' . self::ends($subscription);
            if ($order->type === OrderType::ExtraDevices) {
                $lines[] = '👥 تعداد کاربر: ' . Messages::devices($subscription->ip_limit);
            }
        }

        return implode("\n", [...$lines, ...self::takings($order, pricing: false)]);
    }

    /**
     * @return list<string> What was paid and how (with the price it was made at, unless `$pricing` is false), the
     *                      discounts, and the referrer's commission
     */
    private static function takings(Order $order, bool $pricing = true): array
    {
        $payment = self::paymentOf($order);

        return [self::paid($order, $payment) . ($pricing ? self::pricing($order) : ''), ...self::discounts($order), ...self::commission($payment)];
    }

    /** How much an order of extra traffic, time or devices brings, in words: «۱۰ گیگابایت», «۷ روز», «۲ کاربر». */
    private static function quantity(Order $order): string
    {
        $kind = ExtraKind::of($order->type) ?? throw new \LogicException("Order #{$order->id} buys no extra.");

        return $kind->words($kind->quantityOf($order));
    }

    private static function extraIcon(Order $order): string
    {
        return match ($order->type) {
            OrderType::ExtraTraffic => '🔋',
            OrderType::ExtraDevices => '👥',
            default => '⏳',
        };
    }

    private static function trafficText(Order $order): string
    {
        $payment = self::paymentOf($order);
        $bot = $order->user->ownBot;
        $lines = [
            sprintf("💾 <b>خرید حجم نمایندگی</b> · سفارش \u{200E}#%d", $order->id),
            '👤 ' . self::customer($order->user),
            '📦 حجم: ' . Messages::bytes((int) $order->traffic_bytes),
            self::paid($order, $payment),
        ];
        if ($bot !== null) {
            $lines[] = '🗄 حجم باقی‌مانده نماینده: ' . Messages::trafficBalance($bot->trafficBalance());
        }

        return implode("\n", $lines);
    }

    private static function topUpText(Order $order): string
    {
        $payment = self::paymentOf($order);
        $lines = [
            sprintf("💰 <b>شارژ کیف پول</b> · سفارش \u{200E}#%d", $order->id),
            '👤 ' . self::customer($order->user),
            self::paid($order, $payment),
            '👛 موجودی: ' . Messages::balance($order->user->balance()),
        ];

        return implode("\n", [...$lines, ...self::commission($payment)]);
    }

    /** « · 🎁 قیمت خرید اول» or « · 🤝 قیمت نماینده» for an order made at another price than the plan's; '' otherwise. */
    private static function pricing(Order $order): string
    {
        $label = $order->pricing->label();

        return $label === null ? '' : ' · ' . ($order->pricing === OrderPricing::FirstPurchase ? '🎁 ' : '🤝 ') . $label;
    }

    /**
     * «🏷 تخفیف: ۲۴٬۰۰۰ تومان · فروش ویژه نوروز ۲۰٪ · کد NOWRUZ»: what the order's discounts took off; none without any.
     *
     * @return list<string>
     */
    private static function discounts(Order $order): array
    {
        $lines = $order->discountLines();
        if ($lines === []) {
            return [];
        }

        return ['🏷 تخفیف: ' . Money::format($order->discount_amount) . ' · ' . implode(' · ', array_map(static fn(DiscountLine $line): string => self::inLine($line->label), $lines))];
    }

    /** "💳 مبلغ: ۱۲۰٬۰۰۰ تومان · کارت به کارت (ملت)" — what was paid and how. */
    private static function paid(Order $order, ?Payment $payment): string
    {
        $method = $payment?->method->label;

        return '💳 مبلغ: ' . ($payment === null ? Money::format($order->amount) : self::worth($payment)) . ($method !== null ? ' · ' . self::inLine($method) : '')
            . ($payment?->reviewer === Deposits::REVIEWER ? ' · ✅ تایید با پیامک بانک' : '');
    }

    /**
     * What the payment moved — what it was worth (Payment::worth()) — and, asked in another currency, its sum there
     * beside it, set apart for the line (ForeignAmount::beside()): «۳۰۰٬۰۰۰ تومان (3.00 USD)».
     */
    private static function worth(Payment $payment): string
    {
        return Money::format($payment->worth()) . ForeignAmount::beside($payment);
    }

    /** @return list<string> The line saying what the payment earned the customer's referrer, when it earned anything. */
    private static function commission(?Payment $payment): array
    {
        $commission = $payment === null ? null : ReferralCommission::query()->with('referrer')->where('payment_id', $payment->id)->first();
        if ($commission === null) {
            return [];
        }

        return [sprintf('👥 پورسانت معرف: %s برای %s', Money::format($commission->commission), self::customer($commission->referrer))];
    }

    /** What an order is for, on one line: the plan and the server, the service renewed or given extras, or the wallet. */
    private static function purpose(Order $order): string
    {
        return match ($order->type) {
            OrderType::Purchase => sprintf("📦 خرید %s · %s · سفارش \u{200E}#%d", self::inLine($order->packageName() ?? '—'), self::inLine($order->server->name ?? '—'), $order->id),
            OrderType::Renewal => sprintf("♻️ تمدید <code>%s</code> · سفارش \u{200E}#%d", htmlspecialchars(self::subscriptionOf($order)->remote_name ?? '—'), $order->id),
            OrderType::ExtraTraffic, OrderType::ExtraTime, OrderType::ExtraDevices => sprintf("%s %s %s برای <code>%s</code> · سفارش \u{200E}#%d", self::extraIcon($order), $order->type->label(), self::quantity($order), htmlspecialchars(self::subscriptionOf($order)->remote_name ?? '—'), $order->id),
            OrderType::WalletTopUp => sprintf("💰 شارژ کیف پول · سفارش \u{200E}#%d", $order->id),
            OrderType::Traffic => sprintf("💾 خرید حجم نمایندگی (%s) · سفارش \u{200E}#%d", Messages::bytes((int) $order->traffic_bytes), $order->id),
            OrderType::Usage => sprintf("📊 پرداخت به ازای مصرف (%s) · سفارش \u{200E}#%d", Messages::bytes((int) $order->traffic_bytes), $order->id),
        };
    }

    /**
     * A report's buttons — `$rows`, then «⚙️ مدیریت کاربر» for the customer it is about (UserManagement): their card, to
     * manage them right there. Only for a customer of the group's shop: another shop's is nobody there.
     *
     * @param list<list<array<string, mixed>>> $rows
     * @return list<list<array<string, mixed>>>
     */
    private static function managing(?User $user, array $rows = []): array
    {
        return $user !== null && self::ours($user) ? [...$rows, ...UserManagement::buttons($user->id)] : $rows;
    }

    /**
     * A report about two customers (a transfer): a button for each, labelled whose — the first read first, on a Persian
     * reader's right —, either alone when only it is of the group's shop.
     *
     * @return list<list<array<string, mixed>>>
     */
    private static function managingBoth(User $first, string $firstLabel, User $second, string $secondLabel): array
    {
        $buttons = [
            ...(self::ours($second) ? [UserManagement::button($second->id, $secondLabel)] : []),
            ...(self::ours($first) ? [UserManagement::button($first->id, $firstLabel)] : []),
        ];

        return $buttons === [] ? [] : [$buttons];
    }

    /** A customer of the shop whose group the report goes to. */
    private static function ours(User $user): bool
    {
        return (int) $user->bot_id === CurrentBot::id();
    }

    /**
     * A customer as the group reads them: the name (a profile link), the handle and the Telegram id side by side. One
     * without Telegram shows the name, their email (else their mobile) and their number in the shop («#12»). The handle comes after the name,
     * a left-to-right mark before it as before the number: after a Persian name «@sara» would read «sara@». «—» for none.
     */
    public static function customer(?User $user): string
    {
        if ($user === null) {
            return '—';
        }
        $name = self::name($user->name() ?? 'بدون نام');
        if ($user->telegram_id === null) {
            return sprintf("%s · %s · \u{200E}<code>#%d</code>", $name, match (true) {
                $user->email !== null => htmlspecialchars($user->email),
                // One who signed in by SMS alone: their mobile, after a left-to-right mark as the number is.
                $user->phone !== null => "\u{200E}" . htmlspecialchars($user->phone),
                default => 'بدون ایمیل',
            }, $user->id);
        }
        $handle = $user->handle() === null ? 'بدون نام کاربری' : "\u{200E}@" . htmlspecialchars($user->handle());

        return sprintf('<a href="tg://user?id=%d">%s</a> · %s · <code>%d</code>', $user->telegram_id, $name, $handle, $user->telegram_id);
    }

    /**
     * A customer on a line shared with more (servicesCleanedUp()): the name — a profile link for one with Telegram, with
     * their number in the shop («#12») for one without; «—» for none.
     */
    private static function who(?User $user): string
    {
        if ($user === null) {
            return '—';
        }
        $name = self::name($user->name() ?? 'بدون نام');

        return $user->telegram_id === null ? sprintf("%s \u{200E}<code>#%d</code>", $name, $user->id) : sprintf('<a href="tg://user?id=%d">%s</a>', $user->telegram_id, $name);
    }

    /** The service the order delivered or renewed, read afresh: delivery has just written it. */
    private static function subscriptionOf(Order $order): ?Subscription
    {
        return $order->subscription_id === null ? null : Subscription::query()->with(['plan', 'server'])->find($order->subscription_id);
    }

    /**
     * The customer of a service deleted since it was read: the account that stays when theirs was merged into another
     * meanwhile, its row no more there to say so; null for none.
     */
    private static function lastCustomer(Subscription $deleted): ?User
    {
        $customer = $deleted->getRelationValue('user');

        return $customer instanceof User ? $customer : AccountMerge::survivorOf((int) $deleted->user_id);
    }

    /** The payment that paid the order, with its method — never one an online gateway took after it closed, which went to the wallet. */
    private static function paymentOf(Order $order): ?Payment
    {
        return $order->load('payments.method')->paidBy();
    }

    /** A name in a report, at most `$max` characters, without the direction controls (DIRECTION_CONTROLS) it may carry. */
    private static function name(string $name, int $max = self::NAME_MAX): string
    {
        return htmlspecialchars(mb_substr(trim(preg_replace(self::DIRECTION_CONTROLS, '', $name) ?? $name), 0, $max));
    }

    private static function field(string $text): string
    {
        return htmlspecialchars(Text::fit(trim($text), self::FIELD_MAX));
    }

    /** A percent as the reports write it: one decimal at most, Persian digits and «٫» («۲۱٫۵», «۹۹٬۹۰۰»). */
    private static function percent(string $percent): string
    {
        return Persian::decimal(Decimal::round($percent, 1));
    }

    /** A rate, Toman a unit, with every decimal it has: one of nearly nothing is no «۰ تومان». */
    private static function rate(string $rate): string
    {
        return Persian::decimal($rate) . ' ' . Money::UNIT;
    }

    /** @return list<string> Someone's words on a line of their own, after whose they are (`$label`); none when there are none. */
    private static function note(string $label, ?string $text): array
    {
        $text = trim((string) $text);

        return $text === '' ? [] : [$label . self::field($text)];
    }
}
