import type { ReactNode } from 'react'
import { Gift } from 'lucide-react'
import { formatPrice } from '@/apps/app/lib/prices'
import { useShownPriceStyle } from '@/apps/app/lib/session'
import { Fact, Section } from '@/apps/app/ui/section'
import { Price } from '@/apps/app/ui/visuals'
import type { DiscountLine } from '@/lib/api-types'

/*
 * A checkout's bill — a plan's, a built service's, a renewal's, an extra's —, as the bot's checkout words it: the price,
 * each discount it took («فروش ویژه نوروز ۲۰٪: ۲۴٬۰۰۰ تومان تخفیف»), the gifts that come with it, and what is left to
 * pay, in the shop's style.
 */

export interface BillLine {
  label: ReactNode
  amount: string
  /** `off`: a discount taken off; `struck`: a price the customer does not pay (their own is lower). */
  kind?: 'off' | 'struck'
}

/** A quote's discounts as lines of the bill. */
export function discountLines(discounts: readonly Pick<DiscountLine, 'label' | 'amount'>[]): BillLine[] {
  return discounts.map(({ label, amount }) => ({ label, amount, kind: 'off' }))
}

interface PriceSummaryProps {
  lines: readonly BillLine[]
  /** The gifts that come with it, by their offer's name (lib/gifts' giftLines()). */
  gifts?: readonly { offer: string; words: readonly string[] }[]
  total: string
  before?: string
}

/** The bill: its lines and gifts, then the amount to pay, set apart — what it was before its discounts struck through beside it, smaller. */
export function PriceSummary({ lines, gifts = [], total, before }: PriceSummaryProps) {
  const style = useShownPriceStyle()

  return (
    <Section title="صورتحساب">
      {lines.map(({ label, amount, kind }, index) => (
        <Fact key={index} label={label}>
          {kind === 'off' ? (
            <span className="text-success">{formatPrice(amount, style)} تخفیف</span>
          ) : kind === 'struck' ? (
            <s className="text-hint decoration-danger/70">{formatPrice(amount, style)}</s>
          ) : (
            formatPrice(amount, style)
          )}
        </Fact>
      ))}
      {gifts.map(({ offer, words }, index) => (
        <Fact
          key={`gift-${index}`}
          label={
            <span className="inline-flex items-start gap-1.5">
              <Gift aria-hidden className="text-accent-text mt-0.5 size-3.5 shrink-0" />
              {offer}
            </span>
          }
        >
          {words.map((gift, at) => (
            <span key={at} className="block text-footnote">
              {gift}
            </span>
          ))}
        </Fact>
      ))}
      <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-4 py-3.5">
        <span className="text-body font-semibold">مبلغ قابل پرداخت</span>
        <Price amount={total} before={before} className="text-heading" />
      </div>
    </Section>
  )
}
