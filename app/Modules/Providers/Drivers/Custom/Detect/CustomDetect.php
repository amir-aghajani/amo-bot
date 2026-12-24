<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Providers\Support\PanelConnection;
use App\Support\Input;
use App\Support\Persian;
use Psr\Log\LoggerInterface;

/**
 * «ساخت خودکار»: a «پنل سفارشی» recipe built from the panel's API description — the file the owner uploads, or the one
 * found at the panel's address (DescriptionFinder) —, read (ApiDescription), built (RecipeBuilder), the address its
 * paths are joined to suggested (ServerAddress), the shop's own connector named when the panel is one (KnownPanels), and
 * the built recipe's reads tried on the panel when the form has the credentials (LiveChecks) — at the suggested address
 * when it is on the same origin as the one given, never elsewhere. Nothing is saved; no write is sent. One run every
 * DETECT_SECONDS per admin, counted once the form is accepted (a file that is no description counts none).
 */
final class CustomDetect
{
    /** The least time between two runs of one admin. */
    public const DETECT_SECONDS = 10;

    /** The time limit a run's request is given (LongRunning): the search, the checks and some to answer in. */
    public const TIME_LIMIT = DescriptionFinder::SECONDS + LiveChecks::SECONDS + 30;

    /**
     * The most bytes of the request's body (JsonBodyMiddleware::MOST_ARGUMENT): a description of ApiDescription::MOST_BYTES
     * as JSON escapes it, with the form beside it.
     */
    public const BODY_MOST = 3 * 1024 * 1024;

    /** Where the description comes from. */
    public const SOURCES = ['file', 'address'];

    /** A description the reader or the builder broke on (a bug): nothing to show but this. */
    public const BROKEN = 'دستورها از این توضیح %s ساخته نشد (خطای پیش‌بینی‌نشده‌ای پیش آمد و در لاگ ثبت شد)؛ دستورهای این پنل را در ویرایشگر خودتان بنویسید.';

    /** @var \Closure(ApiDescription): Draft How a recipe is built (RecipeBuilder::build()) */
    private readonly \Closure $build;

    /** @param (\Closure(ApiDescription): Draft)|null $build How a recipe is built; null: RecipeBuilder's own */
    public function __construct(
        private readonly ServerService $servers,
        private readonly DescriptionFinder $finder,
        private readonly KnownPanels $known,
        private readonly LiveChecks $checks,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
        ?\Closure $build = null,
    ) {
        $this->build = $build ?? RecipeBuilder::build(...);
    }

