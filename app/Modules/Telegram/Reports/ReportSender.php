<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Reports;

use App\Core\Config\Repository as Config;
use App\Core\Database\Lease;
use App\Modules\Support\Enums\TicketStatus;
use App\Modules\Support\Models\Ticket;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Api\Refusal;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Customers\CustomerCards;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Users\Services\CustomerPictures;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * Sends the queued reports to their topics in the report group: the lowest Topic::priority() first, each oldest first,
 * no more than Telegram's 20 a minute per group. A flood limit, an unreachable Telegram or trouble with the group holds
 * every report back for a while (ReportGroup::hold()) — nothing is lost and nothing sleeps; but one that may have arrived
 * each time, its answer never coming, is sent MAX_ATTEMPTS times at most. A deleted topic is made
 * again, a closed one reopened. A report with a picture goes as the photo with the report as caption, or as text when the
 * picture cannot go; markup Telegram cannot parse goes as plain words.
 *
 * Each row is leased while it is sent (longer than a send can take) and marked sent only while still held, so the
 * poller, a cron run and a webhook request never send one twice. Called after every update, after a web request's
 * answer that queued one (SendQueuedReports), and by SendReportsTask.
 */
final class ReportSender
{
    /** Telegram's 20 a minute in a group, less room for the bot's own topic-making and replies. */
    public const PER_MINUTE = Limits::GROUP_PER_MINUTE - 2;

    /**
     * The most Telegram calls one send makes: making its topic (3), posting (3: picture, words, plain words), making or
     * reopening the topic again and posting once more (3 + 3), and taking the settled report's buttons off (1).
     */
    private const CALLS_A_SEND = 3 + 3 + 3 + 3 + 1;

    /**
     * A row whose sends ended this many times without Telegram's word — a crash mid-send, a picture that cannot be read, no
     * answer to a call that may have been carried out — is given up on.
     */
    private const MAX_ATTEMPTS = 3;

    /** Rows looked at for one nobody holds. */
    private const CANDIDATES = 5;

    /** The least a daily report's row is kept (prune()): longer than any day of a clock that moves. */
    private const DAILY_KEEP_DAYS = 2;

    /** Under a report whose picture could not be copied (the customer deleted their message, or blocked the bot). */
    private const NO_PICTURE = '🖼 تصویر کپی نشد؛ در پنل مدیریت دیده می‌شود.';

    /** Under a report whose uploaded picture Telegram would not take as a photo. */
    private const NOT_SENT = '🖼 تصویر فرستاده نشد؛ در پنل مدیریت دیده می‌شود.';

    /** Under a report whose uploaded picture is gone from the shop's files. */
    private const NO_FILE = '🖼 فایل این تصویر روی سرور پیدا نشد.';

