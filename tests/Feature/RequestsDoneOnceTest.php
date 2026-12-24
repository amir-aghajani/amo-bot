<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\KeyedRequest;
use App\Core\Database\KeyedRequests;
use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\RequestUnderWayException;
use App\Core\Exceptions\RequestUnsureException;
use App\Core\Http\IdempotencyKey;
use App\Core\Support\Files;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Discounts\Models\Sale;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Reviews\Models\Review;
use App\Modules\Reviews\Services\Reviews;
use App\Modules\Rewards\Models\CashbackRule;
use App\Modules\Rewards\Models\GiftCode;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\WheelPrize;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Models\Grant;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Tasks\GrantsTask;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Support\Services\Tickets;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;
use Tests\Support\FakeTelegram;
use Tests\Support\Pixel;

/**
 * The writes whose Idempotency-Key has no row of its own to be kept on (Core\Database\KeyedRequests): a service extended, a
 * message and a payment's reminder to a customer, a batch of gift codes, an offer of gifts, a slice of the wheel, a sale, a
 * cashback rule, a grant and a mass gift, a ticket opened, a review. The same request again with its key — its answer lost, pressed again — does nothing more and is answered by what
 * the first came to, never refused for what the first changed; with another request the key is a 422; a first try that
 * failed leaves the key free; one nobody can say of whether it was done is a 409. Without a key each request is done.
 */