    /**
     * Build a recipe from the description `$input` names (`source`: `file` with its text in `document`, or `address`),
     * with the server form's connection in `$input`, as `$admin`.
     *
     * @param array<string, mixed> $input
     * @return array{source: array{kind: string, url: string|null}, panel: array{title: string, version: string, standard: string}, connector: array{key: string, label: string}|null, address: array{suggested: string|null, note: string}, recipe: array<string, mixed>|null, findings: list<array{part: string, label: string, state: string, note: string, source: string|null}>, checks: list<array<string, mixed>>|null, notes: list<string>}
     * @throws ValidationException for a form refused, a file that is no API description, none found at the address
     * @throws TooManyAttemptsException within DETECT_SECONDS of the admin's last run
     */
    public function run(array $input, string $admin): array
    {
        if (($input['driver'] ?? null) !== CustomDriver::KEY) {
            throw ValidationException::on('driver', 'ساخت خودکار دستورها فقط برای پنل سفارشی است.');
        }
        $source = $input['source'] ?? null;
        if (!in_array($source, self::SOURCES, true)) {
            throw ValidationException::on('source', sprintf('توضیح %s پنل یا از فایل خوانده می‌شود یا از آدرس پنل.', Problems::latin('API')));
        }
        $document = null;
        if ($source === 'file') {
            $document = $input['document'] ?? null;
            if (!is_string($document) || trim($document) === '') {
                throw ValidationException::on('document', sprintf('فایل توضیح %s پنل (%s یا %s) را بدهید.', Problems::latin('API'), Problems::latin('OpenAPI'), Problems::latin('Swagger')));
            }
            if (strlen($document) > ApiDescription::MOST_BYTES) {
                throw ValidationException::on('document', sprintf(DescriptionText::TOO_BIG, Persian::digits(intdiv(ApiDescription::MOST_BYTES, 1_048_576))));
            }
        }
        $check = $input['check'] ?? true;
        if (!is_bool($check)) {
            throw ValidationException::on('check', sprintf('%s باید %s یا %s باشد.', Problems::latin('check'), Problems::latin('true'), Problems::latin('false')));
        }
        // A file needs no address; one given is checked as the try checks it, and the reads are tried there.
        $server = $source === 'address' || Input::text($input, 'base_url') !== '' ? $this->servers->draft($input, whole: false, skip: ['recipe']) : null;
        // A form refused costs no run: the wait counts from a run that reads a description.
        $key = 'custom-panel-detect|' . $admin;
        $wait = $this->limiter->attempt([[$key, 1, self::DETECT_SECONDS]]);
        if ($wait > 0) {
            throw new TooManyAttemptsException(sprintf('ساخت خودکار همین حالا اجرا شد؛ %s ثانیه دیگر دوباره امتحان کنید.', Persian::digits((string) $wait)), $wait);
        }

        [$description, $foundAt] = $this->described($source, $document, $server, $key);
        try {
            $draft = ($this->build)($description);
        } catch (\Throwable $e) {
            throw $this->broken($e, $source, $key);
        }
        $address = ServerAddress::suggest(
            $server?->base_url,
            $description->servers,
            array_map(static fn(Operation $operation): string => $operation->path, $description->operations),
            $foundAt,
        );
        $recipe = $draft->recipe;
        $findings = array_map(static fn(Finding $finding): array => $finding->toArray(), $draft->findings);
        $notes = $description->notes;
        if ($recipe === null) {
            $notes[] = sprintf('در توضیح %s کاربرها پیدا نشدند؛ دستورها را در ویرایشگر خودتان بنویسید.', Problems::latin('API'));
        }
        $checks = null;
        $target = $recipe !== null && $check && self::signsInSurely($findings, $recipe, $notes) ? $this->target($server, $address['suggested'], $notes) : null;
        if ($recipe !== null && $target !== null) {
            $live = $this->checks->run($target, $recipe, $description->operations);
            $checks = $live['checks'];
            $recipe = $live['recipe'];
            $findings = self::merged($findings, $live['findings']);
            $notes = [...$notes, ...$live['notes']];
        }
        $this->logger->info('A custom panel\'s API description was read from {source}: {result}', [
            'source' => $foundAt !== null ? parse_url($foundAt, PHP_URL_HOST) : 'a file',
            'result' => $recipe === null ? 'no users' : sprintf('%d findings, %s', count($findings), $checks === null ? 'not checked' : count(array_filter($checks, static fn(array $check): bool => !$check['ok'])) . ' checks failed'),
        ]);

        return [
            'source' => ['kind' => $source, 'url' => $foundAt],
            'panel' => ['title' => $description->title, 'version' => $description->version, 'standard' => $description->standard],
            'connector' => $this->known->recognize($description),
            'address' => $address,
            'recipe' => $recipe,
            'findings' => $findings,
            'checks' => $checks,
            'notes' => array_values(array_unique($notes)),
        ];
    }

    /**
     * The description `$source` names — the file's text, or the one found at `$server`'s address — and where it was
     * found (null for a file). A file that is no description costs no run (`$key`, the admin's wait): the right one may
     * follow at once.
     *
     * @return array{ApiDescription, string|null}
     * @throws ValidationException
     */
    private function described(string $source, ?string $document, ?Server $server, string $key): array
    {
        if ($source === 'file') {
            try {
                return [ApiDescription::read((string) $document), null];
            } catch (DescriptionRefused $e) {
                $this->limiter->release($key);

                throw ValidationException::on('document', $e->getMessage());
            } catch (\Throwable $e) {
                throw $this->broken($e, $source, $key);
            }
        }
        if ($server === null) {
            throw new \LogicException('A search for a description needs the address to look at.');
        }
        try {
            ['description' => $description, 'url' => $url] = $this->finder->find(PanelConnection::of($server));
        } catch (DescriptionMissing $e) {
            throw ValidationException::on('source', $e->getMessage());
        }

        return [$description, $url];
    }

