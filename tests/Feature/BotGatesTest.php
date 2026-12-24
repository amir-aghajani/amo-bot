<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\Models\Order;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use Tests\BotTestCase;

/**
 * The admin's bot settings as the customer meets them: the master switch and phone verification are
 * gates every update passes before any handler — each answers what it holds back itself, and a bot admin
 * passes them all. A contact card nothing asked for (the mini app's «share my number») gets a word, never the menu.
 */
final class BotGatesTest extends BotTestCase
{
    public function testAnOffBotAnswersEveryMessageWithTheNoticeAndTakesTheKeyboardAway(): void
    {
        $this->botSettings('general', ['enabled' => false, 'phone_required' => false]);

        $this->send($this->message('/start'));
        self::assertSame(['sendMessage'], $this->calls());
        self::assertSame(self::text(BotText::BotOff), $this->params(0)['text']);
        self::assertSame(['remove_keyboard' => true], $this->markup(0), 'the menu keyboard is taken off the screen');
        $this->send($this->message(Messages::MENU_BUY));
        self::assertSame([self::text(BotText::BotOff)], $this->said(), 'a leftover menu tap gets the notice, not the shop');
        $this->send($this->tap(PurchaseHandler::planCallback(1)));
        self::assertSame(['answerCallbackQuery'], $this->calls(), 'a button tap gets the popup only');
        self::assertSame([self::text(BotText::BotOff), 'true'], [$this->popup(), $this->params(0)['show_alert']]);
    }

    public function testTheChatRemembersTheNoticeTookTheKeyboardAway(): void
    {
        $this->send($this->message('/start'));
        $this->botSettings('general', ['enabled' => false, 'phone_required' => false]);
        $this->send($this->message('hi'));

        // Back on, with the menu inline now: nothing is under the text field to take away first.
        $this->botSettings('general', ['enabled' => true, 'phone_required' => false]);
        $this->inlineStartMenu([[['action' => 'buy', 'label' => 'خرید']]]);
        $this->send($this->message('/start'));

        self::assertSame(['sendMessage'], $this->calls());
        self::assertSame([MainMenu::PLANS], $this->callbacks(0), 'the greeting carries the menu itself');
    }

    public function testAdminsStillGetThroughAnOffBot(): void
    {
        $this->botSettings('general', ['enabled' => false, 'phone_required' => true]);
        $this->admin();

        $this->send($this->message('/start'));

        self::assertSame(self::text(BotText::Welcome, ['name' => 'Ali']), $this->params(0)['text']);
        self::assertNotSame([], $this->replyKeyboard(0), 'the menu, not the notice or the phone prompt');
    }

    public function testTurningTheBotBackOnBringsTheMenuBack(): void
    {
        $this->botSettings('general', ['enabled' => false, 'phone_required' => false]);
        $this->send($this->message('/start'));

        $this->botSettings('general', ['enabled' => true, 'phone_required' => false]);
        $this->send($this->message('hi'));

        self::assertSame(self::text(BotText::Unknown), $this->params(0)['text']);
        self::assertNotSame([], $this->replyKeyboard(0), 'any text re-sends the menu keyboard');
    }

