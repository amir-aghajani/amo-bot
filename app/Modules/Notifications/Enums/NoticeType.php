<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Enums;

/**
 * The kind of a notice (`notifications.type`), one per CustomerNotifier notice: what the website files it under, and
 * its email's subject line (subject()). The notice's text comes from the bot texts, never from here.
 */
enum NoticeType: string
{
    /** A payment was approved: the service delivered, the wallet charged, the traffic added — or the delivery failed and support finishes it. */
    case PaymentSettled = 'payment_settled';

    /** An online payment came in after its order had closed: its money went to the wallet. */
    case PaymentCredited = 'payment_credited';

    /** An online payment is held for support by the shop's own ask, its order open or closed: said once, to a customer who was not there to read it. */
    case PaymentHeld = 'payment_held';

    /** Support refused the receipt, with their reason. */
    case PaymentRejected = 'payment_rejected';

    /** Support cancelled the order, with their note. */
    case OrderCancelled = 'order_cancelled';

    /** A payment came back to the wallet. */
    case PaymentRefunded = 'payment_refunded';

    /** A wallet top-up was given back, its amount taken out of the wallet again. */
    case TopUpRefunded = 'topup_refunded';

    /** «انتقال موجودی»: they sent money from their wallet to another customer. */
    case WalletSent = 'wallet_sent';

    /** «انتقال موجودی»: another customer sent money to their wallet. */
    case WalletReceived = 'wallet_received';

    /** Support reminded them of a card payment they never finished. */
    case PaymentReminder = 'payment_reminder';

    /** Support switched a service off. */
    case ServiceDisabled = 'service_disabled';

    /** Support switched a service back on. */
    case ServiceEnabled = 'service_enabled';

    /** A service was frozen with its server: off for a while, its time and traffic kept. */
    case ServiceFrozen = 'service_frozen';

    /** A service frozen with its server runs again. */
    case ServiceUnfrozen = 'service_unfrozen';

    /** Support deleted a service that was running. */
    case ServiceDeleted = 'service_deleted';

    /** A service moved to another server: its new link. */
    case ServiceMoved = 'service_moved';

    /** Support handed a service of theirs to another customer. */
    case ServiceTransferred = 'service_transferred';

    /** A service was handed to them: by its previous owner, or by support. */
    case ServiceReceived = 'service_received';

    /** A service got days or traffic: a grant's share, or support's extension. */
    case ServiceGranted = 'service_granted';

    /** «یادآوری»: a service ends soon. */
    case ExpiryReminder = 'expiry_reminder';

    /** «یادآوری»: most of a service's traffic is used. */
    case TrafficReminder = 'traffic_reminder';

    /** «پرداخت به ازای مصرف»: the wallet covers little more of a metered service's usage. */
    case UsageLow = 'usage_low';

    /** «پرداخت به ازای مصرف»: a metered service was switched off: the wallet ran out, or (an agent's shop) for a while. */
    case UsageOff = 'usage_off';

    /** «پرداخت به ازای مصرف»: a metered service switched off is on again. */
    case UsageOn = 'usage_on';

    /** «پرداخت به ازای مصرف»: a metered service switched off for the wallet longer than the shop keeps one was deleted. */
    case UsageDeleted = 'usage_deleted';

    /** «تمدید خودکار» renewed a service from the wallet. */
    case AutoRenewed = 'auto_renewed';

    /** «تمدید خودکار» found the wallet short of the renewal's price. */
    case AutoRenewShort = 'auto_renew_short';

    /** A renewal was paid but not delivered: support finishes it. */
    case RenewalFailed = 'renewal_failed';

    /** Their invite link brought a newcomer. */
    case ReferralJoined = 'referral_joined';

    /** A referral's payment earned them a commission. */
    case ReferralCommission = 'referral_commission';

    /** A referral's wallet top-up was refunded: the commission it had earned them came back out of their wallet. */
    case ReferralCommissionTakenBack = 'referral_commission_back';

    /** «هدیه شروع»: a referral brought them a start gift — the referrer for the newcomer, the newcomer for joining by a link. */
    case ReferralStartGift = 'referral_start_gift';

    /** «جایزه دعوت»: enough of their referrals bought — a plan's service given to them free. */
    case ReferralReward = 'referral_reward';

    /** Their request to become an agent was approved. */
    case AgencyApproved = 'agency_approved';

