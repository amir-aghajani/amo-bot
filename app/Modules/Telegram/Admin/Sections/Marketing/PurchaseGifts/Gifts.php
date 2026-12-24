<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Services\GiftOffers;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Catalog\CatalogFmt;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Moment;

/**
 * The gifts that come with a purchase («هدیه همراه خرید») as the management's screens read, say and send them, in the
 * panel's own words (its lib/purchase-gifts.ts): an offer from the panel's API and as its form's draft, what it gives and
 * when, its gifts' chances in a lucky box, and which offers reach a plan. All of it plain text. A draft's gifts are as the
 * API answers them (`plan` its id and name) with a `key` of their own: `i<id>`, or `n<k>` for one the form added.
 */
final class Gifts
{
    public const ENDPOINT = '/purchase-gifts';

    /** What each way of giving means, by GiftMode. */
    public const ABOUT = [
        'all' => 'هر سفارش همه هدیه‌ها را با هم می‌گیرد.',
        'choice' => 'مشتری پیش از پرداخت یکی را انتخاب می‌کند؛ اگر انتخاب نکند، اولی را می‌گیرد.',
        'random' => 'هنگام تحویل یکی به قرعه می‌آید و همان‌جا به مشتری گفته می‌شود؛ پوچ ندارد.',
    ];

    /** The most gifts of an offer a line names one by one. */
    private const NAMED_MOST = 8;

    /** The fields of a gift the panel is sent, besides its id and its plan's. */
    private const SENT = ['kind', 'amount', 'percent', 'max_amount', 'code_days', 'code_for_friend', 'weight'];

    /**
     * Every offer of the shop, newest first.
     *
     * @return list<array<string, mixed>>
     * @throws ApiRefusal
     */
    public static function offers(Admin $admin): array
    {
        return Marketing::all($admin, self::ENDPOINT, 'offers');
    }

    /**
     * Offer `$id` as the panel has it now; null for none.
     *
     * @return array<string, mixed>|null
     * @throws ApiRefusal
     */
    public static function offer(Admin $admin, int $id): ?array
    {
        return Marketing::find(self::offers($admin), $id);
    }

    /**
     * An offer's form as its draft: a saved one's — with when it was last saved, which its save sends back —, or — of no
     * offer — a new one's defaults, every plan's purchase, with the `nonce` its one save goes under (GiftOfferForm).
     *
     * @param array<string, mixed>|null $offer
     * @return array<string, mixed>
     */
    public static function draft(?array $offer): array
    {
        if ($offer === null) {
            return ['name' => '', 'mode' => GiftMode::All->value, 'items' => [], 'plans' => null, 'on' => 'purchase', 'early_days' => null, 'starts_at' => null, 'ends_at' => null, 'max_uses' => null, 'per_user' => null, 'enabled' => true, 'nonce' => bin2hex(random_bytes(8))];
        }
        $count = static fn(string $key): ?int => is_int($offer[$key] ?? null) ? $offer[$key] : null;

        return [
            'updated_at' => $offer['updated_at'] ?? null,
            'name' => (string) ($offer['name'] ?? ''),
            'mode' => (string) ($offer['mode'] ?? GiftMode::All->value),
            'items' => array_map(static fn(array $item): array => ['key' => 'i' . (int) ($item['id'] ?? 0)] + $item, Json::rows($offer, 'items')),
            'plans' => Marketing::reachOf($offer['plans'] ?? null, $offer['categories'] ?? null),
            'on' => match (true) {
                Json::on($offer, 'first_purchase_only') => 'first',
                Json::on($offer, 'on_purchase') && Json::on($offer, 'on_renewal') => 'both',
                Json::on($offer, 'on_renewal') => 'renewal',
                default => 'purchase',
            },
            'early_days' => $count('early_days'),
            'starts_at' => Moment::fromIso($offer['starts_at'] ?? null),
            'ends_at' => Moment::fromIso($offer['ends_at'] ?? null),
            'max_uses' => $count('max_uses'),
            'per_user' => $count('per_user'),
            'enabled' => Json::on($offer, 'enabled'),
            // Said where its cap is asked; never sent back (body()).
            'uses' => $count('uses'),
        ];
    }

