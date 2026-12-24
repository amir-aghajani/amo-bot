import { useId } from 'react'
import { Check } from 'lucide-react'
import { useRadioGroup } from '@/components/use-radio-group'
import type { GiftMode } from '@/lib/api-types'
import { GIFT_MODE } from '@/lib/statuses'
import { cn } from '@/lib/utils'

/** What each way of giving means for the customer, in a line. */
const ABOUT: Record<GiftMode, string> = {
  all: 'هر سفارش همه هدیه‌های زیر را با هم می‌گیرد.',
  choice: 'مشتری پیش از پرداخت یکی را انتخاب می‌کند؛ اگر انتخاب نکند، اولی را می‌گیرد.',
  random: 'هنگام تحویل یکی به قرعه می‌آید و همان‌جا به مشتری گفته می‌شود؛ پوچ ندارد.',
}

const MODES = Object.keys(GIFT_MODE) as GiftMode[]

/** How an offer's gifts go to an order: three cards, one picked (a radio group: arrows move the pick, Tab leaves). */
export function ModePicker({ value, onChange }: { value: GiftMode; onChange: (mode: GiftMode) => void }) {
  const id = useId()
  const choice = useRadioGroup({ values: MODES, value, onChange })

  return (
    <div {...choice.group} aria-label="چطور داده شود" className="grid gap-2 sm:grid-cols-3">
      {MODES.map((mode) => {
        const selected = mode === value
        return (
          <button
            key={mode}
            {...choice.radio(mode)}
            aria-labelledby={`${id}-${mode}`}
            aria-describedby={`${id}-${mode}-about`}
            className={cn(
              'grid content-start gap-0.5 rounded-lg border px-3 py-2.5 text-start transition-colors duration-150 outline-none focus-visible:focus-ring',
              selected ? 'border-selected bg-info-soft/40' : 'border-border bg-card hover:bg-fill',
            )}
          >
            <span className="flex items-center gap-2">
              <span id={`${id}-${mode}`} className="min-w-0 flex-1 text-body font-medium">
                {GIFT_MODE[mode]}
              </span>
              {selected && <Check className="size-4 shrink-0 text-selected" aria-hidden />}
            </span>
            <span id={`${id}-${mode}-about`} className="text-footnote leading-relaxed text-muted-foreground">
              {ABOUT[mode]}
            </span>
          </button>
        )
      })}
    </div>
  )
}
