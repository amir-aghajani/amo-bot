<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Answer;
use App\Modules\Providers\Drivers\Custom\CustomClient;
use App\Modules\Providers\Drivers\Custom\Paths;
use App\Modules\Providers\Drivers\Custom\Reader;
use App\Modules\Providers\Drivers\Custom\Recipe\ListMap;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Recipe\Request;
use App\Modules\Providers\Drivers\Custom\Trial\StepFailed;
use App\Modules\Providers\Drivers\Custom\Trial\Steps;
use App\Modules\Providers\Drivers\Custom\Vars;
use App\Modules\Providers\Drivers\Custom\Words;

/**
 * One run of LiveChecks: the client it sends through (watched: each check's last request and answer, secrets masked), the
 * recipe as the answers correct it, and what it found — its checks, the findings its corrections are, its notes.
 */
final class LiveRun
{
    /** Where the editor shows a part a real answer corrected. */
    private const PARTS = [
        'list.items' => 'خواندن جواب › لیست کاربرها › جای کاربرها',
        'list.total' => 'خواندن جواب › لیست کاربرها › تعداد کل کاربرها',
        'user.root' => 'خواندن جواب › جای کاربر در جواب',
        'packages.items' => 'خواندن جواب › پکیج‌ها › جای پکیج‌ها',
    ];

    /** A key a panel writes a list's total under. */
    private const TOTAL = '/^(total|count|total_?count|records_?total|total_?(items|records|rows|users|clients|results))\z/i';

    /** The most of an answer an entry shows, in characters. */
    private const EXCERPT_MOST = 600;

    /** @var list<array{step: string, label: string, ok: bool, note: string, request: string|null, status: int|null, excerpt: string|null}> */
    private array $checks = [];

    /** @var list<array{part: string, label: string, state: string, note: string, source: string|null}> */
    private array $findings = [];

    /** @var list<string> */
    private array $notes = [];

    private readonly Steps $steps;

    /**
     * @param array<string, mixed> $recipe
     * @param list<Operation> $operations The description's operations (LiveChecks::mayTry())
     */
    public function __construct(
        public readonly CustomClient $client,
        /** The panel's address, which a check's request is shown under. */
        private readonly string $base,
        /** The recipe, as the answers so far corrected it. */
        public array $recipe,
        private readonly array $operations = [],
    ) {
        $this->steps = new Steps();
        $this->steps->watch($client);
    }

    /**
     * Run check `$step`: `$do` reads, or throws why it failed (a panel's failure, worded for the owner; StepFailed);
     * `$passed` says what it read (what `$do` answered) once it passed. Whether it passed.
     *
     * @param \Closure(): (array<string, mixed>|null) $do
     * @param \Closure(array<string, mixed>|null): string $passed
     */
    public function check(string $step, \Closure $do, \Closure $passed): bool
    {
        $ok = $this->steps->run($step, $do);
        $all = $this->steps->all();
        $shown = $all[count($all) - 1];
        $request = $shown['request'];
        $answer = $shown['answer'];
        $this->checks[] = [
            'step' => $step,
            'label' => LiveChecks::LABELS[$step],
            'ok' => $ok,
            'note' => $this->client->masked($ok ? $passed($shown['read']) : (string) $shown['problem']),
            'request' => is_array($request) ? $request['method'] . ' ' . $this->under((string) $request['url']) : null,
            'status' => $shown['status'],
            'excerpt' => $answer !== null && mb_strlen($answer) > self::EXCERPT_MOST ? mb_substr($answer, 0, self::EXCERPT_MOST) . '…' : $answer,
        ];

        return $ok;
    }

    /** Say what was passed over, and why. */
    public function note(string $note): void
    {
        $this->notes[] = $note;
    }

    /** The recipe's read `$key` when it is whole and the checks may send it (LiveChecks::mayTry()); else null. */
    public function read(string $key): ?Request
    {
        $request = $this->whole($key);

        return $request !== null && LiveChecks::mayTry($request, $this->recipe, $this->operations) ? $request : null;
    }

    /** The recipe's read `$key` for the check `$step` (read()): null when it is not sent, why said in a note. */
    public function wanted(string $key, string $step): ?Request
    {
        $request = $this->read($key);
        if ($request === null) {
            $this->note(sprintf('«%s» بررسی نشد: %s', LiveChecks::LABELS[$step], $this->reason($key)));
        }

        return $request;
    }

    /** The recipe's request `$key`; null when it has none, or one not whole. */
    private function whole(string $key): ?Request
    {
        $raw = $this->recipe['requests'][$key] ?? null;

        return $raw === null ? null : LiveChecks::whole(fn(Problems $own): ?Request => Request::read($raw, $key, $own, isset($this->recipe['packages'])));
    }

