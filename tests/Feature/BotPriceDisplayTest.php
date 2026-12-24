<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\ForAdmins;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Handlers\AgencyHandler;
use App\Modules\Telegram\Handlers\BroadcastHandler;
use App\Modules\Telegram\Handlers\CustomEmojiHandler;
use App\Modules\Telegram\Handlers\DiscountCodeHandler;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Handlers\TypedAmounts;
use App\Modules\Telegram\Handlers\WalletTransferHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\TextCatalog;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Telegram\Update\Dispatcher;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Prices\PriceStyle;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;

/**
 * «نمایش قیمت» in the bot: what a customer reads is in the shop's styles — the buttons' on a plan's or an amount's button,
 * the messages' everywhere else, a refusal worded deep in the shop's services too —, but a sum to pay exactly (the card
 * transfer's) stays full Toman; an amount typed is read in the unit the messages show, and the money it moves is
 * confirmed in full Toman beside it. The bot texts' samples the panel previews follow the same styles. The shop's
 * management in the bot stays outside the customer's style.
 */
final class BotPriceDisplayTest extends BotTestCase
{
    private const SARA = 7070;
    private const AGENT = 5252;

    private Server $server;
    private Plan $plan;
    private User $ali;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-14 12:00:00');
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(on: $this->server);
        $this->ali = $this->wallet($this->customer(), '100000');
        $this->card = $this->cardMethod();
    }

    public function testThePlanButtonsTheDetailsAndTheCheckoutTakeTheirStylesButTheSumToTransferStaysExact(): void
    {
        $this->styles(messages: 'main', buttons: 'custom');

        $this->send($this->tap(MainMenu::PLANS));
        self::assertSame(self::text(BotText::PlanButton, [
            'plan' => $this->plan->name,
            'traffic' => Messages::traffic($this->plan->trafficBytes()),
            'duration' => Messages::duration($this->plan->duration_hours),
            'price' => '۱۲۰ ت',
        ]), $this->inlineKeyboard(0)[0][0]['text'], 'the buttons: Toman, three zeros dropped');

        $this->send($this->tap(PurchaseHandler::planCallback($this->plan->id)));
        self::assertStringContainsString('۱٬۲۰۰٬۰۰۰ ریال', $this->said()[0], 'the messages: in Rial');
        self::assertStringNotContainsString(Money::UNIT, $this->said()[0]);

        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        self::assertSame([self::text(BotText::Checkout, ['plan' => $this->plan->name, 'server' => $this->server->name, 'amount' => '۱٬۲۰۰٬۰۰۰ ریال'])], $this->said());

        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->card)));
        self::assertSame([$this->cardInstructions('120000')], $this->said(), 'the sum to transfer exactly: full Toman, its Rial digits beside it');
    }

    public function testATopUpIsReadInTheUnitShownAndConfirmedInFullToman(): void
    {
        $this->styles(messages: 'custom', buttons: 'main');

        $this->send($this->tap(TopUpHandler::START));
        self::assertSame([self::text(BotText::TopupPick, ['min' => '۱۰ ت'])], $this->said());
        $presets = $this->inlineKeyboard(0)[0];
        self::assertSame([TopUpHandler::checkoutCallback(100000), TopUpHandler::checkoutCallback(50000)], array_column($presets, 'callback_data'), 'the amount in Toman, as ever');
        self::assertSame(['۱۰۰ ت', '۵۰ ت'], array_column($presets, 'text'), 'labelled in the messages\' style, the one a typed amount is read in — not the buttons\'');

        $this->send($this->tap(CallbackData::build(TopUpHandler::CALLBACK, 'custom')));
        self::assertSame([self::text(BotText::TopupAsk, ['min' => '۱۰ ت'])], $this->said());

        $this->send($this->message('۵'));
        self::assertSame([self::text(BotText::TopupInvalid, ['min' => '۱۰ ت'])], $this->said(), '5,000 Toman: below the minimum');

        $this->send($this->message('۸۸۰'));
        self::assertSame([self::text(BotText::TopupCheckout, ['amount' => '۸۸۰ ت (۸۸۰٬۰۰۰ تومان)'])], $this->said(), 'read as the unit shown, confirmed in full Toman');
        self::assertSame([CallbackData::build(TopUpHandler::checkoutCallback(880000), $this->card->id), TopUpHandler::START], $this->callbacks(0), '880,000 Toman to pay');

        $this->send($this->tap(TopUpHandler::START));
        $this->send($this->message('۸۸۰ هزار تومان'));
        self::assertSame([CallbackData::build(TopUpHandler::checkoutCallback(880000), $this->card->id), TopUpHandler::START], $this->callbacks(0), 'a scale and a word of Toman count absolutely');
    }

    public function testAnAmountTypedInFullInAThreeZeroShopIsConfirmedInFullTomanBeforeAnythingIsOrdered(): void
    {
        $this->styles(messages: 'custom', buttons: 'main');
        $orders = Order::query()->count();
        $payments = Payment::query()->count();

        $this->send($this->tap(TopUpHandler::START));
        $this->send($this->message('200000'));
        self::assertStringStartsWith(self::text(BotText::TopupCheckout, ['amount' => '۲۰۰٬۰۰۰ ت (۲۰۰٬۰۰۰٬۰۰۰ تومان)']), $this->said()[0], 'read in the unit shown — thousands —, the 200 million it would charge said in full');
        self::assertContains(TopUpHandler::START, $this->callbacks(0), 'a way back before any way to pay is tapped');
        self::assertSame([$orders, $payments], [Order::query()->count(), Payment::query()->count()], 'nothing ordered, nothing to pay yet');

        $this->send($this->tap(TopUpHandler::START));
        $this->send($this->message('۲۰۰٬۰۰۰ تومان'));
        self::assertSame([self::text(BotText::TopupCheckout, ['amount' => '۲۰۰ ت (۲۰۰٬۰۰۰ تومان)'])], $this->said(), 'a word of Toman that is not the unit counts absolutely');
        self::assertContains(CallbackData::build(TopUpHandler::checkoutCallback(200000), $this->card->id), $this->callbacks(0));
    }

    public function testAnAmountOfRialThatIsNoWholeTomanIsRefusedSayingWhy(): void
    {
        $this->styles(messages: 'main', buttons: 'main');
        $refusal = self::text(BotText::TopupInvalid, ['min' => '۱۰۰٬۰۰۰ ریال']);

        $this->send($this->tap(CallbackData::build(TopUpHandler::CALLBACK, 'custom')));
        $this->send($this->message('۸۸۰۰۰۵'));
        self::assertSame([$refusal . "\n" . TypedAmounts::NOT_WHOLE_TOMAN], $this->said(), '880,005 Rial: 88,000.5 Toman');
        $this->send($this->message('۸۸۰۰۰۵ ریال'));
        self::assertSame([$refusal . "\n" . TypedAmounts::NOT_WHOLE_TOMAN], $this->said(), 'with the unit too');
        $this->send($this->message('سلام'));
        self::assertSame([$refusal], $this->said(), 'no amount at all: the refusal alone');
        $this->send($this->message('۵۰۰۰۰'));
        self::assertSame([$refusal], $this->said(), 'whole Toman under the least: the refusal alone');
        $this->send($this->message('۸۸۰۰۰۰'));
        self::assertSame([self::text(BotText::TopupCheckout, ['amount' => '۸۸۰٬۰۰۰ ریال (۸۸٬۰۰۰ تومان)'])], $this->said());

        // Rial with a zero dropped shows whole Toman or more: never said there.
        $this->botSettings('prices', ['price_custom_currency' => 'rial', 'price_custom_zeros' => 1, 'price_custom_unit' => 'تومان', 'price_bot_messages' => 'custom']);
        $this->send($this->tap(CallbackData::build(TopUpHandler::CALLBACK, 'custom')));
        $this->send($this->message('۸۸۰۰۰٫۵'));
        self::assertSame([self::text(BotText::TopupInvalid, ['min' => '۱۰٬۰۰۰ تومان'])], $this->said());
    }

    public function testATransferIsReadInTheUnitShownAndConfirmedInFullToman(): void
    {
        $this->styles(messages: 'custom', buttons: 'main');
        $this->walletTransfersOn();
        $sara = $this->customer(['telegram_id' => self::SARA, 'first_name' => 'Sara', 'last_name' => 'Ahmadi', 'username' => 'sara']);
        $name = "Sara Ahmadi (\u{200E}@sara)";

        $this->send($this->tap(WalletTransferHandler::PREFIX));
        self::assertSame([self::text(BotText::WalletSendAsk, ['min' => '۱۰ ت', 'sendable' => '۱۰۰ ت'])], $this->said());

        $this->send($this->message((string) self::SARA));
        self::assertSame([self::text(BotText::WalletSendAmount, ['name' => $name, 'min' => '۱۰ ت', 'sendable' => '۱۰۰ ت', 'balance' => '۱۰۰ ت'])], $this->said());

        $this->send($this->message('۲۰۰'));
        self::assertSame([self::text(BotText::WalletSendAmountInvalid, ['min' => '۱۰ ت', 'sendable' => '۱۰۰ ت'])], $this->said(), '200,000 Toman: more than the wallet holds');

        $this->send($this->message('۳۰'));
        self::assertSame([self::text(BotText::WalletSendConfirm, ['amount' => '۳۰ ت (۳۰٬۰۰۰ تومان)', 'name' => $name, 'balance' => '۷۰ ت'])], $this->said());
        $yes = WalletTransferHandler::PREFIX . $sara->id . ':30000';
        self::assertContains($yes, $this->callbacks(0));

        $this->send($this->tap($yes));
        self::assertSame(['70000.00', '30000.00'], [$this->ali->balance(), $sara->balance()]);
        $edit = (int) array_search('editMessageText', $this->calls(), true);
        self::assertSame(self::text(BotText::WalletSendDone, ['amount' => '۳۰ ت', 'name' => $name, 'balance' => '۷۰ ت']), $this->params($edit)['text']);
    }

    public function testTheWalletTheReferralsAndTheShortfallFollowTheMessageStyle(): void
    {
        $this->styles(messages: 'custom', buttons: 'main');
        $this->service(WalletService::class)->credit($this->ali, 50000, 'هدیه');

        $this->send($this->tap(MainMenu::WALLET));
        self::assertStringStartsWith(self::text(BotText::WalletBalance, ['balance' => '۱۵۰ ت']), $this->said()[0]);
        self::assertStringContainsString(self::text(BotText::WalletHistoryCredit, ['amount' => '۵۰ ت', 'entry' => 'هدیه', 'when' => Persian::date(now())]), $this->said()[0]);

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->referralProgram(overrides: ['referral_start_referrer' => 20_000, 'referral_start_invitee' => 10_000]);
        $this->send($this->tap(MainMenu::AFFILIATES));
        self::assertStringContainsString(self::text(BotText::ReferralTermsGiftBoth, ['trigger' => 'با اولین خرید', 'you' => '۲۰ ت', 'friend' => '۱۰ ت']), $this->said()[0]);
        self::assertStringNotContainsString(Money::UNIT, $this->said()[0], 'what they earned too');

        $dear = $this->plan(['price' => '250000.00'], $this->server);
        $this->send($this->tap($this->checkoutOf($dear, $this->server)));
        $this->send($this->tap($this->payButton($dear, $this->server, $this->walletMethod())));
        self::assertSame([self::text(BotText::PayInsufficient, ['balance' => '۱۵۰ ت', 'amount' => '۲۵۰ ت', 'missing' => '۱۰۰ ت'])], $this->said());
    }

    /** @return iterable<string, array{array<string, mixed>, array<int, string>}> A style, and each wallet's balance as it shows it */
    public static function balancesInAStyle(): iterable
    {
        $custom = static fn(string $currency, int $zeros, string $unit): array => ['price_custom_currency' => $currency, 'price_custom_zeros' => $zeros, 'price_custom_unit' => $unit, 'price_bot_messages' => 'custom'];

        yield 'full Toman' => [$custom('toman', 0, 'تومان'), ['0' => '۰ تومان', '1' => '۱ تومان', '999' => '۹۹۹ تومان', '999999999999' => '۹۹۹٬۹۹۹٬۹۹۹٬۹۹۹ تومان', '-1' => '۱ تومان بدهی', '-20500' => '۲۰٬۵۰۰ تومان بدهی']];
        yield 'Toman, three zeros dropped' => [$custom('toman', 3, 'ت'), ['0' => '۰ ت', '1' => '۰٫۰۰۱ ت', '999' => '۰٫۹۹۹ ت', '999999999999' => '۹۹۹٬۹۹۹٬۹۹۹٫۹۹۹ ت', '-1' => '۰٫۰۰۱ ت بدهی', '-20500' => '۲۰٫۵ ت بدهی']];
        yield 'Rial' => [$custom('rial', 0, 'ریال'), ['0' => '۰ ریال', '1' => '۱۰ ریال', '999' => '۹٬۹۹۰ ریال', '999999999999' => '۹٬۹۹۹٬۹۹۹٬۹۹۹٬۹۹۰ ریال', '-1' => '۱۰ ریال بدهی', '-20500' => '۲۰۵٬۰۰۰ ریال بدهی']];
        yield 'the number alone' => [$custom('toman', 0, ''), ['0' => '۰', '1' => '۱', '999' => '۹۹۹', '999999999999' => '۹۹۹٬۹۹۹٬۹۹۹٬۹۹۹', '-1' => '۱ بدهی', '-20500' => '۲۰٬۵۰۰ بدهی']];
        yield 'a Latin unit' => [$custom('toman', 3, 'KT'), ['0' => "\u{2068}۰ KT\u{2069}", '1' => "\u{2068}۰٫۰۰۱ KT\u{2069}", '999' => "\u{2068}۰٫۹۹۹ KT\u{2069}", '999999999999' => "\u{2068}۹۹۹٬۹۹۹٬۹۹۹٫۹۹۹ KT\u{2069}", '-1' => "\u{2068}۰٫۰۰۱ KT\u{2069} بدهی", '-20500' => "\u{2068}۲۰٫۵ KT\u{2069} بدهی"]];
    }

    /**
     * Nothing, one Toman, less than the zeros dropped, the most a wallet may come to, and a debt — each to its last Toman.
     *
     * @param array<string, mixed> $style
     * @param array<int, string> $shown By the balance in Toman
     */
    #[DataProvider('balancesInAStyle')]
    public function testABalanceAtEitherEndIsShownToItsLastToman(array $style, array $shown): void
    {
        $this->botSettings('prices', $style);

        foreach ($shown as $balance => $words) {
            $this->wallet($this->ali, (string) $balance);
            $this->send($this->tap(MainMenu::WALLET));
            self::assertStringStartsWith(self::text(BotText::WalletBalance, ['balance' => $words]), $this->said()[0], (string) $balance);
        }
    }

    public function testAPlanOfOneTomanIsPricedChargedAndItsShortfallSaidToTheToman(): void
    {
        $this->withoutQr();
        $this->styles(messages: 'custom', buttons: 'main');
        $cheap = $this->plan(['name' => 'آزمایشی', 'price' => '1.00'], $this->server);
        $pay = $this->payButton($cheap, $this->server, $this->walletMethod());

        $this->send($this->tap(MainMenu::PLANS));
        self::assertStringContainsString('۱۰ ریال', $this->inlineKeyboard(0)[1][0]['text']);

        $this->wallet($this->ali, '0');
        $this->send($this->tap($this->checkoutOf($cheap, $this->server)));
        self::assertSame([self::text(BotText::Checkout, ['plan' => 'آزمایشی', 'server' => $this->server->name, 'amount' => '۰٫۰۰۱ ت'])], $this->said(), 'never «۰ ت»: it is not free');
        $this->send($this->tap($pay));
        self::assertSame([self::text(BotText::PayInsufficient, ['balance' => '۰ ت', 'amount' => '۰٫۰۰۱ ت', 'missing' => '۰٫۰۰۱ ت'])], $this->said());

        $this->wallet($this->ali, '1');
        $this->send($this->tap($this->checkoutOf($cheap, $this->server)));
        $this->send($this->tap($pay));
        self::assertSame(['0.00', '1.00'], [$this->ali->balance(), Order::query()->sole()->amount]);
    }

    public function testAnAgentsAccountAndTrafficFollowTheirStyles(): void
    {
        $this->styles(messages: 'custom', buttons: 'main');
        $agent = $this->agent(credit: '500000', overrides: ['telegram_id' => self::AGENT]);
        $this->agentBot($agent, traffic: 10, overrides: ['monthly_minimum' => '2000000']);

        $this->send($this->tap(MainMenu::AGENCY, self::AGENT));
        $account = $this->said()[0];
        self::assertStringContainsString('۳ ت', $account, 'the price per GB');
        self::assertStringContainsString('۵۰۰ ت', $account, 'the credit');
        self::assertStringContainsString('۲٬۰۰۰ ت', $account, 'the monthly minimum (AgencyTermLines)');
        self::assertStringNotContainsString(Money::UNIT, $account);

        $this->send($this->tap(AgencyHandler::TRAFFIC, self::AGENT));
        self::assertStringContainsString(self::text(BotText::AgencyTrafficButton, ['traffic' => Messages::bytes(Traffic::bytesOfGb(50)), 'amount' => '۱٬۵۰۰٬۰۰۰ ریال']), $this->params(0)['reply_markup'], 'a button: in Rial');

        $this->send($this->tap(AgencyHandler::checkoutCallback(50), self::AGENT));
        self::assertSame([self::text(BotText::AgencyTrafficCheckout, ['traffic' => Messages::bytes(Traffic::bytesOfGb(50)), 'amount' => '۱۵۰ ت'])], $this->said());
    }

    public function testARefusalWordedInTheShopsServicesFollowsTheMessageStyle(): void
    {
        $this->styles(messages: 'custom', buttons: 'main');
        $this->discountCode('BIG', 20, ['min_amount' => '200000']);
        $checkout = $this->checkoutOf($this->plan, $this->server);
        $this->send($this->tap($checkout));
        $this->send($this->tap(DiscountCodeHandler::askCallback($checkout)));

        $this->send($this->message('big'));

        self::assertSame([self::text(BotText::DiscountCodeRefused, ['reason' => sprintf(DiscountCodes::TOO_LITTLE, '۲۰۰ ت')])], $this->said());
        self::assertNull(CustomerPriceStyle::current(), 'nothing left behind once the update is served');
    }

    public function testTheShopsManagementInTheBotRunsOutsideTheCustomersStyle(): void
    {
        $this->styles(messages: 'custom', buttons: 'main');
        $customer = new class implements Handler {
            public ?PriceStyle $seen = null;

            public function handle(Context $ctx): void
            {
                $this->seen = CustomerPriceStyle::current();
            }
        };
        $admin = new class implements Handler, ForAdmins {
            public ?PriceStyle $seen = null;
            public bool $ran = false;

            public function handle(Context $ctx): void
            {
                $this->ran = true;
                $this->seen = CustomerPriceStyle::current();
            }
        };
        $this->swap($customer::class, $customer);
        $this->swap($admin::class, $admin);
        $this->bot()->callback('probe:customer', $customer::class)->callback('probe:admin', $admin::class);

        $this->send($this->tap('probe:customer'));
        $this->send($this->tap('probe:admin'));

        self::assertSame(['toman', 3, 'ت'], array_values($customer->seen?->toArray() ?? []), 'a customer\'s handler: the message style');
        self::assertTrue($admin->ran);
        self::assertNull($admin->seen, 'the management: full Toman');
    }

    public function testTheManagementReachedFromACustomersStepStillRunsOutsideTheirStyle(): void
    {
        $this->styles(messages: 'custom', buttons: 'main');
        // A customer's step that finds a message is not its own and serves it at no step, as a ticket left long ago does.
        $customer = new class ($this->bot()) implements Handler {
            public ?PriceStyle $seen = null;

            public function __construct(private readonly Dispatcher $dispatcher) {}

            public function handle(Context $ctx): void
            {
                if ($ctx->update->isCallback()) {
                    $ctx->session->enter('probe');

                    return;
                }
                $this->seen = CustomerPriceStyle::current();
                $this->dispatcher->atNoStep($ctx);
            }
        };
        $admin = new class implements Handler, ForAdmins {
            public ?PriceStyle $seen = null;
            public bool $ran = false;

            public function handle(Context $ctx): void
            {
                $this->ran = true;
                $this->seen = CustomerPriceStyle::current();
            }
        };
        $this->swap($customer::class, $customer);
        $this->swap($admin::class, $admin);
        $this->bot()->callback('probe:', $customer::class)->state('probe', $customer::class)->pattern('/^probe\z/', $admin::class);

        $this->send($this->tap('probe:'));
        $this->send($this->message('probe'));

        self::assertNotNull($customer->seen, 'the customer\'s step: the message style');
        self::assertTrue($admin->ran, 'served at no step');
        self::assertNull($admin->seen, 'the management reached from it: full Toman all the same');
        self::assertNull(CustomerPriceStyle::current());
    }

    public function testBroadcastAndEmojiAnswerInFullTomanAndOneWhoManagesNothingGetsTheMenuInTheCustomersStyle(): void
    {
        $this->styles(messages: 'custom', buttons: 'main');
        $this->customer(['telegram_id' => self::OWNER, 'role' => UserRole::Admin]);
        // The customer's style each message is sent in.
        $seen = [];
        $this->telegram()->on('sendMessage', static function () use (&$seen): array {
            $seen[] = CustomerPriceStyle::current()?->toArray();

            return ['message_id' => 900 + count($seen)];
        });

        $this->send($this->message('/' . BroadcastHandler::COMMAND, chat: self::OWNER));
        self::assertSame([Messages::BROADCAST_ASK], $this->said());
        $this->send($this->message('/' . CustomEmojiHandler::COMMAND, chat: self::OWNER));
        self::assertSame([Messages::EMOJI_ASK], $this->said());
        self::assertSame([null, null], $seen, '/broadcast and /emoji are the management\'s (ForAdmins): outside any customer\'s style');

        $seen = [];
        $this->send($this->message('/admin'));
        self::assertSame([self::text(BotText::Unknown)], $this->said(), 'a customer: answered as an unknown command is');
        self::assertSame([['currency' => 'toman', 'zeros' => 3, 'unit' => 'ت']], $seen, 'in the customer\'s message style, as the menu always is');
        self::assertNull(CustomerPriceStyle::current());
    }

    public function testTheSamplesServedToThePanelFollowTheShopsStyles(): void
    {
        $texts = $this->service(BotTexts::class);
        $sample = static fn(BotText $text, string $name): string => array_column($texts->present($text)['variables'], 'sample', 'name')[$name];
        foreach (BotText::cases() as $text) {
            if (TextCatalog::says($text)) {
                foreach ($texts->present($text)['variables'] as $variable) {
                    self::assertSame(TextCatalog::SAMPLES[$text->value][$variable['name']] ?? TextCatalog::VARIABLES[$variable['name']][1], $variable['sample'], 'by default, as the catalog writes it');
                }
            }
        }

        $this->styles(messages: 'main', buttons: 'custom');
        self::assertSame('۱۲۰ ت', $sample(BotText::PlanButton, 'price'), 'a button: the buttons\' style');
        self::assertSame('۱٬۲۰۰٬۰۰۰ ریال', $sample(BotText::PlanDetails, 'price'), 'a message: the messages\'');
        self::assertSame('۱٬۲۰۰٬۰۰۰ ریال', $sample(BotText::PayInsufficient, 'amount'));
        self::assertSame('۱٬۲۰۰٬۰۰۰ ریال (۱۲۰٬۰۰۰ تومان)', $sample(BotText::TopupCheckout, 'amount'), 'money about to move, as the bot confirms it');
        self::assertSame(Money::format(120000), $sample(BotText::CardInstructions, 'amount'), 'the sum to transfer exactly');
        self::assertSame(' (شامل ۳٬۰۰۰ تومان کارمزد درگاه)', $sample(BotText::PayOnline, 'gateway_fee'), 'a gateway\'s fee inside the sum to pay exactly: full Toman too');
        self::assertSame('۳٬۰۰۰ تومان', $sample(BotText::PayOnlineFee, 'fee'));
        self::assertSame('۱۰', $sample(BotText::AgencyTraffic, 'min'), 'an agent\'s least traffic: a count of GB, never money');
        self::assertSame('۱۰', $sample(BotText::AgencyTrafficInvalid, 'min'));
        self::assertSame("➕ ۵۰۰٬۰۰۰ ریال · شارژ کیف پول · ۲۰ آبان ۱۴۰۵\n➖ ۱٬۲۰۰٬۰۰۰ ریال · خرید یک‌ماهه · ۱۸ آبان ۱۴۰۵", $sample(BotText::WalletHistory, 'history'), 'every amount in its words');
        self::assertSame(TextCatalog::VARIABLES['prizes'][1], $sample(BotText::WheelScreen, 'prizes'), 'a prize\'s label is the admin\'s own words');

        // Whatever the style, a money sample left in full Toman is a sum to pay exactly, or the full Toman beside one moved.
        $this->botSettings('prices', ['price_custom_currency' => 'toman', 'price_custom_zeros' => 1, 'price_custom_unit' => 'T&C', 'price_bot_messages' => 'custom', 'price_bot_buttons' => 'custom']);
        self::assertSame("\u{2068}۱۲٬۰۰۰ T&C\u{2069}", $sample(BotText::PlanDetails, 'price'), 'as typed: the panel escapes a plain sample itself');
        self::assertStringContainsString("\u{2068}۵٬۰۰۰ T&amp;C\u{2069}", $sample(BotText::WalletHistory, 'history'), 'escaped in an HTML one, as the bot escapes a value');
        foreach (BotText::cases() as $text) {
            if (TextCatalog::says($text)) {
                foreach ($texts->present($text)['variables'] as $variable) {
                    $full = TextCatalog::isMoney($text, $variable['name']) && (in_array($text, TextCatalog::EXACT_AMOUNTS, true) || ($variable['name'] === 'amount' && in_array($text, TextCatalog::MOVED_AMOUNTS, true)));
                    self::assertSame($full, preg_match('/[۰-۹] ' . Money::UNIT . '/u', $variable['sample']) === 1, "{$text->value} %{$variable['name']}%");
                }
            }
        }
    }

    /**
     * The custom style Toman with three zeros dropped and «ت», the main one Rial in full with «ریال», the bot's messages
     * and buttons each showing `$messages` / `$buttons`.
     */
    private function styles(string $messages, string $buttons): void
    {
        $this->botSettings('prices', [
            'price_custom_currency' => 'toman',
            'price_custom_zeros' => 3,
            'price_custom_unit' => 'ت',
            'price_main_currency' => 'rial',
            'price_main_zeros' => 0,
            'price_main_unit' => 'ریال',
            'price_bot_messages' => $messages,
            'price_bot_buttons' => $buttons,
        ]);
    }
}
