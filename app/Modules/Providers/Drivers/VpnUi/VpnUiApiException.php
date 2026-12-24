<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\VpnUi;

use App\Modules\Providers\Exceptions\PanelApiException;
use App\Support\Text;

/**
 * VPN-UI answered and refused the call: `{"success": false, "msg": "…"}`, with HTTP 200 whatever the reason.
 * `panelMessage` is its wording — a sentence in the panel's language, then its own reason in English in parentheses —;
 * the message names the call, for the log. `hint`, when there is one, says what to change on the panel (refused()). Its
 * words are its verdict: a write refused so was not made. An envelope without any is something in front of the panel.
 *
 * Its rules read the English reason alone: the sentence before it comes in whatever language the last browser that
 * asked the panel speaks (its LocalizerMiddleware keeps one for every request).
 */
final class VpnUiApiException extends PanelApiException
{
    /** The status a taken name has for the shop; the panel itself says it with a 200. */
    private const TAKEN_STATUS = 409;

    /** A name another account has, as its email or — on a protocol its customers sign in to — as its login. */
    private const TAKEN = '/Duplicate (email|username):/';

    /** A client asked for on an inbound that does not have it (DelInboundClientByEmail). */
    private const NO_CLIENT = '/client with email .* not found/i';

    /** A client no longer addressed by the credential it was read with: gone, or changed since (UpdateInboundClient). */
    private const NO_IDENTITY = '/empty client ID/';

    /** An inbound the panel does not have: its own words, or its database's for the row asked for by id. */
    private const NO_INBOUND = '/inbound \d+ not found|\(record not found\s*\)/i';

    /** No room for one more account on an inbound: its address pool, or a shared key's one account. */
    private const FULL = '/IP pool full|allows? only one account/i';

    /** Two inbounds of one protocol whose daemon cannot tell them apart (l2tp, pptp, ikev2). */
    private const TWICE = '/an account cannot be on two \w+ inbounds at once/';

    private const HINT_INBOUND = "این اینباند دیگر روی پنل \u{2068}VPN-UI\u{2069} نیست؛ اینباندهای این سرور را دوباره بخوانید و در پلن، اینباندی را انتخاب کنید که روی پنل هست.";
    private const HINT_FULL = "یکی از اینباندهای این پلن برای اکانت تازه جا ندارد: محدوده آدرس (\u{2068}IP\u{2069}) آن پر شده، یا اینباند \u{2068}IKEv2\u{2069} با کلید مشترک است که فقط یک اکانت می‌گیرد. در پنل \u{2068}User Limit\u{2069} آن اینباند را کمتر کنید یا اینباند دیگری بسازید و در پلن بگذارید.";
    private const HINT_TWICE = "پنل \u{2068}VPN-UI\u{2069} یک اکانت را روی دو اینباند \u{2068}L2TP\u{2069}، دو اینباند \u{2068}PPTP\u{2069} یا دو اینباند \u{2068}IKEv2\u{2069} با هم نمی‌پذیرد؛ در پلن از هر کدام از این پروتکل‌ها فقط یک اینباند بگذارید.";
    private const HINT_UNLISTED = "پنل ساخت اکانت را تمام نکرد (آن را فقط روی یک اینباند گذاشت و در بخش \u{2068}Clients\u{2069} ثبت نکرد)؛ برای همین همان لحظه حذف شد. لاگ پنل \u{2068}VPN-UI\u{2069} دلیلش را می‌گوید؛ اینباندهای پلن را در پنل بررسی کنید و دوباره امتحان کنید.";
    private const HINT_UNLISTED_LEFT = "پنل ساخت اکانت را تمام نکرد (آن را فقط روی یک اینباند گذاشت و در بخش \u{2068}Clients\u{2069} ثبت نکرد) و حذفش هم انجام نشد؛ در پنل \u{2068}VPN-UI\u{2069} این اکانت را از فهرست کاربران اینباندهای این پلن حذف کنید.";
    private const HINT_NOT_RENEWED = "پنل \u{2068}VPN-UI\u{2069} لینک اشتراک تازه را روی اکانت ثبت نکرد، ولی شاید بخشی از رمزهایش عوض شده باشد. لاگ پنل دلیلش را می‌گوید؛ «تغییر لینک» را دوباره بزنید.";
    private const HINT_TOO_SLOW = "پنل \u{2068}VPN-UI\u{2069} کند جواب داد و این تغییر روی همه اینباندهای اکانت تمام نشد. وقتی پنل روان شد دوباره امتحان کنید.";
    private const HINT_PARKED = "این اکانت در پنل \u{2068}VPN-UI\u{2069} روی هیچ اینباندی نیست (\u{2068}No inbounds\u{2069}) و سرویسی نمی‌دهد؛ در بخش \u{2068}Clients\u{2069} پنل دست‌کم یک اینباند برایش انتخاب کنید و دوباره امتحان کنید.";
    private const HINT_UNADDRESSED = "پنل \u{2068}VPN-UI\u{2069} این اکانت را با رمزش پیدا می‌کند و رمز این یکی نویسه \u{2068}/\u{2069} دارد، که پنل در آدرس درخواست نمی‌پذیرد؛ در بخش \u{2068}Clients\u{2069} پنل رمز دیگری بدون \u{2068}/\u{2069} برایش بگذارید.";

