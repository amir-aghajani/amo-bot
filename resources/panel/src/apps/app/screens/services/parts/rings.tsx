import { Activity, Coins, Infinity as Unlimited, type LucideIcon } from 'lucide-react'
import { useShownPriceStyle } from '@/apps/app/lib/session'
import { meterFigures, type MeterFigure } from '@/apps/app/lib/usage'
import { termLeft, trafficLeft, type Left } from '@/apps/app/parts/service'
import { ACCENT_FILL, IconTile, Ring, RingValue } from '@/apps/app/ui/visuals'
import type { StoreSubscription } from '@/lib/api-types'
import { UNLIMITED } from '@/lib/format'
import { cn } from '@/lib/utils'

/*
 * A service's two rings — the traffic left of its quota, the term left of its length —, each with its figure and unit
 * at its centre (an ∞ over the word for no limit) and one label under it: large on the service's page, smaller on a card
 * of the list and of home's row. The two sit in equal columns, so their figures line up. A service
 * the wallet pays as it is used has neither a quota nor a term: its two figures stand in their place (MeterFigures) —
 * what it used and what it cost —, each over an icon in its meter's colour.
 */

/** The service's page: two large rings side by side, each with what is left at its centre and its label under it. */
export function ServiceRings({ service }: { service: StoreSubscription }) {
  if (service.meter !== null) return <MeterFigures service={service} size="lg" />

  return (
    <div className="mx-auto grid w-full max-w-80 grid-cols-2 gap-4">
      <Gauge left={trafficLeft(service)} name="حجم" size="lg" />
      <Gauge left={termLeft(service)} name="زمان" size="lg" />
    </div>
  )
}

/** A card of the list, or of home's row: a smaller ring for each in two equal columns, its label under it. */
export function ServiceMiniRings({ service }: { service: StoreSubscription }) {
  if (service.meter !== null) return <MeterFigures service={service} size="sm" />

  return (
    <div className="grid grid-cols-2 gap-3">
      <Gauge left={trafficLeft(service)} name="حجم" size="sm" />
      <Gauge left={termLeft(service)} name="زمان" size="sm" />
    </div>
  )
}

/** A ring with what is left at its centre and its label under it, read out as one. */
function Gauge({ left, name, size }: { left: Left; name: string; size: 'lg' | 'sm' }) {
  const large = size === 'lg'
  const figure = left.figure === UNLIMITED ? <Unlimited className={cn('block', large ? 'size-6' : 'size-5')} /> : left.figure

  return (
    <div role="img" className={cn('flex min-w-0 flex-col items-center', large ? 'gap-3' : 'gap-2')} aria-label={`${name}: ${left.figure} ${left.unit}`}>
      <Ring value={left.fill} size={large ? 104 : 72} stroke={large ? 9 : 6} tone={left.tone}>
        <RingValue size={large ? 'lg' : 'md'} value={figure} unit={left.measure} />
      </Ring>
      <span className={cn('text-hint max-w-full truncate font-medium', large ? 'text-footnote' : 'text-caption')}>{left.caption}</span>
    </div>
  )
}

/** The colour of a metered service's icons: the shop's while it runs, a warning's or a danger's while it is off. */
function meterColor(service: StoreSubscription): string {
  if (service.status === 'deleted') return 'var(--app-hint)'
  switch (service.meter?.state) {
    case 'off_for_balance':
      return 'var(--app-danger)'
    case 'paused':
      return 'var(--app-warning)'
    case 'disabled':
      return 'var(--app-hint)'
    default:
      return ACCENT_FILL
  }
}

/**
 * A metered service's two figures in place of its rings, in two equal columns: what it used and what it cost so far,
 * each over its icon — large on its page, smaller on a card (the list's, home's).
 */
function MeterFigures({ service, size }: { service: StoreSubscription; size: 'lg' | 'sm' }) {
  const style = useShownPriceStyle()
  if (service.meter === null) return null
  const { used, spent } = meterFigures(service.meter, style)
  const color = meterColor(service)

  return (
    <div className={cn('grid grid-cols-2', size === 'lg' ? 'mx-auto w-full max-w-80 gap-4' : 'gap-3')}>
      <Figure figure={used} icon={Activity} color={color} size={size} />
      <Figure figure={spent} icon={Coins} color={color} size={size} />
    </div>
  )
}

function Figure({ figure, icon, color, size }: { figure: MeterFigure; icon: LucideIcon; color: string; size: 'lg' | 'sm' }) {
  const large = size === 'lg'

  return (
    <div role="img" className={cn('flex min-w-0 flex-col items-center', large ? 'gap-3' : 'gap-2')} aria-label={`${figure.caption}: ${figure.figure} ${figure.measure}`}>
      <IconTile icon={icon} size={large ? 'xl' : 'lg'} color={color} look="soft" round />
      <span className="flex max-w-full flex-col items-center gap-1 leading-none">
        <span className={cn('max-w-full truncate font-bold', large ? 'text-title' : 'text-heading')}>{figure.figure}</span>
        {figure.measure !== '' && <span className="text-hint text-micro max-w-full truncate font-medium">{figure.measure}</span>}
      </span>
      <span className={cn('text-hint max-w-full truncate font-medium', large ? 'text-footnote' : 'text-caption')}>{figure.caption}</span>
    </div>
  )
}
