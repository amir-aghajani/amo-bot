<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Wui;

use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Support\PanelSecrets;
use App\Support\Text;

/**
 * W-UI answered and refused the call: `panelMessage` is its `error` sentence; the message names the call, for the log.
 * Its `code` is fixed while the sentence may change, and `field` names the input it is about: the two are what the
 * hints go by (refused()). A name taken is the shop's own finding (taken()): W-UI lets two customers have one name. A
 * 5xx on a write may have come after the write was done (mayHaveBeenDone()) — but for the panel's own word that its
 * database was busy and nothing was changed (BUSY). A panel older than the shop works with leaves the server out of use
 * (tooOld()).
 */
final class WuiApiException extends PanelApiException
{
    /** HTTP 409: what the shop takes for a name taken (ProvisioningService). */
    public const CONFLICT = 409;

    /** The code of a 503 that changed nothing: another change held the panel's database past the wait. */
    private const BUSY = 'database.busy';

    /** How the panel begins its answer about a customer none of whose files is a link (its ErrNoLinks). */
    private const NO_LINKS = 'Nothing on this subscription has a link';

    /**
     * How the panel says that it could not read or write a customer's link: it says so of any error of its database, a
     * customer that is there too — after its new keys were kept as well.
     */
    private const NO_TOKEN = '/^No client \d+\z/';

    /** What a refusal by the rules the owner set on an operator's sales says, whichever field it is about. */
    private const SALE_RULE = 'each sale of yours is held to';

    /** A tunnel gone from the panel, or not one of the operator's, or an inbound that takes no customers. */
    private const TUNNEL_REFUSED = '/^Interface \d+\z|server is not one of yours|was removed on its 3x-ui panel|customers cannot be added to a/i';

    /** The most of a version shown: one is a few numbers, whatever a panel answers for it. */
    private const VERSION_MOST = 40;

    private const HINT_USERS = "ظرفیت «تعداد کاربر» این ادمین یا ریسلر در \u{2068}W-UI\u{2069} پر شده است؛ از مالک پنل بخواهید ظرفیتش را در بخش \u{2068}Admins\u{2069} یا \u{2068}Resellers\u{2069} بیشتر کند.";
    private const HINT_ADDRESSES = "آدرس آزادی روی این تونل \u{2068}W-UI\u{2069} نمانده است؛ در بخش \u{2068}Interfaces\u{2069} پنل، \u{2068}Subnet\u{2069} بزرگ‌تری به آن بدهید یا مشتری‌های بی‌استفاده را حذف کنید.";
    private const HINT_BUSY = "پایگاه داده پنل \u{2068}W-UI\u{2069} همان لحظه مشغول تغییر دیگری بود و چیزی عوض نشد؛ چند ثانیه بعد دوباره امتحان کنید.";
    private const HINT_TUNNEL = "این تونل دیگر روی پنل \u{2068}W-UI\u{2069} نیست، به این ادمین یا ریسلر داده نشده یا مشتری نمی‌گیرد؛ اینباندهای این سرور را دوباره بخوانید و در پلن، تونلی را انتخاب کنید که در پنل هست.";
    private const HINT_SALE_RULE = "قانون فروشی که مالک \u{2068}W-UI\u{2069} برای این ادمین یا ریسلر گذاشته (\u{2068}Sales rules\u{2069}: بیشترین مدت یا بیشترین حجم هر فروش) اجازه این کار را نمی‌دهد؛ آن را در پنل بیشتر کنید یا حجم و مدت پلن را در همان حد بگذارید. با این قانون، پلن با حجم یا زمان نامحدود هم فروخته نمی‌شود.";
    private const HINT_DEVICES = "\u{2068}W-UI\u{2069} برای هر مشتری حداکثر 50 کاربر می‌پذیرد، و ادمین یا ریسلری که ظرفیت کاربر دارد مشتری بدون محدودیت کاربر نمی‌سازد؛ تعداد کاربر پلن را بین 1 تا 50 بگذارید.";
    private const HINT_TWO = "در \u{2068}W-UI\u{2069} دو مشتری با همین نام هست و فروشگاه نمی‌داند کدام مال این سرویس است؛ در بخش \u{2068}Clients\u{2069} پنل نام یکی را عوض کنید.";
    private const HINT_NOT_KEPT = 'پنل حجم، زمان یا تعداد کاربری جز آنچه فرستاده شد نگه داشت؛ شاید مشتری همان لحظه برای اولین بار وصل شده باشد. سرویس را در پنل بررسی کنید و دوباره امتحان کنید.';
    private const HINT_CUT_SHORT = 'پنل مشتری تازه را با حجم، زمان یا تعداد کاربری جز آنچه فرستاده شد ساخت؛ برای همین همان لحظه حذف شد. نسخه پنل را بررسی کنید و دوباره امتحان کنید.';

