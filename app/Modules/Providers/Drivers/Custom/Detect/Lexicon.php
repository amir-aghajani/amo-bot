<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * The words a description's names are read by: a name split into its lowercase words (camelCase, snake_case,
 * kebab-case, a path's segments), each word in its singular, and the word lists RecipeBuilder classifies by — the
 * common words of HTTP APIs and VPN panels, never one panel's own names. Words match whole: `is_activated` is no
 * `active`, `itemsPerPage` no `page` alone.
 */
final class Lexicon
{
    /** What a VPN panel calls the user the shop sells, in the order a tie between two is settled. */
    public const USERS = ['user', 'client', 'customer', 'account', 'subscriber', 'member', 'subscription', 'service', 'peer'];

    /** What a panel sells a reseller: a plan, a package, a product. */
    public const CATALOGUE = ['plan', 'package', 'product', 'tariff', 'bundle'];

    public const CREATE = ['store', 'create', 'add', 'new', 'register', 'insert'];

    public const READ = ['show', 'get', 'read', 'info', 'detail', 'find', 'view', 'retrieve', 'fetch', 'one', 'by'];

    public const UPDATE = ['update', 'edit', 'modify', 'patch', 'change', 'put', 'set'];

    public const DELETE = ['delete', 'remove', 'destroy', 'drop', 'erase', 'del'];

    public const ENABLE = ['enable', 'activate', 'unsuspend', 'resume', 'unblock', 'unban'];

    public const DISABLE = ['disable', 'deactivate', 'suspend', 'pause', 'block', 'ban'];

    /** A request that sets a user's switch, on or off by its body. */
    public const SWITCH = ['active', 'enabled', 'enable', 'status', 'toggle', 'switch', 'state'];

    public const RESET = ['reset'];

    /** A user's traffic, as a reset names it. */
    public const USAGE = ['usage', 'traffic', 'data', 'used', 'bandwidth', 'transfer'];

    public const ROTATE = ['revoke', 'regenerate', 'rotate', 'reissue', 'refresh', 'renew'];

    /** What a rotation renews: the link, the subscription, its token or key. */
    public const LINK = ['sub', 'subscription', 'link', 'token', 'key', 'uuid', 'url', 'secret', 'password'];

    public const LIST = ['list', 'index', 'search', 'all', 'browse', 'query', 'filter'];

    public const BUY = ['renew', 'renewal', 'buy', 'purchase', 'recharge', 'add', 'assign', 'attach', 'charge'];

    public const EXTEND = ['extend', 'extension', 'prolong'];

    public const BALANCE = ['balance', 'credit', 'wallet', 'fund'];

    public const CONFIGS = ['link', 'config', 'configuration', 'uri'];

    /** A name's word for an id the panel gives. */
    public const ID = ['id', 'uuid', 'uid', 'guid'];

    /** A field the shop's name for a user may go to, when the panel makes the username itself — best first. */
    public const LABELS = ['name', 'remark', 'note', 'title', 'email', 'label', 'description', 'comment'];

    /** The words that say a switch is on, as a panel's enum writes them. */
    public const ON = ['active', 'enabled', 'enable', 'on', 'activated', 'true', 'ok', 'normal'];

    /** A waiting state that is on: a term that starts at the first connection. */
    public const ON_HOLD = ['hold', 'onhold', 'pending'];

    /** The words that say a switch is off. */
    public const OFF = ['disabled', 'disable', 'inactive', 'deactive', 'off', 'suspended', 'deactivated', 'paused', 'blocked', 'banned', 'false'];

