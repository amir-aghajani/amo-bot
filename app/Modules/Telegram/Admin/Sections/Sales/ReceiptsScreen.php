<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Sales;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\ListScreen;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use Illuminate\Support\Carbon;

/**
 * «☑️ رد چند رسید» (the panel's selection on the payments list and its DismissReceiptsModal): the receipts waiting for
 * review, each ticked or not at a tap — a page at once too —, then the ticked ones rejected together, or every one
 * waiting; asked first, with a reason for the customers or without (POST /payments/dismiss, a hundred a request; «همه»
 * round after round, held to the receipts that had come when its confirmation was shown — one sent while the admin read
 * it is left for them to see).
 *
 * Actions: `t` (id), `pa` (the page), `pn` (none), `dis` (asks) → `dig` | `din` (each about the receipts ticked); `all` (asks) → `alg` | `aln` (each with
 * the moment the confirmation was shown, in Unix seconds).
 */
final class ReceiptsScreen extends ListScreen
{
    public const ID = 'pyx';

    /** The screen's title, as the payments list's button says it. */
    public const TITLE = '☑️ رد چند رسید';

    /** The way to reject every receipt waiting. */
    public const ALL = Sales::REJECT . ' رد همه رسیدهای در انتظار';

    /** The most receipts one request names (the panel's RECEIPT_DISMISSALS.MOST). */
    private const MOST = 100;

    /** The most rounds «همه» goes through: a queue that keeps filling is not chased for ever. */
    private const ROUNDS_MOST = 50;

    /** What a dismissal does to each receipt, said before it is confirmed (the panel's). */
    private const DOES = 'هر رسید رد می‌شود، همان‌طور که «رد کردن» یک رسید را رد می‌کند: پرداختش ناموفق می‌شود و سفارشش باز می‌ماند تا مشتری دوباره بپردازد یا خودش منقضی شود. مشتری در تلگرام یا با ایمیل خبردار می‌شود، عکس رسیدی که از سایت فرستاده شده پاک می‌شود و در گروه گزارش‌ها یک خط برای همه ثبت می‌شود.';

    /**
     * @var list<int> The receipts ticked, as this showing reads them (show())
     */
    private array $ticked = [];

    /** How many receipts wait, as this showing's meta said it (summary()). */
    private int $waiting = 0;

    public function show(Admin $admin, array $args): View
    {
        $this->ticked = self::tickedOf($admin);

        return parent::show($admin, $args);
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
        return Sales::under(Sales::PAYMENTS);
    }

    protected function parent(): string
    {
        return PaymentsScreen::ID;
    }

    protected function endpoint(): string
    {
        return '/payments';
    }

    protected function key(): string
    {
        return 'payments';
    }

    protected function fixed(): array
    {
        return ['status' => PaymentsScreen::REVIEW];
    }

    protected function searchable(): bool
    {
        return false;
    }

    protected function keepsRows(): bool
    {
        return true;
    }

    protected function noun(): string
    {
        return 'رسید در انتظار بررسی';
    }

    protected function empty(): string
    {
        return 'فعلا رسیدی منتظر بررسی نیست.';
    }

    protected function summary(array $meta): array
    {
        $this->waiting = is_numeric($meta['total'] ?? null) ? (int) $meta['total'] : 0;
        if ($this->waiting === 0) {
            // Nothing to pick: the list says so (empty()).
            return [];
        }

        return ['<i>رسیدهایی را که می‌خواهید با هم رد کنید انتخاب کنید.</i>', '☑️ ' . Fmt::number(count($this->ticked)) . ' رسید انتخاب شده'];
    }

    protected function item(array $row): Button
    {
        $id = (int) ($row['id'] ?? 0);

        return Button::to(Words::tick(in_array($id, $this->ticked, true)) . Sales::paymentRow($row), self::ID, 't', $id);
    }

    protected function extra(View $view, Admin $admin): void
    {
        if ($this->waiting === 0) {
            return;
        }
        $view->row(
            Button::to(Words::TICK_PAGE, self::ID, 'pa'),
            $this->ticked === [] ? null : Button::to(Words::TICK_NONE, self::ID, 'pn'),
        );
        if ($this->ticked !== []) {
            $view->row(Button::to(Sales::REJECT . ' رد ' . Fmt::number(count($this->ticked)) . ' رسید انتخاب‌شده', self::ID, 'dis')->danger());
        }
        $view->row(Button::to(PaymentsScreen::START_REVIEW, PaymentScreen::ID, 'nx', 0))
            ->row(Button::to(self::ALL, self::ID, 'all')->danger());
    }