    public function testPhoneVerificationAsksForTheNumberUntilTheOwnContactArrives(): void
    {
        $this->botSettings('general', ['enabled' => true, 'phone_required' => true]);

        $this->send($this->message('/start'));
        self::assertSame(['sendMessage'], $this->calls());
        self::assertSame(self::text(BotText::PhonePrompt), $this->params(0)['text']);
        self::assertSame([[['text' => self::text(BotText::PhoneButton), 'style' => 'primary', 'request_contact' => true]]], $this->markup(0)['keyboard'] ?? null, 'one button that shares the number');
        self::assertNull(User::query()->where('telegram_id', self::CHAT)->firstOrFail()->phone);

        // Text, a menu tap and a button press all get the same ask.
        $this->send($this->message(Messages::MENU_BUY));
        self::assertSame([self::text(BotText::PhonePrompt)], $this->said());
        $this->send($this->tap(PurchaseHandler::planCallback(1)));
        self::assertSame(['sendMessage', 'answerCallbackQuery'], $this->calls(), 'the ask, then the tap the gate left unanswered acknowledged');
        self::assertSame([self::text(BotText::PhonePrompt)], $this->said());
        self::assertNull($this->popup(), 'with nothing to say on the button');

        // A contact from the address book is not proof of anything.
        $this->send($this->contact('+989120000000', userId: 777));
        self::assertSame(self::text(BotText::PhoneNotYours), $this->params(0)['text']);
        self::assertArrayHasKey('request_contact', $this->markup(0)['keyboard'][0][0] ?? []);
        self::assertNull(User::query()->where('telegram_id', self::CHAT)->firstOrFail()->phone);

        // The customer's own card: stored, confirmed, and straight to the menu.
        $this->send($this->contact('98 912-000 0000', userId: self::CHAT));
        self::assertSame(self::text(BotText::PhoneVerified), $this->params(0)['text']);
        self::assertSame(self::text(BotText::Welcome, ['name' => 'Ali']), $this->params(1)['text']);
        self::assertNotSame([], $this->replyKeyboard(1), 'the menu replaces the contact button');

        $user = User::query()->where('telegram_id', self::CHAT)->firstOrFail();
        self::assertSame('+989120000000', $user->phone, 'digits only, with the international prefix');
        self::assertTrue($user->hasVerifiedPhone());

        // Verified once, never asked again.
        $this->send($this->message('/start'));
        self::assertSame(self::text(BotText::Welcome, ['name' => 'Ali']), $this->params(0)['text']);
    }

    /** The number written, or a card that does not say whose it is (one of the address book, its owner not on Telegram). */
    public function testANumberTelegramDoesNotSayIsTheirsIsNotTaken(): void
    {
        $this->botSettings('general', ['enabled' => true, 'phone_required' => true]);

        foreach (['09120000000', '+989120000000', '۰۹۱۲۰۰۰۰۰۰۰'] as $written) {
            $this->send($this->message($written));
            self::assertSame([self::text(BotText::PhonePrompt)], $this->said(), $written);
        }
        $this->send($this->message(null, ['contact' => ['phone_number' => '+989120000000', 'first_name' => 'Ali']]));
        self::assertSame([self::text(BotText::PhoneNotYours)], $this->said());

        self::assertNull(User::query()->where('telegram_id', self::CHAT)->firstOrFail()->phone);
    }

    /** Telegram's own card always has a number; one forged to an agent's webhook may not: nobody is verified by it. */
    public function testACardWithoutANumberVerifiesNobody(): void
    {
        $this->botSettings('general', ['enabled' => true, 'phone_required' => true]);

        foreach (['', '+', ' - '] as $none) {
            $this->send($this->contact($none, userId: self::CHAT));
            self::assertSame([self::text(BotText::PhonePrompt)], $this->said(), "«{$none}»");
        }
        $ali = User::query()->where('telegram_id', self::CHAT)->firstOrFail();
        self::assertNull($ali->phone);

        // One kept so before is asked again.
        $ali->forceFill(['phone' => '+'])->save();
        $this->send($this->message('/start'));
        self::assertSame([self::text(BotText::PhonePrompt)], $this->said());
    }

    /** One person with two Telegram accounts may share one number from both: each account is verified by its own card. */
    public function testANumberAnotherAccountHasIsTakenFromItsOwnCard(): void
    {
        $sara = $this->customer(['telegram_id' => 7070, 'phone' => '+989120000000']);
        $this->botSettings('general', ['enabled' => true, 'phone_required' => true]);

        $this->send($this->contact('+989120000000', userId: self::CHAT));

        self::assertSame([self::text(BotText::PhoneVerified), self::text(BotText::Welcome, ['name' => 'Ali'])], $this->said());
        self::assertSame('+989120000000', User::query()->where('telegram_id', self::CHAT)->firstOrFail()->phone);
        self::assertSame('+989120000000', $sara->refresh()->phone, 'the other account keeps it');
    }

