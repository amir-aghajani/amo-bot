<?php

declare(strict_types=1);

namespace App\Modules\Providers\Contracts;

use App\Core\Exceptions\ValidationException;
use App\Modules\Providers\Models\Server;

/**
 * A connector that keeps something of a server's beside its form's fields when the server is saved — «پنل سفارشی»'s
 * pass of its test run (`meta.recipe_pass`), or its owner's choice to sell without one (`meta.recipe_waiver`), which no
 * field holds: ServerService asks it as it saves, and keeps what it answers in `meta` beside the form's own keys (a save
 * rebuilds `meta` from the form, so what it keeps across saves it answers again from `$saved`).
 */
interface KeepsBesideItsForm extends PanelDriver
{
    /**
     * What the save keeps in `meta` beside the form's keys: read from what was sent (`$input`), what the save keeps
     * (`$columns`, as ServerService writes them: the columns and `meta`, checked whole) and the server as it was
     * (`$saved`; null for a new one). What it must ask the panel first it asks through `$reach` — the provider of a
     * server not saved, as the form has it (ProviderRegistry::forServer()) —, which nothing else gives (none: it asks
     * nothing, and refuses what needs it). `$by`: who saves (the name decisions are recorded under), null for none.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $columns
     * @param (\Closure(Server): ProviderInterface)|null $reach
     * @return array<string, mixed>
     * @throws ValidationException for what was sent that it refuses
     */
    public function besideForm(array $input, array $columns, ?Server $saved, ?\Closure $reach = null, ?string $by = null): array;

    /**
     * Whether the server's panel serves subscription links, as far as its form alone tells (`$columns` as ServerService
     * writes them) — «پنل سفارشی»: whether its recipe reads a link —, kept in `serves_subscriptions` as the save writes
     * it, so a changed form needs no check to be seen; null when only asking the panel tells.
     *
     * @param array<string, mixed> $columns
     */
    public function servesSubscriptionsBy(array $columns): ?bool;
}
