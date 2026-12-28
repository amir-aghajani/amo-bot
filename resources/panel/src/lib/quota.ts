/*
 * A server whose panel holds a client to no traffic limit (`no_quota`: Capabilities::$quota false on the PHP side): it
 * counts what a service uses and cuts no one off, so only services of unlimited traffic are sold, renewed or moved there.
 * The panels say so where the server would refuse a limit, in the server's own words.
 */
import type { PlanOptionServer } from '@/lib/api-types'

/**
 * Whether a server — its `capabilities`, or a server of the plan form's choices — says its panel holds no traffic limit;
 * said only when so.
 */
export function noQuota(of: Pick<PlanOptionServer, 'no_quota'>): boolean {
  return of.no_quota === true
}

/** Why a plan with a traffic limit is not sold on such a server (ServerSelector::NO_QUOTA). */
export const NO_QUOTA_PLAN = 'پنل این سرور حجم را محدود نمی‌کند و فقط پلن حجم نامحدود روی آن فروخته می‌شود؛ برای این پلن سرور دیگری انتخاب کنید.'

/** Why a service with a traffic limit is not moved onto one (ServerSelector::NO_QUOTA_MOVE). */
export const NO_QUOTA_MOVE = 'پنل این سرور حجم را محدود نمی‌کند؛ سرویس حجم‌دار به آن منتقل نمی‌شود.'

/** Why no service is built on one (CustomServices::NO_QUOTA). */
export const NO_QUOTA_BUILT = 'پنل این سرور حجم را محدود نمی‌کند؛ سرویس دلخواه روی آن ساخته نمی‌شود.'

/** Why its services are given no traffic (SubscriptionActions::NO_QUOTA_TRAFFIC). */
export const NO_QUOTA_TRAFFIC = 'پنل این سرور حجم را محدود نمی‌کند؛ حجم به سرویس‌هایش اضافه نمی‌شود.'

/** Why it gives no free test (TestServers::NO_QUOTA). */
export const NO_QUOTA_TEST = 'پنل این سرور حجم را محدود نمی‌کند؛ اکانت تست همیشه حجم محدود دارد، پس روی آن ساخته نمی‌شود.'
