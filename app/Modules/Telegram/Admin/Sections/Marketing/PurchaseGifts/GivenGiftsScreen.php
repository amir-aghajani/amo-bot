<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts;

use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerRowsScreen;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Sections\Sales\OrderScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\ListScreen;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * «🧾 هدیه‌های سفارش‌ها» (the panel's list under the report): each gift an order was promised, newest first, by how it
 * stands — «🆘 نیازمند رسیدگی» are those given up on, that support may give again —, narrowed to an offer (from its
 * screen) and a kind, and searched by an order or its customer; each said with its order, what became of it and when, and a
 * button to that order, where it is given again.
 *
 * Actions: ListScreen's; `all` (opened with nothing narrowing it), `o` (offer), `st` (status), `k` (the kinds), `kp` (kind).
 */
final class GivenGiftsScreen extends ListScreen
{
    public const ID = 'gog';

    public const TITLE = '🧾 هدیه‌های سفارش‌ها';

    /** How each stands, by the API's `status` (GIVEN_FILTERS), as a chip. */
    private const MARKS = ['given' => '✅', 'due' => '🕒', self::FAILED => '🆘', 'void' => '❌', 'taken_back' => '↩️', 'promised' => '⏳'];

    /** The chip of what support has to give itself: no status of its own (GiftReport::FAILED). */
    private const FAILED = 'failed';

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
        return Marketing::in(Marketing::PURCHASE_GIFTS);
    }

    protected function endpoint(): string
    {
        return Gifts::ENDPOINT . '/given';
    }

    protected function key(): string
    {
        return 'gifts';
    }

    protected function filters(): array
    {
        return ['status' => [self::ANY => 'همه', ...array_combine(array_keys(self::MARKS), array_map(self::chip(...), array_keys(self::MARKS)))]];
    }

    protected function fixed(): array
    {
        $offer = (int) ($this->kept('offer') ?? 0);
        $kind = $this->kept('kind');

        return [...($offer > 0 ? ['offer' => $offer] : []), ...(is_string($kind) && $kind !== '' ? ['kind' => $kind] : [])];
    }

    protected function searchHint(): string
    {
        return 'شماره سفارش یا مشتری';
    }

    protected function noun(): string
    {
        return 'هدیه';
    }

    protected function summary(array $meta): array
    {
        return ['<i>همه زمان‌ها؛ بازه گزارش روی این لیست اثری ندارد.</i>'];
    }

    protected function told(array $rows): array
    {
        return array_map(static function (array $row): string {
            $gift = Json::part($row, 'gift');
            $reason = Json::text($gift, 'reason');

            return '• ' . Fmt::e(Fmt::cut(self::words($gift))) . ' · سفارش ' . Fmt::id((int) (Json::part($row, 'order')['id'] ?? 0)) . "\n"
                . Fmt::e(self::standing($gift) . ($reason === null ? '' : ': ' . $reason)) . ' · ' . Fmt::date(Json::text($gift, 'given_at') ?? Json::text($row, 'created_at'), true);
        }, $rows);
    }

    protected function empty(): string
    {
        return $this->fixed() === [] && $this->kept('search') === null && $this->filterValue($this->here?->state(self::ID) ?? [], 'status') === self::ANY ? 'هنوز سفارشی هدیه نداشته است. هر هدیه‌ای که همراه یک سفارش بیاید، با مشتری و نتیجه‌اش اینجا دیده می‌شود.' : Words::NOTHING_FOUND;
    }

    protected function narrowedBy(): array
    {
        $kind = GiftKind::tryFrom((string) $this->kept('kind'));
        $offer = $this->kept('offer') === null ? null : (string) $this->kept('name');

        return [...($offer === null ? [] : ['«' . Fmt::cut($offer, 30) . '»']), ...($kind === null ? [] : [$kind->label()])];
    }

    protected function tools(Admin $admin): array
    {
        return [
            Button::to('🎛 نوع هدیه', self::ID, 'k'),
            $this->fixed() === [] ? null : Button::to('✖️ همه هدیه‌ها', self::ID, 'all'),
        ];
    }

    protected function parent(): string
    {
        return GiftOffersScreen::ID;
    }

    protected function item(array $row): Button
    {
        $gift = Json::part($row, 'gift');

        return Button::to(self::mark($gift) . ' ' . self::words($gift) . ' · ' . Marketing::customer($row['customer'] ?? null), OrderScreen::ID, 'show', (int) (Json::part($row, 'order')['id'] ?? 0), CustomerRowsScreen::FROM . self::ID);
    }

    protected function action(Admin $admin, string $action, array $args): View
    {
        $open = ['page' => 1, 'search' => '', 'f' => [], 'offer' => null, 'name' => null, 'kind' => null];
        switch ($action) {
            case 'all':
                $admin->remember(self::ID, $open);
                break;
            case 'st':
                $admin->remember(self::ID, [...$open, 'f' => isset(self::MARKS[$args[0] ?? '']) ? ['status' => $args[0]] : []]);
                break;
            case 'o':
                $offer = Gifts::offer($admin, self::id($args));
                $admin->remember(self::ID, $offer === null ? $open : [...$open, 'offer' => (int) $offer['id'], 'name' => (string) ($offer['name'] ?? '')]);
                break;
            case 'k':
                return $this->kinds($admin);
            case 'kp':
                $admin->remember(self::ID, ['page' => 1, 'kind' => GiftKind::tryFrom($args[0] ?? '')?->value]);
                break;
        }

        return $this->show($admin, []);
    }

    /** The kinds to narrow it to, the one in force marked. */
    private function kinds(Admin $admin): View
    {
        $current = $this->kept('kind');
        $view = View::make('کدام هدیه‌ها؟', ...Marketing::in(Marketing::PURCHASE_GIFTS), ...[Fmt::bare(self::TITLE)])->transient()
            ->row(Button::to(($current === null ? Words::PICKED : '') . 'همه', self::ID, 'kp', self::ANY));
        $buttons = [];
        foreach (GiftKind::cases() as $kind) {
            $buttons[] = Button::to(($current === $kind->value ? Words::PICKED : '') . $kind->label(), self::ID, 'kp', $kind->value);
        }

        return $view->grid(2, ...$buttons)->row(Button::to(Words::CANCEL, self::ID));
    }

    /**
     * How an order's gift stands, as a chip: one given up on, that support may give again, marked apart from one that was
     * never to be given.
     *
     * @param array<string, mixed> $gift
     */
    public static function standing(array $gift): string
    {
        $status = (string) ($gift['status'] ?? '');

        return $status === OrderGiftStatus::Void->value && Json::on($gift, 'retry')
            ? self::MARKS[self::FAILED] . ' ' . OrderGiftStatus::Void->label()
            : self::chip($status);
    }

    /** A chip of the list, marked and in words. */
    private static function chip(string $status): string
    {
        return (self::MARKS[$status] ?? '') . ' ' . ($status === self::FAILED ? 'نیازمند رسیدگی' : OrderGiftStatus::tryFrom($status)?->label() ?? $status);
    }

    /**
     * How an order's gift stands, as its chip's mark — an order's screen marks its own the same.
     *
     * @param array<string, mixed> $gift As the API answers it
     */
    public static function mark(array $gift): string
    {
        return explode(' ', self::standing($gift))[0];
    }

    /**
     * An order's gift in words; a box not drawn yet says what it is.
     *
     * @param array<string, mixed> $gift
     */
    public static function words(array $gift): string
    {
        $words = (string) ($gift['words'] ?? '');

        return $words !== '' ? $words : 'جعبه شانس';
    }

    /** What the list keeps in its state under `$key`; null for none. */
    private function kept(string $key): int|string|null
    {
        $value = $this->here?->state(self::ID)[$key] ?? null;

        return is_int($value) || (is_string($value) && $value !== '') ? $value : null;
    }
}
