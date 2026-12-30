<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Sales;

use App\Modules\Metering\MeteredGates;
use App\Modules\Payments\Enums\MoneyPlace;
use App\Modules\Payments\Services\Receipts;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerRowsScreen;
use App\Modules\Telegram\Admin\Sections\Owner\Payments\DepositSettingsScreen;
use App\Modules\Telegram\Admin\Sections\Owner\Payments\PaymentWords;
use App\Modules\Telegram\Admin\Sections\Support\Words as SupportWords;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Reports\ShopReports;
use App\Support\Money;
use App\Support\Text;

/**
 * One payment (the panel's review dialog, GET /payments/{id}): its receipt — the screen is the picture, its card the
 * caption; one that is no picture is sent as a file —, or why it has none, and what its state allows (`actions`). The
 * seat's own payment (Customer::own()) offers no approval, deposit nor refund: those are another admin's.
 *
 * A receipt in review opened from the shop's payments, or walked to, is in the review queue: a decision opens the next
 * one waiting. An approval, a cancel and a refund are held by the API to what their buttons showed (asShown()): a receipt
 * rejected since is not approved over, a refund never takes a service its question said nothing of. A Rikhtam deposit's
 * button carries its place in the list kept and a mark of its id, so a stale or second tap attaches no other.
 *
 * Actions: `ok` (`r` after the id: judged on a receipt in review; else the status it is approved by hand in), `okn`
 * (approve, then the next receipt), `ck` (its gateway asked), `tx` (asks the transaction id to ask it with), `no` (asks
 * how) → `nog` | `non` (asks the reason) — each `q` after the id in the queue, to move on after —, `cx` (asks) → `cxg` |
 * `cxn` (each the status after the id), `rm` (the reminders sent as it was drawn: a button drawn before the last sends
 * none), `rt`, `rf` (asks) → `rfg` | `rfn` (each the refund's fingerprint after the id), `fl` (the receipt as a file), `nx` (the next receipt; 0: the first), `bg` (Rikhtam's
 * deposits, asked afresh) → `bgl` (n: their page n) → `bgp` (n, mark: deposit n, asks) → `bgy` (n, mark: attached) —
 * each with the payment's id.
 *
 * State: `rikhtam` (`id`: the payment, `deposits`: as Rikhtam listed them); `walk` (the receipt the queue walked to
 * last); `reminded` (`id`: the payment last reminded, `n`: how many times); `reminder` (`id`: the payment on the
 * screen, `nonce`: what its next reminder's Idempotency-Key is made of); where it was opened from — a list, an order, a
 * deposit, the search (CustomerRowsScreen::opened()) —, where «⬅️ بازگشت» goes.
 */
final class PaymentScreen extends BaseScreen
{
    public const ID = 'pyv';

    /** A decision's argument after the payment's id: made in the review queue, the next receipt follows it. */
    private const QUEUE = 'q';

    /**
     * An approval's argument after the payment's id: judged on a receipt in review, made only while it still is. One by
     * hand carries the payment's status in its place.
     */
    private const RECEIPT = 'r';

    /** The status «لغو پرداخت» is asked in that makes it support's word that they settled it (settlesHeld()). */
    private const SETTLES = 'cancelled';

    /** The screen's state of the receipt the queue walked to last (onwards()). */
    private const WALK = 'walk';

    /** The screen's state of the reminders sent from it (reminders()): the payment, and how many. */
    private const REMINDED = 'reminded';

    /** The screen's state of the reminder its window offers (reminderKey()): the payment, and the key it goes under. */
    private const REMINDER_KEY = 'reminder';

    /** The longest note or reason the card carries (a caption holds 1000 characters, the receipt's facts beside it). */
    private const NOTE_MOST = 200;

    /** Beside the status of a payment with money in that is not settled yet (`money_in`), the panel's words too. */
    private const MONEY_IN = 'پول رسیده و هنوز نهایی نشده است';

    /** MONEY_IN of what is final and less than the sum (`money_short`). */
    private const MONEY_SHORT = 'واریزی کمتر از مبلغ پرداخت رسیده است';

    /** The answer of an ask that found it so: waiting completes nothing. */
    private const CAME_SHORT = 'واریزی برای این پرداخت رسیده که از مبلغ آن کمتر است و واریزها جمع نمی‌شوند؛ اگر مشتری تا پایان مهلت کل مبلغ را یک‌جا بفرستد خودکار تایید می‌شود، وگرنه پرداخت برای بررسی شما نگه داشته می‌شود';

    /** The most transfers a held payment's card says (`held_transfers`), the latest: each a hash to look up. */
    private const TRANSFERS_MOST = 5;

    /** What approving brings, by what the payment paid for: how the button says it, and the word once done. */
    private const BRINGS = [
        'purchase' => ['تحویل', 'تحویل داده شد'],
        'renewal' => ['تحویل', 'تحویل داده شد'],
        'wallet_topup' => ['شارژ کیف پول', 'کیف پول شارژ شد'],
        'traffic' => ['افزودن حجم', 'حجم به ربات نماینده اضافه شد'],
        'extra_traffic' => ['افزودن حجم', 'حجم به سرویس اضافه شد'],
        'extra_time' => ['افزودن زمان', 'زمان به سرویس اضافه شد'],
        'extra_devices' => ['افزودن کاربر', 'کاربر به سرویس اضافه شد'],
    ];

    /**
     * What the refund of an order paid and never delivered takes back, whatever it was for (PaymentService::refund()):
     * nothing. The panel's same sentence (lib/refunds.ts, UNDELIVERED_REFUND; its test holds it to this one).
     */
    private const UNDELIVERED_REFUND = 'این سفارش تحویل نشده است، پس چیزی از مشتری پس گرفته نمی‌شود؛ بعد از بازپرداخت هم دیگر تحویل داده نمی‌شود.';

    /** What cancelling does, asked first (the panel's words). */
    private const CANCELLING = 'این پرداخت لغو می‌شود؛ سفارشش هم لغو می‌شود و مشتری خبردار می‌شود، مگر رسید پرداخت دیگری از همین سفارش در انتظار بررسی باشد.';

    /**
     * Before CANCELLING, of a payment held for support: a cancel ends it, and nothing gives its customer their due after.
     * %s: where they look first.
     */
    private const CANCELLING_HELD = 'این پرداخت برای بررسی شما نگه داشته شده است: آن را در %s بررسی کنید و فقط اگر پول آن پیش شماست و مال همین مشتری است، پیش از لغو حقش را دستی بدهید (کیف پول یا سفارش دستی).';

    /**
     * «لغو پرداخت» on an online payment held for support after its order had closed (settlesHeld()), asked first: support's
     * word that they settled it — nothing is cancelled, nobody is told. %s: where they look first.
     */
    private const SETTLING_HELD = 'سفارش این پرداخت پیش‌تر بسته شده است؛ با این کار چیزی لغو یا جابه‌جا نمی‌شود و پیامی برای مشتری نمی‌رود: فقط نام شما و توضیحتان روی پرداخت ثبت می‌شود و از فهرست «نگه داشته شده» بیرون می‌رود. پیش از آن، پرداخت را در %s بررسی کنید؛ فقط اگر پول آن پیش شماست و مال همین مشتری است، حقش را دستی بدهید (کیف پول یا سفارش دستی).';

    /** What rejecting does, as the panel's bulk dismissal says it of each receipt. */
    private const REJECTING = 'پرداخت ناموفق می‌شود و سفارشش باز می‌ماند تا مشتری دوباره بپردازد یا خودش منقضی شود. مشتری در تلگرام یا با ایمیل خبردار می‌شود.';

    /** «ثبت شماره تراکنش»'s hint (%d: the payment, its invoice number at the gateway), the panel's TransactionForm's words. */
    private const TRANSACTION = 'پرداختی را در پنل درگاه پیدا کنید که شماره فاکتورش %d است و شماره تراکنش آن را بفرستید؛ فروشگاه با آن از درگاه می‌پرسد و اگر پرداخت شده باشد، آن را تایید می‌کند.';

    /** «ثبت هش تراکنش»'s hint, for a payment made straight on a blockchain: the panel's TransactionForm's words. */
    private const HASH = 'هش (TxID) تراکنش مشتری یا لینک آن را بفرستید؛ فروشگاه آن را در شبکه پیدا می‌کند و اگر دقیقا واریز همین پرداخت باشد، آن را تایید می‌کند. اگر مقدار آن فرق داشته باشد، پرداخت همان لحظه برای بررسی پشتیبانی نگه داشته می‌شود و دیگر استعلام یا هش دیگری نمی‌پذیرد؛ پس فقط هشی را بفرستید که از آن مطمئن هستید. هش فقط نشان می‌دهد واریزی انجام شده است، نه اینکه چه کسی آن را فرستاده است.';

