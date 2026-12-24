import { useId, useRef, useState, type ComponentProps, type KeyboardEvent, type Ref, type RefObject } from 'react'
import { Clock3 } from 'lucide-react'
import { fieldClasses } from '@/components/ui/input'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { formatNumber } from '@/lib/format'
import { typedClockValue } from '@/lib/typed-clock'
import { cn } from '@/lib/utils'

const HOURS = Array.from({ length: 24 }, (_, hour) => String(hour).padStart(2, '0'))
const MINUTES = Array.from({ length: 60 }, (_, minute) => String(minute).padStart(2, '0'))

/** Two places of a clock, in Persian digits: «۰۸». */
const clockPlaces = (value: string) => formatNumber(Number(value)).padStart(2, '۰')

/** A time on a clock: an hour «۰۸:۰۰», or with its minute ('30', two digits) «۰۸:۳۰». */
const clockTime = (hour: string, minute = '00') => `${clockPlaces(hour)}:${clockPlaces(minute)}`

/** How far Page Up and Page Down move in a column. */
const PAGE = 5

/** How long a typed digit waits for a second one to join it. */
const TYPED_MS = 1000

/** "HH:MM" as its hour and minute; 00:00 for anything that is no time of day. */
function partsOf(value: string): [string, string] {
  const parts = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(value)
  return [parts?.[1] ?? '00', parts?.[2] ?? '00']
}

/** Scroll `list` to its option `value`: to the middle (`centre`), or only as far as it takes to show it. */
function reveal(list: HTMLElement | null, value: string, centre: boolean) {
  const option = list?.querySelector<HTMLElement>(`[data-value="${value}"]`)
  if (!list || !option) return
  const top = option.offsetTop
  const bottom = top + option.offsetHeight
  if (centre) list.scrollTop = top - (list.clientHeight - option.offsetHeight) / 2
  else if (top < list.scrollTop) list.scrollTop = top
  else if (bottom > list.scrollTop + list.clientHeight) list.scrollTop = bottom - list.clientHeight
}

type TimePickerProps = {
  /** "HH:MM", as the server keeps it. */
  value: string
  /** The time picked, "HH:MM" in two-digit Latin digits — as the server answers it, so a form holding it reads unchanged. */
  onChange: (value: string) => void
  disabled?: boolean
  /** The button: what a press beside it (a default put back) gives the focus to. */
  ref?: Ref<HTMLButtonElement>
} & Pick<ComponentProps<'button'>, 'id' | 'className' | 'aria-label' | 'aria-invalid' | 'aria-describedby'>

/**
 * A time of the day, any hour and any minute, picked on a clock: its button shows it («۰۹:۳۰») and opens the hours and
 * the minutes side by side, read left to right as the time is — each a list to scroll and tap, or to walk with the arrow
 * keys (Page Up/Down five at a time, Home and End to its ends) or to type into (3 then 7 is 37). Enter on the hours goes
 * on to the minutes, and so does an hour typed whole or a «:», so a time typed in one go («۲۳:۵۹», «2359») is read as
 * written; a minute tapped, or Enter on the minutes, closes it. The time of day anywhere the panel asks one: the
 * daily report, the nightly draw, a discount's or an agency's ends, a scheduled task's start. The button is named by its
 * field's label (or its `aria-label`), and the time it shows is read with it, before the field's own lines: a name alone
 * would leave the time unsaid.
 */