    /** Why the read `$key` is not sent: the recipe has none, it is not whole, or the checks may not send it. */
    public function reason(string $key): string
    {
        $request = $this->whole($key);

        return match (true) {
            !isset($this->recipe['requests'][$key]) => sprintf('دستورها درخواست «%s» ندارند.', Request::LABELS[$key]),
            $request === null => sprintf('درخواست «%s» هنوز کامل نیست.', Request::LABELS[$key]),
            $request->method !== 'GET' => sprintf('درخواست «%s» با %s فرستاده می‌شود و بررسی خودکار فقط درخواست‌های %s را می‌فرستد؛ آن را با «گرفتن جواب از پنل» در ویرایشگر بفرستید.', Request::LABELS[$key], Problems::latin($request->method), Problems::latin('GET')),
            default => sprintf('درخواست «%s» (مسیرش یا آنچه توضیح API درباره‌اش گفته) به کاری جز خواندن می‌ماند؛ اگر فقط می‌خواند، آن را با «گرفتن جواب از پنل» در ویرایشگر بفرستید.', Request::LABELS[$key]),
        };
    }

    /**
     * The values a read of `$part` (list, packages) is sent with: its first page when it pages — of the size the part
     * gives (none: noted, null) —, else none.
     */
    public function firstPage(Request $request, string $part, string $sizeLabel): ?Vars
    {
        if (!$request->paged()) {
            return Vars::panel();
        }
        $size = $this->recipe[$part]['page_size'] ?? null;
        if (is_int($size) && $size >= 1 && $size <= ListMap::PAGE_MOST) {
            return Vars::page(1, $size);
        }
        $this->note(sprintf('«%s» بررسی نشد: درخواستش صفحه به صفحه است اما «%s» داده نشده است.', LiveChecks::LABELS[$part], $sizeLabel));

        return null;
    }

    /**
     * The panel's answer to `$request`: no redirect, a 2xx — any other a failure, quoting the panel's words with every
     * secret masked.
     *
     * @throws StepFailed
     */
    public function send(Request $request, Vars $vars): Answer
    {
        $answer = $this->client->send($request, $vars);
        if ($answer->redirects()) {
            throw new StepFailed(sprintf('پنل درخواست را به %s هدایت کرد (HTTP %d)؛ آدرس پنل را بررسی کنید.', $answer->location !== '' ? $this->client->masked($answer->location) : 'جای دیگری', $answer->status));
        }
        if (!$answer->succeeded()) {
            $message = $this->recipe['errors']['message'] ?? null;
            $words = Words::of($answer, is_string($message) ? $message : null, $this->client->masked(...));

            throw new StepFailed(sprintf('پنل با HTTP %d جواب داد.', $answer->status) . ($words !== '' ? " ({$words})" : ''));
        }

        return $answer;
    }

    /**
     * The JSON the panel answers `$request` with (send()); an answer that is none is a failure.
     *
     * @throws StepFailed
     */
    public function json(Request $request, Vars $vars): mixed
    {
        $answer = $this->send($request, $vars);
        if (!$answer->isJson) {
            throw new StepFailed('جواب پنل JSON نبود؛ آدرس پنل و مسیر این درخواست را بررسی کنید.');
        }

        return $answer->json;
    }

    /**
     * The list at `$part`'s `items` (list, packages) in `$json` — where the recipe says (a null there an empty list, as a
     * Go panel writes one; anything else there but a list of objects a failure, never corrected); else, when the path is
     * not in the answer and the answer has one list of objects alone whose first item holds what the recipe reads of a
     * user or a package (signs()), there: the recipe corrected (and the user's place with the list's, when get is the
     * list request too), a `guessed` finding saying so. Never corrected to an empty list, nor to a slimmer one.
     *
     * @return list<array<mixed>>
     * @throws StepFailed
     */
    public function items(mixed $json, string $part, Request $request): array
    {
        $said = $this->recipe[$part]['items'] ?? null;
        $said = is_string($said) ? $said : null;
        [$found, $items] = $said === null ? [false, null] : Paths::get($json, $said);
        if ($said !== null && $found) {
            // Where the recipe says, the answer is taken as it is — never a reason to look elsewhere.
            return self::objects($items ?? []) ?? throw new StepFailed(sprintf(
                'در جواب پنل، %s فهرستی از %s نبود؛ «%s» را در ویرایشگر بررسی کنید.',
                Findings::place($said),
                $part === 'list' ? 'کاربرها' : 'پکیج‌ها',
                self::PARTS["{$part}.items"],
            ));
        }
        $signs = $this->signs($part);
        $fitting = [];
        foreach ($signs === [] ? [] : self::places($json) as $place => $value) {
            $first = (self::objects($value) ?? [])[0] ?? null;
            if ($first !== null && array_filter($signs, static fn(string $path): bool => !Paths::get($first, $path)[0]) === []) {
                $fitting[] = (string) $place;
            }
        }
        if (count($fitting) !== 1) {
            throw new StepFailed(sprintf(
                'در جواب پنل فهرستی%s نبود و جای آن از جواب هم معلوم نشد؛ «%s» را در ویرایشگر بدهید.',
                $said !== null ? ' در ' . Findings::place($said) : '',
                self::PARTS["{$part}.items"],
            ));
        }
        $place = $fitting[0];
        $this->correct("{$part}.items", $said, $place, $request);
        if ($part === 'list' && $said !== null && ($this->recipe['user']['many'] ?? false) === true && ($this->recipe['user']['root'] ?? null) === $said && $this->sameAsGet($request)) {
            $this->correct('user.root', $said, $place, $request);
        }

        return self::objects(Paths::get($json, $place)[1]) ?? [];
    }

