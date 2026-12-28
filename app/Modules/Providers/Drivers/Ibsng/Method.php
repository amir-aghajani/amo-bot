<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Ibsng;

/**
 * Every method of IBSng's API the shop calls, and the only ones IbsngClient can send: the admin it signs in as may do
 * anything on that server, so what the shop asks of it is held to this list.
 */
enum Method: string
{
    /** One the free IBSng does not have, and the commercial one does (IbsngProvider::testConnection()). */
    case Version = 'util.version';
    case HasPermission = 'perm.hasPerm';
    case Groups = 'group.listGroups';
    case Group = 'group.getGroupInfo';
    case ChargeRules = 'charge.listChargeRules';
    case UserInfo = 'user.getUserInfo';
    case SearchUsers = 'user.searchUser';
    case OnlineUsers = 'report.getOnlineUsers';
    case AddUsers = 'user.addNewUsers';
    case UpdateUser = 'user.updateUserAttrs';
    case DeleteUser = 'user.delUser';
    case KillUser = 'user.killUser';
    case ChangePassword = 'normal_user.changePassword';

    /** Whether it changes something on the panel: a lost answer to one is no word on whether it was done. */
    public function writes(): bool
    {
        return match ($this) {
            self::AddUsers, self::UpdateUser, self::DeleteUser, self::KillUser, self::ChangePassword => true,
            self::Version, self::HasPermission, self::Groups, self::Group, self::ChargeRules, self::UserInfo, self::SearchUsers, self::OnlineUsers => false,
        };
    }
}
