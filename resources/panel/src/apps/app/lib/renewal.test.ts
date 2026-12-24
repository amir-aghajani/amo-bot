import { describe, expect, it } from 'vitest'
import { replacesQuestion } from '@/apps/app/lib/renewal'
import { CONFIRM_MOST } from '@/apps/app/telegram/webapp'
import type { StoreRenewal } from '@/lib/api-types'
import { isolate } from '@/lib/direction'

/*
 * What the renewal screen's pay tap asks before paying a renewal that replaces renewals ahead (lib/renewal): the pay
 * button is Telegram's own, on screen whether or not the warning above it was scrolled to, so the tap names what goes —
 * and that its money is not given back — in a confirm box, which takes CONFIRM_MOST characters at most.
 */

type Replaces = NonNullable<StoreRenewal['replaces']>

const FSI = String.fromCodePoint(0x2068)
const PDI = String.fromCodePoint(0x2069)
const GB = 1024 ** 3

function replaces(plans: string[], days = 30, bytes = 50 * GB): Replaces {
  return { count: plans.length, hours: days * 24, days, bytes, plans, fingerprint: 'abcd1234' }
}

describe('the question a renewal replacing renewals ahead asks on the pay tap', () => {
  it('names the one it replaces, what it gives, and that its time and traffic go and its money stays', () => {
    expect(replacesQuestion(replaces(['یک‌ماهه']))).toBe(
      `این تمدید جایگزین تمدید قبلی (${isolate('یک‌ماهه')}؛ ۳۰ روز و ۵۰ گیگابایت) می‌شود؛ زمان و حجم آن حذف می‌شود و مبلغش برنمی‌گردد. ادامه می‌دهید؟`,
    )
  })

  it('counts several, and says what they give without a part they have none of', () => {
    expect(replacesQuestion(replaces(['Gold', 'سرویس دلخواه'], 60, 0))).toBe(
      `این تمدید جایگزین ۲ تمدید قبلی (${isolate('Gold')}، ${isolate('سرویس دلخواه')}؛ ۶۰ روز) می‌شود؛ زمان و حجم آن‌ها حذف می‌شود و مبلغشان برنمی‌گردد. ادامه می‌دهید؟`,
    )
    expect(replacesQuestion(replaces(['Gold'], 0, 0))).toContain(`(${isolate('Gold')}) می‌شود`)
  })

  it('cuts long plan names to fit the confirm box, never the words on its money, each name still closed in its isolate', () => {
    const long = 'Premium Unlimited Germany Frankfurt Ultra Fast Gaming Edition Plus '.repeat(3).trim()
    for (const plans of [[long], [long, long, long], ['Silver', long, 'Gold'], Array.from({ length: 12 }, (_, index) => `Plan number ${index + 1}`)]) {
      const question = replacesQuestion(replaces(plans))

      expect(question.length).toBeLessThanOrEqual(CONFIRM_MOST)
      expect(question).toContain('مبلغ')
      expect(question.endsWith('برنمی‌گردد. ادامه می‌دهید؟')).toBe(true)
      expect(question.split(FSI).length).toBe(question.split(PDI).length)
      expect(question).toContain('…')
    }
  })
})