    private const HINT_BROUGHT_IN = "یکی از فایل‌های این مشتری کاربری است که از یک نود \u{2068}3x-ui\u{2069} یا \u{2068}Pasarguard\u{2069} به \u{2068}W-UI\u{2069} آورده شده و پنل کلید چنین کاربری را عوض نمی‌کند؛ کانفیگ قبلی روی نود کار می‌کرد، برای همین چیزی عوض نشد. کلید او را روی خود نود عوض کنید، یا برای مشتری سرویس تازه‌ای بسازید و این یکی را حذف کنید.";
    private const HINT_TAKEN_BACK = "یکی از فایل‌های این مشتری روی تونلی است که دیگر به این ادمین یا ریسلر داده نشده یا از پنل \u{2068}W-UI\u{2069} حذف شده است، و بدون آن فایل‌ها کامل عوض نمی‌شوند؛ برای همین چیزی عوض نشد. مالک پنل باید آن تونل را در بخش \u{2068}Admins\u{2069} یا \u{2068}Resellers\u{2069}، زیر \u{2068}Access\u{2069} › \u{2068}Servers\u{2069}، دوباره به او بدهد، یا در بخش \u{2068}Clients\u{2069} آن را از تونل‌های این مشتری (\u{2068}Servers this customer can use\u{2069}) بردارد.";
    private const HINT_INBOUND_CLOSED = "یکی از فایل‌های این مشتری روی اینباندی از یک نود \u{2068}3x-ui\u{2069} یا \u{2068}Pasarguard\u{2069} است که روی نود حذف شده یا مشتری نمی‌گیرد، و پنل \u{2068}W-UI\u{2069} فایل تازه‌ای روی آن نمی‌سازد؛ برای همین چیزی عوض نشد. در بخش \u{2068}Clients\u{2069} پنل آن تونل را از تونل‌های این مشتری (\u{2068}Servers this customer can use\u{2069}) بردارید یا تونل دیگری جایش بگذارید و دوباره «تغییر لینک» را بزنید.";
    private const HINT_NOT_YET = "این مشتری از یک نود \u{2068}3x-ui\u{2069} یا \u{2068}Pasarguard\u{2069} به \u{2068}W-UI\u{2069} آورده شده و پنل او را روی نود فقط خاموش می‌کند، نه حذف. در پنل خاموش است، ولی حذفش فقط وقتی انجام می‌شود که نود روشن و در دسترس باشد و خاموش شدن او را گرفته باشد؛ وضعیت نود را در بخش \u{2068}Nodes\u{2069} پنل ببینید و دست‌کم یک دقیقه بعد از در دسترس شدن نود دوباره حذف کنید. اگر همین حالا حذف می‌شد، کانفیگش روی نود بدون محدودیت می‌ماند.";
    private const HINT_NO_CONFIG_YET = "پنل هنوز کانفیگی برای این مشتری ندارد. معمولا تونلش روی یک نود \u{2068}3x-ui\u{2069} یا \u{2068}Pasarguard\u{2069} است و لینک آن تا دور بعدی همگام‌سازی نود (حدود 20 ثانیه، و تا وقتی نود جواب ندهد بیشتر) آماده نمی‌شود؛ برای سروری که چنین تونلی می‌فروشد «تحویل سرویس» را روی لینک اشتراک بگذارید.";
    private const HINT_TOO_SLOW = "پنل \u{2068}W-UI\u{2069} کند جواب داد و تعویض کلیدها نیمه‌کاره ماند: لینک تازه است ولی بعضی فایل‌های قبلی هنوز کار می‌کنند. وقتی پنل روان شد «تغییر لینک» را دوباره بزنید.";

    /** Read before the sentence is masked, as every rule on it is. */
    private readonly bool $noLinks;

