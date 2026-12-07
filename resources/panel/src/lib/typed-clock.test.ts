import { describe, expect, it } from 'vitest'
import { typedClockValue } from '@/lib/typed-clock'

const HOURS = Array.from({ length: 24 }, (_, hour) => String(hour).padStart(2, '0'))
const MINUTES = Array.from({ length: 60 }, (_, minute) => String(minute).padStart(2, '0'))

/** The values a run of keys picks, each key after the digits the one before left. */
function typed(values: readonly string[], keys: string[]): string[] {
  let pending = ''
  return keys.map((key) => {
    const next = typedClockValue(values, pending, key)
    pending = next?.digits ?? ''
    return next?.value ?? '-'
  })
}

describe('typedClockValue', () => {
  it('picks a digit on its own, then the two together', () => {
    expect(typed(MINUTES, ['3', '7'])).toEqual(['03', '37'])
    expect(typed(HOURS, ['2', '1'])).toEqual(['02', '21'])
    expect(typed(HOURS, ['0', '9'])).toEqual(['00', '09'])
  })

  it('takes Persian digits as the keyboard types them', () => {
    expect(typed(MINUTES, ['۴', '۵'])).toEqual(['04', '45'])
  })

  it('starts again where the two are no value, and after two digits', () => {
    expect(typed(HOURS, ['2', '7'])).toEqual(['02', '07'])
    expect(typed(MINUTES, ['6', '0'])).toEqual(['06', '00'])
    expect(typed(MINUTES, ['1', '2', '3'])).toEqual(['01', '12', '03'])
  })

  it('leaves any other key alone', () => {
    expect(typedClockValue(MINUTES, '3', 'a')).toBeNull()
    expect(typedClockValue(MINUTES, '', 'ArrowDown')).toBeNull()
  })
})