    /**
     * Words of an action that changes something: a request named so — a GET too (`GET /wallet/topup`, an operationId
     * `deleteUser`) — never only reads.
     */
    private const WRITES = [
        'create', 'add', 'insert', 'register', 'update', 'edit', 'modify', 'patch', 'change', 'delete', 'remove', 'del',
        'destroy', 'drop', 'erase', 'purge', 'buy', 'purchase', 'reset', 'rotate', 'revoke', 'regenerate',
        'enable', 'disable', 'activate', 'deactivate', 'suspend', 'unsuspend', 'ban', 'unban', 'block', 'unblock',
        'extend', 'renew', 'topup', 'recharge', 'charge', 'withdraw', 'deposit', 'transfer', 'pay', 'checkout', 'apply',
        'assign', 'import', 'upload', 'sync', 'shutdown', 'terminate', 'kill', 'restart', 'reboot', 'cancel', 'refund',
        'send', 'clear', 'save', 'toggle',
        'approve', 'reject', 'confirm', 'grant', 'generate', 'trigger', 'migrate', 'restore', 'install', 'stop', 'logout',
        'kick', 'disconnect', 'claim', 'redeem', 'detach', 'merge', 'unlock', 'invalidate', 'submit', 'pause', 'resume',
        'refresh', 'reissue', 'set', 'put', 'start', 'issue', 'attach', 'prolong', 'lock',
    ];

    /**
     * The verbs of a read: an operation whose name or summary begins with one of them (or with a noun of its own
     * description — `Users`, `Seller balance`) may only read; one that begins with anything else is no read.
     */
    private const READ_VERBS = [
        'get', 'list', 'show', 'read', 'fetch', 'find', 'search', 'retrieve', 'view', 'query', 'lookup', 'look', 'info',
        'information', 'detail', 'describe', 'count', 'all', 'index', 'export', 'display', 'return', 'load', 'obtain', 'see',
        'browse', 'inspect', 'one', 'paginate', 'check', 'inquiry', 'inquire', 'download', 'filter', 'overview', 'status',
        'usage', 'summary', 'stat', 'statistic', 'profile',
    ];

    /** A read's first word in Persian: a read's verb. */
    private const PERSIAN_READS = ['دریافت', 'نمایش', 'لیست', 'فهرست', 'خواندن', 'جستجو', 'مشاهده', 'اطلاعات', 'جزئیات', 'گرفتن', 'بررسی', 'استعلام'];

    /** A read's first word in Persian: a noun of what the shop reads (a user, its details, the credit, the plans). */
    private const PERSIAN_NOUNS = [
        'کاربر', 'کاربران', 'کاربرها', 'مشتری', 'مشتریان', 'اکانت', 'حساب', 'مشخصات', 'وضعیت', 'مصرف', 'موجودی', 'اعتبار',
        'کیف', 'پلن', 'بسته', 'محصول', 'محصولات', 'سرویس', 'اشتراک', 'لینک', 'کانفیگ', 'تعداد',
    ];

    /**
     * A write in Persian, wherever it is in a name — each the start of a word, so its forms count too (`حذف‌کردن`,
     * `ویرایشها`, `بروزرسانی`): one stops a read and a sign-in.
     */
    private const PERSIAN_WRITES = [
        'حذف', 'ایجاد', 'ویرایش', 'تغییر', 'تمدید', 'خرید', 'شارژ', 'افزایش', 'کاهش', 'ریست', 'بازنشانی', 'پاکساز', 'قطع', 'ببند',
        'لغو', 'انتقال', 'افزودن', 'ارسال', 'تایید', 'ثبت', 'توقف', 'بروز', 'روزرسان', 'تنظیم', 'واریز', 'برداشت', 'فعالساز',
        'غیرفعالساز', 'مسدودساز', 'ساختن',
    ];

    /** A write in Persian only as the whole word: its longer words are other things (`ساخته`, `پاکت`, `بسته`, `خروجی`). */
    private const PERSIAN_WHOLE_WRITES = ['ساخت', 'پاک', 'بستن', 'بست', 'بستند', 'اضافه', 'شروع', 'خروج', 'بندد', 'بندند', 'بندیم'];

    /** Persian words that are a write only as a verb — with «کردن», «سازی» after them —, an adjective else («کاربران فعال»). */
    private const PERSIAN_STATES = ['فعال', 'غیرفعال', 'مسدود', 'صفر'];

    /** What makes a Persian state a verb after it. */
    private const PERSIAN_DOING = ['کردن', 'کن', 'کنید', 'نمودن', 'سازی', 'شود', 'شوند', 'شدن', 'گردد'];

