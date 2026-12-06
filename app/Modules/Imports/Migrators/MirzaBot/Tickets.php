<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

use App\Modules\Imports\Records\ImportedTicket;
use App\Modules\Imports\Staging\Staged;
use App\Modules\Support\Services\Tickets as ShopTickets;
use App\Support\Persian;

/**
 * A bot of MirzaBot's line's support conversations (`support_message`), one a customer's tracking code, as the
 * customers' history. MirzaBot keeps a row for each message of the customer's, its staff's one answer beside it
 * (`result`; «0» or nothing for none) — a reply of the customer's is a row under a code of its own (index.php,
 * `getextuserfors`) —; Faoxima a row for each message, `result` saying whose («user», «admin»), its subject and its
 * pictures and videos as marks in the text (`[[subj:…]]`, `[[photo:<file id>]]`), rows of MirzaBot's shape from before
 * beside them. Every row names the thread's customer (`iduser`; Faoxima's answers too, copied from the thread), so two
 * customers whose codes happen to match are two threads. A thread stands as its last row says (`status`): answered,
 * when support wrote last in it; anything else closed — never one waiting on support. Times are the bot's
 * `Y/m/d H:i:s`, Tehran's (date(), its time zone set in index.php).
 */
final class Tickets
{
    private const ZONE = 'Asia/Tehran';

    private const ANSWERED = 'answered';

    /** A thread still waiting on support, by its last row's `status`. */
    private const AWAITING = ['unseen', 'customerresponse', 'pending'];

    /** Faoxima's word of whose a row is (`result`). */
    private const CUSTOMER = 'user';
    private const STAFF = 'admin';

    /** What a picture or video of Faoxima's stands as in a message: its file id is the other bot's alone. */
    private const PLACEHOLDERS = ['photo' => '[تصویر]', 'video' => '[ویدیو]'];
    private const FILE = '[فایل]';

    /** A thread's subject when nothing of it makes one. */
    private const NO_SUBJECT = 'پیام پشتیبانی';

    private const AWAITING_NOTE = '%s تیکت در ربات قبلی هنوز منتظر جواب پشتیبانی بود؛ اینجا بسته می‌آید تا در صف پشتیبانی ننشیند، و به کسی خبری داده نمی‌شود. اگر هنوز جوابی لازم است، در «پشتیبانی» با «باز کردن دوباره» بازش کنید.';

    /**
     * Each thread whose last row comes after `$after`, under that row's key (Staged's seq), once that row is read — so a
     * thread is never cut in two when the import resumes. The table is read twice: once for where each thread begins and
     * ends (bounds()), then from the first thread still to come, holding only the messages of the threads not ended yet.
     * A thread with no words is passed over. `$marked`: Faoxima's rows.
     *
     * @return iterable<int, ImportedTicket>
     */
    public static function tickets(Staged $staged, int $after = 0, bool $marked = false): iterable
    {
        [$firsts, $lasts] = self::bounds($staged);
        $from = null;
        foreach ($lasts as $thread => $last) {
            if ($last > $after) {
                $from = $from === null ? $firsts[$thread] : min($from, $firsts[$thread]);
            }
        }
        if ($from === null) {
            return;
        }
        $open = [];
        $resellers = null;
        foreach ($staged->rows('support_message', $from - 1) as $seq => $row) {
            $thread = self::thread($seq, $row);
            $last = $lasts[$thread] ?? $seq;
            if ($last <= $after) {
                continue;
            }
            $open[$thread] ??= ['customer' => trim((string) ($row['iduser'] ?? '')), 'department' => Cell::text($row['name_departman'] ?? null), 'subject' => null, 'messages' => []];
            if ($marked) {
                $open[$thread]['subject'] ??= self::subjectMark($row);
            }
            array_push($open[$thread]['messages'], ...self::messages($row, $marked));
            if ($seq < $last) {
                continue;
            }
            ['customer' => $customer, 'department' => $department, 'subject' => $subject, 'messages' => $messages] = $open[$thread];
            unset($open[$thread]);
            if ($messages !== []) {
                $resellers ??= self::resellers($staged, $lasts, $after);
                yield $seq => self::ticket($thread, $customer, $subject, $department, $messages, self::state($row), $resellers);
            }
        }
    }