    /**
     * A draft as the panel's form sends it, whole: its gifts in order, a saved one by its id.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public static function body(array $draft): array
    {
        $on = $draft['on'] ?? 'purchase';
        $renewal = $on === 'renewal' || $on === 'both';

        return [
            'updated_at' => $draft['updated_at'] ?? null,
            'name' => $draft['name'] ?? '',
            'mode' => $draft['mode'] ?? null,
            'on_purchase' => $on !== 'renewal',
            'on_renewal' => $renewal,
            'first_purchase_only' => $on === 'first',
            'early_days' => $renewal ? $draft['early_days'] ?? null : null,
            ...Marketing::reachBody($draft['plans'] ?? null),
            'starts_at' => $draft['starts_at'] ?? null,
            'ends_at' => $draft['ends_at'] ?? null,
            'max_uses' => $draft['max_uses'] ?? null,
            'per_user' => $draft['per_user'] ?? null,
            'enabled' => (bool) ($draft['enabled'] ?? true),
            'items' => array_map(static fn(array $item): array => [
                'id' => is_int($item['id'] ?? null) ? $item['id'] : null,
                'plan_id' => is_int($item['plan']['id'] ?? null) ? $item['plan']['id'] : null,
                ...array_intersect_key($item, array_flip(self::SENT)),
            ], Json::rows($draft, 'items')),
        ];
    }

    /**
     * A gift in words, as the panel says it: its own answer's, or — one the form made or changed — the same words from what
     * it is (GiftOffers::words()).
     *
     * @param array<string, mixed> $gift
     */
    public static function words(array $gift): string
    {
        if (is_string($gift['words'] ?? null)) {
            return $gift['words'];
        }
        $item = new GiftItem([
            'kind' => (string) ($gift['kind'] ?? GiftKind::Days->value),
            'amount' => $gift['amount'] ?? null,
            'percent' => (bool) ($gift['percent'] ?? false),
            'max_amount' => $gift['max_amount'] ?? null,
            'plan_id' => $gift['plan']['id'] ?? null,
            'code_days' => $gift['code_days'] ?? null,
            'code_for_friend' => (bool) ($gift['code_for_friend'] ?? false),
        ]);
        $item->setRelation('plan', is_array($gift['plan'] ?? null) ? new Plan(['name' => (string) ($gift['plan']['name'] ?? '')]) : null);

        return GiftOffers::words($item);
    }

    /**
     * What an offer gives as one line: «۵ روز زمان اضافه و ۲۰٬۰۰۰ تومان شارژ کیف پول», «یکی به انتخاب مشتری: الف یا ب»,
     * «جعبه شانس، یکی از: الف یا ب» — one gift alone of a choice or a box is simply what the order gets —, past NAMED_MOST
     * of them the rest in a number.
     *
     * @param list<array<string, mixed>> $gifts
     */
    public static function giving(mixed $mode, array $gifts): string
    {
        $mode = count($gifts) === 1 ? null : $mode;
        $words = self::named($gifts);

        return match ($mode) {
            GiftMode::Choice->value => 'یکی به انتخاب مشتری: ' . self::listed($words, 'یا'),
            GiftMode::Random->value => 'جعبه شانس، یکی از: ' . self::listed($words, 'یا'),
            default => self::listed($words),
        };
    }

    /**
     * Each gift in words; past NAMED_MOST of them the first ones, then «۵ مورد دیگر».
     *
     * @param list<array<string, mixed>> $gifts
     * @return list<string>
     */
    public static function named(array $gifts): array
    {
        $rest = count($gifts) - self::NAMED_MOST;

        return $rest > 1
            ? [...array_map(self::words(...), array_slice($gifts, 0, self::NAMED_MOST)), Fmt::number($rest) . ' مورد دیگر']
            : array_map(self::words(...), $gifts);
    }