    private readonly bool $noToken;

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, string $hint = '', string $code = '', private readonly bool $outOfUse = false)
    {
        $this->noLinks = $httpStatus === 404 && str_starts_with($panelMessage, self::NO_LINKS);
        $this->noToken = $httpStatus === 404 && preg_match(self::NO_TOKEN, $panelMessage) === 1;
        parent::__construct(self::callFailed('W-UI', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint, write: $method !== 'GET' && $code !== self::BUSY);
    }

    /** The panel's refusal of a call, with what to do about it where its code, its field or its sentence says. */
    public static function refused(string $method, string $path, int $httpStatus, string $panelMessage, string $code = '', string $field = ''): self
    {
        return new self($method, $path, $httpStatus, $panelMessage, match (true) {
            $code === 'capacity.insufficient' => self::HINT_USERS,
            $code === 'interface.addressesExhausted' => self::HINT_ADDRESSES,
            $code === self::BUSY => self::HINT_BUSY,
            stripos($panelMessage, self::SALE_RULE) !== false => self::HINT_SALE_RULE,
            preg_match(self::TUNNEL_REFUSED, $panelMessage) === 1 => self::HINT_TUNNEL,
            $field === 'deviceLimit' || stripos($panelMessage, 'device limit must be') !== false => self::HINT_DEVICES,
            default => '',
        }, $code);
    }

    /** A new customer by a name one on the panel has already. */
    public static function taken(string $name): self
    {
        return new self('POST', '/api/clients', self::CONFLICT, "a customer called \"{$name}\" already exists");
    }

    /** Two customers by the one name asked for: neither is guessed to be the shop's. */
    public static function twoByName(): self
    {
        return new self('GET', '/api/clients', 200, 'two customers by the one name asked for', self::HINT_TWO);
    }

    /** A write answered with other limits than were sent; `$deleted`: a new customer, deleted again. */
    public static function notKept(string $method, string $path, bool $deleted = false): self
    {
        return new self($method, $path, 200, 'the customer has other limits than were sent', $deleted ? self::HINT_CUT_SHORT : self::HINT_NOT_KEPT);
    }

    /**
     * A new link asked for a customer with a file brought in from a node, refused before anything is sent: the shop
     * would record a new link while the old config works on, on the node.
     */
    public static function broughtIn(string $name): self
    {
        return new self('POST', '/api/clients/rotate-keys', 422, "\"{$name}\" has a file brought in from a node, whose keys W-UI does not renew", self::HINT_BROUGHT_IN);
    }

    /**
     * A new link asked for a customer with a file on a tunnel this token is not given, refused before anything is sent:
     * what a login there speaks cannot be told, nor a new file be put on it.
     */
    public static function tunnelTakenBack(): self
    {
        return new self('POST', '/api/clients/rotate-keys', 422, 'the customer has a file on a tunnel that is not this token\'s', self::HINT_TAKEN_BACK);
    }

    /** The same, of a node's inbound that is gone from there or takes no customers: no new file can be put on it. */
    public static function inboundClosed(): self
    {
        return new self('POST', '/api/clients/rotate-keys', 422, 'the customer has a file on a node\'s inbound that takes no new ones', self::HINT_INBOUND_CLOSED);
    }

    /** A customer brought in from a node, switched off and not deleted until the node has heard of it. */
    public static function notYetDeleted(string $path): self
    {
        return new self('DELETE', $path, 200, 'a customer brought in from a node is deleted once the node has it switched off', self::HINT_NOT_YET);
    }

    /** The panel's fault as it renders the configs of a customer that has none yet. */
    public static function noConfigYet(self $fault): self
    {
        return new self('GET', '/api/clients/configs', $fault->httpStatus, $fault->panelMessage, self::HINT_NO_CONFIG_YET);
    }

    /** A new link stopped between its steps, the time one call may take being up. */
    public static function tooSlow(): self
    {
        return new self('POST', '/api/clients/rotate-keys', 200, 'the panel answered too slowly to finish the new link', self::HINT_TOO_SLOW);
    }

    /**
     * A panel not known to be `$floor` or later — by the version it tells a caller it let in: an older one, a build
     * without a number, or none. What it answered is shown as a version alone, in this order: the server's secrets
     * masked (one may hold a character no version has), such characters dropped, the secrets masked again (one a
     * dropped character split is whole only now), then cut (never through a secret).
     */
    public static function tooOld(string $version, string $floor): self
    {
        $version = PanelSecrets::hide((string) preg_replace('/[^A-Za-z0-9.+_-]/', '', PanelSecrets::hide($version)));
        $version = mb_substr($version, 0, self::VERSION_MOST);
        $is = $version === '' ? 'این پنل نسخه‌اش را نگفت' : 'نسخه این پنل ' . Text::isolated($version) . ' است';
        $hint = "{$is} و فروشگاه با \u{2068}W-UI\u{2069} {$floor} و بالاتر کار می‌کند؛ پنل را به‌روز کنید.";

        return new self('GET', '/api/meta', 200, $version === '' ? 'W-UI did not say its version' : "W-UI {$version} is not known to be {$floor} or later", $hint, outOfUse: true);
    }

    /** Whether the panel says that none of the customer's files is a link: a customer without configs, no failure. */
    public function saysNoLinks(): bool
    {
        return $this->noLinks;
    }

    /**
     * Whether the panel says it has no customer whose link it was to read or write (NO_TOKEN): no word that it is gone.
     */
    public function saysNoToken(): bool
    {
        return $this->noToken;
    }

    /** Another operator's customer is not found, never forbidden; and its name is free to this one. */
    public function hidesAnothersClient(): bool
    {
        return false;
    }

    /** A panel too old refuses every call there is. */
    public function unavailable(): bool
    {
        return $this->outOfUse;
    }
}
