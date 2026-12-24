import { useQuery } from '@tanstack/react-query'
import { customerDisplays, PRICE_SURFACES, type PriceSurface } from '@/lib/price-display'
import { formatPrice } from '@/lib/prices'
import { botSettingsQuery } from '@/lib/queries'

interface CustomerPriceHintProps {
  /** Whole Toman, as read of what was typed. */
  amounts: readonly (number | string)[]
  /** Where customers see these amounts; every surface by default. */
  surfaces?: readonly PriceSurface[]
}

const EVERY_SURFACE: readonly PriceSurface[] = PRICE_SURFACES.map(({ surface }) => surface)

/**
 * «مشتری می‌بیند: ۸۸۰ ت»: an amount typed in the panel as the shop's customers see it («نمایش قیمت»), a line of its own in
 * a field's hint — each display not in full Toman, with the surfaces it is on unless it is on all of them. Nothing while
 * they all show full Toman (what the hint says already), or the shop's settings are not read.
 */
export function CustomerPriceHint({ amounts, surfaces = EVERY_SURFACE }: CustomerPriceHintProps) {
  const { data } = useQuery(botSettingsQuery)
  const displays = data && amounts.length > 0 ? customerDisplays(data.settings, surfaces) : []
  if (displays.length === 0) return null

  const words = displays.map(({ style, labels }) => amounts.map((amount) => formatPrice(amount, style)).join(' · ') + (labels.length > 0 ? ` (${labels.join('، ')})` : ''))

  return <span className="block">مشتری می‌بیند: {words.join('؛ ')}</span>
}