    /**
     * The places of paragraphs so long, packed in order into pages of at most `$room` characters and `$most` of them (one
     * longer than that, alone on its page): what a message has no room for is on the next one, never lost to its cut.
     *
     * @param list<int> $lengths
     * @return non-empty-list<list<int>>
     */
    public static function pages(array $lengths, int $room, int $most = PHP_INT_MAX): array
    {
        $pages = [[]];
        $left = $room;
        foreach ($lengths as $place => $length) {
            $last = count($pages) - 1;
            if ($pages[$last] !== [] && ($length > $left || count($pages[$last]) >= $most)) {
                $pages[++$last] = [];
                $left = $room;
            }
            $pages[$last][] = $place;
            $left -= $length;
        }

        return array_values($pages);
    }

    /**
     * What a customer reads of a draft beside a plan, under its name, in the bot's words (Notifications\GiftLines) — a code
     * with how long it will be good for —; null while it gives nothing yet. One gift alone of a choice or a box is simply
     * what the order gets.
     *
     * @param array<string, mixed> $draft
     */
    public static function preview(array $draft): ?string
    {
        $words = array_map(static fn(array $gift): string => self::words($gift) . GiftLine::goodFor(($gift['kind'] ?? null) === GiftKind::Code->value && is_numeric($gift['code_days'] ?? null) ? (int) $gift['code_days'] : null), Json::rows($draft, 'items'));
        if ($words === []) {
            return null;
        }
        $mode = count($words) === 1 ? null : $draft['mode'] ?? null;
        $name = trim((string) ($draft['name'] ?? ''));
        $any = self::listed($words, 'یا');

        return match ($mode) {
            GiftMode::Choice->value => ($name === '' ? '' : $name . '، ') . 'یکی به انتخاب شما: ' . $any,
            GiftMode::Random->value => ($name === '' ? 'جعبه شانس' : $name) . '، یکی از این‌ها به قید قرعه: ' . $any,
            default => ($name === '' ? '' : $name . ': ') . self::listed($words),
        };
    }

    /**
     * What an offer gives in short, for its row in the list: its one gift's words, else how many it holds and how.
     *
     * @param array<string, mixed> $offer
     */
    public static function short(array $offer): string
    {
        $gifts = Json::rows($offer, 'items');
        $many = Fmt::number(count($gifts));

        return match (true) {
            count($gifts) === 1 => self::words($gifts[0]),
            ($offer['mode'] ?? null) === GiftMode::Choice->value => "یکی از {$many} هدیه",
            ($offer['mode'] ?? null) === GiftMode::Random->value => "جعبه شانس، {$many} هدیه",
            default => "{$many} هدیه با هم",
        };
    }

    /**
     * When an offer holds: «خرید», «فقط خرید اول», «خرید و تمدید», «تمدید زودهنگام، با دست‌کم ۵ روز مانده».
     *
     * @param array<string, mixed> $offer
     */
    public static function when(array $offer): string
    {
        $early = $offer['early_days'] ?? null;
        $parts = [];
        if (Json::on($offer, 'on_purchase')) {
            $parts[] = Json::on($offer, 'first_purchase_only') ? 'فقط خرید اول' : 'خرید';
        }
        if (Json::on($offer, 'on_renewal')) {
            $parts[] = is_int($early) ? 'تمدید زودهنگام، با دست‌کم ' . Fmt::number($early) . ' روز مانده' : 'تمدید';
        }

        return implode(' و ', $parts);
    }

    /**
     * How many orders an offer came to, of its cap when it has one: «۱۲ سفارش», «۱۲ از ۱۰۰ سفارش».
     *
     * @param array<string, mixed> $offer
     */
    public static function uses(array $offer): string
    {
        $most = $offer['max_uses'] ?? null;

        return Fmt::number((int) ($offer['uses'] ?? 0)) . (is_int($most) ? ' از ' . Fmt::number($most) : '') . ' سفارش';
    }

