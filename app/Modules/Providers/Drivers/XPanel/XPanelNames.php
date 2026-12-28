<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\XPanel;

use App\Modules\Providers\DTO\ClientNameRule;

/**
 * What the shop takes as an X-Panel user's name. The panel itself checks nothing: it puts whatever it is sent, unescaped,
 * into the commands it runs as root (`sudo adduser … {username}`, `sudo userdel -r {username}`, `sudo killall -u
 * {username}`), and never looks at how they ended. So a name with a shell's characters would run on the owner's server;
 * one Linux refuses makes a user of the panel with no account behind it, answered as a success; and one of the server's
 * own accounts would have its password changed, and be deleted later. Every call that carries a name is held to
 * allows() before anything is sent (XPanelClient).
 */
final class XPanelNames
{
    /** A name Ubuntu's adduser takes as it comes: a small letter, then small letters, digits, `_` and `-`, 32 in all. */
    private const NAME = '/^[a-z][a-z0-9_-]{0,31}$/D';

    private const MAX = 32;

    /**
     * What every account the shop makes begins with. The panel's add_user() looks for a name in its own table alone, runs
     * `adduser` without looking at how it ended, then `passwd`: an account the server had by that name — the owner's own
     * login — gets the buyer's password and keeps its shell and groups, and is deleted with its home when the service
     * ends. No list can know those names, and a buyer picks theirs; under this prefix none of them can be one.
     */
    public const PREFIX = 'xp_';

    /**
     * Accounts and groups the server has of its own (adduser makes a group by the account's name, and refuses one that is
     * there): Ubuntu's base accounts and groups; those of what the panel installs (nginx, MariaDB, stunnel, Dropbear)
     * and of services often beside it; a cloud image's admins; and `videocall`, the account the panel's own UDP gateway
     * runs as (its cronexp() spares it by name).
     */
    private const OF_THE_SERVER = [
        'root', 'daemon', 'bin', 'sys', 'sync', 'games', 'man', 'lp', 'mail', 'news', 'uucp', 'proxy', 'www-data', 'backup', 'list', 'irc', 'gnats', 'nobody',
        'messagebus', 'syslog', 'uuidd', 'tcpdump', 'tss', 'landscape', 'pollinate', 'usbmux', 'fwupd-refresh', 'dnsmasq', 'polkitd', 'sshd',
        'adm', 'tty', 'disk', 'kmem', 'dialout', 'fax', 'voice', 'cdrom', 'floppy', 'tape', 'sudo', 'audio', 'dip', 'operator', 'src', 'shadow', 'utmp', 'video', 'sasl',
        'plugdev', 'staff', 'users', 'nogroup', 'crontab', 'input', 'sgx', 'render', 'kvm', 'netdev', 'ssh', 'ssl-cert', 'lxd', 'docker', 'wheel',
        'nginx', 'apache', 'mysql', 'mariadb', 'postgres', 'redis', 'postfix', 'ntp', 'chrony', 'stunnel4', 'dropbear', 'videocall',
        'openvpn', 'xray', 'squid', 'haproxy', 'caddy', 'tor', 'bind', 'named', 'vsftpd', 'ftp', 'git', 'gitlab-runner', 'jenkins', 'mongodb', 'memcache', 'rabbitmq', 'zabbix', 'grafana', 'prometheus',
        'admin', 'administrator', 'ubuntu', 'debian', 'centos', 'fedora', 'rocky', 'almalinux', 'opc', 'ec2-user', 'azureuser', 'cloud-user', 'vagrant',
    ];

    /** How systemd names the accounts of its own services. */
    private const OF_SYSTEMD = 'systemd-';

    /**
     * The panel counts connections in `lsof`'s lines without those holding this word (`grep -v root`, its multiuser(),
     * getOnlineSSHUsers() and online_user()): a user with it in its name is never seen connected, so it is held to no
     * number of connections and its term never starts. The only word its scripts leave out by a part of a name.
     */
    private const UNSEEN = 'root';

    /**
     * What the shop's own names are made to fit: lengths, characters, the prefix (which begins with a letter, as an
     * account must), and no word the panel cannot see (UNSEEN). A user the panel has already may go without the prefix:
     * allows() says what a call about one may carry.
     */
    public static function rule(): ClientNameRule
    {
        return new ClientNameRule(min: 1, max: self::MAX, characters: 'a-z0-9_-', lowercase: true, prefix: self::PREFIX, without: [self::UNSEEN]);
    }

    /** Whether a call about `$name` may be sent at all. */
    public static function allows(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1 && !self::isTheServers($name);
    }

    /** Whether the shop may make an account by `$name`: one under its prefix, which the panel can see connected. */
    public static function isTheShops(string $name): bool
    {
        return str_starts_with($name, self::PREFIX) && self::isSeen($name) && self::allows($name);
    }

    /** Whether `$name` is an account or a group known to be the server's own. */
    private static function isTheServers(string $name): bool
    {
        return in_array($name, self::OF_THE_SERVER, true) || str_starts_with($name, self::OF_SYSTEMD);
    }

    /**
     * Whether the panel can see the user connected, and so start its term at its first connection: one it cannot see
     * would wait for ever, connected all the while.
     */
    public static function isSeen(string $name): bool
    {
        return !str_contains($name, self::UNSEEN);
    }
}
