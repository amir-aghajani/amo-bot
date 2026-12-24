<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts;

use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\ListScreen;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * «🎁 هدیه همراه خرید» (the panel's page of it): the shop's offers of gifts, newest first — a list the panel answers whole
 * —, each a button with its state's chip, its name and what it gives in short, opening its own screen (GiftOfferScreen);
 * «➕ ساخت هدیه» (GiftOfferForm), the report (GiftReportScreen), the gifts given (GivenGiftsScreen) and the panel's ⓘ,
 * folded. With none made yet, the panel's ready starts: each opens the form filled in, nothing saved until the admin saves.
 */
final class GiftOffersScreen extends ListScreen
{
    public const ID = 'go';

    public const TITLE = Icons::PURCHASE_GIFTS . ' ' . Marketing::PURCHASE_GIFTS;

    public const ADD = '➕ ساخت هدیه';

    /** The program in a paragraph: the panel's ⓘ. */
    private const PROGRAM = 'مشتری هدیه را پیش از پرداخت می‌بیند و همان را می‌گیرد؛ تغییر یا حذف یک هدیه، سفارش‌های ثبت‌شده را عوض نمی‌کند. زمان، حجم و کاربر اضافه همراه خود سرویس می‌آید و بقیه بلافاصله بعد از تحویل. اگر چند هدیه به یک سفارش برسد، همه داده می‌شوند.' . "\n\n"
        . 'هدیه‌ای که به آن پلن یا سرور نمی‌خورد — مثلا حجم روی پلن نامحدود — به مشتری نشان داده نمی‌شود. با بازپرداخت سفارش، هدیه‌هایش هم پس گرفته می‌شود، مگر آنچه دیگر برگشتنی نیست، مثل کدی که استفاده شده.';

    /** Whether the shop has no offer at all, as summary() found it for the page it draws (empty(), extra(), its chips). */
    private bool $none = false;

    /** The screen lives as long as the bot does: what the page drawn before — another shop's, maybe — found is let go. */
    public function act(Admin $admin, string $action, array $args): View
    {
        $this->none = false;

        return parent::act($admin, $action, $args);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $this->none = false;

        return parent::input($admin, $action, $args, $answer);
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
        return Marketing::PATH;
    }

    protected function endpoint(): string
    {
        return Gifts::ENDPOINT;
    }

    protected function key(): string
    {
        return 'offers';
    }

    protected function filters(): array
    {
        return $this->none ? [] : ['state' => [self::ANY => 'همه'] + Marketing::states()];
    }

    protected function searchable(): bool
    {
        return !$this->none;
    }

    protected function searchHint(): string
    {
        return 'نام هدیه';
    }

    protected function noun(): string
    {
        return 'هدیه';
    }

    protected function summary(array $meta): array
    {
        $state = $this->here?->state(self::ID) ?? [];
        // Asked with every chip there is: filterValue() reads filters().
        $this->none = false;
        $this->none = (int) ($meta['total'] ?? 0) === 0 && (string) ($state['search'] ?? '') === '' && $this->filterValue($state, 'state') === self::ANY;

        return [];
    }

    protected function empty(): string
    {
        return $this->none
            ? 'هنوز هدیه‌ای نساخته‌اید. با خرید یا تمدید پلن‌هایی که انتخاب می‌کنید، زمان، حجم یا کاربر اضافه، شارژ کیف پول، سرویس رایگان یا کد تخفیف هدیه بدهید. از یکی از این‌ها شروع کنید؛ تا نسازید چیزی فعال نمی‌شود.'
            : Words::NOTHING_FOUND;
    }

    protected function parent(): string
    {
        return Marketing::MENU;
    }

    protected function item(array $row): Button
    {
        // A long name (up to 64) cut, so what it gives stays on its button.
        return Button::to(Marketing::mark($row['state'] ?? null) . ' ' . Fmt::name((string) ($row['name'] ?? ''), 22) . ' · ' . Gifts::short($row), GiftOfferScreen::ID, 'show', (int) ($row['id'] ?? 0));
    }

    protected function extra(View $view, Admin $admin): void
    {
        if ($this->none) {
            foreach (GiftOfferForm::starts($admin) as $n => [$title, $about]) {
                $view->line()->line('<b>' . Fmt::e($title) . '</b>')->line(Fmt::e($about))
                    ->row(Button::to('✨ ' . $title, GiftOfferForm::ID, 'start', $n));
            }
        }
        $view->row(Button::to(self::ADD, GiftOfferForm::ID, 'new')->success())
            ->row(Button::to(GiftReportScreen::TITLE, GiftReportScreen::ID), Button::to(GivenGiftsScreen::TITLE, GivenGiftsScreen::ID, 'all'))
            ->help(Fmt::e(self::PROGRAM));
    }
}
