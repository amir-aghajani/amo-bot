import { fullDay } from '@/components/date-range-picker'
import { dayOf, windowRequest, type WindowEnd } from '@/components/discounts/window'
import { Field } from '@/components/field'
import { clockTime, HourSelect } from '@/components/hour-select'
import { Input } from '@/components/ui/input'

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
 * One end of a discount's window: a typed Jalali day («1405/07/20») and an hour, read back in words under them — to the
 * minute for a saved end kept so (keptWindowEnd()), on the hour while its day is changed and for good once an hour is
 * picked. The hour's picker shows the time the hint says.
 */
export function WindowField({ id, label, value, onChange, error, open }: WindowFieldProps) {
  const day = value.day.trim() === '' ? null : dayOf(value.day)
  // The minute it goes at: '00', or a saved end's kept to the minute (windowRequest()) while its day and hour name it.
  const minute = day === null ? '00' : (windowRequest(value)?.slice(-2) ?? '00')
  const hint = value.day.trim() === '' ? open : day === null ? 'روز را به شکل 1405/07/20 بنویسید.' : `${fullDay(day)}، ساعت ${clockTime(value.hour, minute)}`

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
          {/* An hour picked is a whole hour: the saved end's minute (`kept`) is dropped, never brought back by picking its hour again. */}
          <HourSelect value={value.hour} minute={minute} onChange={(hour) => onChange({ day: value.day, hour })} className="w-24" aria-label={`ساعت ${label}`} />
        </div>
      )}
    </Field>
  )
}
