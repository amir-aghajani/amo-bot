<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedTicket;
use App\Modules\Support\Enums\TicketAuthor;
use App\Modules\Support\Enums\TicketChannel;
use App\Modules\Support\Enums\TicketStatus;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Support\Services\Tickets;
use App\Support\Persian;
use App\Support\Text;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;

/**
 * The tickets stage: each of the other bot's support conversations made a ticket of its customer's history, quietly —
 * nobody is told, the report group hears nothing, and nothing lands in support's queue: it comes answered (support
 * wrote last) or closed, read on both sides, at the times the other bot kept. Written as a ticket's rows, held to the
 * shop's limits for one (Tickets: a subject's length, a message's, how many a ticket holds — a longer conversation its
 * latest ones, the cut named in the report), not through Tickets itself, whose every way in tells someone. Each
 * customer message was written in the bot, each answer from its management; a picture of the other bot's is a word in
 * its place (its Telegram file id is that bot's alone). A conversation whose customer did not come is named in the
 * report — one whose customer the owner deleted since, or a reseller bot's customer's left out, only counted.
 */
final class TicketWriter
{
    private const KIND = 'tickets';

    private const CUT = '«%s»: از %s پیامش %s پیام آخر آمد؛ هر تیکت حداکثر همین تعداد پیام نگه می‌دارد.';

    public function __construct(
        private readonly Links $links,
        private readonly ConnectionInterface $db,
    ) {}

    public function write(Run $run, ImportedTicket $ticket): void
    {
        if ($run->broughtBefore(Links::TICKET, self::KIND, $ticket->key, Ticket::class)) {
            return;
        }
        $subject = Text::fit($ticket->subject, Tickets::SUBJECT_MAX, true);
        $customer = $this->links->customer($run->import, $ticket->customerKey);
        if ($customer === null) {
            // A customer brought and deleted by the owner since takes their history with them (brought once); a reseller
            // bot's, not chosen, theirs.
            $reason = match (true) {
                $this->links->brought($run->import, Links::CUSTOMER, $ticket->customerKey) => ProblemReason::Removed,
                $ticket->reseller !== null && !$run->choices->on('resellers') => ProblemReason::Reseller,
                default => ProblemReason::NoCustomer,
            };
            $run->skipped(self::KIND, $ticket->key, $reason, Run::isolate($ticket->customerKey) . ": «{$subject}»");

            return;
        }
        $cut = max(0, count($ticket->messages) - Tickets::MESSAGES_MAX);
        $messages = array_slice($ticket->messages, $cut);
        if ($messages === []) {
            $run->skipped(self::KIND, $ticket->key, ProblemReason::Unreadable, "«{$subject}»");

            return;
        }

        [$first, $last] = self::span($ticket->messages);
        $times = self::times($messages, $first);
        $answered = !$ticket->closed && $messages[array_key_last($messages)]['staff'];

        $this->db->transaction(function () use ($run, $ticket, $customer, $subject, $messages, $times, $first, $last, $answered): void {
            $made = (new Ticket())->forceFill([
                'user_id' => $customer,
                'subject' => $subject,
                'status' => $answered ? TicketStatus::Answered : TicketStatus::Closed,
                'last_message_at' => $last,
                'customer_unread' => false,
                'support_read_at' => $last,
                'closed_at' => $answered ? null : $last,
                'created_at' => $first,
                'updated_at' => $last,
            ]);
            $made->save();
            foreach ($messages as $n => $message) {
                (new TicketMessage())->forceFill([
                    'ticket_id' => $made->id,
                    'author' => $message['staff'] ? TicketAuthor::Support : TicketAuthor::Customer,
                    'reviewer' => null,
                    'body' => Text::fit($message['text'], Tickets::BODY_MAX),
                    'channel' => $message['staff'] ? TicketChannel::Manage : TicketChannel::Bot,
                    'created_at' => $times[$n],
                ])->save();
            }
            $this->links->add($run->import, Links::TICKET, $ticket->key, $made->id);
        });
        $run->created(self::KIND);
        if ($cut > 0) {
            $run->problem(self::KIND, $ticket->key, ProblemReason::Refused, sprintf(self::CUT, $subject, Persian::number(count($ticket->messages)), Persian::number(Tickets::MESSAGES_MAX)));
        }
    }

    /**
     * When the conversation began and when it was last written in, by the earliest and the latest time the other bot
     * kept of it — now, with none at all.
     *
     * @param list<array{staff: bool, text: string, at: \DateTimeImmutable|null}> $messages
     * @return array{Carbon, Carbon}
     */
    private static function span(array $messages): array
    {
        $first = null;
        $last = null;
        foreach ($messages as $message) {
            if ($message['at'] !== null) {
                $at = Carbon::instance($message['at'])->utc();
                $first = $first === null || $at->lt($first) ? $at : $first;
                $last = $last === null || $at->gt($last) ? $at : $last;
            }
        }
        $first ??= now();

        return [$first, $last ?? $first];
    }

    /**
     * Each message's time as the other bot kept it; one it kept none for, the one before it's (the conversation's first,
     * for none before).
     *
     * @param non-empty-list<array{staff: bool, text: string, at: \DateTimeImmutable|null}> $messages
     * @return non-empty-list<Carbon>
     */
    private static function times(array $messages, Carbon $first): array
    {
        $times = [];
        $before = $first;
        foreach ($messages as $message) {
            $before = $message['at'] === null ? $before : Carbon::instance($message['at'])->utc();
            $times[] = $before;
        }

        return $times;
    }
}
