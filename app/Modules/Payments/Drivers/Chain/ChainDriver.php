<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Core\Forms\Fields\Choice;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\Ruled;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\FieldSpec;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\ExchangeRates;
use App\Support\Persian;

/**
 * What the driver of every Network does alike with a method's settings: the wallet's address (`address`), held to the
 * network's own form, the coin it takes (`coin`; one a method), its currency, its line on the list and its gateway.
 *
 * The driver brings: key() and describe(), whose form has addressField() and, for more than one coin, coinField(); a
 * constant COINS, the coins it takes, the default first; the properties `$book`, the ChainBook, and `$container`: the
 * exchange rates are asked of it as a rate is needed, since they are made of the scheduler, whose reports are made of the
 * gateways; and network(), its Network made with the settings that are its own — called with none for the form's own
 * checks, so its constructor neither throws nor calls anything.
 */
trait ChainDriver
{
    /** The first note of each driver's: only the spelling of an address is checked, and what is sent to a wrong one is gone. */
    private const TRY_FIRST = 'پیش از اینکه این روش را به مشتری‌ها نشان دهید، خودتان یک پرداخت کوچک انجام دهید و ببینید پول به کیف پول شما می‌رسد و سفارش تحویل می‌شود. فروشگاه فقط درست نوشته شدن آدرس را بررسی می‌کند و نمی‌داند کیف پول مال شماست یا نه؛ پولی که به آدرس اشتباه فرستاده شود برنمی‌گردد';

    /** A note of each driver's: what is reserved and spent is known within one installation alone. */
    private const ONE_SHOP = 'این آدرس را فقط در همین فروشگاه وارد کنید (فروشگاه نماینده‌های خودتان اشکالی ندارد). اگر همین آدرس در فروشگاه یا ربات دیگری که جدا نصب شده هم باشد، ممکن است یک واریز در هر دو تایید شود و برای یک پول دو سفارش تحویل شود. بهتر است آن را برای کار دیگری هم استفاده نکنید';

    /** The coin and the wallet's address, its middle left out. */
    public function summary(array $settings): ?string
    {
        $address = self::text($settings, 'address');
        $short = strlen($address) > 16 ? substr($address, 0, 6) . '…' . substr($address, -6) : $address;

        return $address === '' ? null : "\u{2068}{$this->currency($settings)->unit()} · {$short}\u{2069}";
    }

    /** The coin the method takes: its payments are asked in it. */
    public function currency(array $settings): Currency
    {
        $coin = Currency::tryFrom(self::text($settings, 'coin'));

        return in_array($coin, self::COINS, true) ? $coin : self::COINS[0];
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new ChainGateway(
            $this->network($settings),
            $this->currency($settings),
            self::text($settings, 'address'),
            $this->book,
            fn(Currency $coin): ?string => $this->container->get(ExchangeRates::class)->trustedRate($coin),
        );
    }

    /** @param array<string, mixed> $settings */
    abstract private function network(array $settings): Network;

    /**
     * The wallet's address, kept in the network's one form.
     *
     * @return Field<string>
     */
    private function addressField(string $mismatch, FieldSpec $spec): Field
    {
        $network = $this->network([]);

        return new Ruled(
            new Text('address', 'address', '', label: 'آدرس کیف پول', max: 128, required: true, normalize: static fn(string $typed): string => $network->address($typed) ?? $typed, spec: $spec),
            static fn(array $values): ?string => is_string($values['address'] ?? null) && $network->address($values['address']) === null ? $mismatch : null,
        );
    }

    /**
     * A note of each driver's, after timesNote(): what money sent once the payment's time was over must be worth to settle
     * by itself (ChainGateway::FELL_MOST_PERCENT), at a rate the shop trusts (ExchangeRates::trustedRate()).
     */
    private static function lateNote(): string
    {
        return sprintf(
            'واریزی که بیشتر از %s دقیقه پس از پایان مهلت فرستاده شود فقط وقتی خودکار تایید می‌شود که ارزش آن به نرخ آن لحظه در «نرخ ارز» هنوز به اندازه مبلغ پرداخت باشد (تا %s درصد کمتر هم پذیرفته می‌شود). اگر ارز در این مدت ارزان شده باشد، نرخ آن در دسترس نباشد یا نرخ پایین‌تری برای آن در «نرخ ارز» نگه داشته شده باشد، پرداخت برای بررسی شما نگه داشته می‌شود',
            Persian::digits((string) ChainGateway::LATE_MINUTES),
            Persian::digits((string) ChainGateway::FELL_MOST_PERCENT),
        );
    }

    /**
     * A note of each driver's: how long a payment has, until when money that comes late is found by itself, and what is done
     * after. `$own`: what the payment keeps meanwhile («مبلغ»).
     */
    private static function timesNote(string $own): string
    {
        return sprintf(
            'مهلت هر پرداخت %s دقیقه است و %s آن تا دو روز بعد برای پرداخت دیگری به کار نمی‌رود. فروشگاه تا پایان همین دو روز خودش دنبال واریز می‌گردد: اگر سفارش هنوز باز باشد تحویل می‌شود، وگرنه پول به کیف پول مشتری در فروشگاه اضافه می‌شود. واریزی که پس از آن دو روز برسد برای این پرداخت پیدا نمی‌شود. اگر مبلغ آن تا آن روز به پرداخت دیگری داده شده باشد، ممکن است همان پرداخت با آن تایید شود؛ وگرنه مشتری یا خود شما هش تراکنش را روی همین پرداخت ثبت می‌کنید و پرداخت برای بررسی شما نگه داشته می‌شود',
            Persian::digits((string) ChainGateway::PAGE_MINUTES),
            $own,
        );
    }

    /**
     * The coins it takes, the first one the default.
     *
     * @param array<string, string> $labels By the coin's code, in COINS' order
     */
    private static function coinField(array $labels, string $hint): Choice
    {
        $coins = array_map(static fn(Currency $coin): string => $coin->value, self::COINS);

        return new Choice('coin', 'coin', $coins[0], $coins, 'ارز این روش را از فهرست انتخاب کنید.', new FieldSpec('ارز', hint: $hint, options: $labels));
    }

    /** @param array<string, mixed> $settings */
    private static function text(array $settings, string $field): string
    {
        return is_string($settings[$field] ?? null) ? $settings[$field] : '';
    }
}