    /** A checkout on screen as the bot is switched off, or starts asking the number: its pay button buys nothing. */
    public function testAPayButtonDrawnBeforeAGateClosedBuysNothing(): void
    {
        $this->withoutQr();
        $server = $this->sellingServer();
        $plan = $this->plan(on: $server);
        $ali = $this->wallet($this->customer(), '500000.00');
        $this->send($this->tap($this->checkoutOf($plan, $server)));

        foreach ([['enabled' => false, 'phone_required' => false], ['enabled' => true, 'phone_required' => true]] as $gate) {
            $this->botSettings('general', $gate);
            $this->send($this->tap($this->payButton($plan, $server, $this->walletMethod())));
            self::assertSame([0, '500000.00'], [Order::query()->count(), $ali->balance()], (string) json_encode($gate));
        }

        $this->botSettings('general', ['enabled' => true, 'phone_required' => false]);
        $this->send($this->tap($this->payButton($plan, $server, $this->walletMethod())));
        self::assertSame([1, '380000.00'], [Order::query()->count(), $ali->balance()], 'open again: the same button buys');
    }

    public function testTheNumbersButtonIsTakenAwayForAnInlineMenuOnceTheNumberIsIn(): void
    {
        $this->inlineStartMenu([[['action' => 'buy', 'label' => 'خرید']]]);
        $this->botSettings('general', ['enabled' => true, 'phone_required' => true]);
        $this->send($this->message('/start'));

        $this->send($this->contact('+989120000000', userId: self::CHAT));

        self::assertSame([self::text(BotText::PhoneVerified), self::text(BotText::Welcome, ['name' => 'Ali']), self::text(BotText::MenuPrompt)], $this->said());
        self::assertSame(['remove_keyboard' => true], $this->markup(1), 'the greeting takes the button off the screen');
        self::assertSame([MainMenu::PLANS], $this->callbacks(2), 'the menu follows under a message');
    }

    public function testACustomerVerifiedEarlierIsNotAskedWhenTheSwitchComesBackOn(): void
    {
        $this->customer(['phone' => '+989350000000']);
        $this->botSettings('general', ['enabled' => true, 'phone_required' => true]);

        $this->send($this->message('/start'));

        self::assertSame(self::text(BotText::Welcome, ['name' => 'Ali']), $this->params(0)['text']);
    }

    public function testWithoutTheSwitchAContactGetsAWordAndStoresNothing(): void
    {
        $this->send($this->message('/start'));

        // The mini app's «share my number» sends the customer's own card into the chat.
        $this->send($this->contact('+989120000000', userId: self::CHAT));

        self::assertSame(['sendMessage'], $this->calls());
        self::assertSame(self::text(BotText::PhoneNotNeeded), $this->params(0)['text']);
        self::assertArrayNotHasKey('reply_markup', $this->params(0), 'no menu again: the chat has it');
        self::assertNull(User::query()->where('telegram_id', self::CHAT)->firstOrFail()->phone, 'nothing is stored the customer was not asked for');
    }

    public function testACardSentAgainOnceVerifiedIsConfirmedWithoutTheMenu(): void
    {
        $this->customer(['phone' => '+989350000000']);
        $this->botSettings('general', ['enabled' => true, 'phone_required' => true]);
        $this->send($this->message('/start'));

        $this->send($this->contact('+989350000000', userId: self::CHAT));
        self::assertSame([self::text(BotText::PhoneVerified)], $this->said());
        self::assertArrayNotHasKey('reply_markup', $this->params(0), 'the menu stays as it is');

        // Someone else's card proves nothing, and is not kept.
        $this->send($this->contact('+989120000000', userId: 777));
        self::assertSame([self::text(BotText::PhoneNotNeeded)], $this->said());
        self::assertSame('+989350000000', User::query()->where('telegram_id', self::CHAT)->firstOrFail()->phone);
    }

    public function testTheMiniAppsCardFirstThroughThePhoneGateOpensTheMenu(): void
    {
        $this->botSettings('general', ['enabled' => true, 'phone_required' => true]);

        // The customer's own card before the bot ever asked: the mini app's «share my number».
        $this->send($this->contact('+989120000000', userId: self::CHAT));

        self::assertSame([self::text(BotText::PhoneVerified), self::text(BotText::Welcome, ['name' => 'Ali'])], $this->said());
        self::assertNotSame([], $this->replyKeyboard(1), 'the bot opens to them: the menu');
        self::assertSame('+989120000000', User::query()->where('telegram_id', self::CHAT)->firstOrFail()->phone);
    }
}
