<?php

declare(strict_types=1);

namespace App\Modules\Metering;

/**
 * What every other feature does with a service the wallet pays as it is used («پرداخت به ازای مصرف»: Subscription::
 * isMetered()), its refusals in one place, in its customer's and support's words.
 *
 * Refused for a metered service, at every door: a renewal (it has no term to renew — nor a plan to change to, nor a
 * package to build), «تمدید خودکار», extra traffic, time or devices, support's days and traffic, a prorated refund on its
 * delete (no period to take a share of), handing it to another customer, leaving its client on its panel at a delete (its
 * last usage must be read), and the refund of a month's usage order (the wallet paid it as it was used). A plan the wallet
 * pays as used (Plan::isUsage()) is no gift code's or prize's plan, and no service brought from another bot or claimed by
 * its link is put on one. A mass gift passes metered services by, counting none. What works as for any service: its link
 * and configs, «آموزش», its client name, a new link, its device limit, support's switch, a move, a manual order of its
 * plan, the refund of its purchase (deleting it) — and its customer's own delete (SubscriptionActions::deleteOwn()).
 *
 * A service switched off for its balance (`meter_off_at`) is not running (Subscription::runs()): its panel may give a
 * switched-off client's notice configs in place of its own.
 */
final class MeteredGates
{
    /** Renewal: the bot, the website, the mini app and «تمدید خودکار» ask CustomerRenewal and AutoRenewal, which refuse it. */
    public const RENEWAL = 'سرویس «پرداخت به ازای مصرف» تمدید نمی‌شود؛ تا وقتی کیف پول موجودی دارد کار می‌کند.';
    public const AUTO_RENEW = 'سرویس «پرداخت به ازای مصرف» تمدید خودکار ندارد؛ هزینه مصرفش از کیف پول برداشته می‌شود.';

    /** Extra traffic, time or devices (CustomerExtras), and support's days and traffic (SubscriptionActions::extend()). */
    public const EXTRAS = 'سرویس «پرداخت به ازای مصرف» حجم، زمان یا کاربر اضافه نمی‌گیرد؛ هزینه هر گیگابایت مصرفش از کیف پول برداشته می‌شود.';
    public const EXTEND = 'سرویس «پرداخت به ازای مصرف» سقف حجم و تاریخ پایان ندارد؛ زمان و حجم به آن اضافه نمی‌شود.';

    /**
     * Why its delete gives nothing back (RefundReason::Metered's clause — the bot adds what follows), and the refusal of an
     * amount sent with it.
     */
    public const NO_PERIOD = 'سرویس «پرداخت به ازای مصرف» دوره‌ای ندارد که سهم باقی‌مانده‌اش حساب شود';
    public const PRORATED_REFUND = self::NO_PERIOD . '؛ با حذفش چیزی به کیف پول برنمی‌گردد.';

    /** The refund of a month's usage order (OrderType::Usage): its money was the wallet's charges as the services were used. */
    public const USAGE_REFUND = 'این سفارش هزینه مصرف سرویس‌های «پرداخت به ازای مصرف» است که از کیف پول برداشته شده؛ بازپرداخت نمی‌شود. برای برگرداندن مبلغی، آن را دستی به کیف پول مشتری اضافه کنید.';

    public const TRANSFER = 'سرویس «پرداخت به ازای مصرف» به حساب دیگری منتقل نمی‌شود.';

    /** A gift code's, a wheel slice's, the draw's or the referral program's plan. */
    public const PRIZE_PLAN = 'پلن «پرداخت به ازای مصرف» هدیه یا جایزه داده نمی‌شود؛ یک پلن زمانی انتخاب کنید.';

    /** A delete that leaves its client on its panel: what it used last would never be read, nor charged. */
    public const LEAVE_ON_PANEL = 'کلاینت سرویس «پرداخت به ازای مصرف» روی پنل نمی‌ماند: مصرف آخرش باید از پنل خوانده و حساب شود؛ وقتی پنل جواب داد دوباره امتحان کنید.';

    /**
     * A delete whose panel did not answer as its last usage was read: the service stays, and goes on being metered — in
     * support's words, and in its customer's (their own delete, SubscriptionActions::deleteOwn()).
     */
    public const PANEL_DOWN = 'پنل الان در دسترس نیست؛ کمی بعد دوباره امتحان کنید.';
    public const PANEL_DOWN_CUSTOMER = 'سرور الان جواب نمی‌دهد؛ کمی بعد دوباره امتحان کنید. سرویس سر جایش است و هزینه مصرفش مثل قبل برداشته می‌شود.';

    /** Their own delete sent to its panel, which gave no answer: nobody can say whether its client is gone. */
    public const DELETE_UNSURE_CUSTOMER = 'سرور جواب نداد و معلوم نیست سرویس حذف شده باشد؛ چند دقیقه دیگر نگاه کنید و اگر هنوز در سرویس‌هایتان بود، دوباره حذفش کنید.';

    /**
     * Its client sent by its link to be added back once its panel had lost it (ServiceClaims): never made again as a free
     * service without a plan nor limit — support decides.
     */
    public const CLAIM_METERED = 'این سرویس «پرداخت به ازای مصرف» بوده است و با لینک دوباره اضافه نمی‌شود؛ برای برگرداندنش به پشتیبانی پیام بدهید.';

    /** Its customer's own delete («🗑 حذف سرویس»): of any other service, and while an order of it is not finished with. */
    public const NOT_DELETABLE = 'فقط سرویس «پرداخت به ازای مصرف» را خودتان حذف می‌کنید؛ برای حذف این سرویس به پشتیبانی پیام بدهید.';
    public const DELETE_OPEN_ORDER = 'سفارشی از این سرویس هنوز تمام نشده است؛ بعد از تحویل یا لغو آن دوباره امتحان کنید، یا به پشتیبانی پیام بدهید.';
}
