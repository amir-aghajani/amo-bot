import type { ReactNode } from 'react'
import { formatMoney } from '@/lib/format'
import type { PriceSurface } from '@/lib/price-display'
import { formatPrice, type PriceStyleData } from '@/lib/prices'
import { cn } from '@/lib/utils'

/** The amounts a display's examples show: a round price, one a dropped zero splits, a small one, and nothing. */
const EXAMPLES = [880_000, 1_250_500, 99_000, 0]

/** A display's examples: each amount in full Toman, and what customers see of it. */
export function PriceExamples({ style }: { style: PriceStyleData }) {
  return (
    <div className="grid gap-1.5 rounded-lg bg-fill px-3 py-2.5 text-footnote">
      <p className="text-muted-foreground">نمونه‌ها</p>
      <ul className="grid gap-x-6 gap-y-1 sm:grid-cols-2">
        {EXAMPLES.map((amount) => (
          <li key={amount} className="flex flex-wrap items-baseline gap-x-1.5">
            <span className="text-muted-foreground">{formatMoney(amount)}</span>
            <span aria-hidden className="text-faint">
              ←
            </span>
            <span className="sr-only">دیده می‌شود</span>
            <span className="font-medium text-foreground">{formatPrice(amount, style)}</span>
          </li>
        ))}
      </ul>
    </div>
  )
}

/** The wallet balance a message shows, and the plan a button and the mini app sell. */
const BALANCE = 1_250_500
const PLAN = 880_000

/** Where each surface is drawn, for its figure's name. */
const PLACES: Record<PriceSurface, string> = {
  bot_messages: 'پیش‌نمایش پیام ربات',
  bot_buttons: 'پیش‌نمایش دکمه ربات',
  web: 'پیش‌نمایش مینی‌اپ',
}

/**
 * A price where a surface shows it, in the style it is given — the form's draft, so it follows every change: a bot
 * message and a plan's button as Telegram Desktop's dark theme draws them (whatever the panel's theme, as the other
 * previews), and a plan in the mini app.
 */
export function SurfacePreview({ surface, style, className }: { surface: PriceSurface; style: PriceStyleData; className?: string }) {
  if (surface === 'web') {
    return (
      <div role="figure" aria-label={PLACES.web} className={cn('grid content-start gap-2 rounded-xl border border-border bg-card p-3 text-footnote shadow-card', className)}>
        <div className="flex items-baseline justify-between gap-2">
          <span className="font-medium">۱ ماهه</span>
          <span className="text-caption text-muted-foreground">۳۰ گیگ · ۳۰ روز</span>
        </div>
        <span className="text-body font-semibold">{formatPrice(PLAN, style)}</span>
      </div>
    )
  }

  return (
    <div role="figure" aria-label={PLACES[surface]} className={cn('tg-preview flex flex-col overflow-hidden rounded-xl border border-white/10 text-footnote', className)}>
      <div className="tg-chat grid flex-1 content-end gap-1 p-3" dir="ltr">
        {surface === 'bot_messages' ? (
          <Bubble>
            موجودی کیف پول: <b>{formatPrice(BALANCE, style)}</b>
          </Bubble>
        ) : (
          <div className="me-auto grid w-full max-w-[92%] grid-cols-[minmax(0,1fr)] gap-1">
            <Bubble>پلن را انتخاب کنید:</Bubble>
            <span className="flex h-8 items-center justify-center rounded-md px-2 text-caption font-medium wrap-anywhere" style={{ background: 'var(--tg-inline)' }} dir="rtl">
              ۱ ماهه · {formatPrice(PLAN, style)}
            </span>
          </div>
        )}
      </div>
    </div>
  )
}

/** A message the bot sent, with its time. */
function Bubble({ children }: { children: ReactNode }) {
  return (
    <div className="me-auto max-w-[92%] rounded-xl rounded-bl-sm px-3 pt-1.5 pb-1 leading-relaxed wrap-anywhere" style={{ background: 'var(--tg-in)' }} dir="rtl">
      {children}
      <span className="mt-0.5 block text-left text-caption" style={{ color: 'var(--tg-muted)' }} dir="ltr">
        12:00
      </span>
    </div>
  )
}