    /** A sign-in's own words, in its path or operationId. */
    private const SIGN_IN = ['token', 'login', 'signin', 'auth', 'authenticate', 'session', 'oauth', 'jwt'];

    /** Words of what is never a sign-in, whatever else its path or operationId says. */
    private const NOT_SIGN_IN = ['register', 'signup', 'logout', 'signout', 'revoke', 'reset', 'password', 'delete', 'remove', 'refresh', 'invalidate', 'destroy', 'verify', 'introspect', '2fa', 'otp', 'mfa'];

    /** The writes a sign-in may name: a token made or issued. */
    private const SIGN_IN_WRITES = ['create', 'issue'];

    /**
     * Words that say nothing of what is done: what letters glued together (`USERSOFINBOUND`) may hold besides read verbs
     * and the operation's own nouns, and still only read.
     */
    private const FILLERS = [
        'of', 'and', 'or', 'for', 'by', 'with', 'without', 'the', 'an', 'in', 'on', 'at', 'to', 'from', 'per', 'its',
        'their', 'each', 'every', 'any', 'current', 'own', 'my', 'me', 'your', 'our', 'this', 'that', 'these',
        'those', 'is', 'are', 'as', 'via', 'using', 'given', 'specific', 'single', 'multiple', 'id', 'uuid', 'name',
        'username', 'email', 'page', 'paged', 'paginated', 'data', 'total', 'record', 'item', 'object',
        'endpoint', 'action', 'controller', 'handler', 'route', 'api', 'available', 'enabled', 'active', 'public',
        'you', 'we', 'can', 'may', 'sell', 'sellable', 'sale',
    ];

    /** The longest run of glued letters read: a longer one is no name, and reading it would only cost time. */
    private const MOST_GLUED = 100;

    /** Words a generator puts before an operationId's verb (`executeSearch`), and an article before a summary's. */
    private const LEADING = [
        'the', 'an', 'your', 'my', 'our', 'own', 'this', 'that', 'current', 'single', 'active', 'enabled', 'available',
        'paginated', 'paged', 'detailed', 'full', 'execute', 'do', 'handle', 'invoke', 'call', 'api', 'http', 'rest', 'please',
        'specific', 'remaining', 'seller', 'reseller', 'agent', 'merchant', 'admin',
    ];

    /** Words for an answer's count of all the items there are. */
    public const TOTAL = ['total', 'count'];