    /**
     * `$value` when it is a list of objects (an empty one too); null for anything else.
     *
     * @return list<array<mixed>>|null
     */
    private static function objects(mixed $value): ?array
    {
        return is_array($value) && array_is_list($value) && array_filter($value, static fn(mixed $item): bool => !is_array($item)) === [] ? $value : null;
    }

    /**
     * Each place of `$json` a list or a total is looked for in, with what is there: the whole of a list (''), else its
     * keys and theirs one level down — none with a dot in its name, which no path could name.
     *
     * @return array<int|string, mixed>
     */
    private static function places(mixed $json): array
    {
        if (!is_array($json) || array_is_list($json)) {
            return ['' => $json];
        }
        $places = [];
        foreach ($json as $key => $value) {
            if (str_contains((string) $key, '.')) {
                continue;
            }
            $places[$key] = $value;
            foreach (is_array($value) && !array_is_list($value) ? $value : [] as $inner => $deeper) {
                if (!str_contains((string) $inner, '.')) {
                    $places["{$key}.{$inner}"] = $deeper;
                }
            }
        }

        return $places;
    }

    /**
     * What an item of `$part`'s list must hold to be taken for its list (items()): a user's name and every value of a user
     * the recipe reads — used (or upload and download), limit, expire, enabled —; a package's key and title. None when
     * the name or the key is not mapped: then nothing is corrected.
     *
     * @return list<string>
     */
    private function signs(string $part): array
    {
        [$section, $first, $others] = $part === 'list'
            ? ['user', 'name', ['used', 'upload', 'download', 'limit', 'expire', 'enabled']]
            : ['packages', 'key', ['title']];
        $map = $this->recipe[$section] ?? null;
        if (!is_array($map) || !is_string($map[$first] ?? null) || $map[$first] === '') {
            return [];
        }
        $paths = [$map[$first]];
        foreach ($others as $field) {
            $path = is_array($map[$field] ?? null) ? $map[$field]['path'] ?? null : $map[$field] ?? null;
            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * The list's total in `$json` where the recipe says; else, when the answer has one total alone (TOTAL), there
     * (corrected as items() does); null when the recipe reads none, or the answer has none.
     */
    public function total(mixed $json, Request $request): ?int
    {
        $said = $this->recipe['list']['total'] ?? null;
        if (!is_string($said)) {
            return null;
        }
        if (!is_numeric(Paths::get($json, $said)[1])) {
            $totals = array_keys(array_filter(self::places($json), static fn(mixed $value, int|string $place): bool => is_numeric($value)
                && preg_match(self::TOTAL, substr((string) strrchr(".{$place}", '.'), 1)) === 1, ARRAY_FILTER_USE_BOTH));
            if (count($totals) !== 1) {
                return null;
            }
            $this->correct('list.total', $said, (string) $totals[0], $request);
            $said = (string) $totals[0];
        }

        return Reader::count(Paths::get($json, $said)[1]);
    }

    /**
     * What the run found.
     *
     * @return array{checks: list<array{step: string, label: string, ok: bool, note: string, request: string|null, status: int|null, excerpt: string|null}>, recipe: array<string, mixed>, findings: list<array{part: string, label: string, state: string, note: string, source: string|null}>, notes: list<string>}
     */
    public function result(): array
    {
        return ['checks' => $this->checks, 'recipe' => $this->recipe, 'findings' => $this->findings, 'notes' => $this->notes];
    }

    /** Correct `$part` (a dot path into the recipe) from `$said` to `$place`, the real answer of `$request` the reason. */
    private function correct(string $part, ?string $said, string $place, Request $request): void
    {
        [$section, $key] = explode('.', $part, 2);
        if (!is_array($this->recipe[$section] ?? null)) {
            $this->recipe[$section] = [];
        }
        $this->recipe[$section][$key] = $place;
        $this->findings[] = [
            'part' => $part,
            'label' => self::PARTS[$part],
            'state' => Finding::GUESSED,
            'note' => $this->client->masked($said === null
                ? sprintf('از جواب واقعی پنل: در %s است.', Findings::place($place))
                : sprintf('از جواب واقعی پنل: در %s است، نه %s.', Findings::place($place), Findings::place($said))),
            'source' => "{$request->method} {$request->path}",
        ];
    }

    /** Whether the recipe's get is `$request` itself (a list read as get, `many`). */
    private function sameAsGet(Request $request): bool
    {
        $get = $this->recipe['requests']['get'] ?? null;

        return is_array($get) && strtoupper((string) ($get['method'] ?? '')) === $request->method && ($get['path'] ?? null) === $request->path;
    }

    /** `$url` as a check shows it: under the panel's address, its path and query alone. */
    private function under(string $url): string
    {
        return str_starts_with($url, $this->base) ? (substr($url, strlen($this->base)) ?: '/') : $url;
    }
}