    /** Their request to become an agent was rejected. */
    case AgencyRejected = 'agency_rejected';

    /** Their level or credit as an agent changed. */
    case AgencyChanged = 'agency_changed';

    /** Their agency ended. */
    case AgencyRevoked = 'agency_revoked';

    /** Their bot could not deliver an order: its traffic does not cover it. */
    case AgencyTrafficShort = 'agency_traffic_short';

    /** Their agency ends in a few days, and their bot's selling with it. */
    case AgencyExpiring = 'agency_expiring';

    /** A month nears its end with their traffic bought below their monthly minimum. */
    case AgencyMinimumShort = 'agency_minimum_short';

    /** Their bot's selling was suspended: their agency's end passed, a month below the minimum, or by the owner. */
    case AgencySuspended = 'agency_suspended';

    /** Their bot sells again. */
    case AgencyResumed = 'agency_resumed';

    /** Their request for their agency's end to be moved on was approved, with the new end. */
    case AgencyRenewed = 'agency_renewed';

    /** Their request for their agency's end to be moved on was rejected. */
    case AgencyRenewalRejected = 'agency_renewal_rejected';

    /** The two-factor sign-in of their account on the website was turned off — by support, or by them. */
    case TwoFactorDisabled = 'two_factor_disabled';

    /** A way into their account on the website was added: a Telegram account, a Google account, an email. */
    case WayInAdded = 'way_in_added';

    /** A way into their account on the website was taken away. */
    case WayInRemoved = 'way_in_removed';

    /** Their account's password on the website was set or changed. */
    case PasswordChanged = 'password_changed';

    /** They turned the two-factor sign-in of their account on the website on. */
    case TwoFactorEnabled = 'two_factor_enabled';

    /** Another account of theirs in the shop and this one were made one. */
    case AccountMerged = 'account_merged';

    /** The second step of their password sign-in was failed so often that it waits a while. */
    case SecondStepLocked = 'second_step_locked';

    /** The codes emailed to their account's address were failed so often that no new one goes to it for a while. */
    case EmailCodesFailed = 'email_codes_failed';

    /** Support answered their ticket. */
    case TicketAnswered = 'ticket_answered';

    /** Support closed their ticket. */
    case TicketClosed = 'ticket_closed';

    /** A delivered order moved them up to a higher loyalty tier. */
    case LoyaltyTierUp = 'loyalty_tier_up';

    /** A delivered order earned them cashback in their wallet. */
    case CashbackEarned = 'cashback_earned';

    /** «هدیه همراه خرید»: wallet credit or a discount code their order came with, given after its own message. */
    case PurchaseGifts = 'purchase_gifts';

    /** They won the shop's nightly draw among its buyers, and were given its prize. */
    case LotteryWon = 'lottery_won';

    /** Toman or a free service they won on the wheel, given later: the shop stopped half-way through their spin. */
    case WheelWon = 'wheel_won';

    /** A prize of the wheel or the draw whose server gave no answer, or that was cut short, turned out not to be given. */
    case PrizeNotAdded = 'prize_not_added';

    /** Support wrote to them by hand, from the panel, the website's admin side or the report group's card. */
    case SupportMessage = 'support_message';