    /** The chance a weight comes to in a box whose other gifts weigh `$rest`: «شانس ۲۵٪». */
    public static function chance(int $weight, int $rest): string
    {
        return 'شانس ' . Fmt::percent($weight + $rest > 0 ? round($weight / ($weight + $rest) * 100, 1) : 0);
    }

    /**
     * The weights of a box's gifts together.
     *
     * @param list<array<string, mixed>> $gifts
     */
    public static function weights(array $gifts): int
    {
        return array_sum(array_map(static fn(array $gift): int => max(1, (int) ($gift['weight'] ?? 1)), $gifts));
    }

    /**
     * What stands beside a gift in its offer: its chance in a lucky box, «پیش‌فرض» for the first of a choice; '' for none.
     *
     * @param list<array<string, mixed>> $gifts Every gift of the offer
     */
    public static function beside(mixed $mode, array $gifts, int $place): string
    {
        $weight = max(1, (int) ($gifts[$place]['weight'] ?? 1));

        return match (true) {
            $mode === GiftMode::Random->value => self::chance($weight, self::weights($gifts) - $weight),
            $mode === GiftMode::Choice->value && $place === 0 => 'پیش‌فرض',
            default => '',
        };
    }

    /**
     * Whether an order of the plan can be given the gift on some server it is sold on (GiftWarnings::takes()): none for a
     * plan the wallet pays as it is used; days, traffic and devices only where the plan has a limit to add to and the
     * server's panel takes it — its connector is installed here, it sells no fixed packages, and holds a service to its
     * devices —, the rest only where something is paid.
     *
     * @param array<string, mixed> $plan With its `servers`
     * @param array<string, mixed> $gift
     */
    public static function takes(array $plan, array $gift): bool
    {
        if (CatalogFmt::usage($plan)) {
            return false;
        }
        $servers = array_filter(Json::rows($plan, 'servers'), static fn(array $server): bool => !Json::on($server, 'sells_packages') && !Json::on($server, 'connector_missing'));

        return match (GiftKind::tryFrom((string) ($gift['kind'] ?? ''))) {
            GiftKind::Days => $servers !== [] && (int) ($plan['duration_hours'] ?? 0) > 0,
            GiftKind::Traffic => $servers !== [] && (float) ($plan['traffic_gb'] ?? 0) > 0,
            GiftKind::Devices => (int) ($plan['ip_limit'] ?? 0) > 0 && array_filter($servers, static fn(array $server): bool => Json::on($server, 'limits_devices')) !== [],
            GiftKind::Wallet, GiftKind::Service, GiftKind::Code => (float) ($plan['price'] ?? 0) > 0,
            null => false,
        };
    }

    /**
     * Whether an offer names the plan: every plan's, one by one, or by the category it is filed under.
     *
     * @param array<string, mixed> $offer
     * @param array<string, mixed> $plan
     */
    public static function reaches(array $offer, array $plan): bool
    {
        $plans = Marketing::ids($offer['plans'] ?? null);
        $categories = Marketing::ids($offer['categories'] ?? null);
        if ($plans === null && $categories === null) {
            return true;
        }
        $category = (int) (Json::part($plan, 'category')['id'] ?? 0);

        return in_array((int) ($plan['id'] ?? 0), $plans ?? [], true) || ($category > 0 && in_array($category, $categories ?? [], true));
    }

    /**
     * Words as a list: «الف»، «الف و ب»، «الف، ب و ج».
     *
     * @param list<string> $words
     */
    public static function listed(array $words, string $and = 'و'): string
    {
        $last = array_pop($words);

        return $words === [] ? (string) $last : implode('، ', $words) . " {$and} " . $last;
    }
}
