import { formatPrice, NO_PRICE, priceNumber } from '@/apps/app/lib/prices'
import type { Tone } from '@/apps/app/ui/visuals'
import type { StorePlan, StoreServiceMeter, StoreSubscription, StoreWalletResponse } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { formatBytes } from '@/lib/format'
import { priceUnit, type PriceStyleData } from '@/lib/prices'
import { METER_STATE as PANEL_METER_STATE } from '@/lib/subscriptions'

/*
 * «پرداخت به ازای مصرف» in the mini app: a plan whose service the wallet pays per GB as it is used (`billing` `usage`) and
 * a service so paid (`metered`, its `meter`) — the kind's words, a plan's price per GB and what its buyer is told, the
 * catalogue's term chips, the meter's state and figures, what its page warns of, and the words of deleting one. Pure:
 * the screens draw them.
 */

/** The kind's name; `USAGE_SHORT` where room is tight (a chip, a badge). */
export const USAGE = 'پرداخت به ازای مصرف'
export const USAGE_SHORT = 'مصرفی'

/** Whether a plan is paid per GB as its service uses it, its price a one-time creation fee. */
export function isUsagePlan(plan: Pick<StorePlan, 'billing'>): boolean {
  return plan.billing === 'usage'
}

/**
 * What an order of the plan says of its price per GB: a usage plan's, as the screen showed it — the shop sells none to a
 * client that does not name it, and refuses another than it is now —, nothing for a plan by the term.
 */
export function shownGbPrice(plan: Pick<StorePlan, 'billing' | 'gb_price'>): { expected_gb_price?: string } {
  return isUsagePlan(plan) && plan.gb_price !== null ? { expected_gb_price: plan.gb_price } : {}
}

/** A usage plan's price per GB as a card says it: «۵٬۰۰۰ تومان»; «—» while it has none. */
export function gbPriceWords(gbPrice: string | null, style: PriceStyleData): string {
  return gbPrice === null ? NO_PRICE : formatPrice(gbPrice, style)
}

/**
 * What a buyer of a usage plan is told before they buy, a line each: what the wallet pays, when the service goes off and
 * on, what a debt does, and that it is never renewed and theirs to delete.
 */
export const USAGE_LINES: readonly string[] = [
  'حجم و زمان سرویس محدود نیست؛ هزینه هر گیگابایتی که مصرف می‌کنید از کیف پول برداشته می‌شود.',
  'وقتی موجودی کیف پول تمام شود، سرویس خاموش می‌شود و بعد از شارژ کیف پول، خودکار دوباره روشن می‌شود.',
  'مصرف بین دو بار خواندن از سرور ممکن است کیف پول را کمی منفی کند؛ این بدهی از شارژ بعدی کم می‌شود. تا وقتی کیف پول بدهی دارد، سرویس مصرفی تازه خریده نمی‌شود.',
  'این سرویس تمدید نمی‌شود و هر وقت بخواهید خودتان حذفش می‌کنید.',
]

/** Why a usage plan is not bought now: the wallet is in debt — the shop refuses it as WalletInDebtException says. */
export const IN_DEBT = 'کیف پول شما بدهی دارد؛ اول کیف پول را شارژ کنید تا بدهی صاف شود، بعد سرویس «پرداخت به ازای مصرف» تازه بخرید.'

/** The shop's refusal of a usage plan while another usage service of the customer's is off for their wallet, as UsageServiceOffException says it. */
export const SERVICE_OFF = 'یکی از سرویس‌های «پرداخت به ازای مصرف» شما به‌خاطر موجودی کیف پول خاموش است؛ اول کیف پول را شارژ کنید تا روشن شود، بعد سرویس تازه بخرید.'

/**
 * The first of the customer's services, newest first as `GET /subscriptions` lists them, that is off for their wallet —
 * the one the shop refuses another usage plan for (OrderService::usageOffForWallet()); null for none.
 */
export function offForWallet<S extends Pick<StoreSubscription, 'meter'>>(services: readonly S[]): S | null {
  return services.find((service) => service.meter?.state === 'off_for_balance') ?? null
}

/**
 * What keeps a usage plan from being bought, said before the order with the service's name and what switches it on — as
 * the bot says it (BotText::PlanUsageServiceOff).
 */
export function serviceOffWords(title: string, resumeAmount: string | null, style: PriceStyleData): string {
  const on = resumeAmount === null ? 'با شارژ کیف پول' : `با شارژ دست‌کم ${formatPrice(resumeAmount, style)}`

  return `سرویس ${isolate(title)} شما به‌خاطر موجودی کیف پول خاموش است؛ ${on} خودکار روشن می‌شود. بعد از شارژ، سرویس تازه بخرید.`
}