    /** An email's subject line for the notice, also the heading over its text. */
    public function subject(): string
    {
        return match ($this) {
            self::PaymentSettled => 'پرداخت شما تایید شد',
            self::PaymentCredited => 'مبلغ پرداخت شما به کیف پولتان اضافه شد',
            self::PaymentHeld => 'پرداخت شما به بررسی پشتیبانی رسید',
            self::PaymentRejected => 'رسید پرداخت شما تایید نشد',
            self::OrderCancelled => 'سفارش شما لغو شد',
            // Of a free order too, whose refund gives no money back.
            self::PaymentRefunded => 'سفارش شما برگشت داده شد',
            self::TopUpRefunded => 'پرداخت شارژ کیف پول شما برگشت داده شد',
            self::WalletSent => 'مبلغی از کیف پول شما به مشتری دیگری منتقل شد',
            self::WalletReceived => 'مبلغی به کیف پول شما منتقل شد',
            self::PaymentReminder => 'پرداخت سفارش شما هنوز کامل نشده است',
            self::ServiceDisabled => 'سرویس شما غیرفعال شد',
            self::ServiceEnabled => 'سرویس شما دوباره فعال شد',
            self::ServiceFrozen => 'سرویس شما فعلا متوقف شد',
            self::ServiceUnfrozen => 'سرویس شما دوباره راه افتاد',
            self::ServiceDeleted => 'سرویس شما حذف شد',
            self::ServiceMoved => 'سرویس شما به سرور دیگری منتقل شد',
            self::ServiceTransferred => 'سرویس شما به حساب دیگری منتقل شد',
            self::ServiceReceived => 'سرویسی به حساب شما منتقل شد',
            self::ServiceGranted => 'زمان یا حجم به سرویس شما اضافه شد',
            self::ExpiryReminder => 'سرویس شما رو به پایان است',
            self::TrafficReminder => 'حجم سرویس شما رو به پایان است',
            self::UsageLow => 'موجودی کیف پول شما برای مصرف سرویس رو به پایان است',
            self::UsageOff => 'سرویس پرداخت به ازای مصرف شما خاموش شد',
            self::UsageOn => 'سرویس شما دوباره روشن شد',
            self::UsageDeleted => 'سرویس خاموش شما حذف شد',
            self::AutoRenewed => 'سرویس شما خودکار تمدید شد',
            self::AutoRenewShort => 'موجودی کیف پول برای تمدید خودکار کافی نیست',
            self::RenewalFailed => 'تمدید سرویس شما روی سرور انجام نشد',
            self::ReferralJoined => 'زیرمجموعه جدید با لینک دعوت شما',
            self::ReferralCommission => 'پورسانت زیرمجموعه به کیف پول شما اضافه شد',
            self::ReferralCommissionTakenBack => 'پورسانت زیرمجموعه از کیف پول شما برداشته شد',
            self::ReferralStartGift => 'هدیه شروع به کیف پول شما اضافه شد',
            self::ReferralReward => 'جایزه دعوت: یک سرویس رایگان برای شما',
            self::AgencyApproved => 'درخواست نمایندگی شما تایید شد',
            self::AgencyRejected => 'درخواست نمایندگی شما تایید نشد',
            self::AgencyChanged => 'نمایندگی شما به‌روز شد',
            self::AgencyRevoked => 'نمایندگی شما لغو شد',
            self::AgencyTrafficShort => 'حجم ربات شما برای تحویل سفارش کافی نیست',
            self::AgencyExpiring => 'نمایندگی شما به‌زودی به پایان می‌رسد',
            self::AgencyMinimumShort => 'خرید حجم این ماه شما هنوز به کف خرید ماهانه نرسیده است',
            self::AgencySuspended => 'فروش ربات شما متوقف شد',
            self::AgencyResumed => 'فروش ربات شما دوباره باز شد',
            self::AgencyRenewed => 'نمایندگی شما تمدید شد',
            self::AgencyRenewalRejected => 'درخواست تمدید نمایندگی شما تایید نشد',
            self::TwoFactorDisabled => 'ورود دو مرحله‌ای حساب شما خاموش شد',
            self::WayInAdded => 'روش ورود تازه‌ای به حساب شما اضافه شد',
            self::WayInRemoved => 'یکی از روش‌های ورود حساب شما برداشته شد',
            self::PasswordChanged => 'رمز عبور حساب شما عوض شد',
            self::TwoFactorEnabled => 'ورود دو مرحله‌ای حساب شما روشن شد',
            self::AccountMerged => 'حساب دیگری با حساب شما یکی شد',
            self::SecondStepLocked => 'کد ورود دو مرحله‌ای حساب شما چند بار اشتباه وارد شد',
            self::EmailCodesFailed => 'کد ایمیل حساب شما چند بار اشتباه وارد شد',
            self::TicketAnswered => 'پاسخ پشتیبانی به تیکت شما',
            self::TicketClosed => 'تیکت پشتیبانی شما بسته شد',
            self::LoyaltyTierUp => 'سطح وفاداری شما بالاتر رفت',
            self::CashbackEarned => 'کش‌بک به کیف پول شما اضافه شد',
            self::PurchaseGifts => 'هدیه سفارش شما رسید',
            self::LotteryWon => 'شما برنده قرعه‌کشی شبانه شدید',
            self::WheelWon => 'جایزه گردونه شانس شما رسید',
            self::PrizeNotAdded => 'جایزه شما داده نشد',
            self::SupportMessage => 'پیامی از طرف پشتیبانی',
        };
    }
}