    public function __construct(
        private readonly BotApi $api,
        private readonly ReportGroupState $state,
        private readonly ReportGroup $group,
        private readonly ReportTopics $topics,
        private readonly GroupButtons $groupButtons,
        private readonly CustomerPictures $pictures,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Send what waits for up to `$seconds`, as many as this minute has room for; returns how many went out. With nothing
     * waiting it costs two reads (the group's row and the queue), since it runs after every update.
     */
    public function flush(float $seconds = 3.0): int
    {
        $chatId = $this->state->sendingTo();
        if ($chatId === null) {
            return 0;
        }

        $deadline = microtime(true) + $seconds;
        $sent = 0;
        while (microtime(true) < $deadline) {
            $claimed = $this->claimNext();
            if ($claimed === null) {
                break;
            }

            [$message, $lease] = $claimed;
            try {
                $sentId = $this->deliver($message, $lease, $chatId);
            } catch (TelegramApiException $e) {
                if ($this->group->hold($e)) {
                    if ($message->attempts >= self::MAX_ATTEMPTS) {
                        $lease->finish(['failed_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 255)]);
                        $this->logger->warning('Report {id} is given up on: each of its sends may have reached the group', ['id' => $message->id]);
                    }

                    break;
                }
                $lease->finish(['failed_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 255)]);
                $this->logger->warning('Report {id} was refused and dropped: {message}', ['id' => $message->id, 'message' => $e->getMessage()]);

                continue;
            } catch (\Throwable $e) {
                // Not Telegram's word (a picture the shop's files fail to give): a try of this row, which holds up the rest
                // for this run alone, and is given up on in the end.
                $lease->increment('attempts');
                if ($message->attempts >= self::MAX_ATTEMPTS) {
                    $lease->finish(['failed_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 255)]);
                }
                $this->logger->error('Report {id} could not be sent (try {try}): {message}', ['id' => $message->id, 'try' => $message->attempts, 'message' => $e->getMessage(), 'exception' => $e]);

                break;
            } finally {
                $lease->release();
            }

            if ($sentId === null) {
                // Someone else is making the topic right now: everything waits for it, in order.
                break;
            }
            $sent++;
        }
        if ($sent > 0) {
            $this->state->reached();
        }

        return $sent;
    }

    /**
     * Forget rows sent or given up on `$keepDays` ago (but tickets' reports: pruneTickets()) and give up on rows waiting
     * longer than `$waitHours`. Both halves are ranges of the pruning index under a null ticket, so a run with nothing
     * old reads nothing. A daily report's row stays DAILY_KEEP_DAYS at least: it marks its day as reported
     * (DailyReport), and a day of 25 hours would see it go at one day's keeping while still the day it was sent on —
     * and the day reported again.
     */
    public function prune(int $keepDays, int $waitHours): void
    {
        self::old(ReportMessage::query()->whereNull('ticket_id'), $keepDays)
            ->where(static fn(Builder $rows) => $rows->whereNull('ref')->orWhere('ref', 'not like', DailyReport::REF . '%')->orWhere('created_at', '<', now()->subDays(self::DAILY_KEEP_DAYS)))
            ->delete();
        ReportMessage::waiting()->where('created_at', '<', now()->subHours($waitHours))->update(['failed_at' => now(), 'error' => 'Waited too long to be sent.'] + Lease::FREE);
    }

    /**
     * Forget reports of closed (or deleted) tickets sent `$keepDays` ago. Those of an open ticket stay however old: a
     * reply to any of them still answers the ticket (TicketReplies). Runs with the tickets' housekeeping.
     */
    public function pruneTickets(int $keepDays): void
    {
        self::old(ReportMessage::query()->whereNotNull('ticket_id'), $keepDays)
            ->whereNotIn('ticket_id', Ticket::query()->select('id')->where('status', '!=', TicketStatus::Closed->value))
            ->delete();
    }

    /**
     * Of `$query`, what was sent, or given up on without being sent, `$days` ago.
     *
     * @param Builder<ReportMessage> $query
     * @return Builder<ReportMessage>
     */
    private static function old(Builder $query, int $days): Builder
    {
        $old = now()->subDays($days);

        return $query->where(static fn(Builder $rows) => $rows
            ->where('sent_at', '<', $old)
            ->orWhere(static fn(Builder $failed) => $failed->whereNull('sent_at')->where('failed_at', '<', $old)));
    }

    /**
     * How many more this minute takes: the messages sent in it — the reports, and the questions the bot posted —, never
     * a card's buttons recorded on its message (CustomerCards::ONCE_REF), which sent nothing.
     */
    private function room(): int
    {
        return self::PER_MINUTE - ReportMessage::query()
            ->where('sent_at', '>=', now()->subMinute())
            ->where(static fn(Builder $rows) => $rows->whereNull('ref')->orWhere('ref', 'not like', CustomerCards::ONCE_REF . '%'))
            ->count();
    }

    /**
     * Take the first waiting row nobody holds (by priority, then oldest), read again once held (a folded ticket message
     * goes with it) — never a follow-up while the report it replies to is being sent: it would find no message to answer,
     * nor buttons to take off. A row whose sender went quiet holding it counts an attempt, and is given up on after MAX_ATTEMPTS.
     * Null when nothing waits or this minute has no room left.
     *
     * @return array{ReportMessage, Lease}|null
     */
    private function claimNext(): ?array
    {
        $waiting = static fn(Builder $query) => $query->whereNull('sent_at')->whereNull('failed_at');
        $candidates = ReportMessage::waiting()->orderBy('priority')->oldest('id')->limit(self::CANDIDATES)->get();
        if ($candidates->isEmpty() || $this->room() <= 0) {
            return null;
        }

        $held = [];
        foreach ($candidates as $message) {
            if ($message->reply_ref !== null && in_array($message->reply_ref, $held, true)) {
                continue;
            }
            // A row taken while a token is still on it was left by a sender whose time ran out mid-send.
            $abandoned = $message->lease_token !== null;
            $lease = Lease::take($message, $this->leaseSeconds(), $waiting);
            if ($lease === null) {
                $held[] = $message->ref;
                continue;
            }
            if ($abandoned) {
                $lease->increment('attempts');
            }
            if ($message->attempts >= self::MAX_ATTEMPTS) {
                $lease->finish(['failed_at' => now(), 'error' => 'Its sends kept ending without an answer.']);
                continue;
            }

            return [$message, $lease];
        }

        return null;
    }

    /** How long a sender holds a row: CALLS_A_SEND calls at their longest, so nobody takes it over mid-send. */
    private function leaseSeconds(): int
    {
        return self::CALLS_A_SEND * BotApi::longestCall((float) $this->config->get('app.http_timeout', 30));
    }

    /**
     * Post the report in its topic (made or reopened as needed), mark it sent while still held, and take the buttons off
     * the report it settles — but its «⚙️ مدیریت کاربر». Returns the message's id, or null while another process is making
     * the topic.
     *
     * @throws TelegramApiException
     */
    private function deliver(ReportMessage $message, Lease $lease, int $chatId): ?int
    {
        $thread = $this->topics->threadFor($message->topic);
        if ($thread === null) {
            return null;
        }

        $replied = $this->replyTarget($message, $chatId);
        $target = $replied?->message_id;
        try {
            $sentId = $this->post($message, $lease, $chatId, $thread, $target);
        } catch (TelegramApiException $e) {
            if ($e->is(Refusal::ThreadGone)) {
                $this->logger->info('Report topic {topic} (thread {thread}) is gone; making it again', ['topic' => $message->topic->value, 'thread' => $thread]);
                $thread = $this->topics->replaceThread($message->topic, $thread);
                if ($thread === null) {
                    return null;
                }
            } elseif ($e->is(Refusal::TopicClosed)) {
                $this->logger->info('Report topic {topic} (thread {thread}) is closed; opening it again', ['topic' => $message->topic->value, 'thread' => $thread]);
                $this->topics->reopen($thread);
            } else {
                throw $e;
            }
            $sentId = $this->post($message, $lease, $chatId, $thread, $target);
        }

        if (!$lease->finish(['sent_at' => now(), 'chat_id' => $chatId, 'message_id' => $sentId])) {
            // Taken over meanwhile: the new holder marks it and settles the buttons.
            $this->logger->warning('Report {id} went out as message {message}, but another sender holds it now: it may show twice in the group', ['id' => $message->id, 'message' => $sentId]);

            return $sentId;
        }
        if ($message->clears_buttons && $replied !== null && $target !== null) {
            // Its «⚙️ مدیریت کاربر» stays: the customer is still there to manage.
            $this->groupButtons->set($chatId, $target, UserManagement::kept($replied->keyboard ?? []));
        }

        return $sentId;
    }

    /**
     * One send of the report (compose()). One that may have reached the group though no answer came is a try of its row:
     * after MAX_ATTEMPTS of them it is given up on (flush()), rather than shown again after every pause.
     *
     * @throws TelegramApiException
     */
    private function post(ReportMessage $message, Lease $lease, int $chatId, int $thread, ?int $target): int
    {
        try {
            return $this->compose($message, $chatId, $thread, $target);
        } catch (TelegramApiException $e) {
            if ($e->refusal()->isTransient() && !$e->didNothing()) {
                $lease->increment('attempts');
            }
            throw $e;
        }
    }

    /**
     * Post the message with its buttons: the picture captioned with the report (a copy of the customer's message, or an
     * upload sent by its bytes), or the text when there is no picture or it cannot go.
     *
     * @throws TelegramApiException
     */
    private function compose(ReportMessage $message, int $chatId, int $thread, ?int $target): int
    {
        $options = ['message_thread_id' => $thread];
        if ($target !== null) {
            $options['reply_parameters'] = ['message_id' => $target, 'allow_sending_without_reply' => true];
        }
        if ($message->keyboard !== null && $message->keyboard !== []) {
            $options['reply_markup'] = ['inline_keyboard' => $message->keyboard];
        }
        $captioned = ['caption' => $message->text, 'parse_mode' => 'HTML'] + $options;

        if ($message->copy_chat_id !== null && $message->copy_message_id !== null) {
            try {
                return $this->api->copyMessage($chatId, $message->copy_chat_id, $message->copy_message_id, $captioned);
            } catch (TelegramApiException $e) {
                $this->throwUnlessThePicturesOwn($e);
                $this->logger->info('Report {id}: the customer\'s message was not copied ({message}); sending the text', ['id' => $message->id, 'message' => $e->getMessage()]);

                return $this->text($message, $chatId, $message->text . "\n\n" . self::NO_PICTURE, $options);
            }
        }

        if ($message->photo_path !== null) {
            $bytes = $this->pictures->readReference($message->photo_path);
            if ($bytes === null) {
                $this->logger->warning('Report {id}: the uploaded picture {name} is gone; sending the text', ['id' => $message->id, 'name' => $message->photo_path]);

                return $this->text($message, $chatId, $message->text . "\n\n" . self::NO_FILE, $options);
            }
            try {
                return (int) ($this->api->sendPhoto($chatId, $bytes, basename($message->photo_path), $captioned)['message_id'] ?? 0);
            } catch (TelegramApiException $e) {
                $this->throwUnlessThePicturesOwn($e);
                $this->logger->info('Report {id}: the uploaded picture was not taken as a photo ({message}); sending the text', ['id' => $message->id, 'message' => $e->getMessage()]);

                return $this->text($message, $chatId, $message->text . "\n\n" . self::NOT_SENT, $options);
            }
        }

        return $this->text($message, $chatId, $message->text, $options);
    }

    /**
     * A refused picture: Telegram out of reach or asking to wait, or the topic gone or closed, goes up (the text would
     * fare no better, and the topic is made or opened again); any other refusal lets the report go as text. A copy's
     * "forbidden" or "chat not found" may be the customer's chat it is copied from (they blocked the bot, their account is
     * gone) as well as the group: the text tells them apart — refused in turn, the group's trouble holds everything.
     *
     * @throws TelegramApiException
     */
    private function throwUnlessThePicturesOwn(TelegramApiException $e): void
    {
        if ($e->refusal()->isTransient() || $e->is(Refusal::ThreadGone, Refusal::TopicClosed)) {
            throw $e;
        }
    }

    /**
     * The report as a message — as plain words when Telegram cannot parse its markup.
     *
     * @param array<string, mixed> $options
     * @throws TelegramApiException
     */
    private function text(ReportMessage $message, int $chatId, string $text, array $options): int
    {
        $options += BotApi::NO_LINK_PREVIEW;

        try {
            $sent = $this->api->sendMessage($chatId, $text, $options);
        } catch (TelegramApiException $e) {
            if (!$e->is(Refusal::Unparsable)) {
                throw $e;
            }
            $this->logger->warning('Report {id}: Telegram could not parse its markup ({message}); sent as plain words', ['id' => $message->id, 'message' => $e->getMessage()]);
            $sent = $this->api->sendText($chatId, TelegramHtml::visible($text), $options);
        }

        return (int) ($sent['message_id'] ?? 0);
    }

    /** The report a follow-up report (a receipt's verdict) replies to, when that one went to this group. */
    private function replyTarget(ReportMessage $message, int $chatId): ?ReportMessage
    {
        if ($message->reply_ref === null) {
            return null;
        }

        return ReportMessage::query()->where('ref', $message->reply_ref)->where('chat_id', $chatId)->whereNotNull('message_id')->latest('id')->first();
    }
}