final class RequestsDoneOnceTest extends HttpTestCase
{
    private User $ali;
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-20 12:00:00');
        $this->fakePanel();
        $this->telegram();
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->server = $this->fakeServer();
    }

    public function testAnExtensionAgainWithItsKeyAddsNothingAndTellsNobodyAgain(): void
    {
        $this->loginAsAdmin();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan(), $this->server, 'ali_1', ['expires_at' => now()->addDays(10)]));

        $first = $this->keyed("/api/admin/subscriptions/{$service->id}/extend", ['days' => 3, 'traffic_gb' => '10'], 'extend-1');
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $again = $this->keyed("/api/admin/subscriptions/{$service->id}/extend", ['days' => '۳', 'traffic_gb' => '10.0', 'note' => ''], 'extend-1');
        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());

        self::assertSame($this->decode($first)['subscription'], $this->decode($again)['subscription'], 'the service as the first left it');
        self::assertSame([33 * 24, 40 * Traffic::GIGABYTE], [$service->refresh()->duration_hours, $service->traffic_limit_bytes]);
        self::assertCount(1, FakeProvider::$updated, 'its panel was changed once');
        self::assertCount(1, $this->telegram()->sentTo(1001), 'its customer told once');

        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->keyed("/api/admin/subscriptions/{$service->id}/extend", ['days' => 4, 'traffic_gb' => '10'], 'extend-1'), message: 'other days');
        $other = $this->mirrored($this->subscription($this->ali, $this->plan(), $this->server, 'ali_2'));
        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->keyed("/api/admin/subscriptions/{$other->id}/extend", ['days' => 3, 'traffic_gb' => '10'], 'extend-1'), message: 'another service');

        foreach ([1, 2] as $time) {
            self::assertSame(200, $this->postJson("/api/admin/subscriptions/{$service->id}/extend", ['days' => 1])->getStatusCode(), "without a key, given each time ({$time})");
        }
        self::assertSame(35 * 24, $service->refresh()->duration_hours);
    }

    public function testAnExtensionAgainIsAnsweredThoughTheServiceEndedSince(): void
    {
        $this->loginAsAdmin();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan(), $this->server, 'ali_1'));
        $this->keyed("/api/admin/subscriptions/{$service->id}/extend", ['days' => 3], 'extend-1');
        $service->forceFill(['status' => 'expired'])->save();

        self::assertSame(200, $this->keyed("/api/admin/subscriptions/{$service->id}/extend", ['days' => 3], 'extend-1')->getStatusCode());
        self::assertSame(422, $this->keyed("/api/admin/subscriptions/{$service->id}/extend", ['days' => 3], 'extend-2')->getStatusCode());
    }

    public function testInAnAgentsShopAnExtensionAgainTakesItsTrafficOnce(): void
    {
        $bot = $this->agentBot(traffic: 20);
        $service = $this->mirrored(CurrentBot::run($bot, fn(): Subscription => $this->subscription($this->customer(['telegram_id' => 2001]), $this->plan(), $this->server, 'reza_1')));
        // The main shop used the very same key for a service of its own: a key is its shop's alone.
        $this->loginAsAdmin();
        $main = $this->mirrored($this->subscription($this->ali, $this->plan(), $this->server, 'ali_1'));
        self::assertSame(200, $this->keyed("/api/admin/subscriptions/{$main->id}/extend", ['traffic_gb' => 5], 'extend-1')->getStatusCode());
        $this->loginAsAgent($bot);

        foreach ([1, 2] as $time) {
            self::assertSame(200, $this->keyed("/api/agent/subscriptions/{$service->id}/extend", ['traffic_gb' => 5], 'extend-1')->getStatusCode(), "time {$time}");
        }

        self::assertSame([Traffic::bytesOfGb(15), 35 * Traffic::GIGABYTE], [$bot->trafficBalance(), $service->refresh()->traffic_limit_bytes]);
    }

    public function testAnExtensionItsPanelRefusedOrNeverHeardOfIsGivenWhenSentAgain(): void
    {
        $this->loginAsAdmin();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan(), $this->server, 'ali_1'));
        $extend = fn(): int => $this->keyed("/api/admin/subscriptions/{$service->id}/extend", ['days' => 3], 'extend-1')->getStatusCode();

        FakeProvider::$refusing = [$this->server->id => ['updateClient']];
        self::assertSame(502, $extend(), 'refused');
        FakeProvider::$refusing = [];
        FakeProvider::$failing = [$this->server->id => ['findClient' => ConnectionFailure::Timeout]];
        self::assertSame(502, $extend(), 'its first read got no answer: nothing was sent');
        FakeProvider::$failing = [];

        self::assertSame(200, $extend());
        self::assertSame(33 * 24, $service->refresh()->duration_hours);
    }

    public function testAnExtensionItsPanelMayHaveTakenIsNotGivenAgainUnderItsKey(): void
    {
        $this->loginAsAdmin();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan(), $this->server, 'ali_1'));
        // The update goes out and no answer comes; then the panel does not say how the client stands either.
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        FakeProvider::$onCall = static function (int $server, string $call): void {
            if ($call === 'updateClient') {
                FakeProvider::$failing[$server] = ['findClient' => ConnectionFailure::Timeout];
            }
        };
        self::assertSame(502, $this->keyed("/api/admin/subscriptions/{$service->id}/extend", ['days' => 3], 'extend-1')->getStatusCode());
        [FakeProvider::$unanswered, FakeProvider::$failing, FakeProvider::$onCall] = [[], [], null];

        $again = $this->keyed("/api/admin/subscriptions/{$service->id}/extend", ['days' => 3], 'extend-1');

        self::assertSame([409, RequestUnsureException::MESSAGE], [$again->getStatusCode(), $this->decode($again)['message']]);
        self::assertCount(1, FakeProvider::$updated, 'its panel was asked for the days once');
    }

    public function testAMessageAgainWithItsKeyReachesTheCustomerOnce(): void
    {
        $this->loginAsAdmin();
        $path = "/api/admin/users/{$this->ali->id}/message";

        self::assertSame('told', $this->decode($this->keyed($path, ['text' => 'سرویس شما درست شد.'], 'message-1'))['delivery']);
        self::assertSame('told', $this->decode($this->keyed($path, ['text' => ' سرویس شما درست شد. '], 'message-1'))['delivery'], 'what came of the first');
        self::assertCount(1, $this->telegram()->sentTo(1001));
        self::assertSame(1, Notification::query()->count(), 'kept once on their website');

        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->keyed($path, ['text' => 'چیز دیگری'], 'message-1'));
        self::assertSame('told', $this->decode($this->postJson($path, ['text' => 'سرویس شما درست شد.']))['delivery'], 'without a key, sent each time');
        self::assertCount(2, $this->telegram()->sentTo(1001));
    }

    public function testAMessageThatReachedNobodyForNowGoesAgainUnderItsKey(): void
    {
        $this->loginAsAdmin();
        $path = "/api/admin/users/{$this->ali->id}/message";
        $this->telegram()->on('sendMessage', static fn(): mixed => FakeTelegram::flood(3600));
        self::assertSame('unreachable', $this->decode($this->keyed($path, ['text' => 'سلام'], 'message-1'))['delivery']);

        $this->telegram()->on('sendMessage', static fn(): array => ['message_id' => 5]);

        self::assertSame('told', $this->decode($this->keyed($path, ['text' => 'سلام'], 'message-1'))['delivery']);
    }

    /** Telegram took the call and never answered: the customer may have it, so its key sends nothing more. */
    public function testAMessageThatMayHaveArrivedIsNotSentAgainUnderItsKey(): void
    {
        $this->loginAsAdmin();
        $payment = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->cardMethod(), ['status' => PaymentStatus::Pending]);
        foreach (["/api/admin/users/{$this->ali->id}/message" => ['text' => 'سلام'], "/api/admin/payments/{$payment->id}/remind" => null] as $path => $body) {
            foreach ([new NetworkTimeoutException('cURL error 28: Operation timed out', new Request('POST', 'https://api.telegram.org')), FakeTelegram::error(504, 'Gateway Timeout')] as $i => $lost) {
                $key = 'lost-' . $i . ($body === null ? '-reminder' : '-message');
                $this->telegram()->reset();
                $this->telegram()->on('sendMessage', static fn(): mixed => $lost instanceof \Throwable ? throw $lost : $lost);
                self::assertSame('unsure', $this->decode($this->keyed($path, $body, $key))['delivery'], $path);

                $this->telegram()->on('sendMessage', static fn(): array => ['message_id' => 5]);
                self::assertSame('unsure', $this->decode($this->keyed($path, $body, $key))['delivery'], "{$path}: what came of the first");
                self::assertCount(1, $this->telegram()->sentTo(1001), "{$path}: sent once");
            }
        }
    }

    public function testAReminderAgainWithItsKeyIsSentOnce(): void
    {
        $this->loginAsAdmin();
        $payment = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->cardMethod(), ['status' => PaymentStatus::Pending]);

        foreach ([1, 2] as $time) {
            $response = $this->keyed("/api/admin/payments/{$payment->id}/remind", null, 'remind-1');
            self::assertSame([200, 'told'], [$response->getStatusCode(), $this->decode($response)['delivery'] ?? null], "time {$time}: " . $response->getBody());
        }

        self::assertCount(1, $this->telegram()->sentTo(1001));
    }

    public function testABatchOfGiftCodesAgainWithItsKeyIsTheSameCodes(): void
    {
        $this->loginAsAdmin();
        $batch = ['count' => 5, 'kind' => 'wallet', 'amount' => '50000', 'batch' => 'نوروز'];

        $first = $this->keyed('/api/admin/gift-codes', $batch, 'codes-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        $again = $this->keyed('/api/admin/gift-codes', ['amount' => '۵۰٬۰۰۰'] + $batch, 'codes-1');

        self::assertSame($this->decode($first), $this->decode($again), 'the codes the key made, in their order');
        self::assertSame(5, GiftCode::query()->count());
        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->keyed('/api/admin/gift-codes', ['count' => 6] + $batch, 'codes-1'));
        self::assertNotSame($this->decode($first)['codes'], $this->decode($this->keyed('/api/admin/gift-codes', $batch, 'codes-2'))['codes'], 'another batch of the same name');
        self::assertSame(10, GiftCode::query()->count());
    }

    public function testAnOfferOfGiftsAgainWithItsKeyIsTheOneItMade(): void
    {
        $this->loginAsAdmin();
        $offer = ['name' => 'هدیه نوروز', 'mode' => 'all', 'on_purchase' => true, 'on_renewal' => false, 'first_purchase_only' => false, 'enabled' => true, 'ends_at' => '2027-03-20T18:00', 'items' => [['kind' => 'wallet', 'amount' => '20000'], ['kind' => 'days', 'amount' => 5]]];

        $first = $this->keyed('/api/admin/purchase-gifts', $offer, 'offer-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        $again = $this->keyed('/api/admin/purchase-gifts', ['items' => [['kind' => 'wallet', 'amount' => '۲۰٬۰۰۰'], ['kind' => 'days', 'amount' => '5']]] + $offer, 'offer-1');
        self::assertSame(201, $again->getStatusCode(), (string) $again->getBody());

        self::assertSame($this->decode($first), $this->decode($again), 'the offer the key made');
        self::assertSame([1, 2], [GiftOffer::query()->count(), GiftItem::query()->count()]);
        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->keyed('/api/admin/purchase-gifts', ['name' => 'هدیه یلدا'] + $offer, 'offer-1'));
        self::assertSame(201, $this->keyed('/api/admin/purchase-gifts', $offer, 'offer-2')->getStatusCode(), 'another key: another offer of the same shape');
        self::assertSame(2, GiftOffer::query()->count());

        GiftOffer::query()->oldest('id')->firstOrFail()->delete();
        self::assertSame(404, $this->keyed('/api/admin/purchase-gifts', $offer, 'offer-1')->getStatusCode(), 'deleted since: gone, and not made again');
    }

    /** @return iterable<string, array{string, class-string<Model>, array<string, mixed>, array<string, mixed>, array<string, mixed>}> A row with no name of its own to be unique by: its list, its model, a form, the same written otherwise, another */
    public static function rowsMadeOnce(): iterable
    {
        yield 'a slice of the wheel' => ['/wheel/prizes', WheelPrize::class, ['label' => 'ده روز', 'kind' => 'days', 'amount' => 10, 'weight' => 3], ['label' => ' ده روز ', 'amount' => '10', 'weight' => '۳'], ['weight' => 4]];
        yield 'a sale' => ['/sales', Sale::class, ['name' => 'یلدا', 'percent' => 20, 'order_types' => null, 'plan_ids' => null, 'category_ids' => null, 'starts_at' => null, 'ends_at' => '2026-12-25T18:00', 'enabled' => true], ['percent' => '۲۰'], ['percent' => 30]];
        yield 'a cashback rule' => ['/cashback/rules', CashbackRule::class, ['percent' => 5, 'order_types' => ['purchase', 'renewal'], 'customer_group_id' => null, 'payment_method_id' => null], ['percent' => '5', 'order_types' => ['renewal', 'purchase']], ['percent' => 6]];
    }

    /**
     * @param class-string<Model> $model
     * @param array<string, mixed> $form
     * @param array<string, mixed> $same
     * @param array<string, mixed> $other
     */
    #[DataProvider('rowsMadeOnce')]
    public function testARowAgainWithItsKeyIsTheOneItMade(string $path, string $model, array $form, array $same, array $other): void
    {
        $this->loginAsAdmin();
        $path = "/api/admin{$path}";

        $first = $this->keyed($path, $form, 'row-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        $again = $this->keyed($path, $same + $form, 'row-1');
        self::assertSame(201, $again->getStatusCode(), (string) $again->getBody());

        self::assertSame($this->decode($first), $this->decode($again), 'the one the key made');
        self::assertSame(1, $model::query()->count());
        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->keyed($path, $other + $form, 'row-1'));
        self::assertSame(201, $this->keyed($path, $form, 'row-2')->getStatusCode(), 'another key: another of the same');
        self::assertSame(2, $model::query()->count());

        $model::query()->whereKey(array_values($this->decode($first))[0]['id'])->delete();
        self::assertSame(404, $this->keyed($path, $form, 'row-1')->getStatusCode(), 'deleted since: gone, and not made again');
        self::assertSame(1, $model::query()->count());
    }

    public function testAGrantAgainWithItsKeyIsTheOneItMadeThoughItIsOver(): void
    {
        $this->loginAsAdmin();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan(), $this->server, 'ali_1', ['expires_at' => now()->addDays(10)]));

        foreach (['/api/admin/mass-grants' => ['audience' => 'all'], "/api/admin/servers/{$this->server->id}/grants" => []] as $path => $whom) {
            $hours = $service->refresh()->duration_hours;
            $first = $this->keyed($path, $whom + ['days' => 3, 'reason' => 'جبران قطعی'], 'grant-1' . strlen($path));
            self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
            $this->service(GrantsTask::class)->run();
            $grants = Grant::query()->count();

            $again = $this->keyed($path, $whom + ['days' => 3, 'reason' => 'جبران قطعی'], 'grant-1' . strlen($path));
            self::assertSame([$this->decode($first)['grant']['id'], 'done'], [$this->decode($again)['grant']['id'] ?? null, $this->decode($again)['grant']['status'] ?? null], (string) $again->getBody());
            $this->service(GrantsTask::class)->run();
            self::assertSame([$grants, $hours + 3 * 24], [Grant::query()->count(), $service->refresh()->duration_hours], "{$path}: given once");
            $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->keyed($path, $whom + ['days' => 4], 'grant-1' . strlen($path)));
        }
    }

    public function testATicketAgainWithItsKeyIsTheOneItOpened(): void
    {
        $this->reportGroup();
        $website = $this->website();
        $this->bearer($this->customerSession($this->ali));
        $path = $this->storeApi($website, '/tickets');

        $first = $this->keyed($path, ['subject' => 'قطعی اتصال', 'body' => 'وصل نمی‌شود.'], 'ticket-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        // The window its first ticket filled refuses it nothing.
        for ($opened = 1; $opened < Tickets::OPENS; $opened++) {
            self::assertSame(201, $this->keyed($path, ['subject' => 'موضوع دیگر', 'body' => 'سلام'], "other-{$opened}")->getStatusCode());
        }
        $again = $this->keyed($path, ['subject' => ' قطعی  اتصال', 'body' => 'وصل نمی‌شود.'], 'ticket-1');
        self::assertSame(201, $again->getStatusCode(), (string) $again->getBody());

        self::assertSame($this->decode($first)['ticket'], $this->decode($again)['ticket']);
        self::assertSame([Tickets::OPENS, Tickets::OPENS, Tickets::OPENS], [Ticket::query()->count(), TicketMessage::query()->count(), ReportMessage::query()->count()], 'one ticket, one message, one report a key');
        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->keyed($path, ['subject' => 'قطعی اتصال', 'body' => 'کند است.'], 'ticket-1'));

        $this->bearer($this->customerSession($this->customer(['telegram_id' => 1002])));
        $theirs = $this->keyed($path, ['subject' => 'قطعی اتصال', 'body' => 'وصل نمی‌شود.'], 'ticket-1');
        self::assertSame(201, $theirs->getStatusCode(), 'a key is its customer\'s alone');
        self::assertNotSame($this->decode($first)['ticket']['id'], $this->decode($theirs)['ticket']['id']);
    }

    public function testATicketWithAPictureAgainKeepsNoSecondFile(): void
    {
        $this->bearer($this->customerSession($this->ali));
        $path = $this->storeApi($this->website(), '/tickets');
        $send = fn(string $bytes): ResponseInterface => $this->upload($path, 'file', 'shot.png', $bytes, ['subject' => 'قطعی اتصال', 'body' => 'این خطا'], [IdempotencyKey::HEADER => 'ticket-1']);

        self::assertSame([201, 201], [$send(Pixel::PNG)->getStatusCode(), $send(Pixel::PNG)->getStatusCode()]);
        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $send(Pixel::OTHER_PNG), message: 'another picture of the same name');

        self::assertSame(1, Ticket::query()->count());
        self::assertCount(1, Files::in($this->app()->container()->get('tickets.path')));
    }

    public function testAReviewAgainWithItsKeyIsTheOneItWrote(): void
    {
        $this->reportGroup();
        $website = $this->website(['reviews_enabled' => true]);
        $this->bearer($this->customerSession($this->ali));
        $review = ['name' => 'Ali', 'rating' => 5, 'body' => 'سرویس پایدار و سریع است.'];
        $path = $this->storeApi($website, '/reviews');

        $first = $this->keyed($path, $review, 'review-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        for ($written = 1; $written < Reviews::CUSTOMER_REVIEWS; $written++) {
            $this->keyed($path, $review, "other-{$written}");
        }
        $again = $this->keyed($path, $review, 'review-1');

        self::assertSame([201, $this->decode($first)['review']], [$again->getStatusCode(), $this->decode($again)['review'] ?? null], 'answered though the day\'s reviews are used up');
        self::assertSame([Reviews::CUSTOMER_REVIEWS, Reviews::CUSTOMER_REVIEWS], [Review::query()->count(), ReportMessage::query()->count()]);
        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->keyed($path, ['rating' => 1] + $review, 'review-1'));
    }

    public function testARequestStillAtWorkIsToldSoAndOneWhoseProcessDiedIsNotDoneAgain(): void
    {
        $requests = $this->service(KeyedRequests::class);
        $request = KeyedRequest::of('key-1', Bot::MAIN, 'work', ['of' => 1]);
        $met = [];
        $again = static function () use ($requests, $request): string {
            try {
                return $requests->once($request, static fn(): string => self::fail('done twice'), static fn(): bool => false) ?? 'done';
            } catch (RequestUnderWayException|RequestUnsureException $refused) {
                return $refused::class;
            }
        };

        $requests->once($request, function () use ($again, &$met): string {
            $met[] = $again();
            // As long as one change may hold a service on the slowest panel: it is at work still.
            Carbon::setTestNow(now()->addSeconds(ProvisioningService::holdSeconds($this->fakeServer('کند', ['meta' => ['timeout' => PanelConnection::MAX_TIMEOUT]]))));
            $met[] = $again();
            // Past any panel's answer: whoever began it is gone.
            Carbon::setTestNow(now()->addMinutes(2));
            $met[] = $again();

            return '7';
        }, static fn(): bool => false);

        self::assertSame([RequestUnderWayException::class, RequestUnderWayException::class, RequestUnsureException::class], $met);
        self::assertSame('7', $again(), 'done after all: answered by what it came to');
        self::assertSame('7', $requests->answered($request));
    }

    public function testAFailedRequestLeavesItsKeyFreeAndAnOldKeyIsForgotten(): void
    {
        $requests = $this->service(KeyedRequests::class);
        $request = KeyedRequest::of('key-1', Bot::MAIN, 'work', ['of' => 1]);
        foreach (['once', 'record'] as $way) {
            try {
                $work = static fn(): string => throw new \RuntimeException('refused');
                $way === 'once' ? $requests->once($request, $work, static fn(): bool => false) : $requests->record($request, $work);
                self::fail('The work\'s own failure comes through.');
            } catch (\RuntimeException $e) {
                self::assertSame('refused', $e->getMessage());
            }
            self::assertNull($requests->answered($request), "{$way}: nothing was done, so the key is free");
        }

        self::assertNull($requests->record($request, static fn(): int => 7));
        self::assertSame('7', $requests->record($request, static fn(): int => 8));
        Carbon::setTestNow(now()->addDays(KeyedRequests::KEEP_DAYS)->subMinute());
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame('7', $requests->answered($request), 'within the week');
        Carbon::setTestNow(now()->addMinutes(2));
        $this->service(ExpireOrdersTask::class)->run();
        self::assertNull($requests->answered($request));
    }

    /**
     * POST `$path` under `$key`, as a panel or the customer's website sends it.
     *
     * @param array<string, mixed>|null $body
     */
    private function keyed(string $path, ?array $body, string $key): ResponseInterface
    {
        return $this->send('POST', $path, $body, ['X-Requested-With' => 'XMLHttpRequest', IdempotencyKey::HEADER => $key]);
    }
}
