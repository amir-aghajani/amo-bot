import { useId } from 'react'
import { SwitchRow } from '@/components/switch-row'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { ManualOrderGiftOffer } from '@/lib/api-types'
import { giftsWords, givenOfChoice } from '@/lib/purchase-gifts'
import { cn } from '@/lib/utils'

interface ManualGiftsProps {
  /** What the order gives its customer, offer by offer (useOrderGifts()). */
  offers: readonly ManualOrderGiftOffer[]
  /** They are read again for the amount typed: those on screen are of the one before. */
  waiting: boolean
  on: boolean
  onChange: (on: boolean) => void
  /** The gift support picked of a `choice` offer, by the offer; the one the server gives where none is, or is no more. */
  picks: Readonly<Record<number, number>>
  onPick: (offer: number, item: number) => void
  error?: string
}

/**
 * The gifts of the plan on an order support makes by hand: given with it or not, each offer with what it gives this
 * customer, and the one of a `choice` support picks for them.
 */
export function ManualGifts({ offers, waiting, on, onChange, picks, onPick, error }: ManualGiftsProps) {
  const id = useId()

  return (
    <div className="grid gap-3">
      <SwitchRow
        label="هدیه‌های پلن هم داده شود"
        hint="همان هدیه‌هایی که با خرید این پلن می‌آید، همراه سفارش به مشتری داده می‌شود."
        checked={on}
        onCheckedChange={onChange}
        error={error}
        bordered={false}
      />
      {on && (
        <ul aria-busy={waiting || undefined} className={cn('grid gap-3 rounded-lg border border-border px-3 py-2.5 transition-opacity duration-150', waiting && 'opacity-60')}>
          {offers.map((offer) => {
            const given = givenOfChoice(offer, picks)
            return (
              <li key={offer.offer_id} className="grid gap-1.5">
                {offer.mode === 'choice' && offer.gifts.length > 1 ? (
                  <>
                    <Label htmlFor={`${id}-${offer.offer_id}`}>{offer.name}</Label>
                    <Select value={given === undefined ? '' : String(given.id)} onValueChange={(gift) => gift !== '' && onPick(offer.offer_id, Number(gift))}>
                      <SelectTrigger id={`${id}-${offer.offer_id}`} className="w-full">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        {offer.gifts.map((gift) => (
                          <SelectItem key={gift.id} value={String(gift.id)}>
                            {gift.words}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </>
                ) : (
                  <>
                    <span className="text-body font-medium">{offer.name}</span>
                    <span className="text-footnote wrap-anywhere text-muted-foreground">
                      {giftsWords(
                        offer.mode,
                        offer.gifts.map((gift) => gift.words),
                      )}
                    </span>
                  </>
                )}
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}
