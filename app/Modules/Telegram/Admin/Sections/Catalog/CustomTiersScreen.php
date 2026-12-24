<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Catalog;

use App\Modules\Catalog\Forms\TierPrices;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\Settings\BotGroupSource;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Input;
use App\Support\Persian;

/**
 * One quantity's price tiers of «سرویس دلخواه» (the settings card's «قیمت هر گیگابایت» / «قیمت هر روز» rows): each
 * tier from how many units up and its price a unit — every unit at the rate of the tier the quantity falls into. A tier
 * added (one with the same start replaced), every tier typed anew a line each, or one taken off, asked first; each change
 * saved through the bot settings' route at once, the panel's checks answering it. The prices are in the builder's «ارز
 * قیمت» (`custom_currency`): Toman whole, or another currency at its decimals — kept as decimal text, never rounded.
 *
 * Actions: `add` (quantity: asks), `all` (quantity: asks), `del` (quantity, from: asks), `gone` (quantity, from).
 */
final class CustomTiersScreen extends BaseScreen
{
    public const ID = 'cst';

    public function __construct(private readonly BotSettingsScreen $settings) {}

    public function allows(AdminSeat $seat): bool
    {
        return CustomServicesScreen::opens($seat);
    }

    public function show(Admin $admin, array $args): View
    {
        $quantity = self::quantity($args);
        $words = CustomPricing::QUANTITIES[$quantity];
        $settings = BotGroupSource::settings($admin);
        $currency = CustomPricing::currency($settings);
        $tiers = CustomPricing::tiers($settings, $quantity);
        $view = View::make($words['title'] . ': ' . $words['unitPrice'], ...CatalogFmt::under(Fmt::bare(CustomServicesScreen::TITLE)))
            ->total(count($tiers), 'پله')
            ->lines(...CustomPricing::tierLines($tiers, $quantity, $currency));
        if (count($tiers) < TierPrices::MOST) {
            $view->row(Button::to(Words::add('پله'), self::ID, 'add', $quantity)->success());
        }
        $view->row(Button::to(Words::edit('همه پله‌ها با هم'), self::ID, 'all', $quantity));
        foreach ($tiers as $tier) {
            $view->row(Button::to(Words::DELETE . ' پله از ' . Persian::number($tier['from']) . ' ' . $words['unit'], self::ID, 'del', $quantity, $tier['from'])->danger());
        }
        $view->help(Fmt::e($words['about'] . " هر پله: از چند {$words['unit']} به بالا، هر {$words['unit']} چند " . $currency->title() . ". همه {$words['unit']}‌ها با قیمت پله‌ای حساب می‌شوند که عدد مشتری در آن است؛ حداکثر " . Persian::number(TierPrices::MOST) . ' پله.'
            . ($currency->isBase() ? '' : ' قیمت‌ها به ' . $currency->title() . '، ارز قیمت سرویس دلخواه، است و قیمت سرویس ساخته‌شده با «نرخ فعلی» آن به تومان حساب می‌شود.')));

        return CustomServicesScreen::backTo($view, CustomServicesScreen::opener($admin, self::ID, $args[1] ?? null));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $quantity = self::quantity($args);
        $unit = CustomPricing::QUANTITIES[$quantity]['unit'];
        switch ($action) {
            case 'add':
                $currency = CustomPricing::currency(BotGroupSource::settings($admin));

                return $admin->ask((new Prompt('پله تازه', self::ID, 'add', [$quantity, $currency->value], Fmt::e("دو عدد بنویسید: از چند {$unit} به بالا، و قیمت هر {$unit} " . Currencies::howTyped($currency) . '. اگر پله‌ای با همین شروع باشد، پله تازه جای آن را می‌گیرد.'), Button::to(Words::CANCEL, self::ID, Nav::SHOW, $quantity)))
                    ->example($currency->isBase() ? '۵۰ ۲۵۰۰' : '50 ' . Currencies::example($currency)));
            case 'all':
                $settings = BotGroupSource::settings($admin);
                $currency = CustomPricing::currency($settings);
                $current = implode("\n", array_map(static fn(array $tier): string => $tier['from'] . ' ' . Currencies::typedBack($tier['price'], $currency), CustomPricing::tiers($settings, $quantity)));

                return $admin->ask((new Prompt(
                    'همه پله‌ها',
                    self::ID,
                    'all',
                    [$quantity, $currency->value],
                    Fmt::e("هر پله در یک خط: از چند {$unit}، و قیمت هر {$unit} " . Currencies::howTyped($currency) . '. همه پله‌های فعلی جای خود را به این‌ها می‌دهند.'),
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $quantity),
                ))->current($current === '' ? null : $current)->example($currency->isBase() ? "۱ ۳۰۰۰\n۵۰ ۲۵۰۰" : '1 ' . Currencies::example($currency) . "\n50 " . Currencies::example($currency))->limits('حداکثر ' . Persian::number(TierPrices::MOST) . ' پله'));
            case 'del':
                $from = self::id($args, 1);

                return $admin->confirm(
                    'این پله حذف شود؟',
                    Button::to(Words::yes('حذف شود', CatalogFmt::emoji(Words::DELETE)), self::ID, 'gone', $quantity, $from),
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $quantity),
                    Fmt::e('پله «از ' . Persian::number($from) . " {$unit}» از پله‌های قیمت برداشته می‌شود و قیمت سرویس‌های تازه بدون آن حساب می‌شود."),
                    danger: true,
                );
            case 'gone':
                $from = self::id($args, 1);
                $settings = BotGroupSource::settings($admin);
                $kept = CustomPricing::tiers($settings, $quantity);
                $tiers = array_values(array_filter($kept, static fn(array $tier): bool => $tier['from'] !== $from));
                if (count($tiers) === count($kept)) {
                    // Gone already (a second tap, the panel meanwhile): nothing saved, nothing said done.
                    $admin->notice('این پله دیگر نیست.');
                    break;
                }
                $this->save($admin, $settings, $quantity, $tiers);
                $admin->notice('🗑 پله حذف شد');
                break;
        }

        return $this->show($admin, [$quantity]);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $quantity = self::quantity($args);
        $settings = BotGroupSource::settings($admin);
        $currency = CustomPricing::currency($settings);
        // Asked in a currency (the question's second argument): an answer after the tiers' currency changed is read in
        // no other — a number typed in Toman never kept as Tether.
        $asked = isset($args[1]) ? Currency::tryFrom($args[1]) : null;
        if ($asked !== null && $asked !== $currency) {
            $admin->alert('ارز قیمت سرویس دلخواه همین حالا ' . $currency->title() . ' شد و پاسخ به ' . $asked->title() . ' ذخیره نشد؛ پله را دوباره، به ' . $currency->title() . '، بنویسید.');

            return $this->show($admin, [$quantity]);
        }
        if ($action === 'add') {
            $tier = self::tier($answer->text(), $currency);
            $tiers = array_values(array_filter(CustomPricing::tiers($settings, $quantity), static fn(array $kept): bool => $kept['from'] !== $tier['from']));
            $this->save($admin, $settings, $quantity, [...$tiers, $tier]);
            $admin->notice('✅ پله ذخیره شد');
        } elseif ($action === 'all') {
            $tiers = [];
            foreach (preg_split('/\R/u', $answer->text()) ?: [] as $line) {
                if (trim($line) !== '') {
                    $tiers[] = self::tier($line, $currency);
                }
            }
            $this->save($admin, $settings, $quantity, $tiers);
            $admin->notice('✅ پله‌ها ذخیره شدند');
        }

        return $this->show($admin, [$quantity]);
    }

    /**
     * «✏️ پله‌های حجم» · «✏️ پله‌های مدت»: a button to each quantity's tiers, whose way back is `$opener` (the page or the
     * settings card the row is on: CustomServicesScreen::opener()).
     *
     * @return list<Button>
     */
    public static function buttons(string $opener): array
    {
        return array_map(static fn(string $quantity): Button => Button::to(Words::edit('پله‌های ' . Fmt::bare(CustomPricing::QUANTITIES[$quantity]['title'])), self::ID, Nav::SHOW, $quantity, $opener), array_keys(CustomPricing::QUANTITIES));
    }

    /**
     * The quantity's tiers saved, the group's other fields as they are — every price as kept, never rounded.
     *
     * @param array<string, mixed> $settings
     * @param list<array{from: int, price: string}> $tiers
     */
    private function save(Admin $admin, array $settings, string $quantity, array $tiers): void
    {
        usort($tiers, static fn(array $a, array $b): int => $a['from'] <=> $b['from']);
        $sent = array_map(static fn(array $tier): array => ['from' => $tier['from'], 'price' => $tier['price']], $tiers);
        (new BotGroupSource('custom_services', $this->settings))->save($admin, $settings, "custom_{$quantity}_tiers", $sent);
    }

    /**
     * A tier typed: its start, a whole number, then its price a unit in the tiers' currency (`$currency`) — whole Toman
     * («۲۵ هزار تومان» too), or another currency at most its decimals —, whatever words stand between («از ۵۰: ۲٬۵۰۰»). A
     * number that is not one («۱٬۵»), or a word after the price that is not its currency's, is refused.
     *
     * @return array{from: int, price: string}
     * @throws ApiRefusal
     */
    private static function tier(string $line, Currency $currency): array
    {
        $typed = preg_match('/^[^0-9]*([0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)(?![.,]?[0-9])[^0-9]*(.*)$/uD', Input::numberOf($line), $match) === 1;
        $from = $typed ? Input::wholeOf($match[1]) : null;
        $price = $typed ? Currencies::price($match[2], $currency) : null;
        if ($from === null || $price === null) {
            throw new ApiRefusal(422, 'هر پله دو عدد است: شروعش و قیمت هر واحد ' . Currencies::howTyped($currency) . '؛ مثل «' . ($currency->isBase() ? '۵۰ ۲۵۰۰' : '50 ' . Currencies::example($currency)) . '».');
        }

        return ['from' => $from, 'price' => $price];
    }

    /** @param list<string> $args */
    private static function quantity(array $args): string
    {
        return isset(CustomPricing::QUANTITIES[$args[0] ?? '']) ? (string) $args[0] : 'traffic';
    }
}
