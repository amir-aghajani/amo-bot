<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;

/**
 * An offer's gifts where a gift's own screens find and change them: a saved offer's, each change its whole form sent back
 * at once (the panel has no route for one gift) — so the others keep their ids, and with them the orders' gifts and the
 * report —, or those of the offer's form that is open (offer 0), changed in its draft and sent with it.
 */
final readonly class OfferGifts
{
    /** Said where the gift asked for is not among the offer's any more. */
    public const GONE = 'این مورد دیگر در این هدیه نیست؛ هدیه‌های آن را دوباره ببینید.';

    /**
     * @param array<string, mixed> $draft The offer's form, whole (Gifts::draft())
     */
    private function __construct(
        public int $offer,
        private array $draft,
    ) {}

    /**
     * Those of offer `$offer`, or of the open form's draft (0); null when there is none (deleted, or the form left since).
     *
     * @throws ApiRefusal
     */
    public static function at(Admin $admin, int $offer): ?self
    {
        if ($offer === 0) {
            $draft = GiftOfferForm::drafted($admin);

            return $draft === null ? null : new self(0, $draft);
        }
        $row = Gifts::offer($admin, $offer);

        return $row === null ? null : new self($offer, Gifts::draft($row));
    }

    public function name(): string
    {
        return (string) ($this->draft['name'] ?? '');
    }

    public function mode(): string
    {
        return (string) ($this->draft['mode'] ?? '');
    }

    /** @return list<array<string, mixed>> In the owner's order */
    public function all(): array
    {
        return Json::rows($this->draft, 'items');
    }

    /** The place of the gift `$key` among them; null when it is not there (any more). */
    public function place(string $key): ?int
    {
        foreach ($this->all() as $place => $gift) {
            if (($gift['key'] ?? null) === $key) {
                return $place;
            }
        }

        return null;
    }

    /** A key for one more: `n<k>`, none of theirs. */
    public function fresh(): string
    {
        $used = array_map(static fn(array $gift): int => (int) substr((string) ($gift['key'] ?? ''), 1), $this->all());

        return 'n' . (max([0, ...$used]) + 1);
    }

    /** When a saved offer was last saved, as it was read here (its `updated_at`); null for the open form's draft. */
    public function savedAt(): ?string
    {
        return is_string($this->draft['updated_at'] ?? null) ? $this->draft['updated_at'] : null;
    }

    /**
     * Keep `$gifts` as the offer's.
     *
     * @param list<array<string, mixed>> $gifts
     * @param int|null $own The place of the one that was changed: what is refused of it stays under its own fields
     * @param string|null $since The offer's savedAt() as the gift's form was opened on it: saved by anyone since, the change
     *                           is refused; null: as it was read just now
     * @throws ApiRefusal a saved offer's form refused (refused())
     */
    public function keep(Admin $admin, array $gifts, ?int $own = null, ?string $since = null): void
    {
        if ($this->offer === 0) {
            GiftOfferForm::keep($admin, $gifts);

            return;
        }
        try {
            $admin->api->put(Gifts::ENDPOINT . "/{$this->offer}", Gifts::body(['items' => $gifts, 'updated_at' => $since ?? $this->savedAt()] + $this->draft));
        } catch (ApiRefusal $refusal) {
            throw self::refused($refusal, $gifts, $own, $this->all());
        }
    }

    /**
     * A refusal of an offer's form with what it says of single gifts (`items.<place>.<field>`) under `items`, each by its
     * gift — so the review marks «هدیه‌ها», and an admin knows whose screen to open —, but that of gift `$own` under the
     * field alone.
     *
     * @param list<array<string, mixed>> $gifts As they were sent
     * @param list<array<string, mixed>>|null $shown As the screen numbers them, when one was removed or moved in what was
     *                                               sent; null: as they were sent
     */
    public static function refused(ApiRefusal $refusal, array $gifts, ?int $own = null, ?array $shown = null): ApiRefusal
    {
        $numbers = array_flip(array_map(static fn(array $gift): string => (string) ($gift['key'] ?? ''), $shown ?? $gifts));
        $errors = [];
        $said = $refusal->errors['items'] ?? [];
        foreach ($refusal->errors as $field => $messages) {
            if (preg_match('/^items\.(\d+)\.(.+)\z/', $field, $match) !== 1) {
                if ($field !== 'items') {
                    $errors[$field] = $messages;
                }
                continue;
            }
            $place = (int) $match[1];
            if ($place === $own) {
                $errors[$match[2]] = $messages;
                continue;
            }
            $number = $numbers[(string) ($gifts[$place]['key'] ?? '')] ?? $place;
            foreach ($messages as $message) {
                $said[] = 'هدیه ' . Fmt::number($number + 1) . (isset($gifts[$place]) ? ' («' . Gifts::words($gifts[$place]) . '»)' : '') . ': ' . $message;
            }
        }
        if ($said !== []) {
            $errors['items'] = [implode("\n", $said)];
        }

        return new ApiRefusal($refusal->status, $refusal->getMessage(), $errors);
    }

    /**
     * Where a gift's screens lead back to: the offer's own, or its form's gifts.
     *
     * @return array{0: string, 1: string, 2: list<int|string>}
     */
    public static function home(int $offer): array
    {
        return $offer === 0 ? [GiftOfferForm::ID, 'at', [GiftOfferForm::GIFTS]] : [GiftOfferScreen::ID, 'show', [$offer]];
    }
}
