<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\FieldRefused;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\FieldType;
use App\Modules\Providers\Drivers\Custom\Recipe\Auth;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\Recipe\RecipeRefused;

/**
 * «پنل سفارشی»'s recipe as a field of its server's form (FieldType::Recipe, `panel_recipe`): an object (CustomPanelRecipe)
 * checked whole by the recipe model — every problem at once, in the owner's words naming the request and field — and
 * kept as the model writes it, under `meta.recipe`; presented as the object kept. Left out of a save it keeps the one
 * kept, so a form that does not draw it (the bot's) changes nothing of it; a server with none must be sent one. The
 * credentials its sign-in needs must be kept beside it (conflict()): the token for `auth.mode` token, a username and
 * password for login and basic.
 *
 * @extends Field<array<string, mixed>|null>
 */
final class RecipeField extends Field
{
    public const MISSING = 'دستورهای پنل سفارشی را بدهید.';
    public const NO_TOKEN = 'دستورها ورود با توکن دارند، اما توکن API داده نشده است.';
    public const NO_LOGIN = 'دستورها ورود با نام کاربری و رمز دارند، اما نام کاربری یا رمز داده نشده است.';

    public function __construct(
        string $name,
        string $key,
        /** The fields the sign-in's credentials are in. */
        private readonly string $token = 'api_token',
        private readonly string $username = 'username',
        private readonly string $password = 'password',
        ?FieldSpec $spec = null,
    ) {
        parent::__construct($name, $key, null, $spec);
    }

    public function type(): FieldType
    {
        return FieldType::Recipe;
    }

    /** A server must have one — though a save that leaves it out keeps the one kept. */
    public function required(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function read(array $input, mixed $kept): array
    {
        $sent = $input[$this->name] ?? null;
        if ($sent === null) {
            return is_array($kept) ? $kept : throw new FieldRefused(self::MISSING);
        }

        try {
            return Recipe::parse($sent)->toArray();
        } catch (RecipeRefused $refused) {
            throw new FieldRefused($refused->getMessage());
        }
    }

    /** @return array<string, mixed>|null The recipe kept, as it is kept; null for none */
    public function cast(mixed $kept): ?array
    {
        return is_array($kept) && $kept !== [] ? $kept : null;
    }

    public function conflict(array $values): ?string
    {
        return self::unsigned(Recipe::tryParse($values[$this->name] ?? null)?->auth, $values[$this->token] ?? null, $values[$this->username] ?? null, $values[$this->password] ?? null);
    }

    /**
     * Why `$auth`'s sign-in cannot be made with these credentials — NO_TOKEN, NO_LOGIN —, or null when it can: the one
     * rule of a save (conflict()) and of a try (CustomTry).
     */
    public static function unsigned(?Auth $auth, mixed $token, mixed $username, #[\SensitiveParameter] mixed $password): ?string
    {
        $none = static fn(mixed $value): bool => $value === null || $value === '';

        return match ($auth?->mode) {
            Auth::TOKEN => $none($token) ? self::NO_TOKEN : null,
            Auth::LOGIN, Auth::BASIC => $none($username) || $none($password) ? self::NO_LOGIN : null,
            default => null,
        };
    }
}
