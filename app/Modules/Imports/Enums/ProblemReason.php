<?php

declare(strict_types=1);

namespace App\Modules\Imports\Enums;

/**
 * Why an import did not bring something, for its report. A reason that is the owner's own choice, or nothing to act
 * on, is only counted (counted()); every other is a row of `import_problems` naming the thing, to look into. A note on
 * what did come (noted()) is counted too, but said apart from the problems and never among them.
 */
enum ProblemReason: string
{
    // Counted only.
    case Reseller = 'reseller';
    case PanelSkipped = 'panel_skipped';
    case NotChosen = 'not_chosen';
    case UsedUp = 'used_up';
    case Expired = 'expired';
    case Ended = 'ended';
    /** Brought by an earlier import and deleted from the shop since: the owner's to remove, never brought back. */
    case Removed = 'removed';
    /** A setting the owner has set in the shop already: theirs, never overwritten. */
    case SetAlready = 'set_already';
    /** A customer's rule or cashback rule whose payment method is not in the shop: it did not come (its own row says why), or was deleted since. */
    case MethodGone = 'method_gone';
    /** An allow on a card method the import did not make, or while card payments go to support's private chat: never opened by an import. */
    case AllowWithheld = 'allow_withheld';

    // A note on what came: counted, never a problem (noted()).
    /**
     * A customer made new whose join day the source does not know: joined on the day of the import — what a payment
     * method's account age («حداقل عمر حساب») counts from. Brought all the same.
     */
    case NoJoinDate = 'no_join_date';

    // Each one a row.
    case Unreadable = 'unreadable';
    case NotATelegramAccount = 'not_telegram';
    case NoCustomer = 'no_customer';
    case NotOnPanel = 'not_on_panel';
    case PanelUnreachable = 'panel_unreachable';
    case NoLink = 'no_link';
    case KeptAlready = 'kept_already';
    case ServerNotAdded = 'server_not_added';
    case PlanWithoutServer = 'plan_no_server';
    case AgentsOnlyPlan = 'agents_only_plan';
    case CodeTaken = 'code_taken';
    case ScopeLost = 'scope_lost';
    case MultiUseGift = 'multi_use_gift';
    case ChannelRefused = 'channel_refused';
    case CardInvalid = 'card_invalid';
    /** The card-to-card settings, while the shop has no card method for them. */
    case NoMethod = 'no_method';
    /** A gift code the other bot kept for one customer: the shop's are anyone's who has them. */
    case OneCustomer = 'one_customer';
    /** The shop's own check of it refused it (a plan's form, a code's), in `detail`. */
    case Refused = 'refused';
    /** Writing it failed for a reason the shop did not expect; the app's log has it. */
    case Failed = 'failed';

    /** Only counted, never a row of its own. */
    public function counted(): bool
    {
        return in_array($this, [self::Reseller, self::PanelSkipped, self::NotChosen, self::UsedUp, self::Expired, self::Ended, self::Removed, self::SetAlready, self::MethodGone, self::AllowWithheld], true);
    }

    /** A note on what came, not a problem: only counted, said apart in the report (`problems.notes`), never in its total. */
    public function noted(): bool
    {
        return $this === self::NoJoinDate;
    }

    /** Kept as a number alone (counted(), or a note): no row names the things, so a report has none to list. */
    public function rowless(): bool
    {
        return $this->counted() || $this->noted();
    }

    /** In the owner's words, as the report shows it. */
    public function label(): string
    {
        return match ($this) {
            self::Reseller => 'از ربات‌های نماینده؛ انتخاب نشده بود',
            self::PanelSkipped => 'پنلش منتقل نشد',
            self::NotChosen => 'انتخاب نشده بود',
            self::UsedUp => 'استفاده‌هایش تمام شده بود',
            self::Expired => 'مهلتش گذشته بود',
            self::Ended => 'تمام شده بود',
            self::Removed => 'بعد از انتقال قبلی از فروشگاه حذف شده بود؛ دوباره آورده نشد',
            self::SetAlready => 'در فروشگاه از قبل تنظیم شده بود؛ عوض نشد',
            self::MethodGone => 'روش پرداختش در فروشگاه نیست (نیامد، یا بعد از انتقال حذف شد)',
            self::AllowWithheld => 'لیست سفید فقط روی روش کارت به کارتی می‌آید که خود انتقال ساخته، آن هم وقتی پرداخت‌ها به پیوی پشتیبانی نمی‌رود',
            self::NoJoinDate => 'مشتری بدون تاریخ عضویت در منبع؛ عمر حسابشان (برای «حداقل عمر حساب» روش‌های پرداخت) از روز انتقال شمرده می‌شود',
            self::Unreadable => 'خوانده نشد',
            self::NotATelegramAccount => 'شناسه تلگرام معتبر ندارد',
            self::NoCustomer => 'مشتری‌اش منتقل نشده بود',
            self::NotOnPanel => 'روی پنلش پیدا نشد',
            self::PanelUnreachable => 'پنلش جواب نداد',
            self::NoLink => 'پنل لینک اشتراکی برایش نمی‌دهد',
            self::KeptAlready => 'این سرویس از قبل برای مشتری دیگری در فروشگاه هست',
            self::ServerNotAdded => 'پنلش به‌عنوان سرور اضافه نشد',
            self::PlanWithoutServer => 'هیچ‌کدام از پنل‌هایش منتقل نشد؛ پلن بدون سرور آمد',
            self::AgentsOnlyPlan => 'فقط برای نماینده‌ها بود؛ خاموش آمد',
            self::CodeTaken => 'کدی با همین نام از قبل در فروشگاه هست',
            self::ScopeLost => 'هیچ‌کدام از پلن‌ها، دسته‌ها، پنل‌ها یا نوع سفارش‌هایی که برایشان بود منتقل نشد؛ نیامد',
            self::MultiUseGift => 'کد هدیه چندبارمصرف است و کدهای هدیه اینجا یک‌بارمصرف‌اند',
            self::ChannelRefused => 'کانال اضافه نشد',
            self::CardInvalid => 'شماره کارت معتبر نیست',
            self::NoMethod => 'روش پرداختش منتقل نشد',
            self::OneCustomer => 'فقط برای یک مشتری بود و کدهای هدیه اینجا مال هر کسی است که کد را دارد',
            self::Refused => 'فروشگاه آن را نپذیرفت',
            self::Failed => 'نوشتنش ناموفق بود؛ جزئیات در لاگ برنامه است',
        };
    }
}