/**
 * What the wallet does to buying a usage plan, by what it can pay now (an agent's credit counted, as the shop counts
 * it) and the customer's services: `debt` — below zero — and `service_off` — one of theirs is off for the wallet
 * (offForWallet()): the shop refuses it (OrderService::openPurchase(), in this order) —, `off` — the wallet is at the
 * line the shop stops usage services at (`usage_starts_off`): the service is made switched off —, or null.
 */
export function usageBuying(
  { spendable, usage_starts_off }: Pick<StoreWalletResponse, 'spendable' | 'usage_starts_off'>,
  services: readonly Pick<StoreSubscription, 'meter'>[] = [],
): 'debt' | 'service_off' | 'off' | null {
  if (Number(spendable) < 0) return 'debt'
  if (offForWallet(services) !== null) return 'service_off'
  return usage_starts_off ? 'off' : null
}

/** What a usage plan's buyer is told when the wallet does not pay for one now: the service is made switched off. */
export const STARTS_OFF = 'موجودی کیف پول شما الان برای این سرویس کافی نیست؛ سرویس خاموش ساخته می‌شود و بعد از شارژ کیف پول، خودکار روشن می‌شود.'

/** What the purchase of one made so says once it is delivered. */
export const STARTS_OFF_DELIVERED = 'سرویس تا شارژ کیف پول خاموش است و بعد از شارژ، خودکار روشن می‌شود.'

/** The catalogue's key of a plan's term chip: its hours, or `usage` for a usage plan (it has no term). */
export function termKey(plan: Pick<StorePlan, 'billing' | 'duration_hours'>): string {
  return isUsagePlan(plan) ? 'usage' : String(plan.duration_hours)
}

/** The plans' term keys, each once: shortest first, a term that never ends after them, usage plans last. */
export function termKeys(plans: readonly Pick<StorePlan, 'billing' | 'duration_hours'>[]): string[] {
  const hours = [...new Set(plans.filter((plan) => !isUsagePlan(plan)).map((plan) => plan.duration_hours))]
  hours.sort((a, b) => (a === 0 ? 1 : b === 0 ? -1 : a - b))
  const keys = hours.map(String)

  return plans.some(isUsagePlan) ? [...keys, 'usage'] : keys
}

type MeterState = StoreServiceMeter['state']

/** A metered service's state as its badge says it — the panels' words, in this app's tones. */
export const METER_STATE: Readonly<Record<MeterState, { label: string; tone: Tone }>> = {
  running: { label: PANEL_METER_STATE.running.label, tone: 'success' },
  off_for_balance: { label: PANEL_METER_STATE.off_for_balance.label, tone: 'danger' },
  paused: { label: PANEL_METER_STATE.paused.label, tone: 'warning' },
  disabled: { label: PANEL_METER_STATE.disabled.label, tone: 'danger' },
  frozen: { label: PANEL_METER_STATE.frozen.label, tone: 'accent' },
}

/** A figure in place of a ring: its number, its unit under it and its label — «۲٫۵» «گیگابایت» «مصرف تا الان». */
export interface MeterFigure {
  figure: string
  measure: string
  caption: string
}

/** A quantity in words split for a figure: «۲٫۵ گیگابایت» → «۲٫۵» and «گیگابایت». */
export function split(words: string): [string, string] {
  const at = words.indexOf(' ')

  return at === -1 ? [words, ''] : [words.slice(0, at), words.slice(at + 1)]
}

/** A metered service's two figures in place of its rings: what it used, and what it cost — «مصرف تا الان», «هزینه تا الان». */
export function meterFigures(meter: Pick<StoreServiceMeter, 'used_bytes' | 'spent'>, style: PriceStyleData): { used: MeterFigure; spent: MeterFigure } {
  const [figure, measure] = split(formatBytes(meter.used_bytes))
  const spent = priceNumber(meter.spent, style)

  return {
    used: { figure, measure, caption: 'مصرف تا الان' },
    spent: { figure: spent, measure: spent === NO_PRICE ? '' : priceUnit(style), caption: 'هزینه تا الان' },
  }
}

/** What a service off for a while by itself says: it comes back by itself, and when to ask support. */
export const PAUSED_WORDS = 'این سرویس موقتا خاموش است و خودکار دوباره روشن می‌شود؛ لازم نیست کیف پول را شارژ کنید. اگر طولانی شد، به پشتیبانی پیام بدهید.'

