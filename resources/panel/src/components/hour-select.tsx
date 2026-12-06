import { Fragment, type ComponentProps } from 'react'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { formatNumber } from '@/lib/format'

const HOURS = Array.from({ length: 24 }, (_, hour) => String(hour))

/** Two places of a clock, in Persian digits: «۰۸». */
const places = (value: string) => formatNumber(Number(value)).padStart(2, '۰')

/** A time on a clock: an hour «۰۸:۰۰», or with its minute ('30', two digits) «۰۸:۳۰». */
export const clockTime = (hour: string, minute = '00') => `${places(hour)}:${places(minute)}`

type HourSelectProps = {
  /** The hour as text, '0' to '23'. */
  value: string
  onChange: (hour: string) => void
  /**
   * The minute of a time kept off the hour ('30' of a saved 18:30, two digits): shown as picked, listed after its hour,
   * until an hour is picked — its own too, which drops the minute. Left out (or '00'): on the hour.
   */
  minute?: string
  disabled?: boolean
} & Pick<ComponentProps<typeof SelectTrigger>, 'id' | 'className' | 'aria-label' | 'aria-invalid' | 'aria-describedby'>

/** One of the day's 24 hours, «۰۰:۰۰» to «۲۳:۰۰» (a discount's window, the nightly draw) — or a time kept off the hour. */
export function HourSelect({ value, onChange, minute = '00', disabled, ...trigger }: HourSelectProps) {
  // A kept time is a choice of its own (Radix tells nothing of a pick of the value it holds): picking its hour then
  // changes the value, and goes out as that hour. Only an hour ever goes out.
  const kept = Number(minute) === 0 ? null : `${value}:${minute}`
  const pick = (picked: string) => {
    if (HOURS.includes(picked)) onChange(picked)
  }

  return (
    <Select value={kept ?? value} onValueChange={pick} disabled={disabled}>
      <SelectTrigger {...trigger}>
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        {HOURS.map((hour) => (
          <Fragment key={hour}>
            <SelectItem value={hour}>{clockTime(hour)}</SelectItem>
            {kept !== null && hour === value && <SelectItem value={kept}>{clockTime(hour, minute)}</SelectItem>}
          </Fragment>
        ))}
      </SelectContent>
    </Select>
  )
}
