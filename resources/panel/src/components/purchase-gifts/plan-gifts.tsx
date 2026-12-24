import { useId } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ReadFailure, useReadFailure } from '@/components/page'
import { StatusBadge } from '@/components/status-badge'
import { TextLink } from '@/components/text-link'
import { Skeleton } from '@/components/ui/skeleton'
import type { PlanRow, PurchaseGift } from '@/lib/api-types'
import { formatNumber, listed } from '@/lib/format'
import { giftsWords, planTakes, reachesPlan, whenWords, type PanelTerms } from '@/lib/purchase-gifts'
import { purchaseGiftsQuery } from '@/lib/queries'
import { DISCOUNT_STATE } from '@/lib/statuses'

const PAGE = '/purchase-gifts'

interface PlanGiftsProps {
  plan: PlanRow
  /** The category picked in the form now, saved or not: an offer may reach the plan by it. */
  categoryId: number | null
  /** What the panels of the form's servers take, saved or not: none of them taking a gift, nobody gets it. */
  servers: readonly PanelTerms[]
}

/**
 * «هدیه‌های این پلن» in a saved plan's form, only read: the offers that reach the plan now or soon — by its name, by the
 * category picked, or as every plan's —, those switched off or over counted in a line, and the way to the gifts' page: the
 * list, or a new offer started for this plan. A gift the plan has nothing for (days on one without an end), or no server of
 * its takes (devices where no panel limits them), is said apart.
 * Nothing on a plan the wallet pays as it is used: no gift comes with it.
 */
export function PlanGifts({ plan, categoryId, servers }: PlanGiftsProps) {
  const id = useId()
  const read = useQuery({ ...purchaseGiftsQuery, enabled: plan.billing === 'term' })
  const failure = useReadFailure(read)
  if (plan.billing !== 'term') return null
  if (read.data === undefined) {
    return failure.error ? <ReadFailure what="هدیه‌های این پلن" failure={failure} /> : <Skeleton className="h-20 w-full" aria-busy="true" aria-label="در حال بارگذاری هدیه‌های این پلن" />
  }

  const reaching = read.data.offers.filter((offer) => reachesPlan(offer, plan.id, categoryId))
  const standing = reaching.filter((offer) => offer.state === 'active' || offer.state === 'scheduled')
  const over = reaching.length - standing.length

  return (
    <section aria-labelledby={id} className="grid gap-2">
      <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
        <h3 id={id} className="text-body font-medium">
          هدیه‌های این پلن
        </h3>
        <TextLink to={PAGE} className="text-footnote">
          همه هدیه‌ها
        </TextLink>
      </div>
      {standing.length === 0 ? (
        <p className="rounded-lg border border-dashed border-border px-3 py-2.5 text-footnote text-muted-foreground">الان با خرید یا تمدید این پلن هدیه‌ای نمی‌آید.</p>
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border">
          {standing.map((offer) => (
            <OfferOfPlan key={offer.id} offer={offer} plan={plan} servers={servers} />
          ))}
        </ul>
      )}
      <p className="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-footnote text-muted-foreground">
        <TextLink to={`${PAGE}?plan=${plan.id}`}>هدیه تازه برای این پلن</TextLink>
        {over > 0 && <span>{formatNumber(over)} هدیه غیرفعال یا تمام‌شده هم برای این پلن هست.</span>}
      </p>
    </section>
  )
}

/** One offer that reaches the plan: its name, what of its gifts the plan is given and when, and what it is not. */
function OfferOfPlan({ offer, plan, servers }: { offer: PurchaseGift; plan: PlanRow; servers: readonly PanelTerms[] }) {
  const given = offer.items.filter((item) => planTakes(plan, item.kind, servers)).map((item) => item.words)
  const withheld = offer.items.filter((item) => !planTakes(plan, item.kind, servers)).map((item) => item.words)

  return (
    <li className="grid gap-0.5 px-3 py-2.5">
      <span className="flex flex-wrap items-center gap-2">
        <span className="min-w-0 text-body font-medium wrap-anywhere">{offer.name}</span>
        {offer.state !== 'active' && <StatusBadge status={DISCOUNT_STATE[offer.state]} />}
        <span className="text-footnote text-muted-foreground">{whenWords(offer)}</span>
      </span>
      {given.length > 0 && <span className="text-footnote wrap-anywhere text-muted-foreground">{giftsWords(offer.mode, given)}</span>}
      {withheld.length > 0 && <span className="text-footnote wrap-anywhere text-warning">به این پلن داده نمی‌شود: {listed(withheld)}</span>}
    </li>
  )
}