    /**
     * A description the reader or the builder broke on: logged, the admin's wait given back, and a 422 in plain words —
     * never a 500.
     */
    private function broken(\Throwable $e, string $source, string $key): ValidationException
    {
        $this->logger->error('Building a custom panel\'s recipe from its API description failed: {error}', ['error' => $e->getMessage(), 'exception' => $e]);
        $this->limiter->release($key);

        return ValidationException::on($source === 'file' ? 'document' : 'source', sprintf(self::BROKEN, Problems::latin('API')));
    }

    /**
     * Whether the built recipe's sign-in is sure enough to be sent the form's credentials: not when the builder could
     * not tell it (`missing`), wants it confirmed (`confirm`), or guessed a sign-in request — noted then, and no check
     * runs at all.
     *
     * @param list<array{part: string, label: string, state: string, note: string, source: string|null}> $findings
     * @param array<string, mixed> $recipe
     * @param list<string> $notes
     */
    private static function signsInSurely(array $findings, array $recipe, array &$notes): bool
    {
        $login = is_array($recipe['auth'] ?? null) && ($recipe['auth']['mode'] ?? null) === 'login';
        foreach ($findings as $finding) {
            if ($finding['part'] === 'auth' && (in_array($finding['state'], [Finding::MISSING, Finding::CONFIRM], true) || ($login && $finding['state'] === Finding::GUESSED))) {
                $notes[] = 'بررسی‌های پنل اجرا نشد: راه ورود به پنل از توضیح API قطعی نیست (یافته «ورود به پنل»)؛ هیچ نام کاربری، رمز یا توکنی فرستاده نشد. آن را در ویرایشگر بررسی کنید و «آزمایش کامل» را اجرا کنید.';

                return false;
            }
        }

        return true;
    }

    /**
     * The draft the reads are tried on: the form's, at the suggested address when there is one on the same origin (its
     * secrets were given for that origin); null — noted — with no address, or a suggestion elsewhere.
     *
     * @param list<string> $notes
     */
    private function target(?Server $server, ?string $suggested, array &$notes): ?Server
    {
        if ($server === null) {
            $notes[] = 'بررسی‌های پنل اجرا نشد: «آدرس پنل» داده نشده است.';

            return null;
        }
        if ($suggested === null) {
            return $server;
        }
        if (DescriptionFinder::origin($suggested) !== DescriptionFinder::origin($server->base_url)) {
            $notes[] = 'بررسی‌های پنل اجرا نشد: آدرس پیشنهادی هاست یا درگاه دیگری دارد؛ آن را در «آدرس پنل» بگذارید و دوباره بسازید.';

            return null;
        }
        $moved = clone $server;
        $moved->base_url = $suggested;

        return $moved;
    }

    /**
     * The builder's findings with the checks' after them, a part the checks corrected in place of the builder's guess —
     * and of what the builder said of its whole section (`list`, `packages`), so the two never contradict.
     *
     * @param list<array{part: string, label: string, state: string, note: string, source: string|null}> $built
     * @param list<array{part: string, label: string, state: string, note: string, source: string|null}> $checked
     * @return list<array{part: string, label: string, state: string, note: string, source: string|null}>
     */
    private static function merged(array $built, array $checked): array
    {
        $corrected = array_column($checked, 'part');
        foreach ($corrected as $part) {
            $section = explode('.', $part)[0];
            if (in_array($section, ['list', 'packages'], true)) {
                $corrected[] = $section;
            }
        }

        return [...array_values(array_filter($built, static fn(array $finding): bool => !in_array($finding['part'], $corrected, true))), ...$checked];
    }
}
