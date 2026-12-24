<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Core\Exceptions\ValidationException;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Models\ImportLink;
use App\Modules\Imports\Records\ImportedPaymentMethod;
use App\Modules\Payments\Drivers\Manual\ManualGateway;
use App\Modules\Payments\Drivers\Manual\ReviewWindow;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentMethods;
use App\Support\Text;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * The payment methods stage: each gateway of the other bot made as the shop's method of that driver through its own form
 * (PaymentMethods) — always switched off, its other values the form's defaults, for the owner to check before customers
 * see it —, or, the shop having one of that driver already, linked to it and left as it is. The card-to-card settings
 * configure the method the cards stage made — its bounds and help, where it has none —, never the owner's own, and only
 * with «کارت‌های بانکی» on; nothing is switched on, not even an automatic approval.
 */
final class PaymentMethodWriter
{
    private const KIND = 'payment_methods';

    public function __construct(
        private readonly PaymentMethods $methods,
        private readonly GatewayRegistry $gateways,
        private readonly Links $links,
        private readonly ConnectionInterface $db,
    ) {}

    public function write(Run $run, ImportedPaymentMethod $record): void
    {
        if ($run->broughtBefore(Links::PAYMENT_METHOD, self::KIND, $record->key, PaymentMethod::class)) {
            return;
        }
        if ($record->driver === ManualGateway::key()) {
            $this->cards($run, $record);

            return;
        }
        $existing = self::first($record->driver);
        if ($existing !== null) {
            $run->linkTo(Links::PAYMENT_METHOD, self::KIND, $record->key, $existing->id);

            return;
        }

        $descriptor = $this->gateways->find($record->driver)?->describe();
        $label = $record->label ?? $descriptor->label ?? $record->driver;
        // The form's own defaults under what the other bot kept: a switch or a fee it never had is the form's default. Its
        // driver, its name and its switch the import's alone, whatever a record says: a method always comes switched off.
        $input = ['driver' => $record->driver, 'label' => $label, 'enabled' => false] + $record->config
            + ($descriptor?->form->values(static fn(): mixed => null) ?? []) + self::bounds($record->minAmount, $record->maxAmount);
        try {
            // The method and its link together.
            $this->db->transaction(function () use ($run, $record, $input): void {
                $method = $this->methods->create($input);
                $this->links->add($run->import, Links::PAYMENT_METHOD, $record->key, $method->id);
            });
        } catch (ValidationException $e) {
            $run->skipped(self::KIND, $record->key, ProblemReason::Refused, Text::isolated($label) . ': ' . Run::words($e));

            return;
        }
        $run->created(self::KIND);
    }

    /** The shop's first method of the driver, in the owner's order; null for none. */
    public static function first(string $driver): ?PaymentMethod
    {
        return PaymentMethod::query()->where('driver', $driver)->oldest('sort')->oldest('id')->first();
    }

    /**
     * A method's cards as its form sends them back unchanged — their `group_ids` left out, so each keeps its groups.
     *
     * @param Collection<int, PaymentCard> $cards
     * @return list<array{id: int, number: string, holder: string, bank: string|null, enabled: bool, daily_cap: string|null}>
     */
    public static function cardRows(Collection $cards): array
    {
        return array_values($cards->map(static fn(PaymentCard $card): array => [
            'id' => $card->id,
            'number' => $card->number,
            'holder' => $card->holder,
            'bank' => $card->bank,
            'enabled' => $card->enabled,
            'daily_cap' => $card->daily_cap,
        ])->all());
    }

    /**
     * Whether the card-to-card method is the one an import of this bot made (CardWriter's MADE_METHOD link), still
     * switched off with no payment yet — anything else is the owner's, left as it is. Made no later than its link, as
     * CardWriter makes it: a method made since under the id of the one deleted (an id MySQL hands out again after a
     * restart) is the owner's.
     */
    public static function madeHere(Import $import, PaymentMethod $method): bool
    {
        if ($method->enabled || $method->payments()->exists()) {
            return false;
        }
        $link = ImportLink::query()->where('bot_id', $import->bot_id)->where('migrator', $import->migrator)->where('kind', Links::MADE_METHOD)->where('target_id', $method->id)->first(['created_at']);

        return $link?->created_at !== null && $method->created_at !== null && $method->created_at->lessThanOrEqualTo($link->created_at);
    }

    /**
     * The card-to-card settings onto the shop's first card method (CardWriter's): made by the import, it takes the
     * bounds and the help it has none of, through its whole form again — its cards, their groups and its review window
     * as they are —; the owner's own is linked and left as it is. «کارت‌های بانکی» off leaves them behind — the owner's
     * own method then takes no block or cashback of the bot's either —, as no card method (no card came) does. Settings
     * its form refuses are named, the method linked all the same: its rules and cashback still go on it.
     */
    private function cards(Run $run, ImportedPaymentMethod $record): void
    {
        if ($run->cardsLeft(ImportedPaymentMethod::CARDS)) {
            $run->skipped(self::KIND, $record->key, ProblemReason::NotChosen);

            return;
        }
        $method = self::first(ManualGateway::key());
        if ($method === null) {
            $run->skipped(self::KIND, $record->key, ProblemReason::NoMethod);

            return;
        }
        $input = self::madeHere($run->import, $method) ? $this->settings($method, $record) : null;
        if ($input === null) {
            $run->linkTo(Links::PAYMENT_METHOD, self::KIND, $record->key, $method->id);

            return;
        }
        try {
            $this->db->transaction(function () use ($run, $record, $method, $input): void {
                $this->methods->update($method, $input);
                $this->links->add($run->import, Links::PAYMENT_METHOD, $record->key, $method->id);
            });
        } catch (ValidationException $e) {
            $this->links->add($run->import, Links::PAYMENT_METHOD, $record->key, $method->id);
            $run->skipped(self::KIND, $record->key, ProblemReason::Refused, Text::isolated($method->label) . ': ' . Run::words($e));

            return;
        }
        $run->created(self::KIND);
    }

    /**
     * The card method's whole form with what it lacks of the record — a bound, its help — filled in; null when it lacks
     * none of it. Its cards go as they are (cardRows()).
     *
     * @return array<string, mixed>|null
     */
    private function settings(PaymentMethod $method, ImportedPaymentMethod $record): ?array
    {
        $config = $method->config;
        $min = $method->min_amount ?? $record->minAmount;
        $max = $method->max_amount ?? $record->maxAmount;
        $kept = is_string($config['instructions'] ?? null) ? trim($config['instructions']) : '';
        $help = $kept === '' ? $record->config['instructions'] ?? '' : $kept;
        if ($min === $method->min_amount && $max === $method->max_amount && $help === $kept) {
            return null;
        }

        return self::bounds($min, $max) + [
            'label' => $method->label,
            'instructions' => $help,
            ReviewWindow::NAME => (string) ReviewWindow::of($config),
            'cards' => self::cardRows($method->cards()->get()),
        ];
    }

    /** @return array<string, string> The bounds the form is sent: each one there is. */
    private static function bounds(?string $min, ?string $max): array
    {
        return array_filter(['min_amount' => $min, 'max_amount' => $max], static fn(?string $bound): bool => $bound !== null);
    }
}
