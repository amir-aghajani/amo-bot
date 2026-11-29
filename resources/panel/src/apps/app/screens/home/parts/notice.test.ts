import { Bell, Clock } from 'lucide-react'
import { describe, expect, it } from 'vitest'
import { noticeLook } from '@/apps/app/screens/home/parts/notice'

/** A notice's look by its type (apps/app/screens/home/parts/notice). */

describe('a notice’s look', () => {
  it('draws a payment held for support — it reached the shop, support is checking it — as one waiting, as a reminder is', () => {
    expect(noticeLook('payment_held')).toEqual({ icon: Clock, tint: 'var(--app-warning)' })
    expect(noticeLook('payment_held')).toEqual(noticeLook('payment_reminder'))
  })

  it('draws a type the app does not know yet plainly', () => {
    expect(noticeLook('something_new').icon).toBe(Bell)
  })
})