    /** How many threads come as tickets (tickets()), counted without holding a thread's messages. */
    public static function count(Staged $staged, bool $marked = false): int
    {
        return count(self::census($staged, $marked));
    }

    /** How many of the threads that come were still waiting on support: they come closed. */
    public static function awaiting(Staged $staged, bool $marked = false): int
    {
        return count(array_filter(self::census($staged, $marked)));
    }

    /** @return list<string> What the owner is told of the threads: those still waiting on support, which come closed. */
    public static function warnings(Staged $staged, bool $marked = false): array
    {
        $awaiting = self::awaiting($staged, $marked);

        return $awaiting > 0 ? [sprintf(self::AWAITING_NOTE, Persian::number($awaiting))] : [];
    }

    /**
     * A row's thread: its code and its customer (`code|customer`) — a row without a code a thread of its own, by its id
     * (its seq when it has none): what a later import of the bot knows it by, as no seq is (a newer backup is staged
     * anew). Never a number, so never an array's integer key.
     *
     * @param array<string, ?string> $row
     */
    private static function thread(int $seq, array $row): string
    {
        return (Cell::text($row['Tracking'] ?? null) ?? '#' . (Cell::text($row['id'] ?? null) ?? $seq)) . '|' . trim((string) ($row['iduser'] ?? ''));
    }

    /**
     * Where each thread begins and ends, by its first and its last row's seq — the table read once, no row held.
     *
     * @return array{array<string, int>, array<string, int>}
     */
    private static function bounds(Staged $staged): array
    {
        $firsts = [];
        $lasts = [];
        foreach ($staged->rows('support_message') as $seq => $row) {
            $thread = self::thread($seq, $row);
            $firsts[$thread] ??= $seq;
            $lasts[$thread] = $seq;
        }

        return [$firsts, $lasts];
    }

    /**
     * The threads that come (one with words), each with whether it was still waiting on support — its last row says so,
     * or says answered while the customer wrote last (ticket() closes both) — the table read once, no row held.
     *
     * @return array<string, bool>
     */
    private static function census(Staged $staged, bool $marked): array
    {
        $staffLast = [];
        $states = [];
        foreach ($staged->rows('support_message') as $seq => $row) {
            $thread = self::thread($seq, $row);
            $messages = self::messages($row, $marked);
            if ($messages !== []) {
                $staffLast[$thread] = $messages[array_key_last($messages)]['staff'];
            }
            $states[$thread] = self::state($row);
        }
        $waiting = [];
        foreach ($staffLast as $thread => $staff) {
            $state = $states[$thread];
            $waiting[$thread] = in_array($state, self::AWAITING, true) || ($state === self::ANSWERED && !$staff);
        }

        return $waiting;
    }

    /**
     * A thread as a ticket: its subject (Faoxima's own, else the customer's first message, else its department) and its
     * state — answered only when support wrote last and its last row says so.
     *
     * @param non-empty-list<array{staff: bool, text: string, at: \DateTimeImmutable|null}> $messages
     * @param array<string, string> $resellers The reseller bot of each customer who is a reseller bot's alone
     */
    private static function ticket(string $key, string $customer, ?string $subject, ?string $department, array $messages, string $state, array $resellers): ImportedTicket
    {
        return new ImportedTicket(
            key: $key,
            customerKey: $customer,
            subject: self::subject($subject, self::firstWords($messages), $department),
            messages: $messages,
            closed: !($messages[array_key_last($messages)]['staff'] && $state === self::ANSWERED),
            reseller: $resellers[$customer] ?? null,
        );
    }

    /**
     * A row's messages: Faoxima's one, whose `result` says whose; else the customer's words with support's answer beside
     * them (`result`, «0» for none) — MirzaBot's `result` is always its answer.
     *
     * @param array<string, ?string> $row
     * @return list<array{staff: bool, text: string, at: \DateTimeImmutable|null}>
     */
    private static function messages(array $row, bool $marked): array
    {
        $at = self::moment($row['time'] ?? null);
        $text = (string) ($row['text'] ?? '');
        $result = trim((string) ($row['result'] ?? ''));
        $messages = [];
        if ($marked) {
            $text = self::unmarked($text);
            $whose = strtolower($result);
            if ($whose === self::CUSTOMER || $whose === self::STAFF) {
                self::add($messages, $whose === self::STAFF, $text, $at);

                return $messages;
            }
        }
        self::add($messages, false, $text, $at);
        if ($result !== '' && $result !== '0') {
            self::add($messages, true, $marked ? self::unmarked($result) : $result, $at);
        }

        return $messages;
    }

