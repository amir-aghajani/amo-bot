<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Bot\Keyboards\KeyboardScreen;
use App\Modules\Telegram\Admin\Sections\Bot\Keyboards\KeyboardsScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Icons;

/** The way from a program's screen to the bot's keyboards, whose menu button customers reach it by. */
final class Links
{
    /**
     * The panel's warning over a program on whose menu button the bot has none (MenuButtonNotice: a menu saved before the
     * button existed): its words (plain text, no mark) and the way to the keyboards; nothing while the program is off or
     * the button is there.
     *
     * @return array{0: string, 1: ?Button}|null
     * @throws ApiRefusal
     */
    public static function menuNotice(Admin $admin, bool $on, string $action, string $label, string $what): ?array
    {
        if (!$on || KeyboardScreen::hasButton($admin, $action)) {
            return null;
        }

        return [KeyboardScreen::missing($label, $what),$admin->link(Icons::KEYBOARDS . ' افزودن دکمه در کیبوردها', KeyboardsScreen::ID)?->primary()];
    }
}
