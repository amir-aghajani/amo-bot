<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Core\Security\Encrypter;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;

/**
 * The pass a full test run gives a «پنل سفارشی» server (CustomTrial): what lets it sell. A run is of a recipe on an
 * address for a delivery; its fingerprint is a hash of the three — the recipe as it is kept (Recipe::canonical()), the
 * address as the form keeps it, the delivery as the server reads it —, and its pass that fingerprint signed with APP_KEY
 * (Encrypter::mac()). A save that sends a pass of what it saves keeps the fingerprint (`meta.recipe_pass`); a recipe,
 * address or delivery saved since without a new pass no longer matches it, and the server does not sell
 * (CustomDriver::problemOf()).
 */
final class CustomPass
{
    /** Where a server keeps the fingerprint of the run that passed. */
    public const META = 'recipe_pass';

    /** The keyed hash's purpose: a key derived for these passes alone. */
    private const PURPOSE = 'custom-panel-pass';

    public function __construct(private readonly Encrypter $encrypter) {}

    /** The fingerprint of a run of `$recipe` on `$address` for `$delivery`. */
    public static function fingerprint(Recipe $recipe, string $address, Delivery $delivery): string
    {
        return hash('sha256', (string) json_encode([$recipe->canonical(), rtrim(trim($address), '/'), $delivery->value], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** The fingerprint of a run of what `$server` holds now; null while its recipe is none the check would take. */
    public static function of(Server $server): ?string
    {
        $recipe = Recipe::tryParse($server->meta['recipe'] ?? null);

        return $recipe === null ? null : self::fingerprint($recipe, $server->base_url, $server->delivery());
    }

    /** Whether a run that passed for what `$server` holds now is the one it keeps. */
    public static function holds(Server $server): bool
    {
        return self::keeps($server, self::of($server));
    }

    /** Whether the pass `$server` keeps is of fingerprint `$now` (what it holds now, of()'s, read once by the caller). */
    public static function keeps(Server $server, ?string $now): bool
    {
        $kept = $server->meta[self::META] ?? null;

        return is_string($kept) && $now !== null && hash_equals($kept, $now);
    }

    /** The pass of the run of fingerprint `$fingerprint`: what a save sends back as `recipe_pass`. */
    public function token(string $fingerprint): string
    {
        return $this->encrypter->mac($fingerprint, self::PURPOSE);
    }

    /** Whether `$token` is the pass of the run of fingerprint `$fingerprint`. */
    public function verify(string $token, string $fingerprint): bool
    {
        return $this->encrypter->isReady() && hash_equals($this->token($fingerprint), $token);
    }
}
