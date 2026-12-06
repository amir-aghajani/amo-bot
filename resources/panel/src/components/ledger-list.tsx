import type { ReactNode } from 'react'
import { ArrowDownLeft, ArrowUpRight } from 'lucide-react'
import { cn } from '@/lib/utils'

/** One line of a ledger, as LedgerList draws it. */
export interface LedgerEntry {
  id: number
  /** Money or traffic in (true) or out. */
  credit: boolean
  /** What the line was: the ledger's own words, its note. */
  title: ReactNode
  /** When, and what was left after it. */
  detail: ReactNode
  /** How much, without its sign — the figure first, then its unit if it has one: "۵۰٬۰۰۰", "۱۰ گیگابایت". */
  amount: string
}

/** An amount's figure (its first word) and the rest of it (" گیگابایت", or nothing). */
const FIGURE = /^(\S*)(.*)$/s

/**
 * A ledger's lines, newest first — a customer's wallet, an agent's traffic: in green with a +, out in red with a −. The
 * sign and the figure are set apart left to right together («+۱۰»), the unit after them right to left as the line
 * reads («+۱۰ گیگابایت» — not the unit first, as a left-to-right line would put it).
 */
export function LedgerList({ entries }: { entries: LedgerEntry[] }) {
  return (
    <ul className="max-h-72 scrollbar-thin divide-y divide-border overflow-y-auto rounded-xl border border-border">
      {entries.map((entry) => {
        const [, figure = '', unit = ''] = FIGURE.exec(entry.amount) ?? []
        return (
          <li key={entry.id} className="flex items-center gap-3 px-3 py-2.5">
            <span aria-hidden className={cn('flex size-7 shrink-0 items-center justify-center rounded-full', entry.credit ? 'bg-success-soft text-success' : 'bg-danger-soft text-danger')}>
              {entry.credit ? <ArrowUpRight className="size-4" /> : <ArrowDownLeft className="size-4" />}
            </span>
            <div className="min-w-0 flex-1">
              {/* Wrapped, never cut: the title carries the line's note, which the reader may have nowhere else. */}
              <div className="wrap-break-word">{entry.title}</div>
              <div className="text-footnote text-faint">{entry.detail}</div>
            </div>
            <span className={cn('font-medium whitespace-nowrap tabular', entry.credit ? 'text-success' : 'text-danger')}>
              <span className="sr-only">{entry.credit ? 'افزایش' : 'کاهش'} </span>
              <bdi dir="ltr">
                <span aria-hidden>{entry.credit ? '+' : '−'}</span>
                {figure}
              </bdi>
              {unit}
            </span>
          </li>
        )
      })}
    </ul>
  )
}