    /**
     * The lowercase words of `$text`, each singular: `listMembers` → list, member; `/members/set-is-enabled` →
     * member, set, is, enabled; `itemsPerPage` → item, per, page.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        return array_map(self::singular(...), self::raw($text));
    }

    /**
     * The lowercase words of `$text` as written (plurals kept).
     *
     * @return list<string>
     */
    public static function raw(string $text): array
    {
        // Looked around, never consumed: a run of capitals is read once however long it is.
        $text = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', $text);

        return preg_split('/[^A-Za-z0-9]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** A word's singular, by the common English endings: members → member, entries → entry, statuses → status; `mbps` as it is. */
    private static function singular(string $word): string
    {
        return match (true) {
            in_array($word, ['ips', 'ids'], true) => substr($word, 0, -1),
            strlen($word) <= 3, str_ends_with($word, 'bps') => $word,
            str_ends_with($word, 'ies') => substr($word, 0, -3) . 'y',
            str_ends_with($word, 'uses'), str_ends_with($word, 'sses'), str_ends_with($word, 'xes'), str_ends_with($word, 'ches'), str_ends_with($word, 'shes') => substr($word, 0, -2),
            str_ends_with($word, 'ss'), str_ends_with($word, 'us'), str_ends_with($word, 'is') => $word,
            str_ends_with($word, 's') => substr($word, 0, -1),
            default => $word,
        };
    }

    /**
     * The write `$words` hold — a write's word as it is or inflected (`purging`, `deletion`, `charges`; never an
     * adjective, `blocked`, `deleted`), or the two words `top up` —; null for none.
     *
     * @param list<string> $words
     */
    public static function written(array $words): ?string
    {
        foreach ($words as $index => $word) {
            // "a set of", "the set", a setting: nouns.
            if (($word === 'set' && (in_array($words[$index - 1] ?? '', ['a', 'the'], true) || ($words[$index + 1] ?? '') === 'of')) || in_array($word, ['setting', 'settings'], true)) {
                continue;
            }
            if (self::any(self::forms($word), self::stems('writes', self::WRITES))) {
                return $word;
            }
            if (self::stem($word) === 'top' && ($words[$index + 1] ?? null) === 'up') {
                return 'top up';
            }
        }

        return null;
    }

    /**
     * Why `$operation` is no read — the word that says it does something else —; null when it may read. No write's word
     * in its path (its parameters aside: `/delete/users/{name}`), nor a word of a script not read here anywhere it is
     * named. Its verb is the first word of its operationId and of its summary — of its description when it has neither,
     * of its tags when it has none of them —: each must be a read's (misnamed()). No write's word in its operationId or
     * summary, as the first word of its description — a description that names it alone, in none of its sentences
     * (laterWrite()) —, in a tag, in a required parameter's name, or in a parameter's default or listed values.
     */
    public static function notRead(Operation $operation): ?string
    {
        return self::pathWritten($operation->path)
            ?? self::foreignIn([$operation->path, (string) $operation->operationId, $operation->summary, self::firstSentence($operation->description), ...$operation->tags])
            ?? self::misnamed($operation)
            ?? self::writtenBeside($operation);
    }

    /** The word an operation's name begins with that is no read's (leading()), or the Persian write in it; null for none. */
    private static function misnamed(Operation $operation): ?string
    {
        $named = array_filter([(string) $operation->operationId, $operation->summary], static fn(string $text): bool => trim($text) !== '');
        $described = trim($operation->description) !== '';
        $nouns = self::nouns($operation);
        foreach ($named !== [] ? $named : ($described ? [$operation->description] : $operation->tags) as $text) {
            $word = self::leading($text, $nouns) ?? self::persianWrite($text);
            if ($word !== null) {
                return $word;
            }
        }

        return $named === [] ? self::laterWrite($operation->description) : null;
    }

    /** The write's word in anything `$operation` is named or parameterized by, but its path; null for none. */
    private static function writtenBeside(Operation $operation): ?string
    {
        $required = [];
        // A parameter's default or listed values that do something (`action=purge`) do it unsent too.
        $values = [];
        foreach ($operation->parameters as $parameter) {
            if ($parameter->required) {
                $required[] = $parameter->name;
            }
            array_push($values, ...array_filter([$parameter->schema['default'] ?? null, ...SchemaFields::enum($parameter->schema)], is_string(...)));
        }

        return self::written(self::words((string) $operation->operationId))
            ?? self::written(self::words($operation->summary))
            ?? self::written(array_slice(self::words($operation->description), 0, 1))
            ?? self::written(self::words(implode(' ', $operation->tags)))
            ?? self::written(self::words(implode(' ', $required)))
            ?? self::written(self::words(implode(' ', $values)));
    }

    /**
     * A write a description names in a sentence of its own: one that begins with it ("Deletes the user"), one done after
     * ("…, then deletes it"), one done to them ("expired users are purged first") — never a thing so named ("deleted
     * users are not listed"); null for none.
     */
    private static function laterWrite(string $description): ?string
    {
        // A participle is a write here ("are purged"), where written() takes it for an adjective.
        $done = static fn(string $word): bool => self::any(
            [...self::forms($word), ...(str_ends_with($word, 'ed') ? [self::stem(substr($word, 0, -2)), self::stem(substr($word, 0, -1))] : [])],
            self::stems('writes', self::WRITES),
        );
        foreach (preg_split('/[.!?;\n]+/', $description) ?: [] as $sentence) {
            $words = self::unled(array_values(array_filter(self::raw($sentence), static fn(string $word): bool => strlen($word) > 1)));
            if ($words !== [] && self::written([$words[0]]) !== null) {
                return $words[0];
            }
            foreach ($words as $index => $word) {
                if ($word !== 'then' && !in_array($word, ['is', 'are', 'was', 'were', 'be', 'been', 'being', 'get', 'gets', 'got'], true)) {
                    continue;
                }
                $after = array_values(array_diff(array_slice($words, $index + 1, 3), ['also', 'then', 'first', 'automatically', 'permanently', 'immediately', 'it', 'them', 'all']))[0] ?? null;
                if ($after !== null && $done($after)) {
                    return $after;
                }
            }
        }

        return null;
    }

    /**
     * The Persian write `$text` holds anywhere: a word that begins as one (PERSIAN_WRITES), is one (PERSIAN_WHOLE_WRITES)
     * or a present form of «بستن» (`می‌بندد`); a state only as a verb («غیرفعال کردن») — never a thing it was done to
     * («کاربران حذف‌شده») —; null for none.
     */
    private static function persianWrite(string $text): ?string
    {
        $tokens = self::persian($text);
        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1] ?? '';
            $verb = in_array($token, self::PERSIAN_WHOLE_WRITES, true)
                || array_filter(self::PERSIAN_WRITES, static fn(string $write): bool => str_starts_with($token, $write)) !== []
                || (($tokens[$index - 1] ?? '') === 'می' && (str_starts_with($token, 'بند') || str_starts_with($token, 'بست')));
            if ($verb && !in_array($next, ['شده', 'شدهها', 'شدگان'], true)) {
                return $token;
            }
            if (in_array($token, self::PERSIAN_STATES, true) && in_array($next, self::PERSIAN_DOING, true)) {
                return $token . ' ' . $next;
            }
        }

        return null;
    }