    protected function action(Admin $admin, string $action, array $args): View
    {
        $ticked = self::tickedOf($admin);
        switch ($action) {
            case 't':
                $id = self::id($args);
                $ticked = in_array($id, $ticked, true) ? array_values(array_diff($ticked, [$id])) : [...$ticked, $id];
                $admin->remember(self::ID, ['ticked' => $ticked]);
                break;
            case 'pa':
                $rows = (array) ($admin->state(self::ID)['rows'] ?? []);
                $admin->remember(self::ID, ['ticked' => array_values(array_unique([...$ticked, ...array_map(intval(...), array_keys($rows))]))]);
                break;
            case 'pn':
                $admin->remember(self::ID, ['ticked' => []]);
                break;
            case 'dis':
                if ($ticked === []) {
                    break;
                }

                return Sales::choose(
                    $admin,
                    Fmt::number(count($ticked)) . ' رسید انتخاب‌شده رد شود؟',
                    'رسیدهای انتخاب‌شده رد می‌شوند. ' . self::DOES,
                    true,
                    Button::to(Sales::WITH_NOTE, self::ID, 'din')->about(...$ticked),
                    Button::to(Sales::WITHOUT_NOTE, self::ID, 'dig')->about(...$ticked),
                    Button::to(Words::CANCEL, self::ID),
                );
            case 'all':
                $waiting = (int) (Json::part($admin->api->get('/payments', ['status' => PaymentsScreen::REVIEW]), 'meta')['total'] ?? 0);
                if ($waiting === 0) {
                    $admin->notice('فعلا رسیدی منتظر بررسی نیست');

                    return $admin->open(PaymentsScreen::ID);
                }
                // Held to what had come by now: a receipt sent while the admin reads this is not rejected unseen.
                $shown = Carbon::now()->getTimestamp();

                return Sales::choose(
                    $admin,
                    'همه رسیدهای در انتظار رد شوند؟',
                    'همه ' . Fmt::number($waiting) . ' رسیدی که الان در انتظار بررسی هستند رد می‌شوند؛ رسیدی که از این لحظه برسد می‌ماند. ' . self::DOES,
                    true,
                    Button::to(Sales::WITH_NOTE, self::ID, 'aln', $shown),
                    Button::to(Sales::WITHOUT_NOTE, self::ID, 'alg', $shown),
                    Button::to(Words::CANCEL, PaymentsScreen::ID),
                );
            case 'dig':
                return $this->dismissTicked($admin, $args, '');
            case 'alg':
                return $this->dismissAll($admin, self::id($args), '');
            case 'din':
            case 'aln':
                return $admin->ask((new Prompt('دلیل رد برای مشتری', self::ID, $action, $action === 'aln' ? [self::id($args)] : $args, 'هر مشتری این متن را با خبر رد رسیدش می‌بیند.', Button::to(Words::CANCEL, self::ID)))
                    ->example('رسید تکراری بود')
                    ->limits(Sales::NOTE_LIMIT));
        }

        return $this->show($admin, []);
    }

    protected function typed(Admin $admin, string $action, array $args, Answer $answer): View
    {
        return match ($action) {
            'din' => $this->dismissTicked($admin, $args, $answer->text()),
            'aln' => $this->dismissAll($admin, self::id($args), $answer->text()),
            default => $this->show($admin, []),
        };
    }

    /**
     * @return list<int>
     */
    private static function tickedOf(Admin $admin): array
    {
        $ticked = $admin->state(self::ID)['ticked'] ?? [];

        return is_array($ticked) ? array_values(array_map(intval(...), array_filter($ticked, is_numeric(...)))) : [];
    }

    /**
     * The ticked receipts rejected with `$note`, a hundred a request — those the question counted (`$args`, its yes's),
     * or none.
     *
     * @param list<string> $args
     * @throws ApiRefusal
     */
    private function dismissTicked(Admin $admin, array $args, string $note): View
    {
        $ticked = self::tickedOf($admin);
        if (!$admin->stillAbout($args, ...$ticked)) {
            return $this->show($admin, []);
        }

        return $this->dismiss($admin, array_map(static fn(array $ids): array => ['ids' => $ids, 'note' => $note], array_chunk($ticked, self::MOST)));
    }

    /**
     * Every receipt that had come by `$shown` — the moment the confirmation was shown, in Unix seconds — rejected with
     * `$note`, round after round until none of them is left.
     *
     * @throws ApiRefusal
     */
    private function dismissAll(Admin $admin, int $shown, string $note): View
    {
        return $this->dismiss($admin, array_fill(0, self::ROUNDS_MOST, ['all' => true, 'until' => Carbon::createFromTimestamp($shown)->toIso8601String(), 'note' => $note]));
    }

    /**
     * The dismissals `$requests` sent one after another, said once over the payments list as it then stands, the ticks
     * gone: how many were rejected, how many had been decided meanwhile — and, refused after some went through, that the
     * rest were not, with why.
     *
     * @param list<array{ids?: list<int>, all?: true, until?: string, note: string}> $requests
     * @throws ApiRefusal Refused before any was rejected
     */
    private function dismiss(Admin $admin, array $requests): View
    {
        $dismissed = 0;
        $skipped = 0;
        $refused = null;
        foreach ($requests as $request) {
            try {
                $answer = $admin->api->post('/payments/dismiss', $request);
            } catch (ApiRefusal $refusal) {
                if ($dismissed === 0) {
                    throw $refusal;
                }
                $refused = $refusal->lines();

                break;
            }
            $dismissed += (int) ($answer['dismissed'] ?? 0);
            $skipped += (int) ($answer['skipped'] ?? 0);
            if (isset($request['all']) && ((int) ($answer['left'] ?? 0) === 0 || (int) ($answer['dismissed'] ?? 0) === 0)) {
                break;
            }
        }
        $said = ($dismissed > 0 ? Fmt::number($dismissed) . ' رسید رد شد' : 'رسیدی رد نشد')
            . ($skipped > 0 ? '؛ ' . Fmt::number($skipped) . ' رسید پیش‌تر تعیین تکلیف شده بود' : '');
        if ($refused !== null) {
            $admin->alert($said . '. بقیه رد نشدند: ' . $refused);
        } else {
            $admin->notice(($dismissed > 0 ? '✅ ' : '⚠️ ') . $said);
        }
        $admin->forget(self::ID);

        return $admin->open(PaymentsScreen::ID);
    }
}
