<?php

declare(strict_types=1);

namespace Tests\Unit\Rates;

use App\Core\Drivers\Registry;
use App\Modules\Rates\Contracts\RateSource;
use App\Modules\Rates\Drivers\RateHttp;
use App\Modules\Rates\DTO\RateQuote;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateSide;
use App\Modules\Rates\Exceptions\RateSourceException;
use GuzzleHttp\Psr7\Response;
use Tests\Support\FakeRates;
use Tests\TestCase;

/**
 * The rate sources read on their real answers (tests/Fixtures/rates, captured 2026-12-11, GRAM's markets 2026-12-29; tgju's built from its source
 * code): every quote out of a driver is Toman per unit — Nobitex's Rial divided by ten, tgju's Toman as it is, a price
 * in Tether or dollars crossed with the same answer's —, each side where the source gives it; what a source has no
 * price for ("-", a closed market, an item it marks stale, a unit it does not know, another asset) is no quote, and an
 * answer that is no price list is the source's failure, in the owner's words. Each is asked as every source is: short
 * timeouts, no redirect, the answer capped, a generic User-Agent.
 */
final class RateSourcesTest extends TestCase
{
    private FakeRates $sources;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app();
        $this->sources = $this->outgoingFake(FakeRates::class);
    }

    public function testWallexIsTomanWithEverySideOfItsBook(): void
    {
        $quotes = $this->quotes('wallex');

        self::assertSame(['last' => '296112', 'buy' => '296002', 'sell' => '296112', 'mid' => '296057', 'higher' => '296112', 'lower' => '296002'], $quotes['USDT']->prices, 'TMN is Toman: the strings padded to sixteen places read whole');
        self::assertSame('13868410175', $quotes['BTC']->price(RateSide::Last));
        self::assertSame('13886', $quotes['DOGE']->price(RateSide::Last));
        self::assertSame(['204473', '203851'], [$quotes['TON']->price(RateSide::Last), $quotes['TON']->price(RateSide::Buy)], 'GRAM, the name its coin has now');
        self::assertArrayNotHasKey('USD', $quotes, 'no money markets');
        self::assertSame(['GET https://api.wallex.ir/v1/markets'], $this->sources->calls(), 'one call for every market');
    }

    public function testATetherMarketIsCrossedWithTheSameAnswersTetherOnTheSameSide(): void
    {
        $quotes = $this->quotes('wallex', ['BTC' => 'BTCUSDT', 'TRX' => 'TRXUSDT']);

        self::assertSame('13834352640', $quotes['BTC']->price(RateSide::Last), '46,720 USDT × 296,112 Toman');
        self::assertSame('13816538634.36', $quotes['BTC']->price(RateSide::Buy), 'the bid times the bid');
        self::assertSame('13867857712.8', $quotes['BTC']->price(RateSide::Sell), 'the ask times the ask');
        self::assertSame('79805.14512', $quotes['TRX']->price(RateSide::Last));
        self::assertSame(Currency::USDT, $quotes['BTC']->via);

        // Without its own Tether market the answer has nothing to cross with: never another source's.
        $this->sources->edit('wallex', static function (array $json): array {
            unset($json['result']['symbols']['USDTTMN']);

            return $json;
        });
        self::assertArrayNotHasKey('BTC', $this->quotes('wallex', ['BTC' => 'BTCUSDT']));
    }

    public function testATetherPriceIsCrossedWithTheSourcesOwnTetherWhateverTheOwnerReadsTetherBy(): void
    {
        $this->sources->edit('wallex', static function (array $json): array {
            $json['result']['symbols']['USDTTMN2'] = $json['result']['symbols']['USDTTMN'];
            $json['result']['symbols']['USDTTMN2']['symbol'] = 'USDTTMN2';
            $json['result']['symbols']['USDTTMN2']['stats']['lastPrice'] = '300000';

            return $json;
        });
        $quotes = $this->quotes('wallex', ['USDT' => 'USDTTMN2', 'BTC' => 'BTCUSDT']);

        self::assertSame('300000', $quotes['USDT']->price(RateSide::Last), 'the owner reads Tether by another market');
        self::assertSame('13834352640', $quotes['BTC']->price(RateSide::Last), 'Bitcoin in Tether still crossed with USDTTMN\'s 296,112');
    }

    public function testAWallexMarketOfAnotherAssetOrUnitIsNoQuote(): void
    {
        $quotes = $this->quotes('wallex', ['BTC' => 'ETHTMN', 'ETH' => 'XLMTMN']);

        self::assertArrayNotHasKey('BTC', $quotes, 'ETHTMN is no Bitcoin market');
        self::assertArrayNotHasKey('ETH', $quotes);
        $this->sources->edit('wallex', static function (array $json): array {
            $json['result']['symbols']['LTCTMN']['quoteAsset'] = 'BTC';
            $json['result']['symbols']['USDCTMN']['stats']['lastPrice'] = '0';

            return $json;
        });
        $quotes = $this->quotes('wallex');
        self::assertArrayNotHasKey('LTC', $quotes, 'a unit it does not know');
        self::assertSame('296386.5', $quotes['USDC']->price(RateSide::Last), 'a last price of zero is none: its middle stands in');
    }

    public function testWallexSayingItFailedOrAnsweringNoListIsItsFailure(): void
    {
        $this->sources->edit('wallex', static fn(array $json): array => ['success' => false, 'message' => 'Service unavailable', 'result' => []]);
        self::assertSame('منبع والکس خطا داد (HTTP 200): ⁨Service unavailable⁩', $this->failure('wallex'));

        $this->sources->answer('wallex', new Response(200, [], '<html>maintenance</html>'));
        self::assertSame('منبع والکس خطا داد (HTTP 200).', $this->failure('wallex'));

        $this->sources->answer('wallex', new Response(200, [], (string) json_encode(['success' => true, 'result' => ['symbols' => []]])));
        self::assertSame('جواب منبع والکس فهرست قیمت نبود.', $this->failure('wallex'));

        $this->sources->down('wallex');
        self::assertSame('منبع والکس جواب نداد.', $this->failure('wallex'));
    }

    public function testNobitexRialIsDividedByTenToToman(): void
    {
        $quotes = $this->quotes('nobitex');

        self::assertSame(['last' => '295480', 'buy' => '295480', 'sell' => '295699', 'mid' => '295589.5', 'higher' => '295699', 'lower' => '295480'], $quotes['USDT']->prices, 'bestBuy the bid, bestSell the ask, each a tenth');
        self::assertSame('13809260132', $quotes['BTC']->price(RateSide::Last));
        self::assertSame('13865.1', $quotes['DOGE']->price(RateSide::Last), 'a tenth of a Toman kept');
        self::assertSame('205029', $quotes['TON']->price(RateSide::Last), 'GRAM, the name its coin has now');
        self::assertSame(['GET https://apiv2.nobitex.ir/market/stats?dstCurrency=rls'], $this->sources->calls(), 'one call while no symbol is in Tether');
    }

    public function testANobitexTetherMarketTakesASecondCallAndIsCrossedWithItsRialTether(): void
    {
        $quotes = $this->quotes('nobitex', ['BTC' => 'btc-usdt', 'ETH' => 'eth-usdt']);

        self::assertSame('13826058792.8', $quotes['BTC']->price(RateSide::Last), '46,791.86 USDT × 295,480 Toman');
        self::assertSame('426968600', $quotes['ETH']->price(RateSide::Last));
        self::assertSame(['GET https://apiv2.nobitex.ir/market/stats?dstCurrency=rls', 'GET https://apiv2.nobitex.ir/market/stats?dstCurrency=usdt'], $this->sources->calls());
    }

    public function testAClosedNobitexMarketIsNoQuote(): void
    {
        $this->sources->edit('nobitex:rls', static function (array $json): array {
            $json['stats']['btc-rls']['isClosed'] = true;
            unset($json['stats']['eth-rls']['isClosed']);

            return $json;
        });
        $quotes = $this->quotes('nobitex');

        self::assertArrayNotHasKey('BTC', $quotes);
        self::assertArrayNotHasKey('ETH', $quotes, 'one that does not say it is open is not taken as open');
        self::assertArrayHasKey('USDT', $quotes);
    }

    public function testNobitexFailingWithHttp200AndAskingToWaitAreItsFailures(): void
    {
        $this->sources->edit('nobitex:rls', static fn(): array => ['status' => 'failed', 'code' => 'InvalidSymbol', 'message' => 'نماد نامعتبر']);
        self::assertSame('منبع نوبیتکس خطا داد (HTTP 200): ⁨نماد نامعتبر⁩', $this->failure('nobitex'), 'status failed on a 200');

        $this->sources->answer('nobitex:rls', new Response(429, [], (string) json_encode(['status' => 'failed', 'code' => 'TooManyRequests', 'backOff' => 30])));
        $limited = $this->exception('nobitex');
        self::assertSame(30, $limited->retryAfter, 'its backOff');
        self::assertSame('منبع نوبیتکس فعلا درخواست بیشتری نمی‌پذیرد؛ ۳۰ ثانیه دیگر دوباره پرسیده می‌شود.', $limited->getMessage());

        $this->sources->answer('nobitex:rls', new Response(429, ['Retry-After' => '90'], ''));
        self::assertSame(90, $this->exception('nobitex')->retryAfter, 'else Retry-After');
    }

    public function testTgjuTomanItemsAreTomanAndDollarItemsAreCrossedWithItsTether(): void
    {
        $quotes = $this->quotes('tgju', ['ETH' => 'crypto-ethereum', 'LTC' => 'crypto-bitcoin'], ['base_url' => FakeRates::TGJU]);

        self::assertSame('290850', $quotes['USD']->price(RateSide::Last), 'unit «تومان»: Toman already');
        self::assertSame('5662.5', $quotes['TRY']->price(RateSide::Sell), 'a JSON number with a fraction; one price on every side');
        self::assertSame('13831000000', $quotes['BTC']->price(RateSide::Last), 'a number past a 32-bit integer');
        self::assertSame(['427249728', Currency::USDT], [$quotes['ETH']->price(RateSide::Last), $quotes['ETH']->via], 'unit «دلار»: 1,445.12 × Tether, 295,650 — never the cash dollar (290,850), another market');
        self::assertEquals(new \DateTimeImmutable('2026-12-11T16:29:40.000Z'), $quotes['USD']->sourceTime);

        parse_str($this->sources->request(0)->getUri()->getQuery(), $query);
        self::assertSame('crypto-tether-toman,crypto-ethereum,crypto-bitcoin,price_dollar_rl,price_eur,price_gbp,price_aed,price_try,crypto-bitcoin-toman', $query['symbols'], 'its Tether first, then every symbol as given, once');
        self::assertSame('https://prices.example.com/api/prices', (string) $this->sources->request(0)->getUri()->withQuery(''));
    }

    public function testATgjuTimeIsReadInUtcAndOnePastWhatIsKeptIsNone(): void
    {
        $this->sources->edit('tgju', static function (array $json): array {
            $json['data']['price_dollar_rl']['updatedAt'] = '2026-12-11T11:29:40-05:00';
            $json['data']['price_eur']['updatedAt'] = '2040-01-01T00:00:00Z';

            return $json;
        });
        $quotes = $this->quotes('tgju', [], ['base_url' => FakeRates::TGJU]);

        self::assertSame('2026-12-11T16:29:40+00:00', $quotes['USD']->sourceTime?->format(DATE_ATOM));
        self::assertNull($quotes['EUR']->sourceTime, 'past 2038: no time a database keeps');
        self::assertSame('313500', $quotes['EUR']->price(RateSide::Last), 'the price itself stands');
    }

    public function testTgjusTetherIsAlwaysItsOwnItemWhateverTheOwnerReadsTheDollarOrTetherBy(): void
    {
        $this->sources->edit('tgju', static function (array $json): array {
            $json['data']['crypto-tether'] = ['value' => 1.0003, 'unit' => 'دلار', 'stale' => false, 'suspicious' => false, 'error' => null, 'updatedAt' => '2026-12-11T16:29:55.000Z'];

            return $json;
        });
        $quotes = $this->quotes('tgju', ['USD' => 'price_eur', 'USDT' => 'crypto-tether', 'BTC' => 'crypto-bitcoin'], ['base_url' => FakeRates::TGJU]);

        self::assertSame('13827698325', $quotes['BTC']->price(RateSide::Last), '46,770.5 × crypto-tether-toman\'s 295,650: the dollar read by the euro\'s item changes nothing');
        self::assertArrayNotHasKey('USDT', $quotes, 'Tether in dollars is no Toman price of it');
    }

    public function testATgjuItemItMarksOrOfAnotherUnitIsNoQuote(): void
    {
        $this->sources->edit('tgju', static function (array $json): array {
            $json['data']['price_eur']['stale'] = true;
            $json['data']['price_gbp']['suspicious'] = true;
            $json['data']['price_aed']['error'] = 'scrape failed';

            return $json;
        });
        $quotes = $this->quotes('tgju', ['TRY' => 'gold_index', 'USDT' => 'price_cny'], ['base_url' => FakeRates::TGJU]);

        self::assertSame(['USD', 'BTC'], array_keys($quotes), 'stale, suspicious, in error, a unit «واحد», an item the server marks stale: none');

        // A dollar item while Tether is no Toman price: nothing to cross with.
        $this->sources->edit('tgju', static function (array $json): array {
            $json['data']['crypto-tether-toman']['unit'] = 'ریال';

            return $json;
        });
        $quotes = $this->quotes('tgju', ['BTC' => 'crypto-bitcoin'], ['base_url' => FakeRates::TGJU]);
        self::assertArrayNotHasKey('BTC', $quotes);
        self::assertArrayNotHasKey('USDT', $quotes, 'a unit it does not know');
        self::assertSame(['USD', 'TRY'], array_keys($quotes));
    }

    public function testATgjuServerInDemoModeOrSayingItFailedGivesNothing(): void
    {
        $this->sources->edit('tgju', static fn(array $json): array => ['demoMode' => true] + $json);
        self::assertSame('سرور tgju در حالت نمایشی (DEMO_MODE) است و قیمت‌هایش ساختگی است؛ حالت نمایشی را در آن خاموش کنید.', $this->failure('tgju', ['base_url' => FakeRates::TGJU]));

        $this->sources->answer('tgju', new Response(400, [], (string) json_encode(['success' => false, 'error' => 'No valid symbols requested'])));
        self::assertSame('منبع tgju خطا داد (HTTP 400): ⁨No valid symbols requested⁩', $this->failure('tgju', ['base_url' => FakeRates::TGJU]));

        self::assertSame('آدرس سرور منبع tgju وارد نشده است.', $this->failure('tgju', ['base_url' => '']));
        self::assertSame(2, count($this->sources->calls()), 'no address: nothing asked');
    }

    public function testSarfeCryptoIsTomanAndItsMoneyIsReadByValueAlone(): void
    {
        $quotes = $this->quotes('sarfe');

        self::assertSame('295699', $quotes['USDT']->price(RateSide::Last));
        self::assertSame('13820.9', $quotes['DOGE']->price(RateSide::Last));
        self::assertSame(['mid' => '290600', 'higher' => '290700', 'lower' => '290500'], $quotes['USD']->prices, 'usd1 and usd2 named by value, not by a guess');
        self::assertSame('290600', $quotes['USD']->price(RateSide::Last), 'no last price: their middle');
        self::assertSame('290600', $quotes['USD']->price(RateSide::Sell), 'no sell side either');
        self::assertSame('5665', $quotes['TRY']->price(RateSide::Mid));
        self::assertSame('290500', $this->quotes('sarfe', ['USD' => 'usd2'])['USD']->price(RateSide::Last), 'one of them alone');
    }

    public function testASarfeTetherPriceIsCrossedAndAKeyOfAnotherCurrencyIsNoQuote(): void
    {
        $quotes = $this->quotes('sarfe', ['BTC' => 'BTC/USDT', 'USD' => 'ounce', 'EUR' => 'usd', 'GBP' => 'gol18', 'ETH' => 'BTC/IRT']);

        self::assertSame('13828245455.4', $quotes['BTC']->price(RateSide::Last), '46,764.6 USDT × 295,699');
        foreach (['USD', 'EUR', 'GBP', 'ETH'] as $code) {
            self::assertArrayNotHasKey($code, $quotes, "{$code}: the ounce in dollars, another currency's money, gold, another coin");
        }

        $this->sources->edit('sarfe', static fn(array $json): array => array_values($json));
        self::assertSame('جواب منبع Sarfe فهرست قیمت نبود.', $this->failure('sarfe'));
    }

    public function testTheThreeTetherQuotesAgreeWithinOnePercent(): void
    {
        $tether = [
            'wallex' => $this->quotes('wallex')['USDT']->price(RateSide::Last),
            'nobitex' => $this->quotes('nobitex')['USDT']->price(RateSide::Last),
            'sarfe' => $this->quotes('sarfe')['USDT']->price(RateSide::Last),
        ];
        $prices = array_map(strval(...), $tether);
        usort($prices, static fn(string $a, string $b): int => bccomp($a, $b, 8));

        self::assertSame(['295480', '295699', '296112'], $prices);
        self::assertSame(-1, bccomp(bcdiv(bcmul(bcsub(end($prices), $prices[0], 8), '100', 8), $prices[0], 8), '1', 8), 'Toman per Tether from three sources, each read in its own unit: within 1%');
        self::assertSame(-1, bccomp(bcdiv(bcmul(bcsub($tether['wallex'], $this->quotes('tgju', [], ['base_url' => FakeRates::TGJU])['USDT']->price(RateSide::Last) ?? '0', 8), '100', 8), '296112', 8), '1', 8), 'and tgju\'s');
    }

    public function testEverySourceIsAskedWithShortTimeoutsNoRedirectACapAndAGenericAgent(): void
    {
        $this->quotes('wallex');
        $this->quotes('nobitex');
        $this->quotes('sarfe');
        $this->quotes('tgju', [], ['base_url' => FakeRates::TGJU]);

        self::assertCount(4, $this->sources->calls());
        foreach (range(0, 3) as $call) {
            $options = $this->sources->options($call);
            self::assertSame([false, 5.0, 10.0, false], [$options['allow_redirects'], $options['connect_timeout'], $options['timeout'], $options['decode_content']], 'the cap counts the bytes that came: never unpacked');
            self::assertIsCallable($options['progress'] ?? null, 'the answer capped as it comes');
            self::assertSame(RateHttp::USER_AGENT, $this->sources->request($call)->getHeaderLine('User-Agent'), 'no shop, no AmoBot');
        }
    }

    public function testAnAnswerPastTheCapIsNeverRead(): void
    {
        $this->sources->answer('sarfe', new Response(200, ['Content-Length' => (string) (RateHttp::ANSWER_MOST + 1)], str_repeat(' ', RateHttp::ANSWER_MOST + 1)));

        self::assertSame('جواب منبع Sarfe بیش از ۱ مگابایت بود و خوانده نشد.', $this->failure('sarfe'));
    }

    public function testManualReadsNothing(): void
    {
        $manual = $this->source('manual');

        self::assertSame([], $manual->symbols());
        self::assertSame([], $manual->quotes([], ['USD' => 'x']));
        self::assertTrue($manual->describe()->traits['manual']);
        self::assertSame([], $this->sources->calls());
    }

    public function testAnAnswerThatPricedNothingAskedIsTheSourcesFailure(): void
    {
        $cases = [
            'wallex' => static function (array $json): array {
                foreach ($json['result']['symbols'] as $symbol => $market) {
                    $json['result']['symbols'][$symbol]['stats'] = array_map(static fn(): string => '-', $market['stats']);
                }

                return $json;
            },
            'nobitex:rls' => static function (array $json): array {
                foreach ($json['stats'] as $symbol => $market) {
                    $json['stats'][$symbol]['isClosed'] = true;
                }

                return $json;
            },
            'sarfe' => static fn(array $json): array => ['data' => $json],
            'tgju' => static function (array $json): array {
                foreach ($json['data'] as $id => $item) {
                    $json['data'][$id]['stale'] = true;
                }

                return $json;
            },
        ];
        foreach ($cases as $answer => $change) {
            $this->sources->edit($answer, $change);
            $key = explode(':', $answer)[0];
            $name = ['wallex' => 'والکس', 'nobitex' => 'نوبیتکس', 'sarfe' => 'Sarfe', 'tgju' => 'tgju'][$key];
            self::assertSame("منبع {$name} برای هیچ‌یک از نمادهای خواسته‌شده قیمتی نداد.", $this->failure($key, $key === 'tgju' ? ['base_url' => FakeRates::TGJU] : []), $answer);
        }
        self::assertSame([], $this->source('sarfe')->quotes([], []), 'nothing asked: nothing to price, no failure');
    }

    /** Toncoin was renamed Gram: the exchanges price the new name — the old one's markets are dead —, Sarfe the old one still. */
    public function testTonsCoinIsReadByTheNameEachSourceListsItBy(): void
    {
        self::assertSame(['GRAMTMN', 'gram-rls', 'TON/IRT'], array_map(fn(string $source): string => $this->source($source)->symbols()['TON'], ['wallex', 'nobitex', 'sarfe']));
        self::assertSame('228871', $this->quotes('sarfe')['TON']->price(RateSide::Last));
        self::assertSame('204317.28', $this->quotes('wallex', ['TON' => 'GRAMUSDT'])['TON']->price(RateSide::Last), '0.69 USDT × 296,112 Toman');
        self::assertSame('202994.76', $this->quotes('nobitex', ['TON' => 'gram-usdt'])['TON']->price(RateSide::Last), '0.687 USDT × 295,480 Toman');
        self::assertArrayNotHasKey('TON', $this->quotes('wallex', ['TON' => 'TONTMN', 'BTC' => 'BTCTMN']));

        // Sarfe on the new name too, one day: the owner's symbol is all there is to change.
        $this->sources->edit('sarfe', static fn(array $json): array => ['GRAM/IRT' => $json['TON/IRT'], 'GRAM/USDT' => $json['TON/USDT']] + array_diff_key($json, ['TON/IRT' => true, 'TON/USDT' => true]));
        self::assertSame('228871', $this->quotes('sarfe', ['TON' => 'GRAM/IRT'])['TON']->price(RateSide::Last));
        self::assertSame('228871.026', $this->quotes('sarfe', ['TON' => 'GRAM/USDT'])['TON']->price(RateSide::Last));
        self::assertArrayNotHasKey('BTC', $this->quotes('sarfe', ['BTC' => 'GRAM/IRT']), 'another coin\'s');
    }

    public function testNobitexsTetherCallFailingCostsOnlyItsTetherMarkets(): void
    {
        $this->sources->answer('nobitex:usdt', new Response(429, [], (string) json_encode(['status' => 'failed', 'backOff' => 30])));

        $quotes = $this->quotes('nobitex', ['BTC' => 'btc-usdt']);

        self::assertArrayNotHasKey('BTC', $quotes, 'its Tether market not read');
        self::assertSame(['USDT', 'USDC', 'ETH', 'TRX', 'TON', 'LTC', 'DOGE'], array_keys($quotes), 'the Rial ones stand');
    }

    public function testAPriceThatRoundsToNothingIsNone(): void
    {
        $tiny = RateQuote::single(Currency::DOGE, 'x', '0.00000004');

        self::assertSame([], $tiny->fromRial()->prices, 'a tenth of it, at eight places, is nothing');
        self::assertNull($tiny->fromRial()->price(RateSide::Last));
        self::assertSame([], $tiny->crossed(RateQuote::single(Currency::USDT, 'y', '0.1'))->prices);
        self::assertSame(['last' => '0.00000001'], RateQuote::single(Currency::DOGE, 'x', '0.0000001')->fromRial()->prices, 'one that does not stays');
    }

    /** A price crossed with an older Tether is as old as that Tether: its age, which stops a sale, is never made younger. */
    public function testACrossedPriceIsAsOldAsTheOlderOfTheTwo(): void
    {
        [$older, $newer] = [new \DateTimeImmutable('2026-12-10 08:00:00 UTC'), new \DateTimeImmutable('2026-12-11 08:00:00 UTC')];
        $price = static fn(?\DateTimeImmutable $at): RateQuote => RateQuote::single(Currency::BTC, 'x', '2', $at);
        $tether = static fn(?\DateTimeImmutable $at): RateQuote => RateQuote::single(Currency::USDT, 'y', '3', $at);

        self::assertSame([$older, $older, $older, $older, null], [
            $price($older)->crossed($tether($newer))->sourceTime,
            $price($newer)->crossed($tether($older))->sourceTime,
            $price($older)->crossed($tether(null))->sourceTime,
            $price(null)->crossed($tether($older))->sourceTime,
            $price(null)->crossed($tether(null))->sourceTime,
        ]);
        self::assertSame($older, $price($older)->fromRial()->sourceTime);
    }

    public function testAPriceIsKeptToTheRatesPlacesAndNoneIsPastWhatARateMayBe(): void
    {
        self::assertSame(['last' => '296112.12345679'], RateQuote::single(Currency::USDT, 'x', '296112.123456789012345678901234567')->prices, 'eight decimals: it fits the column it is kept in');
        self::assertSame(['last' => '9999999999999'], RateQuote::single(Currency::BTC, 'x', '9999999999999')->prices);
        self::assertSame([], RateQuote::single(Currency::BTC, 'x', '10000000000000')->prices, 'fourteen whole digits');
        self::assertSame([], RateQuote::single(Currency::BTC, 'x', '65000000')->crossed(RateQuote::single(Currency::USDT, 'y', '296112'))->prices, 'nor crossed past it');
    }

    public function testAWaitIsReadInSecondsWhateverItsForm(): void
    {
        self::assertSame([3600, 3600, 3600, 31, 31, 1, 60, 60, 45], [
            RateHttp::wait(7200), RateHttp::wait(7200.0), RateHttp::wait('7200'), RateHttp::wait('30.5'), RateHttp::wait(30.5),
            RateHttp::wait(-5), RateHttp::wait('Wed, 21 Oct 2015 07:28:00 GMT'), RateHttp::wait(INF), RateHttp::wait(' 45 '),
        ]);
    }

    public function testTheSidesSayWhoseOfferEachIs(): void
    {
        self::assertStringContainsString('خریداران', RateSide::Buy->label());
        self::assertStringContainsString('فروشندگان', RateSide::Sell->label());
        self::assertCount(count(RateSide::cases()), array_unique(array_map(static fn(RateSide $side): string => $side->label(), RateSide::cases())));
    }

    /**
     * A source's quotes on its default symbols with `$overrides`, by currency code.
     *
     * @param array<string, string> $overrides
     * @param array<string, mixed> $values
     * @return array<string, RateQuote>
     */
    private function quotes(string $key, array $overrides = [], array $values = []): array
    {
        $source = $this->source($key);
        $quotes = [];
        foreach ($source->quotes($values, $overrides + $source->symbols()) as $quote) {
            $quotes[$quote->currency->value] = $quote;
        }

        return $quotes;
    }

    /** @param array<string, mixed> $values */
    private function failure(string $key, array $values = []): string
    {
        return $this->exception($key, $values)->getMessage();
    }

    /** @param array<string, mixed> $values */
    private function exception(string $key, array $values = []): RateSourceException
    {
        try {
            $this->quotes($key, [], $values);
        } catch (RateSourceException $e) {
            return $e;
        }

        self::fail("{$key} gave prices");
    }

    private function source(string $key): RateSource
    {
        $drivers = $this->app()->container()->get('rates.drivers');
        assert($drivers instanceof Registry);
        $source = $drivers->get($key);
        assert($source instanceof RateSource);

        return $source;
    }
}
