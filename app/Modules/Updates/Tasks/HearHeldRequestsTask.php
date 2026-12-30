<?php

declare(strict_types=1);

namespace App\Modules\Updates\Tasks;

use App\Core\Application;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Updates\HeldRequests;
use App\Support\Persian;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * What the payment gateways said while an update held the shop (HeldRequests), heard once it is open: each request through
 * the app's own HTTP kernel, so by the very controller that would have answered it — its secret, signature and key checked
 * there —, in the order they came. Answered, whatever it was told (a forged one is refused), it is over; one the shop
 * failed at is heard again by the next runs, TRIES times at most, then told to the report group. Nothing of a request is
 * logged but its kind. What every scheduler run begins with (Scheduler::first()), so no payment is given up on before what was said of it is heard.
 */
final class HearHeldRequestsTask implements Task
{
    /** How many runs hear a request the shop fails at before it is given up on. */
    public const TRIES = 10;

    /** sprintf'd with the kind and how many runs tried. */
    public const GIVEN_UP = "⚠️ <b>خبر یک درگاه پس از به‌روزرسانی ثبت نشد</b>\nهنگام به‌روزرسانی فروشگاه، خبری از درگاه پرداخت رسید (\u{2068}%s\u{2069}) و نگه داشته شد، ولی پس از %s بار تلاش ثبت نشد. پرداخت‌های زمان به‌روزرسانی را در پنل درگاه با صفحه «پرداخت‌ها» مقایسه کنید؛ دلیل خطا در لاگ فروشگاه است.";

    /** sprintf'd with the kind: one never heard, its file no longer to be read. */
    public const UNREADABLE = "⚠️ <b>خبر یک درگاه پس از به‌روزرسانی ثبت نشد</b>\nهنگام به‌روزرسانی فروشگاه، خبری از درگاه پرداخت رسید (\u{2068}%s\u{2069}) و نگه داشته شد، ولی فایل آن بعد از به‌روزرسانی خوانده نشد و این خبر دیگر در دسترس نیست. پرداخت‌های زمان به‌روزرسانی را در پنل درگاه با صفحه «پرداخت‌ها» مقایسه کنید.";

    public const NO_ROOM = "⚠️ <b>بعضی خبرهای درگاه‌ها هنگام به‌روزرسانی نگه داشته نشد</b>\nتعداد خبرها از ظرفیت بیشتر بود. پرداخت‌های زمان به‌روزرسانی را در پنل درگاه‌ها با صفحه «پرداخت‌ها» مقایسه کنید.";

    /** The address a request heard so comes from (TEST-NET-1): no loopback one, which is the owner's own machine's. */
    private const ADDRESS = '192.0.2.1';

    public function __construct(
        private readonly Application $app,
        private readonly HeldRequests $requests,
        private readonly Budget $budget,
        private readonly ShopReports $reports,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(): void
    {
        $kept = $this->requests->kept();
        if ($this->requests->wasFull()) {
            $this->tell(self::NO_ROOM);
        }
        $lock = $kept === [] ? null : $this->requests->hearing();
        if ($lock === null) {
            return;
        }
        try {
            $until = $this->budget->deadline();
            foreach ($kept as $file) {
                if (microtime(true) >= $until) {
                    return;
                }
                $this->hear($file);
            }
        } finally {
            $lock->release();
        }
    }

    private function hear(string $file): void
    {
        $kind = HeldRequests::kindOf($file);
        $taken = $this->requests->take($file);
        if ($taken === null) {
            $this->logger->error('A request kept while an update held the shop ({kind}) could not be read again, and is gone', ['kind' => $kind]);
            $this->tell(sprintf(self::UNREADABLE, $kind));

            return;
        }
        $status = $this->answer($taken['request']);
        if ($status < 500) {
            $this->logger->info('A request kept while an update held the shop ({kind}) was heard: {status}', ['kind' => $kind, 'status' => $status]);
            $this->requests->done($taken['file']);

            return;
        }
        $tries = $taken['heard'] + 1;
        $this->logger->warning('A request kept while an update held the shop ({kind}) failed as it was heard: {status}, try {try} of {tries}', ['kind' => $kind, 'status' => $status, 'try' => $tries, 'tries' => self::TRIES]);
        if ($tries >= self::TRIES) {
            $this->requests->done($taken['file']);
            $this->tell(sprintf(self::GIVEN_UP, $kind, Persian::number($tries)));
        }
    }

    /** @param array{method: string, path: string, query: string, headers: array<string, string>, body: string} $kept */
    private function answer(array $kept): int
    {
        $address = 'http://localhost' . $this->app->container()->get('http.base_path') . $kept['path'];
        $request = (new ServerRequestFactory())
            ->createServerRequest($kept['method'], $address . ($kept['query'] === '' ? '' : '?' . $kept['query']), ['REMOTE_ADDR' => self::ADDRESS])
            ->withBody((new StreamFactory())->createStream($kept['body']));
        // A browser that asked for a page is gone: with nobody to read the answer, what comes of it is told to the customer.
        foreach (array_diff_key($kept['headers'], ['accept' => true]) as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        // PHP parses a form as it takes a request; here nobody has.
        if (str_starts_with(strtolower($request->getHeaderLine('Content-Type')), 'application/x-www-form-urlencoded')) {
            parse_str($kept['body'], $form);
            $request = $request->withParsedBody($form);
        }

        return $this->app->http()->handle($request)->getStatusCode();
    }

    /** To the main shop's «خطاها»: which shop a request is of, its controller alone knows. */
    private function tell(string $text): void
    {
        CurrentBot::run(CurrentBot::main(), fn() => $this->reports->notice(Topic::Errors, $text));
    }
}
