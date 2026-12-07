<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

use App\Modules\Providers\Drivers\Custom\Answer;
use App\Modules\Providers\Drivers\Custom\Paths;

/**
 * How an answer says something the recipe names (no such user, a name taken): its status is one listed, and/or the value
 * at a path holds `contains` (any case) — at least one of the two, and both must hold when both are given. Path "" is
 * the whole answer (the text of one that is no JSON); words given without a path are looked for there. A web page (a
 * body that starts with `<`: a web server's or a proxy's error page) is never the panel's word and matches nothing — it
 * reads as an unexpected answer, never as "no such user".
 */
final readonly class AnswerMatch
{
    /** @param list<int> $status */
    public function __construct(
        public array $status = [],
        public ?string $path = null,
        public string $contains = '',
    ) {}

    public static function read(mixed $raw, string $where, Problems $problems): ?self
    {
        $raw = $problems->object($raw, $where, ['status', 'path', 'contains']);
        if ($raw === null) {
            return null;
        }
        $status = [];
        $listed = $raw['status'] ?? [];
        if (!is_array($listed) || !array_is_list($listed) || count($listed) > 20) {
            $problems->add("{$where} › کدهای وضعیت", 'باید فهرستی از کدهای وضعیت باشد (مثل [404])، حداکثر 20 تا.');
        } else {
            foreach ($listed as $code) {
                if (!is_int($code) || $code < 100 || $code > 599) {
                    $problems->add("{$where} › کدهای وضعیت", 'هر کد وضعیت عددی بین 100 و 599 است.');

                    continue;
                }
                $status[] = $code;
            }
        }
        $contains = $problems->text($raw['contains'] ?? null, "{$where} › که این متن را دارد", required: false, max: 200) ?? '';
        // Words without a path are looked for in the whole answer.
        $path = isset($raw['path']) ? $problems->path($raw['path'], "{$where} › مسیر در جواب") : ($contains !== '' ? '' : null);
        if ($path !== null && $contains === '') {
            // A path without the words to look for says nothing: beside a status it is left out, alone it is refused.
            if ($status === []) {
                $problems->add("{$where} › که این متن را دارد", 'متنی که جواب در این مسیر باید داشته باشد را بدهید.');

                return null;
            }
            $path = null;
        }
        if ($status === [] && $path === null) {
            $problems->add($where, 'کدهای وضعیت یا متنی را که جواب باید داشته باشد بدهید.');

            return null;
        }

        return new self(array_values(array_unique($status)), $path, $contains);
    }

    /** Whether `$answer` says it: a status listed (when any is) and the words at the path (when a path is given). */
    public function matches(Answer $answer): bool
    {
        if (self::isPage($answer)) {
            return false;
        }
        if ($this->status !== [] && !in_array($answer->status, $this->status, true)) {
            return false;
        }
        if ($this->path === null || $this->contains === '') {
            return $this->status !== [];
        }
        if (!$answer->isJson) {
            return $this->path === '' && mb_stripos($answer->body, $this->contains) !== false;
        }
        [$found, $value] = Paths::get($answer->json, $this->path);

        return $found && mb_stripos(Paths::text($value), $this->contains) !== false;
    }

    /**
     * Whether `$answer` is a web page rather than the panel's word: no JSON, and its first character but a byte-order
     * mark and blanks is `<` — an HTML or XML document, as a web server, a proxy or a login page answers. JSON is the
     * panel's word whatever type it is sent as.
     */
    public static function isPage(Answer $answer): bool
    {
        if ($answer->isJson) {
            return false;
        }
        $start = str_starts_with($answer->body, "\xEF\xBB\xBF") ? substr($answer->body, 3, 1024) : substr($answer->body, 0, 1024);

        return str_starts_with(ltrim($start), '<');
    }

    /** @return array{status?: list<int>, path?: string, contains?: string} */
    public function toArray(): array
    {
        return ($this->status !== [] ? ['status' => $this->status] : []) + ($this->path !== null ? ['path' => $this->path, 'contains' => $this->contains] : []);
    }
}