    /**
     * The reseller bot of each customer of the threads still to come who is a reseller bot's alone (People::customer()):
     * their conversations come only with them. The customers' rows are read once; the invoices (People::customer() reads
     * them all) only when such a customer came by a reseller bot at all (`bottype`).
     *
     * @param array<string, int> $lasts Each thread's last row's seq
     * @return array<string, string>
     */
    private static function resellers(Staged $staged, array $lasts, int $after): array
    {
        $wanted = [];
        foreach ($lasts as $thread => $last) {
            if ($last > $after) {
                $wanted[substr($thread, (int) strrpos($thread, '|') + 1)] = true;
            }
        }
        $people = People::of($staged);
        $resellers = [];
        foreach ($staged->rows('user') as $row) {
            $key = trim((string) ($row['id'] ?? ''));
            if (isset($wanted[$key]) && $people->reseller($row['bottype'] ?? null) !== null) {
                $reseller = $people->customer($row)->reseller;
                if ($reseller !== null) {
                    $resellers[$key] = $reseller;
                }
            }
        }

        return $resellers;
    }

    /** The first of the subjects long enough to be one (a ticket's shortest), else NO_SUBJECT. */
    private static function subject(?string ...$candidates): string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null && mb_strlen($candidate) >= ShopTickets::SUBJECT_MIN) {
                return $candidate;
            }
        }

        return self::NO_SUBJECT;
    }

    /**
     * Faoxima's subject mark in a row's text (`[[subj:…]]`); null for none.
     *
     * @param array<string, ?string> $row
     */
    private static function subjectMark(array $row): ?string
    {
        return preg_match('/\[\[subj:([^\]]*)\]\]/u', (string) ($row['text'] ?? ''), $match) === 1 ? Cell::text($match[1]) : null;
    }

    /**
     * A message added, its line breaks made one kind — one with no words is none.
     *
     * @param list<array{staff: bool, text: string, at: \DateTimeImmutable|null}> $messages
     */
    private static function add(array &$messages, bool $staff, string $text, ?\DateTimeImmutable $at): void
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text !== '') {
            $messages[] = ['staff' => $staff, 'text' => $text, 'at' => $at];
        }
    }

    /** Faoxima's text without its subject mark, each picture or video mark a word in its place. */
    private static function unmarked(string $text): string
    {
        $text = (string) preg_replace('/\[\[subj:[^\]]*\]\]/u', '', $text);

        return (string) preg_replace_callback('/\[\[(\w+):[^\]]*\]\]/u', static fn(array $mark): string => self::PLACEHOLDERS[strtolower($mark[1])] ?? self::FILE, $text);
    }

    /**
     * The customer's first message on one line (the ticket cuts it to a subject's length).
     *
     * @param list<array{staff: bool, text: string, at: \DateTimeImmutable|null}> $messages
     */
    private static function firstWords(array $messages): ?string
    {
        foreach ($messages as $message) {
            if (!$message['staff']) {
                return trim((string) preg_replace('/\s+/u', ' ', $message['text']));
            }
        }

        return null;
    }

    /** @param array<string, ?string> $row */
    private static function state(array $row): string
    {
        return strtolower(trim((string) ($row['status'] ?? '')));
    }

    /**
     * A row's time: the bot's `Y/m/d H:i:s` in Tehran's time, or unix seconds; null for anything else — a Jalali date
     * among them, which the line never writes here.
     */
    private static function moment(?string $value): ?\DateTimeImmutable
    {
        $text = trim((string) $value);
        if (preg_match('#^\d{4}/\d{1,2}/\d{1,2} \d{1,2}:\d{2}:\d{2}$#', $text) !== 1) {
            return Cell::moment($text);
        }
        $at = \DateTimeImmutable::createFromFormat('!Y/m/d H:i:s', $text, new \DateTimeZone(self::ZONE));
        $errors = \DateTimeImmutable::getLastErrors();

        return $at !== false && ($errors === false || $errors['warning_count'] + $errors['error_count'] === 0) && (int) $at->format('Y') >= 2000 ? $at : null;
    }
}
