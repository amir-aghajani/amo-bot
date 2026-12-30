import { describe, expect, it } from 'vitest'
import { payingAccepts, STARS_TERMS } from '@/apps/app/lib/terms'
import { phpSource } from '@/test/php'

describe('payingAccepts', () => {
  it('says that paying accepts the shop’s terms for a payment in Stars alone', () => {
    expect(payingAccepts({ currency: 'XTR' })).toBe(STARS_TERMS)
    expect(payingAccepts({ currency: 'USD' })).toBeNull()
    expect(payingAccepts({ currency: null })).toBeNull()
  })

  it('says it in the invoice’s own words (StarsGateway::TERMS)', () => {
    expect(phpSource('Modules/Payments/Drivers/Stars/StarsGateway')).toContain(`const TERMS = "${STARS_TERMS.replace('\u200e', String.raw`\u{200E}`)}"`)
  })
})
