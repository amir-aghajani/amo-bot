<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Discounts\Models\Sale;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Models\CashbackRule;
use App\Modules\Rewards\Models\GiftCode;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\WheelPrize;
use App\Modules\Subscriptions\Models\Grant;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Tasks\GrantsTask;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Models\TelegramSession;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;
use Tests\Support\FakeTelegram;
use Tests\Support\UnsavedChat;

/**
 * A «✔️» of the bot's management whose process died once the work was done, before its chat was saved: the draft is there
 * still, and the same «✔️» again goes under the draft's Idempotency-Key — a service extended, a message to a customer, a
 * batch of gift codes, a mass gift and a server's grant are each done once. A draft begun anew is another request.
 */
final class RequestsDoneOnceTest extends BotTestCase
{
    use UnsavedChat;

    private User $ali;
    private Server $server;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->fakePanel();
        $this->ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $this->server = $this->fakeServer();
        $this->service = $this->mirrored($this->subscription($this->ali, $this->plan(), $this->server, 'ali_1'));
        $this->owner();
    }

    public function testAnExtensionIsGivenOnce(): void
    {
        foreach ([37, 44] as $days) {
            $this->tapAs(Nav::to('sbe', 'new', $this->service->id));
            $this->tapAs(Nav::to('sbe', 'd', $this->service->id, 7));
            $this->pressedAgainUnsaved(Nav::to('sbe', 'go', $this->service->id));
            self::assertSame($days * 24, $this->service->refresh()->duration_hours);
        }
    }

    public function testAMessageReachesTheCustomerOnce(): void
    {
        foreach ([1, 2] as $times) {
            $this->tapAs(Nav::to('usm', 'show', $this->ali->id));
            $this->send($this->message('سرویس شما درست شد.', chat: self::OWNER));
            $this->pressedAgainUnsaved(Nav::to('usm', 'send', $this->ali->id));
            self::assertSame($times, Notification::query()->where('user_id', $this->ali->id)->count(), 'the same words typed anew are another message');
        }
    }

    public function testAPaymentsReminderReachesTheCustomerOnce(): void
    {
        [$first, $other] = array_map(fn(string $amount): Payment => $this->cardPayment($this->topUpOrder($this->ali, $amount), $this->cardMethod()), ['50000.00', '60000.00']);
        $reminded = fn(): int => Notification::query()->where('user_id', $this->ali->id)->count();
        foreach ([[$first, 0], [$other, 0], [$first, 0]] as $i => [$payment, $sent]) {
            $this->tapAs(Nav::to('pyv', 'show', $payment->id));
            $this->pressedAgainUnsaved(Nav::to('pyv', 'rm', $payment->id, $sent));
            self::assertSame($i + 1, $reminded(), 'each opened anew reminds once more');
        }
        $this->pressedAgainUnsaved(Nav::to('pyv', 'rm', $first->id, 1));
        self::assertSame(4, $reminded(), 'the next one from the same window, a deliberate one');
    }

    public function testAReminderThatMayHaveArrivedIsSaidSoAndCounted(): void
    {
        $payment = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->cardMethod());
        $this->tapAs(Nav::to('pyv', 'show', $payment->id));
        $this->telegram()->on('sendMessage', static fn(array $params): mixed => (string) ($params['chat_id'] ?? '') === '1111' ? FakeTelegram::error(504, 'Gateway Timeout') : ['message_id' => 500]);

        $this->tapAs(Nav::to('pyv', 'rm', $payment->id, 0));
        self::assertStringContainsString(Words::unsure('یادآوری', 'مشتری'), (string) $this->popup());
        $this->tapAs(Nav::to('pyv', 'rm', $payment->id, 0));
        self::assertStringContainsString('دوباره فرستاده نشد', (string) $this->popup(), 'the same button sends no second');
    }

    public function testABatchOfGiftCodesIsMadeOnce(): void
    {
        $this->tapAs(Nav::to('gcf', 'new'));
        $this->tapAs(Nav::to('gcf', 'pick', 0, 0));
        foreach (['20000', '3', 'نوروز'] as $typed) {
            $this->send($this->message($typed, chat: self::OWNER));
        }
        $this->tapAs(Nav::to('gcf', 'skip', 5));
        $this->tapAs(Nav::to('gcf', 'skip', 6));
        $this->pressedAgainUnsaved(Nav::to('gcf', 'save'));

        self::assertSame(3, GiftCode::query()->count());
    }

    public function testAnOfferOfGiftsIsMadeOnce(): void
    {
        foreach ([1, 2] as $times) {
            $this->tapAs(Nav::to('gof', 'start', 1));
            $this->pressedAgainUnsaved(Nav::to('gof', 'save'));
            self::assertSame($times, GiftOffer::query()->count(), 'the same ready start begun anew is another offer');
        }
    }

    /** @return iterable<string, array{string, class-string<Model>, array<string, mixed>}> A form's screen, what it makes, and what is typed into it */
    public static function forms(): iterable
    {
        yield 'a slice of the wheel' => ['whf', WheelPrize::class, ['label' => 'ده روز', 'kind' => 'days', 'days' => 10]];
        yield 'a sale' => ['slf', Sale::class, ['name' => 'یلدا', 'percent' => 20]];
        yield 'a cashback rule' => ['cbf', CashbackRule::class, ['percent' => 5]];
    }

    /**
     * @param class-string<Model> $model
     * @param array<string, mixed> $typed
     */
    #[DataProvider('forms')]
    public function testARowOfTheMarketingFormsIsMadeOnce(string $form, string $model, array $typed): void
    {
        foreach ([1, 2] as $times) {
            $this->tapAs(Nav::to($form, 'new'));
            // The form filled in, as its questions would.
            $chat = TelegramSession::query()->where('chat_id', self::OWNER)->firstOrFail();
            $data = $chat->data;
            $data[Admin::FACT]['screens'][$form]['draft'] = $typed + ($data[Admin::FACT]['screens'][$form]['draft'] ?? self::fail('no form open'));
            $chat->forceFill(['data' => $data])->save();

            $this->pressedAgainUnsaved(Nav::to($form, 'save'));
            self::assertSame($times, $model::query()->count(), 'a form begun anew makes another');
        }
    }

    public function testAMassGiftAndAServersGrantAreGivenOnceThoughTheyAreOver(): void
    {
        $this->tapAs(Nav::to('mgn', 'new'));
        $this->tapAs(Nav::to('mgn', 'a', 'all'));
        $this->tapAs(Nav::to('mgn', 'q', 'days', 7));
        $this->tapAs(Nav::to('mgn', 'skip', 'gb'));
        $this->tapAs(Nav::to('mgn', 'skip', 'why'));
        $this->pressedAgainUnsaved(Nav::to('mgn', 'go'), fn() => $this->service(GrantsTask::class)->run());
        self::assertSame([1, 37 * 24], [Grant::query()->count(), $this->service->refresh()->duration_hours]);

        $this->tapAs(Nav::to('svgn', 'new', $this->server->id));
        $this->tapAs(Nav::to('svgn', 'p', 0, 1));
        $this->tapAs(Nav::to('svgn', 's', 1));
        $this->tapAs(Nav::to('svgn', 's', 2));
        $before = $this->service->refresh()->duration_hours;
        $this->pressedAgainUnsaved(Nav::to('svgn', 'save'), fn() => $this->service(GrantsTask::class)->run());
        self::assertSame(2, Grant::query()->count());
        $this->service(GrantsTask::class)->run();
        self::assertSame((int) $before + 24 * (int) Grant::query()->latest('id')->value('days'), $this->service->refresh()->duration_hours);
    }
}
