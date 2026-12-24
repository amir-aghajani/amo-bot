<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Support;

use App\Modules\Telegram\Admin\Sections\Customers\CustomerScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Nav;

/**
 * The ways from the support screens to a customer's page (Admin::link()).
 */
final class Links
{
    /**
     * A button to a customer's page from their reference (UserDirectory::presentRef()); null for none.
     *
     * @param array<string, mixed>|null $ref
     */
    public static function customer(Admin $admin, ?array $ref, string $label): ?Button
    {
        $id = is_int($ref['id'] ?? null) ? $ref['id'] : 0;

        return $id > 0 ? $admin->link(Icons::CUSTOMER . ' ' . $label, CustomerScreen::ID, Nav::SHOW, $id) : null;
    }
}
