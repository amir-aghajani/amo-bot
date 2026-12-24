<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Support;

use App\Modules\Support\Enums\TicketStatus;
use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerRowsScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\ListScreen;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words as UiWords;
use App\Support\Text;

/**
 * «🎧 پشتیبانی» (the panel's tickets screen): the support tickets by the panel's tabs — those waiting on an answer
 * first —, the latest activity first, searched by number, customer or subject, each a row «chip #number · subject ·
 * customer» opening its own screen (TicketScreen) to read and answer it. One customer's alone are on their page
 * (CustomerTicketsScreen).
 */
final class TicketsScreen extends ListScreen
{
    public const ID = 'tk';

    public const TITLE = Icons::SUPPORT . ' پشتیبانی';

    /** A ticket's state in its row's chip, the queue first. */
    public const MARK = ['open' => '🟡', 'answered' => '💬', 'closed' => '✅'];

    /** @return array<string, string> A ticket's states as chips, by the API's value: the panel's tabs before «همه» */
    public static function statuses(): array
    {
        return UiWords::chips(self::MARK, static fn(string $status): string => TicketStatus::from($status)->label());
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
        return [UiWords::ROOT];
    }

    protected function endpoint(): string
    {
        return '/tickets';
    }

    protected function key(): string
    {
        return 'tickets';
    }

    protected function filters(): array
    {
        return ['status' => [...self::statuses(), self::ANY => 'همه']];
    }

    protected function noun(): string
    {
        return 'تیکت';
    }

    protected function searchHint(): string
    {
        return 'شماره تیکت (مثل #۱۲)، مشتری یا موضوع';
    }

    protected function empty(): string
    {
        return $this->tab() === 'open' ? UiWords::NOTHING_WAITING : 'تیکتی پیدا نشد.';
    }

    protected function summary(array $meta): array
    {
        $open = (int) ($meta['open'] ?? 0);

        // Beside another tab, how many wait: the queue's own tab says it in its count.
        return $this->tab() !== 'open' && $open > 0 ? ['🟡 ' . Fmt::number($open) . ' تیکت در انتظار پاسخ شماست.'] : [];
    }

    protected function extra(View $view, Admin $admin): void
    {
        $view->help('تیکت‌هایی که مشتری‌ها از ربات، وب‌سایت یا مینی‌اپ باز کرده‌اند؛ تیکتی که تازه‌ترین پیام را دارد بالاتر است. مشتری از پاسخی که اینجا می‌دهید خبردار می‌شود.');
    }

    protected function item(array $row): Button
    {
        $customer = Json::object($row, 'customer');
        $status = (string) ($row['status'] ?? '');

        return Button::to(
            (self::MARK[$status] ?? '•') . ' ' . Fmt::id(is_int($row['id'] ?? null) ? $row['id'] : null) . ' · ' . Text::isolated(Fmt::cut((string) ($row['subject'] ?? ''), 24)) . ' · ' . Customer::name($customer),
            TicketScreen::ID,
            Nav::SHOW,
            (int) ($row['id'] ?? 0),
            // Opened afresh from this list: its way back is the list (CustomerRowsScreen::opened()).
            CustomerRowsScreen::FROM . self::ID,
        );
    }

    /** The tab in force. */
    private function tab(): string
    {
        return $this->filterValue($this->here?->state(self::ID) ?? [], 'status');
    }
}