    /** Whether the panel says that the client asked for is not on the inbound asked. */
    public readonly bool $clientMissing;

    /** Whether the panel found no client by the credential it was addressed with: gone, or changed since it was read. */
    public readonly bool $identityStale;

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, string $hint = '', bool $write = false, private readonly bool $outOfUse = false)
    {
        $this->clientMissing = preg_match(self::NO_CLIENT, $panelMessage) === 1;
        $this->identityStale = preg_match(self::NO_IDENTITY, $panelMessage) === 1;
        parent::__construct(self::callFailed('VPN-UI', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint, write: $write);
    }

    /** A panel too old refuses every call there is. */
    public function unavailable(): bool
    {
        return $this->outOfUse;
    }

    /** VPN-UI never answers a 403 of its own: nothing it refuses is another admin's client. */
    public function hidesAnothersClient(): bool
    {
        return false;
    }

    /**
     * The panel's refusal of a call: a name taken as the 409 the shop knows it by, anything else with what to do about it
     * when VPN-UI's words say — an inbound gone, one without room, two of a protocol that takes one. Without words it is
     * no verdict: a write answered so with a 5xx may have been done.
     */
    public static function refused(string $method, string $path, int $httpStatus, string $panelMessage): self
    {
        if (preg_match(self::TAKEN, $panelMessage) === 1) {
            return new self($method, $path, self::TAKEN_STATUS, $panelMessage);
        }

        return new self($method, $path, $httpStatus, $panelMessage, match (true) {
            preg_match(self::NO_INBOUND, $panelMessage) === 1 => self::HINT_INBOUND,
            preg_match(self::FULL, $panelMessage) === 1 => self::HINT_FULL,
            preg_match(self::TWICE, $panelMessage) === 1 => self::HINT_TWICE,
            default => '',
        }, write: $method !== 'GET' && $panelMessage === '');
    }

    /** A client asked for on an inbound the panel's list does not have, refused before anything is sent. */
    public static function missingInbound(string $key): self
    {
        return new self('POST', VpnUiClient::ADD, 200, "inbound {$key} not found", self::HINT_INBOUND);
    }

    /**
     * An inbound without an address for one more account, refused before anything is sent: the panel checks that of the
     * one inbound a new client is addressed to, and would put it on the others without a tunnel address, saying nothing.
     */
    public static function fullInbound(string $remark, int $most): self
    {
        return new self('POST', VpnUiClient::ADD, 200, "IP pool full for \"{$remark}\": it can hold at most {$most} account(s)", self::HINT_FULL);
    }

    /**
     * A new client the panel answered a success for and has no account of: it writes the client on the inbound addressed
     * first, and a failure to make the account and put it on its inbounds goes to its log alone. `$deleted`, one taken off
     * again.
     */
    public static function unlisted(bool $deleted): self
    {
        return new self('POST', VpnUiClient::ADD, 200, 'the panel made no account of the new client', $deleted ? self::HINT_UNLISTED : self::HINT_UNLISTED_LEFT);
    }

    /** A renewal of credentials after which the account has its old subscription id still: the panel logs that failure alone. */
    public static function notRenewed(): self
    {
        return new self('POST', VpnUiClient::UPDATE, 200, 'the account kept its old subscription id', self::HINT_NOT_RENEWED);
    }

    /** A change stopped before its next request, the time one call may take being up: that request was not sent. */
    public static function tooSlow(): self
    {
        return new self('POST', VpnUiClient::UPDATE, 200, 'the panel answered too slowly to finish the change', self::HINT_TOO_SLOW);
    }

    /** A client an admin left on no inbound: nothing serves it, and the panel has no way to change it but by hand. */
    public static function parked(): self
    {
        return new self('POST', VpnUiClient::UPDATE, 200, 'the client is on no inbound', self::HINT_PARKED);
    }

    /** A client whose every credential has a slash: the panel's own address for it cannot be written. */
    public static function unaddressed(): self
    {
        return new self('POST', VpnUiClient::UPDATE, 200, 'no credential of the client can be written in a path', self::HINT_UNADDRESSED);
    }

    /**
     * A panel that is not known to be `$floor` or later, by what it says it runs — of that, no more than a version is made
     * of: whatever answers at the address wrote it. The shop does not work with it.
     */
    public static function tooOld(string $version, string $floor): self
    {
        $version = substr((string) preg_replace('/[^A-Za-z0-9.+_-]+/', '', $version), 0, 40);
        $numbered = preg_match('/^v?\d+\.\d+\.\d+/', $version) === 1;
        [$said, $is] = match (true) {
            $version === '' => ['VPN-UI did not say its version', 'این پنل نسخه‌اش را نگفت'],
            $numbered => ["VPN-UI {$version} is older than {$floor}", 'نسخه این پنل ' . Text::isolated($version) . ' است'],
            default => ["VPN-UI {$version} is not known to be {$floor} or later", 'نسخه این پنل (' . Text::isolated($version) . ') شناخته نشد'],
        };

        return new self('GET', VpnUiClient::VERSION, 200, $said, "{$is} و فروشگاه با \u{2068}VPN-UI\u{2069} {$floor} و بالاتر کار می‌کند؛ پنل را به‌روز کنید.", outOfUse: true);
    }
}