/**
 * What a metered service's page warns of, by its meter: switched off for the wallet — and the least top-up that switches
 * it on (`resume_amount`, in the shop's style) —, off for a while by itself (said calmly: nothing for them to do), or —
 * running — a wallet that pays for less than the shop warns at (`low`: its «یادآوری کم شدن موجودی»); null otherwise. A
 * service support switched off, or frozen with its server (frozenWords()), says so in its own words.
 */
export function meterNotice(meter: StoreServiceMeter, style: PriceStyleData): { tone: 'danger' | 'warning' | 'info'; text: string } | null {
  switch (meter.state) {
    case 'off_for_balance':
      return {
        tone: 'danger',
        text:
          meter.resume_amount === null
            ? 'این سرویس به‌خاطر تمام شدن موجودی کیف پول خاموش شده است؛ کیف پول را شارژ کنید تا خودکار دوباره روشن شود.'
            : `این سرویس به‌خاطر تمام شدن موجودی کیف پول خاموش شده است؛ با شارژ دست‌کم ${formatPrice(meter.resume_amount, style)} خودکار روشن می‌شود.`,
      }
    case 'paused':
      return { tone: 'info', text: PAUSED_WORDS }
    case 'running':
      if (!meter.low) return null
      return {
        tone: 'warning',
        text:
          meter.covered_bytes > 0
            ? `موجودی کیف پول فقط حدود ${formatBytes(meter.covered_bytes)} دیگر از مصرف را پرداخت می‌کند؛ برای خاموش نشدن سرویس، کیف پول را شارژ کنید.`
            : 'موجودی کیف پول تقریبا تمام شده است؛ برای خاموش نشدن سرویس، کیف پول را شارژ کنید.',
      }
    case 'disabled':
    case 'frozen':
      return null
  }
}

/** Whether a metered service frozen with its server waits for a top-up too: its server running again is not enough for it. */
function frozenUnpaid(meter: StoreServiceMeter): meter is StoreServiceMeter & { resume_amount: string } {
  return meter.state === 'frozen' && meter.resume_amount !== null
}

/**
 * Whether a top-up is what keeps a metered service on, or switches it on: not once support switched it off, nor while it
 * is off for a while by itself (an agent's traffic out, or a top-up the meter is about to see) or frozen with its server
 * — unless the wallet is empty for it too.
 */
export function topUpHelps(meter: StoreServiceMeter): boolean {
  return meter.state === 'running' || meter.state === 'off_for_balance' || frozenUnpaid(meter)
}

/** What a service frozen with its server tells its customer to do: nothing — or, off for the wallet too, a top-up of at least its `resume_amount`. */
export function frozenWords(meter: StoreServiceMeter | null, style: PriceStyleData): string {
  return meter !== null && frozenUnpaid(meter)
    ? `موجودی کیف پول هم برای هزینه مصرف تمام شده است؛ برای اینکه بعد از راه افتادن دوباره روشن شود، کیف پول را دست‌کم ${formatPrice(meter.resume_amount, style)} شارژ کنید.`
    : 'زمان و حجم آن دست‌نخورده می‌ماند و خودکار دوباره راه می‌افتد؛ لازم نیست کاری بکنید.'
}

/** About how much more the wallet pays for at the service's price: «حدود ۳٫۲ گیگابایت دیگر»; null while it has no price. */
export function coveredWords(meter: Pick<StoreServiceMeter, 'gb_price' | 'covered_bytes'>): string | null {
  if (meter.gb_price === null) return null

  return meter.covered_bytes > 0 ? `حدود ${formatBytes(meter.covered_bytes)} دیگر` : 'هیچ؛ کیف پول را شارژ کنید'
}

/**
 * A metered service's removal by the shop while it is switched off, as a warning: when, and how it is kept — a top-up
 * while the wallet is why (`off_for_balance`); while it is off for a while by itself (`paused`), its switching on.
 */
export function meteredRemovalWords(when: string, state: MeterState): string {
  return state === 'paused'
    ? `این سرویس ${when} از سرور و از سرویس‌های شما حذف می‌شود، مگر پیش از آن دوباره روشن شود.`
    : `این سرویس ${when} از سرور و از سرویس‌های شما حذف می‌شود؛ برای نگه داشتنش کیف پول را شارژ کنید تا دوباره روشن شود.`
}

/** What deleting a metered service does, said before it is confirmed. */
export const DELETE_WORDS: readonly string[] = [
  'سرویس از سرور و از سرویس‌های شما حذف می‌شود و دستگاه‌هایی که با آن وصل‌اند قطع می‌شوند.',
  'مصرف آخرش اول از سرور خوانده و از کیف پول برداشته می‌شود؛ چیزی به کیف پول برنمی‌گردد.',
  'این کار برگشت ندارد.',
]
