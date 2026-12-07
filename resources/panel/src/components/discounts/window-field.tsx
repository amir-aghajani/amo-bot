import { fullDay } from '@/components/date-range-picker'
import { Field } from '@/components/field'
import { TimePicker } from '@/components/time-picker'
import { Input } from '@/components/ui/input'
import { dayOf, type WindowEnd } from '@/lib/discount-window'
import { toPersianDigits } from '@/lib/format'

interface WindowFieldProps {
  id: string
  label: string
  value: WindowEnd
  onChange: (value: WindowEnd) => void
  error?: string
  /** What a blank day means on this side: «از همین حالا», «بدون پایان». */
  open: string
}

/**
 * One end of a discount's (or an agency's) window: a typed Jalali day («1405/07/20») and a time picked on a clock, any
 * hour and minute, read back in words under them.
 */
export function WindowField({ id, label, value, onChange, error, open }: WindowFieldProps) {
  const day = value.day.trim() === '' ? null : dayOf(value.day)
  const hint = value.day.trim() === '' ? open : day === null ? 'روز را به شکل 1405/07/20 بنویسید.' : `${fullDay(day)}، ساعت ${toPersianDigits(value.time)}`

  return (
    <Field id={id} label={label} error={error} hint={hint}>
      {(control) => (
        <div className="flex gap-2">
          <Input
            {...control}
            dir="ltr"
            inputMode="numeric"
            autoComplete="off"
            placeholder="1405/07/20"
            value={value.day}
            onChange={(e) => onChange({ ...value, day: e.target.value })}
            className="min-w-0 flex-1"
          />
          <TimePicker value={value.time} onChange={(time) => onChange({ day: value.day, time })} className="shrink-0" aria-label={`ساعت ${label}`} />
        </div>
      )}
    </Field>
  )
}