    public function show(Admin $admin, array $args): View
    {
        CustomerRowsScreen::opened($admin, self::ID, self::id($args), $args);
        // Opened from somewhere that says so (a list, an order, a deposit, the search): out of the queue's walk.
        foreach (array_slice($args, 1) as $arg) {
            if (str_starts_with($arg, CustomerRowsScreen::FROM)) {
                $admin->remember(self::ID, [self::WALK => null]);
            }
        }

        return $this->view($admin, self::payment($admin, self::id($args)));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        $queue = ($args[1] ?? '') === self::QUEUE;
        switch ($action) {
            case 'ok':
            case 'okn':
                // The receipt after it, found while it is still in the queue: one skipped before stays behind.
                $after = $action === 'okn' ? self::next($admin, $id) : null;
                $payment = self::asShown($admin, "/payments/{$id}/approve", 'expected_status', $action === 'okn' || ($args[1] ?? '') === self::RECEIPT ? PaymentsScreen::REVIEW : $args[1] ?? '');
                if ($payment === null) {
                    // A second tap of «تایید، بعدی»: the window is on the next receipt already, and stays on it.
                    $walked = $admin->state(self::ID)[self::WALK] ?? null;

                    return $action === 'okn' && $walked !== null && $walked !== $id ? View::stay() : $this->view($admin, self::payment($admin, $id));
                }
                if (!$this->approved($admin, $id, $payment) || $action === 'ok') {
                    return $this->view($admin, $payment);
                }

                return $this->onwards($admin, $id, $after);
            case 'ck':
                return $this->asked($admin, $admin->api->post("/payments/{$id}/check"));
            case 'tx':
                if (self::onChain(self::payment($admin, $id))) {
                    return $admin->ask(new Prompt('هش تراکنش', self::ID, 'tx', [$id], Fmt::e(self::HASH), Button::to(Words::CANCEL, self::ID, 'show', $id)));
                }

                return $admin->ask((new Prompt('شماره تراکنش', self::ID, 'tx', [$id], Fmt::e(sprintf(self::TRANSACTION, $id)), Button::to(Words::CANCEL, self::ID, 'show', $id)))
                    ->example('25000'));
            case 'no':
                $more = $queue ? [self::QUEUE] : [];

                return Sales::choose(
                    $admin,
                    'رسید پرداخت ' . Fmt::id($id) . ' رد شود؟',
                    Fmt::e(self::REJECTING) . ($queue ? "\n<i>بعد از رد، رسید بعدی باز می‌شود.</i>" : ''),
                    true,
                    Button::to(Sales::WITH_NOTE, self::ID, 'non', $id, ...$more),
                    Button::to(Sales::WITHOUT_NOTE, self::ID, 'nog', $id, ...$more),
                    Button::to(Words::CANCEL, self::ID, 'show', $id),
                );
            case 'nog':
                return $this->rejected($admin, $id, null, $queue);
            case 'non':
                return $admin->ask((new Prompt('دلیل رد کردن', self::ID, 'non', $queue ? [$id, self::QUEUE] : [$id], 'مشتری این متن را می‌بیند.', Button::to(Words::CANCEL, self::ID, 'show', $id)))
                    ->example('مبلغ رسید با سفارش نمی‌خواند')
                    ->limits(Sales::NOTE_LIMIT));
            case 'cx':
                return $this->cancelling($admin, self::payment($admin, $id));
            case 'cxg':
                return $this->cancelled($admin, $id, null, $args[1] ?? '');
            case 'cxn':
                // Worded as its question was: the answer is held to the status that one showed.
                $seen = $args[1] ?? '';

                return $seen === self::SETTLES
                    ? $admin->ask((new Prompt('توضیح', self::ID, 'cxn', [$id, $seen], 'روی پرداخت ثبت می‌شود و مشتری آن را کنار پرداخت در حسابش می‌بیند؛ پیامی برایش فرستاده نمی‌شود.'))
                        ->example('بررسی شد و مبلغ به کیف پول برگشت')
                        ->limits(Sales::NOTE_LIMIT))
                    : $admin->ask((new Prompt('توضیح برای مشتری', self::ID, 'cxn', [$id, $seen], 'مشتری این متن را با خبر لغو می‌بیند.'))
                        ->example('سفارش تکراری بود')
                        ->limits(Sales::NOTE_LIMIT));
            case 'rm':
                $sent = self::reminders($admin, $id);
                if (self::id($args, 1) !== $sent) {
                    // A window drawn before the last reminder (a second tap, an old window): the customer is not told twice.
                    $admin->notice(Sales::REMIND . ' یادآوری پرداخت ' . Fmt::id($id) . ' قبلا فرستاده شده است؛ دوباره فرستاده نشد');

                    return $this->view($admin, self::payment($admin, $id));
                }
                // Under the key its window was drawn with: pressed again as its process died, it is sent once.
                $nonce = self::reminderKey($admin, $id);
                $answer = $admin->api->post("/payments/{$id}/remind", headers: $nonce === null ? [] : ['Idempotency-Key' => Customer::requestKey(['nonce' => $nonce], ['payment' => $id])]);
                $admin->remember(self::ID, [self::REMINDER_KEY => null]);
                $payment = self::row($answer);
                if ($this->reminded($admin, $payment, (string) ($answer['delivery'] ?? ''))) {
                    // Counted once it reached the customer, or may have: one that did not may be tried again from the same window.
                    $admin->remember(self::ID, [self::REMINDED => ['id' => $id, 'n' => $sent + 1]]);
                }

                return $this->view($admin, $payment);
            case 'rt':
                $payment = self::row($admin->api->post("/payments/{$id}/retry"));
                $this->settled($admin, $payment, '✅ پرداخت ' . Fmt::id($id) . ' تحویل دوباره انجام شد', 'دوباره امتحان شد', again: true);

                return $this->view($admin, $payment);
            case 'rf':
                return $this->refunding($admin, self::payment($admin, $id));
            case 'rfg':
                return $this->refunded($admin, $id, null, $args[1] ?? '');
            case 'rfn':
                return $admin->ask((new Prompt('توضیح بازپرداخت', self::ID, 'rfn', [$id, $args[1] ?? ''], 'در تراکنش کیف پول مشتری ثبت می‌شود.'))
                    ->example('سرویس وصل نشد')
                    ->limits('اختیاری؛ حداکثر ۱۹۰ کاراکتر'));
            case 'fl':
                if ($admin->send($admin->api->file("/payments/{$id}/receipt"), 'رسید پرداخت ' . Fmt::id($id))) {
                    $admin->notice(Sales::FILE . ' فایل رسید فرستاده شد');
                }

                return $this->show($admin, $args);
            case 'nx':
                return $this->onwards($admin, $id);
            case 'bg':
                return $this->deposits($admin, $id, 1, true);
            case 'bgl':
                return $this->deposits($admin, $id, self::page($args, 1), false);
            case 'bgp':
                return $this->attaching($admin, $args);
            case 'bgy':
                return $this->attach($admin, $args);
        }

        return $this->show($admin, $args);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $id = self::id($args);

        return match ($action) {
            'non' => $this->rejected($admin, $id, $answer->text(), ($args[1] ?? '') === self::QUEUE),
            'cxn' => $this->cancelled($admin, $id, $answer->text(), $args[1] ?? ''),
            'rfn' => $this->refunded($admin, $id, $answer->text(), $args[1] ?? ''),
            // Asked of the payment's gateway as the customer's return would have been.
            'tx' => $this->asked($admin, $admin->api->post("/payments/{$id}/transaction", ['transaction' => $answer->latin()])),
            default => $this->show($admin, $args),
        };
    }