export function TimePicker({ value, onChange, disabled, className, 'aria-describedby': describedBy, ...trigger }: TimePickerProps) {
  const [open, setOpen] = useState(false)
  const [hour, minute] = partsOf(value)
  const hours = useRef<HTMLDivElement>(null)
  const minutes = useRef<HTMLDivElement>(null)
  const timeId = useId()

  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PopoverTrigger asChild>
        <button
          type="button"
          disabled={disabled}
          {...trigger}
          aria-describedby={describedBy ? `${timeId} ${describedBy}` : timeId}
          className={cn(fieldClasses, 'flex h-8 w-fit items-center justify-between gap-2 px-3 whitespace-nowrap max-md:h-11', className)}
        >
          <span id={timeId} dir="ltr" className="tabular">
            {clockTime(hour, minute)}
          </span>
          <Clock3 aria-hidden className="size-4 shrink-0 text-faint" />
        </button>
      </PopoverTrigger>
      <PopoverContent
        align="start"
        aria-label="انتخاب ساعت و دقیقه"
        className="w-auto p-2"
        onOpenAutoFocus={(event) => {
          // The time held in the middle of each list, and the hours to walk first.
          event.preventDefault()
          reveal(hours.current, hour, true)
          reveal(minutes.current, minute, true)
          hours.current?.focus()
        }}
      >
        <div dir="ltr" className="flex items-start gap-2">
          <Column
            label="ساعت"
            values={HOURS}
            picked={hour}
            list={hours}
            onPick={(picked) => onChange(`${picked}:${minute}`)}
            onDone={() => minutes.current?.focus()}
            onTyped={() => minutes.current?.focus()}
          />
          <Column
            label="دقیقه"
            values={MINUTES}
            picked={minute}
            list={minutes}
            onPick={(picked, tapped) => {
              onChange(`${hour}:${picked}`)
              if (tapped) setOpen(false)
            }}
            onDone={() => setOpen(false)}
          />
        </div>
      </PopoverContent>
    </Popover>
  )
}

type ColumnProps = {
  label: string
  values: readonly string[]
  picked: string
  list: RefObject<HTMLDivElement | null>
  /** A value picked: by a tap (`tapped`), or walked to with a key. */
  onPick: (value: string, tapped: boolean) => void
  /** Enter on the list. */
  onDone: () => void
  /** A value typed whole — no digit more could join it —, or a «:» typed after it: the list before another goes on to it. */
  onTyped?: () => void
}

/** One list of the clock (the hours or the minutes): the focus stays on the list, its pick the option it points at. */
function Column({ label, values, picked, list, onPick, onDone, onTyped }: ColumnProps) {
  const id = useId()
  const labelId = `${id}-label`
  const optionId = (value: string) => `${id}-${value}`

  // The digits typed a moment before, for a second one to join («۳» then «۷» is 37).
  const typed = useRef({ digits: '', at: 0 })

  const walk = (event: KeyboardEvent<HTMLDivElement>) => {
    if (event.key === 'Enter') {
      event.preventDefault()
      onDone()
      return
    }
    if (event.key === ':' && onTyped) {
      event.preventDefault()
      onTyped()
      return
    }
    const now = Date.now()
    const byDigits = typedClockValue(values, now - typed.current.at < TYPED_MS ? typed.current.digits : '', event.key)
    if (byDigits !== null) {
      event.preventDefault()
      typed.current = { digits: byDigits.digits, at: now }
      onPick(byDigits.value, false)
      reveal(list.current, byDigits.value, false)
      if (byDigits.digits.length === 2 || !values.some((value) => value.startsWith(byDigits.digits))) onTyped?.()
      return
    }
    const at = values.indexOf(picked)
    const steps: Record<string, number> = { ArrowDown: at + 1, ArrowUp: at - 1, PageDown: at + PAGE, PageUp: at - PAGE, Home: 0, End: values.length - 1 }
    const to = steps[event.key]
    if (to === undefined) return
    event.preventDefault()
    const next = values[Math.min(values.length - 1, Math.max(0, to))] ?? picked
    onPick(next, false)
    reveal(list.current, next, false)
  }

  return (
    <div className="grid justify-items-center gap-1">
      <span id={labelId} className="flex h-6 items-center text-footnote text-muted-foreground">
        {label}
      </span>
      <div
        ref={list}
        role="listbox"
        tabIndex={0}
        aria-labelledby={labelId}
        aria-activedescendant={optionId(picked)}
        onKeyDown={walk}
        className="relative scrollbar-none h-56 w-16 overflow-y-auto overscroll-contain rounded-lg bg-fill p-1 outline-none focus-visible:focus-ring max-md:h-64"
      >
        {values.map((value) => {
          const selected = value === picked
          return (
            <div
              key={value}
              id={optionId(value)}
              role="option"
              aria-selected={selected}
              data-value={value}
              onClick={() => onPick(value, true)}
              className={cn(
                'flex min-h-8 cursor-default items-center justify-center rounded-md text-body tabular select-none max-md:min-h-11',
                selected ? 'bg-primary font-medium text-primary-foreground' : 'hover:bg-fill-hover',
              )}
            >
              {clockPlaces(value)}
            </div>
          )
        })}
      </div>
    </div>
  )
}
