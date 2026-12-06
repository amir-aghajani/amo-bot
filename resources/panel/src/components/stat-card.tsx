import type { ReactNode } from 'react'
import { InfoTip } from '@/components/info-tip'
import { Trend } from '@/components/trend-chip'
import { Card } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'

interface StatCardProps {
  label: string
  /** What the number counts, behind an ⓘ beside the label. */
  info?: string
  /**
   * The figure — undefined when there is none to show: «—» (its read failed, said where the page says what failed; or
   * there is no such figure, which the hint says).
   */
  value: string | undefined
  /** What the figure counts in («تومان»), set small beside it so a long amount keeps to one line. */
  unit?: string
  /** Percent change vs the previous period; undefined = no comparison line, null = no baseline to compare with. */
  change?: number | null
  /** The comparison's words, beside its chip. */
  changeLabel?: string
  /** A line of its own when a change does not make sense. */
  hint?: ReactNode
  /** The figure's read has not answered yet. */
  loading?: boolean
}

/**
 * A figure's width at 1em, as the card sets it (Vazirmatn at weight 500, tabular digits, tight tracking), a little over
 * what the browser measures: a digit 0.68em, a thousands separator 0.28em, a decimal point 0.44em, a space 0.24em, a
 * letter at most 0.5em.
 */
function widthInEm(figure: string): number {
  let width = 0
  for (const char of figure) width += /[0-9۰-۹]/.test(char) ? 0.68 : /[٬,]/.test(char) ? 0.28 : /[٫.]/.test(char) ? 0.44 : char === ' ' ? 0.24 : 0.5
  return width
}

/**
 * One headline figure, as the Console's stat cards: the label (with its ⓘ), the number, and how it moved — a skeleton
 * while it is read, «—» when there is none: never a zero it does not know, nor a comparison without a figure. In a
 * narrow card (two to a phone's row) the label wraps, the figure is a size down and its unit goes under it when the two
 * do not fit one line; a figure still too long for the card's width (a revenue of nine digits on a phone) is set
 * smaller, as far as a heading's size, to fit it — and past that wraps —, so a long amount is never cut.
 */
export function StatCard({ label, info, value, unit, change, changeLabel = 'نسبت به دوره قبل', hint, loading }: StatCardProps) {
  return (
    <Card className="@container gap-3 p-4">
      <div className="flex min-h-6 items-center gap-1.5 text-body font-medium">
        <span className="min-w-0">{label}</span>
        {info && (
          <InfoTip small label={`درباره ${label}`}>
            {info}
          </InfoTip>
        )}
      </div>

      {loading ? (
        <Skeleton className="h-9 w-32" />
      ) : value === undefined ? (
        <span className="text-title font-medium text-faint @[11rem]:text-stat">—</span>
      ) : (
        <span className="flex min-w-0 flex-wrap items-baseline gap-x-1.5">
          <span
            // The size the card's width calls for (`--figure`, the classes' own) — or less, down to a heading's, where
            // that is wider than the card (`cqi`: a hundredth of its width).
            className="text-title font-medium tracking-tight wrap-anywhere tabular [--figure:1.375rem] @[11rem]:text-stat @[11rem]:[--figure:1.75rem]"
            style={{ fontSize: `max(0.9375rem, min(var(--figure), ${(100 / Math.max(1, widthInEm(value))).toFixed(2)}cqi))` }}
          >
            {value}
          </span>
          {unit && <span className="shrink-0 text-body text-muted-foreground">{unit}</span>}
        </span>
      )}

      <div className="flex min-h-5 flex-wrap items-center gap-x-2 gap-y-1 text-footnote text-muted-foreground">
        {loading ? <Skeleton className="h-4 w-36" /> : hint !== undefined ? <span>{hint}</span> : change !== undefined && value !== undefined ? <Trend change={change} label={changeLabel} /> : null}
      </div>
    </Card>
  )
}

/**
 * A row of stat cards: four across when the page's column has room for them, else two — a phone's too — measured on
 * the column (a container query), not the window, since the sidebar takes its share.
 */
export function StatGrid({ label, children }: { label: string; children: ReactNode }) {
  return (
    <section aria-label={label} className="@container">
      <div className="grid grid-cols-2 gap-3 @4xl:grid-cols-4">{children}</div>
    </section>
  )
}