    /**
     * The gateway asked («استعلام از درگاه», «ثبت شماره تراکنش»): what it said, over the payment as it then is.
     *
     * @param array<string, mixed> $answer
     */
    private function asked(Admin $admin, array $answer): View
    {
        $payment = self::row($answer);
        $this->checked($admin, $payment, (string) ($answer['state'] ?? ''), ($answer['asked'] ?? true) !== false);

        return $this->view($admin, $payment);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payment(Admin $admin, int $id): array
    {
        return self::row($admin->api->get("/payments/{$id}"));
    }

    /**
     * The payment an answer carries.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function row(array $answer): array
    {
        return Json::part($answer, 'payment');
    }

    /**
     * Whether the payment was made straight on a blockchain: it has no gateway to speak of, its network is what is asked.
     *
     * @param array<string, mixed> $payment
     */
    private static function onChain(array $payment): bool
    {
        return Json::part($payment, 'coin') !== [];
    }

    /**
     * Who says what came of the payment, in a word (`money_teller`, Payments\Enums\MoneyPlace): its gateway, its network,
     * or Telegram.
     *
     * @param array<string, mixed> $payment
     */
    private static function teller(array $payment): string
    {
        return Json::text($payment, 'money_teller') ?? MoneyPlace::Panel->teller();
    }

    /**
     * Whether that is a gateway, with a page of its own: neither a blockchain nor Telegram.
     *
     * @param array<string, mixed> $payment
     */
    private static function hasGateway(array $payment): bool
    {
        return self::teller($payment) === MoneyPlace::Panel->teller();
    }

    /**
     * Whether «لغو پرداخت» on the payment is support's word on an online payment held after its order had closed
     * (Payments\Services\PaymentService::cancel()) — cancelled already, held, and still to be settled — not a cancellation.
     *
     * @param array<string, mixed> $payment
     */
    private static function settlesHeld(array $payment): bool
    {
        return Json::text($payment, 'status') === 'cancelled' && Json::on($payment, 'held') && Json::on(Json::part($payment, 'actions'), 'cancel');
    }

    /**
     * An operation at `$path` with what its button showed of the payment (`$field`: `expected_status`,
     * `refund_fingerprint`), which the API holds it to: the payment as it then is — or null, nothing done and said so, when
     * it is no longer that (a 409), or a window from before its buttons said it: shown, or asked about, as it now stands.
     *
     * @param array<string, string> $more What else is sent (a note)
     * @return array<string, mixed>|null
     * @throws ApiRefusal any other refusal
     */
    private static function asShown(Admin $admin, string $path, string $field, string $seen, array $more = []): ?array
    {
        if ($seen === '') {
            $admin->alert(Words::CHANGED_SINCE);

            return null;
        }
        try {
            return self::row($admin->api->post($path, [$field => $seen] + $more));
        } catch (ApiRefusal $refusal) {
            if ($refusal->status !== 409 || $refusal->field('status') === null) {
                throw $refusal;
            }
            $admin->alert($refusal->lines());

            return null;
        }
    }

    /**
     * «لغو پرداخت» asked, its buttons holding the status it is asked in; the payment as it stands once nothing is left to
     * cancel.
     *
     * @param array<string, mixed> $payment
     */
    private function cancelling(Admin $admin, array $payment): View
    {
        if (!Json::on(Json::part($payment, 'actions'), 'cancel')) {
            return $this->view($admin, $payment);
        }
        $id = (int) ($payment['id'] ?? 0);
        $seen = (string) Json::text($payment, 'status');
        $settles = self::settlesHeld($payment);
        $place = Json::text($payment, 'money_place') ?? MoneyPlace::Panel->name();

        return Sales::choose(
            $admin,
            'پرداخت ' . Fmt::id($id) . ($settles ? ' تسویه‌شده ثبت شود؟' : ' لغو شود؟'),
            Fmt::e(match (true) {
                $settles => sprintf(self::SETTLING_HELD, $place),
                Json::on($payment, 'held') => sprintf(self::CANCELLING_HELD, $place) . "\n\n" . self::CANCELLING,
                default => self::CANCELLING,
            }),
            true,
            Button::to(Sales::WITH_NOTE, self::ID, 'cxn', $id, $seen),
            Button::to(Sales::WITHOUT_NOTE, self::ID, 'cxg', $id, $seen),
            Button::to(Words::CANCEL, self::ID, 'show', $id),
        );
    }

    /**
     * Cancelled as asked — or, asked of a payment held after its order closed (`$seen` SETTLES), settled —; one no longer in
     * the status `$seen` is asked about again, as it is now.
     *
     * @throws ApiRefusal
     */
    private function cancelled(Admin $admin, int $id, ?string $note, string $seen): View
    {
        $payment = self::asShown($admin, "/payments/{$id}/cancel", 'expected_status', $seen, $note === null ? [] : ['note' => $note]);
        if ($payment === null) {
            return $this->cancelling($admin, self::payment($admin, $id));
        }
        $admin->notice(Sales::CANCEL . ' پرداخت ' . Fmt::id($id) . ($seen === self::SETTLES ? ' تسویه‌شده ثبت شد' : ' لغو شد'));

        return $this->view($admin, $payment);
    }

    /**
     * «بازپرداخت» asked, its buttons holding the fingerprint of what it says (`refund_fingerprint`); the payment as it
     * stands once it is not to be refunded.
     *
     * @param array<string, mixed> $payment
     */
    private function refunding(Admin $admin, array $payment): View
    {
        $seen = Json::text($payment, 'refund_fingerprint');
        if ($seen === null || !Json::on(Json::part($payment, 'actions'), 'refund')) {
            return $this->view($admin, $payment);
        }
        $id = (int) ($payment['id'] ?? 0);

        return Sales::choose(
            $admin,
            'پرداخت ' . Fmt::id($id) . ' بازپرداخت شود؟',
            Fmt::e(self::givesBack($payment) . ' ' . self::undoes(Json::part($payment, 'order')) . self::commissionBack($payment)) . self::giftsBack($payment),
            true,
            Button::to(Sales::WITH_NOTE, self::ID, 'rfn', $id, $seen),
            Button::to(Sales::WITHOUT_NOTE, self::ID, 'rfg', $id, $seen),
            Button::to(Words::CANCEL, self::ID, 'show', $id),
        );
    }

    /**
     * What approving the payment brings: [how the button says it, the word once done].
     *
     * @param array<string, mixed> $payment
     * @return array{0: string, 1: string}
     */
    private static function brings(array $payment): array
    {
        return self::BRINGS[(string) (Json::part($payment, 'order')['type'] ?? '')] ?? ['تحویل', 'تحویل داده شد'];
    }

    /**
     * On through the queue: `$after` (the receipt that followed payment `$id`, found before it was decided), else the one
     * after `$id` in it — the first other one when `$id` is the last or no longer in it (decided, or 0), so receipts
     * skipped come round again at the end —; none left, the payments list with it said. The receipt walked to is the
     * queue's (`walk`), whatever list it was once opened from.
     *
     * @throws ApiRefusal
     */
    private function onwards(Admin $admin, int $id, ?int $after = null): View
    {
        $next = $after ?? self::next($admin, $id);
        if ($next === null) {
            $admin->notice('رسید دیگری در انتظار بررسی نیست');

            return $admin->open(PaymentsScreen::ID);
        }
        $admin->remember(self::ID, [self::WALK => $next]);

        return $this->view($admin, self::payment($admin, $next));
    }

    /**
     * Rikhtam's deposits that matched no payment, to attach one to payment `$id`: asked of Rikhtam afresh (`$fresh`) and
     * kept, or read from what was kept for this payment (another page); each a button, the exact sum marked «🎯». A payment
     * that may take none any more (paid or closed meanwhile, or Rikhtam refusing the shop's key) is shown as it stands,
     * with why; Rikhtam out of reach is said in a popup, the screen left as it was.
     *
     * @throws ApiRefusal
     */
    private function deposits(Admin $admin, int $id, int $page, bool $fresh): View
    {
        $kept = (array) ($admin->state(self::ID)['rikhtam'] ?? []);
        if ($fresh || (int) ($kept['id'] ?? 0) !== $id) {
            try {
                $answer = $admin->api->get("/payments/{$id}/rikhtam");
            } catch (ApiRefusal $refusal) {
                if ($refusal->status !== 422 && $refusal->status !== 403) {
                    throw $refusal;
                }

                return $this->moved($admin, $id, $refusal->lines());
            }
            $kept = ['id' => $id, 'connected' => Json::on($answer, 'connected'), 'deposits' => Json::rows($answer, 'deposits')];
            $admin->remember(self::ID, ['rikhtam' => $kept]);
        }
        $payment = self::payment($admin, $id);
        $amount = (string) ($payment['amount'] ?? '0');
        $view = View::make(Sales::ATTACH . ' پیوست واریز ریختم', ...Sales::under(Sales::PAYMENTS, 'پرداخت ' . Fmt::id($id)));

        if (($kept['connected'] ?? false) !== true) {
            // «⚡️ تایید خودکار واریز» (the owner's payment methods), where Rikhtam's key is sent again.
            $settings = $admin->opens(DepositSettingsScreen::ID);
            $view->line($settings
                ? '⚠️ ریختم دیگر به فروشگاه وصل نیست؛ کلید امنیتی درگاه را در «' . Fmt::e(DepositSettingsScreen::TITLE) . '» دوباره بفرستید.'
                : '⚠️ ریختم دیگر به فروشگاه وصل نیست؛ تا مالک فروشگاه کلید امنیتی درگاه را دوباره در «' . Fmt::e(DepositSettingsScreen::TITLE) . '» نفرستد، واریزی پیوست نمی‌شود.');
            if ($settings) {
                $view->row(Button::to(DepositSettingsScreen::TITLE, DepositSettingsScreen::ID)->primary());
            }

            return $view->back(self::ID, 'show', $id);
        }

        $deposits = Json::rows($kept, 'deposits');
        $view->card(['مبلغ پرداخت' => Fmt::money($amount), 'واریزهای بدون پرداخت' => Fmt::number(count($deposits))]);
        if ($deposits === []) {
            $view->line()->line('📭 ریختم واریزی ندارد که به پرداختی وصل نشده باشد. اگر مشتری همین الان واریز کرده، کمی بعد «' . Fmt::e(Words::REFRESH) . '» را بزنید.');
        } else {
            $choices = [];
            foreach ($deposits as $n => $deposit) {
                $choices[] = Button::to(self::depositLabel($deposit, $amount), self::ID, 'bgp', $id, $n)->about((string) Json::text($deposit, 'uid'));
            }
            $view->paged(1, $choices, $page, static fn(int $at): array => [self::ID, 'bgl', [$id, $at]]);
        }

        return $view->help('مشتری‌ای که مبلغ را گرد کرده خودکار تایید نشده است: واریزش را از میان واریزهایی که ریختم به پرداختی وصل نکرده انتخاب کنید تا این پرداخت با آن تایید شود. نزدیک‌ترین مبلغ اول است؛ 🎯 یعنی درست همین مبلغ، و ⚠️ یعنی کمتر از مبلغ خود سفارش، که پرداخت را تایید نمی‌کند.')
            ->back(self::ID, 'show', $id)
            ->refresh(self::ID, 'bg', $id);
    }

    /**
     * A deposit of the kept list (`$args`: the payment, the deposit's place, its mark), asked before it is attached to the
     * payment: what it is — how far from the payment's sum —, and what attaching it does.
     *
     * @param list<string> $args
     * @throws ApiRefusal
     */
    private function attaching(Admin $admin, array $args): View
    {
        $id = self::id($args);
        $n = self::id($args, 1);
        $deposit = self::keptDeposit($admin, $args);
        if ($deposit === null) {
            return $this->relisted($admin, $id);
        }
        if (($deposit['covers'] ?? true) === false) {
            // Short of the order's own price: attaching it would be refused (Deposits::attach()), so it is not offered.
            $admin->notice('⚠️ این واریز از مبلغ خود سفارش کمتر است و پرداخت را تایید نمی‌کند؛ اگر مشتری باقی را هم واریز کرده، آن واریز را انتخاب کنید.');

            return $this->deposits($admin, $id, self::depositPage($n), false);
        }
        $payment = self::payment($admin, $id);
        $sum = (string) (Json::text($deposit, 'amount') ?? '0');
        $price = (string) (Json::text($payment, 'amount') ?? '0');
        $account = Json::text($deposit, 'account');
        $received = Json::text($deposit, 'received_at');
        $card = Sales::quote([
            'واریز' => '<b>' . Fmt::money($sum) . '</b>' . self::distance($sum, $price),
            'به حساب' => $account !== null ? Fmt::ltr('····' . $account) : null,
            'زمان واریز' => $received !== null ? Fmt::date($received, true) : null,
            'پرداخت ' . Fmt::id($id) => Fmt::money($price),
        ]);

        return $admin->confirm(
            'واریز ریختم به پرداخت ' . Fmt::id($id) . ' پیوست شود؟',
            Button::to(Words::yes('پیوست و تایید'), self::ID, 'bgy', $id, $n)->about((string) Json::text($deposit, 'uid')),
            Button::to(Words::CANCEL, self::ID, 'bgl', $id, self::depositPage($n)),
            $card . "\n" . 'پرداخت با این واریز تایید می‌شود و ' . self::brings($payment)[0] . ' انجام می‌شود. ریختم کارمزد معمولش را برای این واریز می‌گیرد.',
        );
    }

    /**
     * The deposit asked of (attaching()'s `$args`) attached to its payment — the tap answered at once, since Rikhtam calls the shop
     * back in the middle of it, and what came of it said over the screen after: approved — Rikhtam's fee and words with
     * it —, or the delivery failed, said with why. Rikhtam's refusal (the deposit taken meanwhile, short of the order's
     * price) is said and its deposits asked again; anything else — Rikhtam out of reach (it may have attached it all the
     * same), the payment taken another way meanwhile — over the payment as it now stands.
     *
     * @param list<string> $args
     * @throws ApiRefusal
     */
    private function attach(Admin $admin, array $args): View
    {
        $id = self::id($args);
        $deposit = self::keptDeposit($admin, $args);
        if ($deposit === null) {
            return $this->relisted($admin, $id);
        }
        $admin->notice('⏳ واریز در ریختم پیوست می‌شود…');
        try {
            $answer = $admin->api->post("/payments/{$id}/rikhtam", ['uid' => (string) ($deposit['uid'] ?? '')]);
        } catch (ApiRefusal $refusal) {
            if ($refusal->status !== 422 || $refusal->field('uid') === null) {
                return $this->moved($admin, $id, $refusal->lines());
            }
            $admin->alert($refusal->lines());
            try {
                return $this->deposits($admin, $id, 1, true);
            } catch (ApiRefusal $again) {
                return $this->moved($admin, $id, $again->lines());
            }
        }
        $admin->remember(self::ID, ['rikhtam' => null]);
        $payment = self::row($answer);
        $fee = Json::text($answer, 'fee');
        $said = array_values(array_filter([$fee !== null ? 'کارمزد ریختم: ' . Fmt::money($fee) : null, Json::text($answer, 'message')]));
        $said = implode('', array_map(static fn(string $part): string => '. ' . rtrim($part, '. '), $said));
        if (($payment['status'] ?? null) !== 'paid') {
            // Rikhtam took the attach, but its call back has not paid the payment (yet): never said done.
            $admin->alert('ریختم واریز را پیوست کرد ولی پرداخت ' . Fmt::id($id) . ' هنوز تایید نشده است' . $said . '. کمی بعد «' . Words::REFRESH . '» را بزنید؛ اگر باز تایید نشده بود، واریز را در پنل ریختم ببینید.');

            return $this->view($admin, $payment);
        }
        $this->settled($admin, $payment, '✅ پرداخت ' . Fmt::id($id) . ' با واریز ریختم تایید شد و ' . self::brings($payment)[1] . $said, 'با واریز ریختم تایید شد');

        return $this->view($admin, $payment);
    }

    /**
     * A deposit picked from a list that is no longer the one kept (a stale or second tap): the deposits asked afresh, the
     * change said when another list was kept for the payment.
     *
     * @throws ApiRefusal
     */
    private function relisted(Admin $admin, int $id): View
    {
        if ((int) (((array) ($admin->state(self::ID)['rikhtam'] ?? []))['id'] ?? 0) === $id) {
            $admin->notice('🔄 فهرست واریزهای ریختم عوض شده بود؛ دوباره انتخاب کنید.');
        }

        return $this->deposits($admin, $id, 1, true);
    }

    /**
     * Payment `$id` after attaching came to something else (`$why`): said, the kept deposits forgotten, and the payment as
     * it now stands.
     *
     * @throws ApiRefusal
     */
    private function moved(Admin $admin, int $id, string $why): View
    {
        $admin->remember(self::ID, ['rikhtam' => null]);
        $admin->alert($why);

        return $this->view($admin, self::payment($admin, $id));
    }

    /**
     * The deposit a button names — its place among those kept for the payment —, while it is still the one the button is
     * about (Rikhtam's id of it: Button::about()); null when nothing is kept for the payment (another's is, or it is gone)
     * or another deposit is there now.
     *
     * @param list<string> $args
     * @return array<string, mixed>|null
     */
    private static function keptDeposit(Admin $admin, array $args): ?array
    {
        $kept = (array) ($admin->state(self::ID)['rikhtam'] ?? []);
        $deposit = (int) ($kept['id'] ?? 0) === self::id($args) ? ((array) ($kept['deposits'] ?? []))[self::id($args, 1)] ?? null : null;
        $uid = is_array($deposit) ? Json::text($deposit, 'uid') : null;

        return $uid !== null && Button::isAbout($args, $uid) ? $deposit : null;
    }

    /** The page of the kept list deposit `$n` is on (from 1). */
    private static function depositPage(int $n): int
    {
        return intdiv($n, View::CHOICES_MOST) + 1;
    }

    /**
     * How far a deposit's sum is from the payment's, after it (HTML): «درست همین مبلغ», or how much less or more.
     */
    private static function distance(string $sum, string $price): string
    {
        if (!is_numeric($sum) || !is_numeric($price)) {
            return '';
        }

        return match (Money::compare($sum, $price)) {
            0 => ' — درست همان مبلغ پرداخت',
            -1 => ' — ' . Fmt::money(Money::subtract($price, $sum)) . ' کمتر از مبلغ پرداخت',
            default => ' — ' . Fmt::money(Money::subtract($sum, $price)) . ' بیشتر از مبلغ پرداخت',
        };
    }

    /**
     * A deposit as its button says it: its sum — «🎯» before it when it is the payment's very sum, «⚠️» when it is short
     * of the order's own price and pays nothing —, the account it came to (left to right) and how long ago.
     *
     * @param array<string, mixed> $deposit
     */
    private static function depositLabel(array $deposit, string $amount): string
    {
        $sum = (string) (Json::text($deposit, 'amount') ?? '0');
        $account = Json::text($deposit, 'account');
        $received = Json::text($deposit, 'received_at');

        return implode(' · ', array_filter([
            match (true) {
                ($deposit['covers'] ?? true) === false => '⚠️ ',
                is_numeric($sum) && is_numeric($amount) && Money::compare($sum, $amount) === 0 => '🎯 ',
                default => '',
            } . Fmt::money($sum),
            $account !== null ? "\u{2068}····{$account}\u{2069}" : null,
            $received !== null ? SupportWords::ago($received) : null,
        ]));
    }

    /**
     * The receipt rejected, with a note for the customer or none: the payment as the panel then has it — or, made in the
     * review queue (`$queue`), the next receipt waiting. One decided meanwhile is refused by the API: only a receipt in
     * review is rejected.
     *
     * @throws ApiRefusal
     */
    private function rejected(Admin $admin, int $id, ?string $note, bool $queue): View
    {
        $after = $queue ? self::next($admin, $id) : null;
        $payment = self::row($admin->api->post("/payments/{$id}/reject", $note === null ? null : ['note' => $note]));
        $admin->notice(Sales::REJECT . ' پرداخت ' . Fmt::id($id) . ' رد شد');

        return $queue ? $this->onwards($admin, $id, $after) : $this->view($admin, $payment);
    }

    /**
     * Refunded as asked; one that would do otherwise by now than its question said (`$seen`) — its order delivered since,
     * another amount — is asked again in the words that are true.
     *
     * @throws ApiRefusal
     */
    private function refunded(Admin $admin, int $id, ?string $note, string $seen): View
    {
        // Read before it: once refunded, nothing more goes back.
        $back = Json::text(self::payment($admin, $id), 'refund_amount') ?? '0';
        $payment = self::asShown($admin, "/payments/{$id}/refund", 'refund_fingerprint', $seen, $note === null ? [] : ['note' => $note]);
        if ($payment === null) {
            return $this->refunding($admin, self::payment($admin, $id));
        }
        $admin->notice(Sales::REFUND . ' پرداخت ' . Fmt::id($id) . (Money::isPositive($back) ? ' به کیف پول بازپرداخت شد' : ' بازپرداخت شد'));

        return $this->view($admin, $payment);
    }

    /**
     * Said after payment `$id` approved: delivered — or the delivery failed, said with why. Returns whether it was
     * delivered.
     *
     * @param array<string, mixed> $payment
     */
    private function approved(Admin $admin, int $id, array $payment): bool
    {
        return $this->settled($admin, $payment, '✅ پرداخت ' . Fmt::id($id) . ' تایید شد و ' . self::brings($payment)[1], 'تایید شد');
    }

    /**
     * Said after an approval or a retry (`$again`) — `$how` it was settled, as the words say it —: delivered (`$done`) —
     * or not (Sales::undelivered(); the retry is right there once it failed), or a renewal not delivered because another came
     * ahead of it that its checkout had not shown, its money in the customer's wallet (Sales::landedInWallet()), said with
     * why — never «تحویل داده شد». Returns whether it was delivered.
     *
     * @param array<string, mixed> $payment
     */
    private function settled(Admin $admin, array $payment, string $done, string $how, bool $again = false): bool
    {
        // Or another order the shop's own rule refused at its delivery: its money in the wallet the same way.
        $renewal = Sales::landedInWallet($payment);
        if ($renewal || Json::on($payment, 'to_wallet')) {
            $admin->alert('پرداخت ' . Fmt::id((int) ($payment['id'] ?? 0)) . ' ' . $how . ' ولی ' . ($renewal ? 'تمدید' : 'سفارش') . ' انجام نشد: ' . Sales::whyInWallet($payment));

            return false;
        }
        $undelivered = Sales::undelivered(Json::part($payment, 'order'), $again);
        if ($undelivered !== null) {
            $admin->alert('پرداخت ' . Fmt::id((int) ($payment['id'] ?? 0)) . ' ' . $undelivered);

            return false;
        }
        $admin->notice($done);

        return true;
    }

    /**
     * What the gateway said when asked: paid — into its order, or into the wallet, why said with it (the payment's own
     * note: its order closed meanwhile; a renewal it paid not delivered, said as an approval's is, never ✅) —, still
     * waiting — with nothing in, or with money in that is not settled yet (`money_in`), which is never "not paid", or is
     * less than the sum (`money_short`), which no waiting completes —, or its page closed; or that it could not be asked
     * at all (`$asked` false: it answers only with what the customer's return names, and none came — the panel's «ثبت
     * شماره تراکنش» gives it one). Of a payment made straight on a blockchain it is its network's word, of one in Telegram
     * Stars Telegram's (teller()).
     *
     * @param array<string, mixed> $payment
     */
    private function checked(Admin $admin, array $payment, string $state, bool $asked = true): void
    {
        $number = 'پرداخت ' . Fmt::id((int) ($payment['id'] ?? 0)) . ' ';
        $onChain = self::onChain($payment);
        $teller = self::teller($payment);
        $where = 'در ' . $teller;
        if ($state === 'paid' && Sales::landedInWallet($payment)) {
            $admin->alert($number . $where . ' پرداخت شده بود ولی تمدید انجام نشد: ' . Sales::whyInWallet($payment));

            return;
        }
        if ($state === 'paid' && Json::on($payment, 'to_wallet')) {
            // Past what a toast holds: atop the screen, whole, when it does not fit a popup.
            $admin->alert('✅ ' . $number . $where . ' پرداخت شده بود؛ ' . (Json::text($payment, 'description') ?? 'مبلغ به کیف پول مشتری رفت'));

            return;
        }
        $undelivered = $state === 'paid' ? Sales::undelivered(Json::part($payment, 'order')) : null;
        if ($undelivered !== null) {
            $admin->alert($number . $undelivered);

            return;
        }
        if (!$asked && $state !== 'paid') {
            $admin->alert($number . 'از درگاه پرسیده نشد: این درگاه فقط با شماره تراکنشی که هنگام بازگشت مشتری می‌دهد جواب می‌دهد و بازگشتی به فروشگاه نرسید. اگر مشتری پرداخت کرده است، شماره تراکنش را از پنل درگاه بردارید و «' . Sales::TRANSACTION . ' ثبت شماره تراکنش» را بزنید');

            return;
        }
        if ($state === 'waiting' && Json::on($payment, 'money_short')) {
            $admin->alert(self::CAME_SHORT);

            return;
        }
        if ($state === 'waiting' && Json::on($payment, 'money_in')) {
            $admin->alert('⏳ ' . $number . ($onChain ? 'در شبکه پیدا شد' : 'به ' . $teller . ' رسیده است') . ' ولی هنوز نهایی نیست؛ تا نهایی شدن آن صبر کنید و چند دقیقه بعد دوباره استعلام بگیرید');

            return;
        }
        $admin->notice(match ($state) {
            'paid' => '✅ ' . $number . $where . ' پرداخت شده بود؛ تایید شد و ' . self::brings($payment)[1],
            'waiting' => 'ℹ️ ' . $number . 'هنوز ' . $where . ($onChain ? ' پیدا نشده است' : ' پرداخت نشده است'),
            default => '⚠️ ' . $number . $where . match (true) {
                $onChain => ' پیدا نشد و مهلت آن تمام شده است',
                self::hasGateway($payment) => ' پرداخت نشد و مهلت صفحه پرداخت تمام شده است',
                default => ' پرداخت نشد و مهلت آن تمام شده است',
            },
        });
    }

    /**
     * How many reminders of payment `$id` this chat got to the customer (0 once another payment's did since): a reminder's
     * button carries it, so one drawn before the last reminder sends none.
     */
    private static function reminders(Admin $admin, int $id): int
    {
        $kept = Json::part($admin->state(self::ID), self::REMINDED);

        return (int) ($kept['id'] ?? 0) === $id ? (int) ($kept['n'] ?? 0) : 0;
    }

    /** The `nonce` payment `$id`'s next reminder goes under, as its window was drawn (view()); null for a window from before. */
    private static function reminderKey(Admin $admin, int $id): ?string
    {
        $kept = Json::part($admin->state(self::ID), self::REMINDER_KEY);

        return (int) ($kept['id'] ?? 0) === $id && is_string($kept['nonce'] ?? null) ? $kept['nonce'] : null;
    }

    /**
     * Whether the reminder reached the customer — in Telegram, by email —, and why not when it did not. Returns whether it
     * did, or may have.
     *
     * @param array<string, mixed> $payment
     */
    private function reminded(Admin $admin, array $payment, string $delivery): bool
    {
        if ($delivery === 'unsure') {
            $admin->alert(Words::unsure('یادآوری', 'مشتری'));

            return true;
        }
        if (!in_array($delivery, ['told', 'emailed'], true)) {
            $admin->alert('یادآوری فرستاده نشد: ' . Words::notTold('مشتری', $delivery, Json::text(Json::part($payment, 'user'), 'telegram_id') !== null) . '.');

            return false;
        }
        $admin->notice(Sales::REMIND . ' پرداخت ' . Fmt::id((int) ($payment['id'] ?? 0)) . ($delivery === 'emailed' ? ' یادآوری با ایمیل فرستاده شد' : ' یادآوری فرستاده شد'));

        return true;
    }

    /**
     * What a refund does besides the money, for what the payment paid for (plain text): what it takes back, and when it is
     * refused — nothing, for an order never delivered.
     *
     * @param array<string, mixed> $order
     */
    private static function undoes(array $order): string
    {
        if (!self::delivered($order)) {
            return self::UNDELIVERED_REFUND;
        }
        $replacedBy = $order['replaced_by'] ?? null;
        $service = 'اگر پنل جواب ندهد، بازپرداخت انجام نمی‌شود.';

        return match ((string) ($order['type'] ?? '')) {
            // A renewal a newer one replaced gave nothing the service still has: the money alone goes back. Those it
            // replaced itself stay replaced either way.
            'renewal' => (is_int($replacedBy)
                ? 'روزها و حجم این تمدید وقتی سفارش ' . Fmt::id($replacedBy) . ' جایش را گرفت از سرویس برداشته شده بود؛ با بازپرداخت چیزی در سرویس عوض نمی‌شود.'
                : 'زمان و حجمی که این تمدید به سرویس داده پس گرفته می‌شود. ' . $service) . self::staysReplaced(Sales::replacedOrders($order)),
            'traffic' => 'حجمی که نماینده با آن خریده بود از حجم رباتش کم می‌شود؛ اگر از آن حجم فروخته باشد، بازپرداخت انجام نمی‌شود.',
            'extra_traffic' => 'حجمی که به سرویس اضافه شده پس گرفته می‌شود. ' . $service,
            'extra_time' => 'زمانی که به سرویس اضافه شده پس گرفته می‌شود. ' . $service,
            'extra_devices' => 'کاربرهایی که به سرویس اضافه شده پس گرفته می‌شود. ' . $service,
            'wallet_topup' => 'اگر خرجش کرده باشد، بازپرداخت انجام نمی‌شود.',
            default => (is_int($order['gift_of'] ?? null) ? 'سرویس' : 'سرویسی که با این خرید ساخته شده') . ' از پنل و فروشگاه حذف می‌شود. اگر پنل جواب ندهد یا سفارش دیگری (تمدید، حجم، زمان یا کاربر اضافه) روی سرویس باشد، بازپرداخت انجام نمی‌شود.',
        };
    }

    /**
     * The commission a top-up's refund takes back out of the referrer's wallet (`commission_back`), a sentence after the
     * others (plain text); '' for a payment that takes none.
     *
     * @param array<string, mixed> $payment
     */
    private static function commissionBack(array $payment): string
    {
        $commission = Json::text($payment, 'commission_back');

        return $commission === null
            ? ''
            : ' پورسانتی که این شارژ برای معرف مشتری آورد (' . Fmt::plain(Fmt::money($commission)) . ') هم از کیف پول معرف کم می‌شود؛ اگر معرف آن را خرج کرده باشد، بازپرداخت انجام نمی‌شود.';
    }

    /**
     * Whether the order gave what it was paid for: what a refund takes back.
     *
     * @param array<string, mixed> $order
     */
    private static function delivered(array $order): bool
    {
        return ($order['status'] ?? '') === 'fulfilled';
    }

    /**
     * A payment asked of its gateway in another currency than Toman (NOWPayments' dollars), as its card says it: that sum
     * and the Toman a unit it was converted at (or what its exact price was worth at), and what it was worth in Toman —
     * never more than its amount; none for a payment in Toman. Held for support, that worth is said to be of the day it was
     * opened: what came late is given at today's (PaymentService::NOTE_HELD_CAME_LATE, beside it).
     *
     * @param array<string, mixed> $payment
     * @return array<string, string>
     */
    private static function inCurrency(array $payment): array
    {
        $currency = self::foreign($payment);
        if ($currency === null) {
            return [];
        }
        $rate = Json::text($payment, 'currency_rate');

        return [
            'مبلغ ارزی' => Currencies::amount(Json::text($payment, 'currency_amount'), $currency)
                . ($rate === null ? '' : ' · هر ' . Fmt::e($currency->title()) . ' ' . Currencies::rate($rate)),
            (Json::on($payment, 'held') ? 'ارزش هنگام باز شدن' : 'ارزش به تومان') => Fmt::money(Json::text($payment, 'worth') ?? Json::text($payment, 'amount')),
        ];
    }

    /**
     * What a payment made straight on a blockchain asked its customer to send, as its card says it: the exact amount that
     * had to arrive (a little over the order's sum in the coin), the network, the address and the comment — what support
     * looks the transfer up by; none for any other payment.
     *
     * @param array<string, mixed> $payment
     * @return array<string, string|null>
     */
    private static function coin(array $payment): array
    {
        $coin = Json::part($payment, 'coin');
        if ($coin === []) {
            return [];
        }
        $memo = Json::text($coin, 'memo');

        return [
            'مقدار دقیق' => Fmt::code((string) Json::text($coin, 'amount')),
            'شبکه' => Fmt::ltr(Json::text($coin, 'network')),
            'آدرس' => Fmt::code((string) Json::text($coin, 'address')),
            'کامنت' => $memo === null ? null : Fmt::code($memo),
        ];
    }

    /**
     * The currency other than Toman the payment was asked in, with its sum there; null for one in Toman. Any currency, not
     * the catalog's alone (Currencies::of()): a payment may be in Telegram Stars.
     *
     * @param array<string, mixed> $payment
     */
    private static function foreign(array $payment): ?Currency
    {
        $currency = Currency::tryFrom(Json::text($payment, 'currency') ?? '');

        return $currency === null || $currency->isBase() || Json::text($payment, 'currency_amount') === null ? null : $currency;
    }

    /**
     * What a refund gives back, with its figures, said first (plain text): a payment asked in another currency, what it
     * was asked there, at what rate and what that was worth; then what goes back (`refund_amount`, the refund's own sum) —
     * what the payment was worth (never the order's Toman) less the cashback its order holds (`cashback`) and the wallet
     * credit its gifts gave (`gifts.wallet`) — or, a top-up's, what leaves the wallet (nothing for one never delivered), the
     * money given back outside the shop. A free service that came with an order as its gift is said to be one: no money
     * goes back for it.
     *
     * @param array<string, mixed> $payment
     */
    private static function givesBack(array $payment): string
    {
        $order = Json::part($payment, 'order');
        if (is_int($order['gift_of'] ?? null)) {
            return 'این سرویس هدیه سفارش ' . Fmt::id($order['gift_of']) . ' است و برایش پولی پرداخت نشده؛ چیزی به کیف پول برنمی‌گردد و آن سفارش سر جایش می‌ماند.';
        }
        $type = (string) ($order['type'] ?? '');
        $currency = self::foreign($payment);
        $amount = (string) (Json::text($payment, 'amount') ?? '0');
        $worth = (string) (Json::text($payment, 'worth') ?? $amount);
        $cashback = Json::text($payment, 'cashback') ?? '0';
        $rate = Json::text($payment, 'currency_rate');
        $money = static fn(string $toman): string => Fmt::plain(Fmt::money($toman));
        $said = $currency === null ? '' : 'این پرداخت ' . Currencies::plain(Json::text($payment, 'currency_amount'), $currency) . ' بوده'
            . ($rate === null ? '' : '، هر ' . $currency->title() . ' ' . Fmt::plain(Currencies::rate($rate)))
            . '، و ارزش آن ' . $money($worth) . ' است'
            . (Money::compare($worth, $amount) < 0 ? '، کمتر از مبلغ سفارش (' . $money($amount) . ')' : '') . '. ';
        if ($type === 'wallet_topup') {
            $foreign = $currency === null ? null : Currencies::plain(Json::text($payment, 'currency_amount'), $currency);

            return $said . (self::delivered($order)
                ? 'با بازپرداخت، همین ' . $money($worth) . ' از کیف پول مشتری کم می‌شود و ' . ($foreign ?? 'مبلغ') . ' را خودتان بیرون از فروشگاه به او برگردانید.'
                : ($foreign ?? $money($worth)) . ' را خودتان بیرون از فروشگاه به مشتری برگردانید.');
        }
        $who = $type === 'traffic' ? 'نماینده' : 'مشتری';
        $not = $currency === null ? '' : ' — نه مبلغ سفارش';
        $gifts = Json::text(Json::part($payment, 'gifts'), 'wallet') ?? '0';
        $less = [
            ...(Money::isPositive($cashback) ? ['کش‌بکی که سفارشش گرفته (' . $money($cashback) . ')'] : []),
            ...(Money::isPositive($gifts) ? ['شارژ کیف پولی که هدیه گرفته بود (' . $money($gifts) . ')'] : []),
        ];
        // None for a payment with nothing to refund (an old window's button): refused when asked, as before.
        $back = Json::text($payment, 'refund_amount') ?? $worth;
        $paid = ($currency === null ? 'مبلغ پرداخت' : 'ارزش پرداخت') . ' (' . $money($worth) . ')';

        return $said . match (true) {
            !Money::isPositive($worth) => 'برای این سفارش پولی پرداخت نشده است و چیزی به کیف پول ' . $who . ' برنمی‌گردد.',
            $less === [] => 'با بازپرداخت، ' . $money($back) . ' به کیف پول ' . $who . ' برمی‌گردد' . $not . '.',
            Money::isPositive($back) => 'با بازپرداخت، ' . $paid . ' منهای ' . implode(' و ', $less) . '، یعنی ' . $money($back) . '، به کیف پول ' . $who . ' برمی‌گردد' . $not . '.',
            default => 'با بازپرداخت، از ' . $paid . ' منهای ' . implode(' و ', $less) . ' چیزی نمی‌ماند و پولی به کیف پول ' . $who . ' برنمی‌گردد.',
        };
    }

    /**
     * What a refund does with each gift the order came with («هدیه همراه خرید»), under its question (HTML): taken back — one
     * not given yet never is —, why it stays with the customer, or gone already with the renewal a newer one replaced; ''
     * for an order with none.
     *
     * @param array<string, mixed> $payment
     */
    private static function giftsBack(array $payment): string
    {
        $lines = array_map(
            static fn(array $gift): string => '• ' . Fmt::e(($gift['words'] ?? '') . ': ' . (Json::text($gift, 'why') ?? match (true) {
                !Json::on($gift, 'given') => 'دیگر داده نمی‌شود',
                Json::on($gift, 'replaced') => 'با جایگزین شدن تمدید برداشته شده',
                default => 'پس گرفته می‌شود',
            })),
            Json::rows(Json::part($payment, 'gifts'), 'items'),
        );

        return $lines === [] ? '' : "\n\n<b>" . Icons::PURCHASE_GIFTS . " هدیه‌های این سفارش</b>\n" . implode("\n", $lines);
    }

    /**
     * What a renewal's refund leaves of the renewals it replaced (`$replaced`), as the panel's confirmation says it: they
     * stay replaced — their days and traffic do not come back, and a refund of one gives its money alone —; "" for none.
     *
     * @param list<int> $replaced
     */
    private static function staysReplaced(array $replaced): string
    {
        if ($replaced === []) {
            return '';
        }
        $ids = implode('، ', array_map(Fmt::id(...), $replaced));

        return count($replaced) === 1
            ? ' سفارش ' . $ids . ' که این تمدید جایش را گرفت جایگزین‌شده می‌ماند: روزها و حجمش به سرویس برنمی‌گردد و بازپرداخت آن هم فقط مبلغش را برمی‌گرداند.'
            : ' سفارش‌های ' . $ids . ' که این تمدید جایشان را گرفت جایگزین‌شده می‌مانند: روزها و حجمشان به سرویس برنمی‌گردد و بازپرداخت آن‌ها هم فقط مبلغشان را برمی‌گرداند.';
    }

    /**
     * The receipt waiting for review after payment `$id` in the queue's order (newest first) — the first other one once
     * `$id` is the last, or no longer in it (decided, or 0), so receipts skipped come round again —; null when none other
     * waits.
     */
    private static function next(Admin $admin, int $id): ?int
    {
        $first = null;
        $found = false;
        for ($page = 1; $page <= 4; $page++) {
            $answer = $admin->api->get('/payments', ['status' => PaymentsScreen::REVIEW, 'page' => $page]);
            foreach (Json::rows($answer, 'payments') as $row) {
                $rowId = (int) ($row['id'] ?? 0);
                if ($found) {
                    return $rowId;
                }
                $found = $rowId === $id;
                $first ??= $rowId === $id ? null : $rowId;
            }
            if ($page >= (int) (Json::part($answer, 'meta')['last_page'] ?? 1)) {
                break;
            }
        }

        return $first;
    }

    /**
     * Why a payment has no receipt, as the panel says it.
     *
     * @param array<string, mixed> $payment
     */
    private static function noReceipt(array $payment): string
    {
        return match (true) {
            self::onChain($payment) => 'پرداخت مستقیم در شبکه؛ رسیدی در کار نیست و فروشگاه واریز را خودش در شبکه پیدا می‌کند',
            ($payment['kind'] ?? '') === 'online' => 'پرداخت آنلاین در ' . (self::hasGateway($payment) ? 'صفحه درگاه' : self::teller($payment)) . '؛ رسیدی در کار نیست و نتیجه‌اش را ' . self::teller($payment) . ' می‌گوید',
            ($payment['status'] ?? '') === 'pending' => 'مشتری هنوز رسیدی نفرستاده است',
            default => 'این پرداخت رسیدی ندارد',
        };
    }

    /**
     * Whether payment `$id` is reviewed as part of the queue: walked to in it, or opened from the shop's payments — not
     * from a customer's own list, an order, a deposit or the search.
     */
    private static function queued(Admin $admin, int $id): bool
    {
        return ($admin->state(self::ID)[self::WALK] ?? null) === $id || CustomerRowsScreen::from($admin, self::ID, $id, PaymentsScreen::ID);
    }

    /**
     * The hashes or transaction numbers named on an unpaid online payment (`named_transactions`), each to copy; null for
     * none. Once it is paid, its reference is the one that counts.
     *
     * @param array<string, mixed> $payment
     */
    private static function named(array $payment): ?string
    {
        $named = in_array(Json::text($payment, 'status'), ['paid', 'refunded'], true) ? [] : array_filter((array) ($payment['named_transactions'] ?? []), is_string(...));

        return $named === [] ? null : implode('، ', array_map(Fmt::code(...), $named));
    }

    /**
     * What came on the blockchain that a held payment is about (`held_transfers`), the latest TRANSFERS_MOST, a few lines
     * each (HTML): how much, when and its hash — and that its money is to be given once, when it held another payment first.
     *
     * @param array<string, mixed> $payment
     * @return list<string>
     */
    private static function came(array $payment): array
    {
        $transfers = Json::rows($payment, 'held_transfers');
        $lines = count($transfers) > self::TRANSFERS_MOST ? [Fmt::number(count($transfers) - self::TRANSFERS_MOST) . ' واریز پیش از این‌ها هم رسیده است.'] : [];
        foreach (array_slice($transfers, -self::TRANSFERS_MOST) as $transfer) {
            $currency = (string) Json::text($transfer, 'currency');
            $lines[] = '• ' . Fmt::code((string) Json::text($transfer, 'amount')) . ' ' . Text::isolated(Currency::tryFrom($currency)?->unit() ?? $currency) . ' · ' . Fmt::date((string) Json::text($transfer, 'at'), true);
            $lines[] = Fmt::code((string) Json::text($transfer, 'transaction'));
            if (is_int($transfer['held_first'] ?? null)) {
                $lines[] = sprintf(ShopReports::HELD_FIRST, $transfer['held_first']);
            }
        }

        return $lines;
    }

    /** @param array<string, mixed> $payment */
    private function view(Admin $admin, array $payment): View
    {
        $id = (int) ($payment['id'] ?? 0);
        $status = (string) ($payment['status'] ?? '');
        $order = Json::part($payment, 'order');
        $receipt = Json::part($payment, 'receipt');
        $held = Json::on($payment, 'held');
        $online = ($payment['kind'] ?? '') === 'online';
        $onChain = self::onChain($payment);
        $teller = self::teller($payment);
        $reviewer = Json::text($payment, 'reviewer');
        $brings = Sales::brings($order);
        $description = Json::text($payment, 'description');
        $expires = Json::text($payment, 'link_expires_at');
        $failed = ($order['status'] ?? '') === 'failed' ? Json::text($order, 'notes') : null;
        $replacedBy = is_int($order['replaced_by'] ?? null) ? $order['replaced_by'] : null;
        $created = Sales::when($payment, 'created_at');
        $sent = Sales::when($receipt, 'sent_at');
        $note = static fn(?string $text): ?string => $text === null ? null : Fmt::e(Fmt::cut($text, self::NOTE_MOST));

        $view = View::make(Icons::PAYMENTS . ' پرداخت ' . Fmt::id($id), ...Sales::under(Sales::PAYMENTS));
        if ($failed !== null) {
            $view->line('⚠️ <b>تحویل انجام نشد:</b> ' . $note($failed));
        }
        if (is_int($payment['same_receipt'] ?? null)) {
            $view->line('⚠️ ' . sprintf(Receipts::SAME_PICTURE, Fmt::id($payment['same_receipt'])));
        }
        $view->card([
            'وضعیت' => Fmt::e(Sales::word(Sales::paymentStatuses(), $status))
                . (Json::on($payment, 'auto_approved') ? ' · خودکار، بعد از مهلت بررسی' : '')
                . ($held ? ' · ' . Sales::HELD : '')
                . (Json::on($payment, 'money_in') ? ' · ' . (Json::on($payment, 'money_short') ? self::MONEY_SHORT : self::MONEY_IN) : '')
                . ($reviewer !== null && !Json::on($payment, 'auto_approved') ? ' · ' . Sales::reviewer($reviewer, Json::text($payment, 'reviewer_name')) : ''),
            'مبلغ' => '<b>' . Fmt::money(Json::text($payment, 'amount')) . '</b>',
            // Asked of its gateway in another currency: that sum and its rate, and what it was worth — what a refund, a
            // credit to the wallet, cashback and commission count.
            ...self::inCurrency($payment),
            ...self::coin($payment),
            'تخفیف' => Sales::discounts($order),
            ...Sales::customerFacts(Json::part($payment, 'user')),
            'بابت' => Fmt::e(implode(' · ', array_filter([Sales::orderType($order['type'] ?? ''), $brings[1] ?? null, Json::text($order, 'plan') === null ? null : Sales::planMoved(Json::text($order, 'plan_was'), (string) Json::text($order, 'plan')), Json::text($order, 'server') === null ? null : Fmt::name(Json::text($order, 'server'))]))),
            Sales::GIFT_OF => is_int($order['gift_of'] ?? null) ? 'سفارش ' . Fmt::id($order['gift_of']) : null,
            Sales::REPLACED_BY => $replacedBy !== null ? Sales::replacedBy($replacedBy, (string) ($order['status'] ?? '')) : null,
            'روش' => Fmt::e((string) ($payment['method'] ?? '')) . (Json::text($payment, 'summary') !== null ? ' · ' . PaymentWords::summary((string) Json::text($payment, 'summary')) : '')
                . ($online && Json::text($payment, 'gateway_label') !== null ? (self::hasGateway($payment) ? ' · درگاه ' : ' · ') . Fmt::e((string) Json::text($payment, 'gateway_label')) : ''),
            // On a blockchain, the transfer that paid it.
            ($onChain ? 'هش تراکنش' : ($online ? 'شناسه در ' . $teller : 'مرجع')) => Json::text($payment, 'reference') !== null ? Fmt::code(Json::text($payment, 'reference')) : null,
            ($onChain ? 'هش ثبت‌شده' : 'شماره تراکنش ثبت‌شده') => self::named($payment),
            (self::hasGateway($payment) ? 'مهلت پرداخت در درگاه' : 'مهلت پرداخت') => $status === 'pending' && !$held && $expires !== null ? Fmt::date($expires, true) . ' (' . Sales::left($expires) . ')' : null,
            'آخرین استعلام' => Sales::when($payment, 'checked_at'),
            'ثبت' => $created,
            // The receipt sent with the payment: its moment said once.
            'رسید' => $sent !== null && $sent !== $created ? $sent : null,
            'پرداخت' => Sales::when($payment, 'paid_at'),
            // Whole: an online payment has no picture its card would be the caption of.
            'بررسی پشتیبانی' => $held && $description !== null ? Fmt::e($description) : null,
            'دلیل' => !$held && in_array($status, ['failed', 'cancelled'], true) ? $note($description) : null,
            'کیف پول' => Json::on($payment, 'to_wallet') ? $note($description) : null,
            'توضیح بازپرداخت' => $note(Json::text($payment, 'refund_note')),
        ]);
        $came = self::came($payment);
        if ($came !== []) {
            $view->section('📦 آنچه رسیده است')->lines(...$came);
        }
        if (Json::text($receipt, 'note') !== null) {
            $view->section(Sales::CHAT . ' پیام مشتری')->line('<i>' . $note(Json::text($receipt, 'note')) . '</i>');
        }

        $file = false;
        if ($receipt === []) {
            // Paid from the wallet or outside the shop (support's), the method says why there is no receipt.
            if (($payment['kind'] ?? '') !== 'instant' && ($payment['gateway'] ?? '') !== 'outside') {
                $view->line()->line('🧾 ' . self::noReceipt($payment));
            }
        } else {
            try {
                $picture = $admin->api->file("/payments/{$id}/receipt");
                if ($picture->isImage()) {
                    $view->picture($picture);
                } else {
                    $file = true;
                    $view->line()->line('🧾 رسید فایلی است که به صورت عکس نشان داده نمی‌شود؛ «' . Sales::FILE . ' فایل رسید» آن را می‌فرستد.');
                }
            } catch (ApiRefusal $refusal) {
                $view->line()->line('🧾 ' . Fmt::e($refusal->getMessage()));
            }
        }

        $actions = Json::part($payment, 'actions');
        $does = self::brings($payment)[0];
        $inReview = $status === PaymentsScreen::REVIEW;
        $queued = self::queued($admin, $id);
        $queue = $inReview && $queued;
        // One of the shop's admins never approves, attaches a deposit to nor refunds their own payment (PaymentActions,
        // RikhtamDeposits: ActorRefusedException::ownPayment()); rejecting, cancelling, reminding stay.
        $own = Customer::own($admin, (int) (Json::part($payment, 'user')['id'] ?? 0));
        if ($own && (Json::on($actions, 'approve') || Json::on($actions, 'rikhtam') || Json::on($actions, 'refund'))) {
            $view->note('این پرداخت خود شماست؛ تایید یا بازپرداختش با مدیر دیگری است.');
        }
        // A month's usage order («پرداخت به ازای مصرف»): the wallet paid it as the services were used — never refunded.
        if (($order['type'] ?? '') === 'usage' && $status === 'paid') {
            $view->note(Fmt::e(MeteredGates::USAGE_REFUND));
        }
        $approves = !$own && Json::on($actions, 'approve');
        $view->row(
            match (true) {
                !$approves => null,
                $queue => Button::to(Sales::APPROVE . ' تایید و ' . $does . '، بعدی', self::ID, 'okn', $id)->success(),
                default => Button::to(Sales::APPROVE . ' ' . ($inReview ? 'تایید' : 'تایید دستی') . ' و ' . $does, self::ID, 'ok', $id, $inReview ? self::RECEIPT : $status)->success(),
            },
            Json::on($actions, 'reject') ? Button::to(Sales::REJECT . ' رد کردن', self::ID, 'no', $id, ...($queue ? [self::QUEUE] : []))->danger() : null,
        );
        // The queue walked a receipt after another: from a receipt in review, or the review tab's list.
        $tab = (array) ($admin->state(PaymentsScreen::ID)['f'] ?? []);
        $walks = $queued && ($inReview || ($tab['status'] ?? null) === PaymentsScreen::REVIEW);
        $view->row($walks ? Button::to(Sales::NEXT . ' رسید بعدی', self::ID, 'nx', $id) : null);
        if (Json::on($actions, 'remind') && self::reminderKey($admin, $id) === null) {
            $admin->remember(self::ID, [self::REMINDER_KEY => ['id' => $id, 'nonce' => bin2hex(random_bytes(8))]]);
        }
        $view->tiles(
            Json::on($actions, 'check') ? Button::to(Sales::CHECK . ' استعلام از ' . $teller, self::ID, 'ck', $id)->primary() : null,
            Json::on($actions, 'transaction') ? Button::to(Sales::TRANSACTION . ($onChain ? ' ثبت هش تراکنش' : ' ثبت شماره تراکنش'), self::ID, 'tx', $id) : null,
            Json::on($actions, 'retry') ? Button::to(Sales::RETRY . ' تلاش دوباره برای تحویل', self::ID, 'rt', $id)->primary() : null,
            !$own && Json::on($actions, 'rikhtam') ? Button::to(Sales::ATTACH . ' پیوست واریز ریختم', self::ID, 'bg', $id) : null,
            Json::on($actions, 'remind') ? Button::to(Sales::REMIND . ' یادآوری به مشتری', self::ID, 'rm', $id, self::reminders($admin, $id)) : null,
            $file ? Button::to(Sales::FILE . ' فایل رسید', self::ID, 'fl', $id) : null,
        );
        $orderId = (int) ($order['id'] ?? 0);
        $service = is_numeric($order['subscription_id'] ?? null) ? (int) $order['subscription_id'] : 0;
        // Their way back is this payment (CustomerRowsScreen::origin()), but for the order it was opened from, whose own
        // way back stays: the two never send back to each other.
        $view->row(Button::to(Sales::mark(Sales::orderStatuses(), $order['status'] ?? '') . ' سفارش ' . Fmt::id($orderId) . ' · ' . Fmt::bare(Sales::word(Sales::orderStatuses(), $order['status'] ?? '')), OrderScreen::ID, 'show', $orderId, ...CustomerRowsScreen::origin($admin, self::ID, $id, OrderScreen::ID, $orderId)))
            ->row($replacedBy !== null ? Button::to(Sales::REPLACED . ' سفارش ' . Fmt::id($replacedBy), OrderScreen::ID, 'show', $replacedBy, ...CustomerRowsScreen::origin($admin, self::ID, $id, OrderScreen::ID, $replacedBy)) : null)
            ->row($service > 0 ? Button::to(Icons::SERVICES . ' سرویس ' . Fmt::id($service), SubscriptionScreen::ID, 'show', $service, ...CustomerRowsScreen::origin($admin, self::ID, $id, SubscriptionScreen::ID, $service)) : null)
            ->row(...Sales::customerButtons(Json::part($payment, 'user')));
        // What undoes or ends it, last.
        $view->row(
            Json::on($actions, 'cancel') ? Button::to(Sales::CANCEL . ' لغو پرداخت', self::ID, 'cx', $id)->danger() : null,
            !$own && Json::on($actions, 'refund') ? Button::to(Sales::REFUND . ' ' . (($order['type'] ?? '') === 'wallet_topup' ? 'بازپرداخت شارژ' : 'بازپرداخت به کیف پول'), self::ID, 'rf', $id)->danger() : null,
        );

        // In the queue's walk, back is the payments; else where it was opened from (a list, an order, a deposit, the search).
        [$back, $at] = ($admin->state(self::ID)[self::WALK] ?? null) === $id ? [PaymentsScreen::ID, []] : CustomerRowsScreen::back($admin, self::ID, $id, PaymentsScreen::ID);

        return $view->back($back, Nav::SHOW, ...$at)->refresh(self::ID, 'show', $id);
    }
}