    /**
     * The words of `$text` in Arabic script, as Persian writes them: Arabic ي and ك as Persian ی and ک, marks and
     * tatweel dropped, words joined by a zero-width non-joiner apart (`حذف‌کردن` → حذف, کردن).
     *
     * @return list<string>
     */
    private static function persian(string $text): array
    {
        $text = str_replace(["\u{064A}", "\u{0649}", "\u{0643}", "\u{200C}", "\u{0640}"], ["\u{06CC}", "\u{06CC}", "\u{06A9}", ' ', ''], $text);
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text);
        preg_match_all('/\p{Arabic}+/u', $text, $found);

        return $found[0];
    }

    /**
     * The first word of `$texts` in a script other than Latin and Arabic (`删除`, `удалить`, `Διαγραφή`), which may say
     * anything; null for none.
     *
     * @param list<string> $texts
     */
    public static function foreignIn(array $texts): ?string
    {
        foreach ($texts as $text) {
            foreach (preg_split('/[^\p{L}\p{M}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                if (preg_match('/[^\p{Latin}\p{Arabic}\p{N}\p{M}]/u', $word) === 1) {
                    return $word;
                }
            }
        }

        return null;
    }

    /** `$text` up to the end of its first sentence or line. */
    private static function firstSentence(string $text): string
    {
        return substr($text, 0, strcspn($text, ".!?\n"));
    }

    /** `$path` without its parameters' names (`/users/{name}`) or a recipe's placeholders (`/users/{{username}}`). */
    private static function literal(string $path): string
    {
        return (string) preg_replace('/\{[^{}]*\}/', ' ', $path);
    }

    /**
     * The verb a path names as a segment of its own, its parameters aside (`/delete/users/{name}`, `resetTraffic`,
     * `/wallet/charge-card`) — a bare verb, not a noun made of one (`/settings`, `/payments`, `/transfers`, `/deleted`) —;
     * null for none.
     */
    public static function pathWritten(string $path): ?string
    {
        $words = self::raw(self::literal($path));
        foreach ($words as $index => $word) {
            if (in_array($word, self::WRITES, true)) {
                return $word;
            }
            if ($word === 'top' && ($words[$index + 1] ?? null) === 'up') {
                return 'top up';
            }
        }

        return null;
    }

    /**
     * The stems of the nouns `$operation` uses — its path's segments, its parameters' names and the names of its schemas;
     * the words of a user, a plan or the credit where its path names one —, no write's word among them: what its name may
     * begin with and still only read. Its tags are not: a tag may be anything ("Lock").
     *
     * @return list<string>
     */
    private static function nouns(Operation $operation): array
    {
        // A read's path names things; a write's may end in its verb (`POST /clients/store`).
        $path = $operation->method === 'GET' ? self::words(self::literal($operation->path)) : [];
        $texts = [...$path, ...array_map(static fn(Parameter $parameter): string => $parameter->name, $operation->parameters)];
        foreach ([$operation->body?->schema, ...array_map(static fn(Reply $reply): ?array => $reply->schema, $operation->responses)] as $schema) {
            $ref = $schema['x-ref'] ?? '';
            $texts[] = substr($ref, (int) strrpos($ref, '/') + 1);
        }
        $nouns = array_filter(
            self::words(implode(' ', $texts)),
            static fn(string $word): bool => strlen($word) > 1 && !self::numbering($word) && self::written([$word]) === null,
        );
        // What the shop reads of a panel, in any of its words, where the path names it; not BALANCE's `fund`, a verb too.
        foreach ([self::USERS, self::CATALOGUE, ['balance', 'credit', 'wallet']] as $group) {
            if (self::any($path, $group)) {
                $nouns = [...$nouns, ...$group];
            }
        }

        return array_values(array_unique(array_map(self::stem(...), $nouns)));
    }

    /**
     * Whether a path (and `$operation`, where described) name a sign-in — a token, a login, a session made — and nothing
     * else. Only the path and operationId make a sign-in; they, its summary and its description's first sentence may
     * unmake one: a write's word but a token made or issued (`regenerate`, `rotate`, `terminate`, «حذف»), a registration,
     * a sign-out, a password, a second factor, an admin or a user made — the description by its writes alone: its prose
     * says a password is sent, an admin signed in. A refresh token named as a kind of token ("an access and refresh token
     * pair") is no refresh.
     */
    public static function signsIn(string $path, ?Operation $operation = null): bool
    {
        $id = (string) $operation?->operationId;
        $summary = (string) $operation?->summary;
        $described = self::firstSentence((string) $operation?->description);
        $named = self::words("{$path} {$id}");
        if (!self::signing($named, self::SIGN_IN)) {
            return false;
        }
        $texts = [$path, $id, $summary, $described, ...($operation->tags ?? [])];
        if (self::foreignIn($texts) !== null || array_filter($texts, static fn(string $text): bool => self::persianWrite($text) !== null) !== []) {
            return false;
        }
        $summarized = self::kinds(self::words($summary));
        foreach ([$named, $summarized] as $words) {
            if (self::any($words, self::NOT_SIGN_IN) || self::pair($words, 'sign', 'up') || self::pair($words, 'log', 'out') || self::pair($words, 'sign', 'out')) {
                return false;
            }
            // An admin or a user made, no token, login or session named beside it (`auth` names no token: `/auth/users`).
            if (self::any($words, self::CREATE) && self::any($words, ['admin', 'administrator', ...self::USERS]) && !self::signing($words, ['token', 'login', 'signin', 'session', 'jwt'])) {
                return false;
            }
        }
        foreach ([$named, $summarized, self::kinds(self::words($described))] as $words) {
            // A session started is one made; a start of nothing else is no sign-in.
            $allowed = self::signing([...$named, ...$words], ['session', 'login', 'signin']) ? [...self::SIGN_IN_WRITES, 'start'] : self::SIGN_IN_WRITES;
            if (self::written(array_values(array_diff($words, $allowed))) !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether `$words` say one signs in: by one of `$nouns`, or as "sign in" or "log in".
     *
     * @param list<string> $words
     * @param list<string> $nouns
     */
    private static function signing(array $words, array $nouns): bool
    {
        return self::any($words, $nouns) || self::pair($words, 'sign', 'in') || self::pair($words, 'log', 'in');
    }

    /**
     * `$words` (a sign-in's summary) without a refresh token named as a kind of token — "an access and refresh JSON web
     * token pair", "returns a refresh token" —: a refresh that is not the first word, after `and` or an article, a token
     * within three words of it.
     *
     * @param list<string> $words
     * @return list<string>
     */
    private static function kinds(array $words): array
    {
        $kept = [];
        foreach ($words as $index => $word) {
            $kind = $word === 'refresh' && $index > 0 && in_array($words[$index - 1], ['and', 'a', 'an', 'the', 'with'], true)
                && self::any(array_slice($words, $index + 1, 3), ['token', 'jwt']);
            if (!$kind) {
                $kept[] = $word;
            }
        }

        return $kept;
    }

    /**
     * Whether `$first` is followed by `$second` among `$words`.
     *
     * @param list<string> $words
     */
    private static function pair(array $words, string $first, string $second): bool
    {
        foreach ($words as $index => $word) {
            if ($word === $first && ($words[$index + 1] ?? null) === $second) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stems `$word` may be of a verb: its own, and a noun's made of one — `removal`, `payment`, `suspension`,
     * `cancellation` — taken back to it.
     *
     * @return list<string>
     */
    private static function forms(string $word): array
    {
        $forms = [self::stem($word)];
        foreach (['al' => '', 'ment' => '', 'ance' => '', 'ence' => '', 'sion' => 'd', 'lation' => '', 'ure' => 'e'] as $ending => $back) {
            if (strlen($word) >= strlen($ending) + 3 && str_ends_with($word, $ending)) {
                $forms[] = self::stem(substr($word, 0, -strlen($ending)) . $back);
            }
        }

        return $forms;
    }

    /**
     * The stems of a word list (`$name` its key), worked out once: a description's every word is held against them.
     *
     * @param list<string> $words
     * @return list<string>
     */
    private static function stems(string $name, array $words): array
    {
        /** @var array<string, list<string>> $stems */
        static $stems = [];

        return $stems[$name] ??= array_map(self::stem(...), $words);
    }

    /**
     * A lowercase word's stem for matching its forms: `-ies` as `-y`, an ending `-ing`, `-ion`, `-es` or `-s` cut (a
     * doubled last letter then made single), a last `e` cut — `deletion`, `deletes` and `delete` all `delet`; `-ed`
     * kept, so an adjective (`blocked`) is no verb.
     */
    private static function stem(string $word): string
    {
        $cut = match (true) {
            strlen($word) > 4 && str_ends_with($word, 'ies') => substr($word, 0, -3) . 'y',
            strlen($word) > 5 && (str_ends_with($word, 'ing') || str_ends_with($word, 'ion')) => substr($word, 0, -3),
            strlen($word) > 4 && (str_ends_with($word, 'ches') || str_ends_with($word, 'shes') || str_ends_with($word, 'xes') || str_ends_with($word, 'sses')) => substr($word, 0, -2),
            strlen($word) > 3 && str_ends_with($word, 's') && !str_ends_with($word, 'ss') && !str_ends_with($word, 'us') => substr($word, 0, -1),
            default => $word,
        };
        if ($cut !== $word && strlen($cut) > 2 && $cut[-1] === $cut[-2] && !in_array($cut[-1], ['l', 's', 'e'], true)) {
            $cut = substr($cut, 0, -1);
        }

        return strlen($cut) > 3 && str_ends_with($cut, 'e') ? substr($cut, 0, -1) : $cut;
    }

    /**
     * `$words` without the words that only lead to the first that says something (LEADING); the last word always kept.
     *
     * @param list<string> $words
     * @return list<string>
     */
    private static function unled(array $words): array
    {
        $at = 0;
        while ($at < count($words) - 1 && in_array($words[$at], self::LEADING, true)) {
            $at++;
        }

        return array_slice($words, $at);
    }

    /**
     * The word `$text` begins with when it is no read's (READ_VERBS, Persian reads and nouns, `$nouns`): a write's, one
     * it does not know, one of a script it does not read (`删除`, an emoji); null when it is a read's, or `$text` says
     * nothing. Letters glued together (`GETUSER`, `userinfo`) are a read's where the whole of them is.
     *
     * @param list<string> $nouns Stems (nouns())
     */
    private static function leading(string $text, array $nouns): ?string
    {
        $text = trim($text);
        $first = (preg_split('/[^\p{L}\p{N}]+/u', $text, 2, PREG_SPLIT_NO_EMPTY) ?: [])[0] ?? null;
        // No letter at all: punctuation says nothing, a symbol (an emoji) something unknown.
        if ($first === null) {
            return preg_match('/[^\x00-\x7F]/', $text) === 1 ? mb_substr($text, 0, 20) : null;
        }
        // A Persian verb or noun: a read's alone — a write's, or one not known, is no read.
        if (preg_match('/\p{Arabic}/u', $first) === 1) {
            $word = self::persian($first)[0] ?? $first;

            return in_array($word, [...self::PERSIAN_READS, ...self::PERSIAN_NOUNS], true) ? null : $word;
        }
        // Another script than Latin: a word it cannot read.
        if (preg_match('/\p{Latin}|[0-9]/u', $first) !== 1) {
            return $first;
        }
        // A possessive's `s` and other single letters say nothing.
        $words = self::unled(array_values(array_filter(self::raw($text), static fn(string $word): bool => strlen($word) > 1 && !self::numbering($word))));
        $word = $words[0] ?? null;
        $known = [...self::stems('reads', self::READ_VERBS), ...$nouns];
        // A read's verb, or a noun: its other words are left to the write words.
        if ($word === null || self::any([self::stem($word), self::stem(self::singular($word))], $known)) {
            return null;
        }
        if (strlen($word) < 6) {
            return $word;
        }
        $known = [...$known, ...self::stems('fillers', self::FILLERS)];
        if (self::segments($word, $known)) {
            return null;
        }
        // Named by the write glued in it, where what comes before it is words too (`SHOWANDKICKUSER` → kick; `credit` is
        // itself).
        foreach (self::WRITES as $write) {
            $at = strpos($word, $write);
            if ($at !== false && self::segments(substr($word, 0, $at), $known)) {
                return $write;
            }
        }

        return $word;
    }

    /**
     * Whether `$word` (letters glued together) is wholly made of `$parts` (stems), each as it is or with a plain ending
     * (`-s`, `-e`, `-es`); never past MOST_GLUED.
     *
     * @param list<string> $parts
     */
    private static function segments(string $word, array $parts): bool
    {
        $length = strlen($word);
        if ($length > self::MOST_GLUED) {
            return false;
        }
        // Each place in the word that parts reach from its start.
        $reached = [0 => true];
        for ($at = 0; $at < $length; $at++) {
            foreach (isset($reached[$at]) ? $parts : [] as $part) {
                if (substr_compare($word, $part, $at, strlen($part)) !== 0) {
                    continue;
                }
                foreach (['', 'e', 's', 'es'] as $ending) {
                    $end = $at + strlen($part) + strlen($ending);
                    if ($end <= $length && substr($word, $at + strlen($part), strlen($ending)) === $ending) {
                        $reached[$end] = true;
                    }
                }
            }
        }

        return isset($reached[$length]);
    }

    /** Whether `$word` is a number or a version (`2`, `v1`), which names nothing. */
    public static function numbering(string $word): bool
    {
        return preg_match('/^v?\d+\z/', $word) === 1;
    }

    /**
     * Whether any of `$words` is in `$list`.
     *
     * @param list<string> $words
     * @param list<string> $list
     */
    public static function any(array $words, array $list): bool
    {
        return array_intersect($words, $list) !== [];
    }

    /**
     * Whether `$words` (a field's name) name an id: `id`, `uuid`, `client_id`, `userId` — not a «telegram id», which is
     * a contact.
     *
     * @param list<string> $words
     */
    public static function namesId(array $words): bool
    {
        return $words !== [] && in_array(end($words), self::ID, true) && !in_array('telegram', $words, true) && !in_array('chat', $words, true);
    }

    /**
     * Whether `$words` (a field's name) name a user's name: `username`, `user_name`, `login`, `account_name`.
     *
     * @param list<string> $words
     */
    public static function namesUsername(array $words): bool
    {
        return in_array($words, [['username'], ['user', 'name'], ['login'], ['account', 'name'], ['account'], ['user'], ['uname'], ['handle']], true);
    }
}
