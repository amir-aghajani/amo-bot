<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Exceptions\ValidationException;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Drivers\Stars\StarsDriver;
use App\Modules\Payments\Drivers\Stars\StarsGateway;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;

/**
 * The Telegram Stars driver: described as an online gateway with one setting, what a Star is counted as in dollars, refused
 * out of its bounds and read as its default when kept so; its rate that setting at the shop's dollar, none while that is not
 * usable; and what its gateway shows of a payment.
 */
final class StarsDriverTest extends DatabaseTestCase
{
    public function testItIsAnOnlineGatewayWithOneSetting(): void
    {
        $about = $this->driver()->describe();

        self::assertSame(['stars', GatewayKind::Online->value, false], [$about->key, $about->traits[GatewayDriver::KIND], $about->traits[GatewayDriver::BUILTIN]]);
        self::assertSame(['star_usd' => '0.013'], array_column($about->form->describe(), 'default', 'name'));
        self::assertSame(Currency::XTR, $this->driver()->currency([]));
        self::assertStringContainsString('BotFather', $about->notes[0], 'nothing to set up there');
        self::assertDoesNotMatchRegularExpression('/[\x{064B}-\x{065F}\x{06C0}]/u', $about->description . implode('', $about->notes), 'plain Persian');
    }

    /** @return iterable<string, array{mixed, string|null}> What is typed, and what is kept (null: refused) */
    public static function values(): iterable
    {
        yield 'as Telegram says it' => ['0.013', '0.013'];
        yield 'Persian digits' => ['۰٫۰۱۵', '0.015'];
        yield 'the least' => ['0.001', '0.001'];
        yield 'the most' => ['0.1', '0.1'];
        yield 'a point too few' => ['13', null];
        yield 'a zero too few' => ['0.13', null];
        yield 'nothing' => ['0', null];
        yield 'too small' => ['0.0009', null];
        yield 'blank' => ['', null];
        yield 'words' => ['سیزده', null];
        yield 'below zero' => ['-0.013', null];
    }

    #[DataProvider('values')]
    public function testAStarsValueIsRefusedOutOfItsBounds(mixed $typed, ?string $kept): void
    {
        $form = $this->driver()->describe()->form;
        try {
            self::assertSame(['star_usd' => $kept], $form->check(['star_usd' => $typed], static fn(): mixed => null));
        } catch (ValidationException $e) {
            self::assertNull($kept, json_encode($e->errors(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            self::assertSame(['star_usd'], array_keys($e->errors()));
        }
    }

    public function testItsRateIsAStarsDollarsAtTheShopsDollarAndNoneWithoutIt(): void
    {
        self::assertNull($this->driver()->ownRate(['star_usd' => '0.013']), 'the dollar is off');

        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '98765.5']]]);

        self::assertSame('1283.9515', $this->driver()->ownRate(['star_usd' => '0.013']));
        self::assertSame('1283.9515', $this->driver()->ownRate(['star_usd' => '13']), 'one its form refuses reads as Telegram\'s own');
        self::assertSame('هر ستاره ۰٫۰۱۳ دلار به نرخ «نرخ ارز»', $this->driver()->summary(['star_usd' => '0.013']));
    }

    public function testItsGatewayShowsThePageKeptAndSettlesWithThePaymentsReference(): void
    {
        $gateway = $this->driver()->gateway([]);
        self::assertInstanceOf(StarsGateway::class, $gateway);
        $payment = (new Payment())->forceFill(['amount' => '50000.00', 'link' => 'https://t.me/$abc', 'link_expires_at' => now()->addHour(), 'reference' => 'stx1']);

        self::assertSame(['https://t.me/$abc', '50000.00'], [$gateway->initiate($payment)->link?->url, $gateway->initiate($payment)->link?->amount]);
        self::assertSame('stx1', $gateway->settle($payment)->reference);
        self::assertNull($gateway->initiate((new Payment())->forceFill(['amount' => '1.00']))->link, 'never opened');
    }

    private function driver(): StarsDriver
    {
        return $this->service(StarsDriver::class);
    }
}
