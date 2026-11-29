import type { MethodRule, PaymentMethodRow, UserPaymentMethod } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import type { Status } from '@/lib/statuses'

/*
 * Who may pay with a method («دسترسی»), in the panels' words: its age rule, its allow list («لیست سفید») and its block
 * list («لیست سیاه») — the method's dialog, its row in the list, and a customer's page say them the same way.
 */

/** The longest note on a rule (`PaymentMethodUserCreateRequest.note`). */
export const RULE_NOTE_MAX = 255

/** Each list: its name, what being on it means, and how its note is asked. */
export const RULE_LISTS: Record<MethodRule, { title: string; about: string; empty: string; placeholder: string }> = {
  allow: {
    title: 'لیست سفید',
    about: 'این مشتری‌ها روش را حتی وقتی خاموش است یا حسابشان جوان‌تر از حداقل عمر است می‌بینند؛ کمترین و بیشترین مبلغ روش و جای خالی کارت‌ها همچنان شرط است.',
    empty: 'هنوز مشتری‌ای در لیست سفید نیست.',
    placeholder: 'اختیاری؛ مثلا: مشتری قدیمی و تاییدشده',
  },
  block: {
    title: 'لیست سیاه',
    about: 'این مشتری‌ها هیچ‌وقت این روش را نمی‌بینند، رسیدشان برای پرداخت باز این روش پذیرفته نمی‌شود و هیچ رسید یا واریزی از آن‌ها خودکار تایید نمی‌شود؛ مثلا بعد از رسید جعلی.',
    empty: 'هنوز مشتری‌ای در لیست سیاه نیست.',
    placeholder: 'اختیاری؛ مثلا: رسید جعلی',
  },
}

/** «فقط برای حساب‌های بالای ۳۰ روز»: a method's age rule; null without one. */
function ageRule(days: number | null): string | null {
  return days !== null && days > 0 ? `فقط برای حساب‌های بالای ${formatNumber(days)} روز` : null
}

/** A method switched off that its allow list still sees: «خاموش · برای ۳ مشتری لیست سفید روشن»; null otherwise. */
export function offButAllowed(method: Pick<PaymentMethodRow, 'enabled' | 'counts'>): string | null {
  return !method.enabled && method.counts.allowed > 0 ? `خاموش · برای ${formatNumber(method.counts.allowed)} مشتری لیست سفید روشن` : null
}

/**
 * A method's rules on one line, under its name in the list: its age rule and how many are on each list — those on the
 * allow list of a method switched off are said apart (offButAllowed). Null for none.
 */
export function accessLine(method: Pick<PaymentMethodRow, 'enabled' | 'min_account_days' | 'counts'>): string | null {
  const parts = [
    ageRule(method.min_account_days),
    method.counts.allowed > 0 && method.enabled ? `${formatNumber(method.counts.allowed)} در لیست سفید` : null,
    method.counts.blocked > 0 ? `${formatNumber(method.counts.blocked)} در لیست سیاه` : null,
  ].filter((part) => part !== null)

  return parts.length > 0 ? parts.join(' · ') : null
}

/**
 * Why a method is or is not offered to one customer now (`UserPaymentMethod.state`), as a status — «مجاز» with what the
 * allow list lets them past, as the bot's card says it: «مجاز · با این‌که روش خاموش است», «مجاز · با این‌که حسابش
 * جوان‌تر از ۳۰ روز است» (`accountDays`: their account's age, `UserPaymentMethodsResponse.account_days`; null when unknown,
 * which counts as old enough).
 */
export function methodState(method: Pick<UserPaymentMethod, 'state' | 'enabled' | 'min_account_days'>, accountDays: number | null): Status {
  const asks = method.min_account_days ?? 0
  switch (method.state) {
    case 'on':
      return { label: 'روشن', tone: 'success' }
    case 'off':
      return { label: 'خاموش', tone: 'neutral' }
    case 'young':
      return { label: `حساب جوان‌تر از ${formatNumber(asks)} روز`, tone: 'warning' }
    case 'blocked':
      return { label: 'مسدود', tone: 'danger' }
    case 'allowed':
      return {
        label: !method.enabled ? 'مجاز · با این‌که روش خاموش است' : accountDays !== null && asks > accountDays ? `مجاز · با این‌که حسابش جوان‌تر از ${formatNumber(asks)} روز است` : 'مجاز',
        tone: 'info',
      }
  }
}
