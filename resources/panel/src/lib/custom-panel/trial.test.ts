import { describe, expect, it } from 'vitest'
import type { CustomPanelStep } from '@/lib/api-types'
import { answerShown, MASK, maskedRead, packagesRead, packageToTry, stepLabel, trialSubject } from '@/lib/custom-panel/trial'

describe('a test run’s steps', () => {
  it('names each step, and one it does not know by its key', () => {
    expect(stepLabel('create')).toBe('ساخت کاربر آزمایشی')
    expect(stepLabel('get_updated')).toBe('خواندن بعد از ویرایش')
    expect(stepLabel('mystery')).toBe('mystery')
  })

  it('names a package panel’s steps, its update «ویرایش مشخصات»', () => {
    expect(stepLabel('packages')).toBe('خواندن پکیج‌ها')
    expect(stepLabel('get_renewed')).toBe('خواندن بعد از تمدید')
    expect(stepLabel('get_extended')).toBe('خواندن بعد از افزودن روز')
    expect(stepLabel('update', true)).toBe('ویرایش مشخصات')
    expect(stepLabel('update')).toBe('ویرایش کاربر')
  })

  it('never shows a password read, at any depth, whatever the server sent', () => {
    expect(maskedRead({ username: 'amo1', password: 'abc12345', first: { password: 'x' }, list: [{ password: 'y' }] })).toEqual({
      username: 'amo1',
      password: MASK,
      first: { password: MASK },
      list: [{ password: MASK }],
    })
    expect(maskedRead({ password: null })).toEqual({ password: null })
  })

  it('shows an answer as JSON when it is, else as it came', () => {
    expect(answerShown('{"a":1}')).toEqual({ json: { a: 1 }, text: '{\n  "a": 1\n}' })
    expect(answerShown('<html>')).toEqual({ json: undefined, text: '<html>' })
  })
})

describe('what a pass stands for', () => {
  const payload = { name: 'A', base_url: 'https://panel.example.com', delivery: 'subscription', recipe: { version: 1 } }

  it('is the recipe, the address and the delivery — not the rest of the form', () => {
    expect(trialSubject({ ...payload, name: 'B' }, 'recipe')).toBe(trialSubject(payload, 'recipe'))
    expect(trialSubject({ ...payload, base_url: ' https://panel.example.com ' }, 'recipe')).toBe(trialSubject(payload, 'recipe'))
    // The server's fingerprint reads the address without a trailing slash.
    expect(trialSubject({ ...payload, base_url: 'https://panel.example.com/' }, 'recipe')).toBe(trialSubject(payload, 'recipe'))
    expect(trialSubject({ ...payload, base_url: 'https://other.example.com' }, 'recipe')).not.toBe(trialSubject(payload, 'recipe'))
    expect(trialSubject({ ...payload, delivery: 'both' }, 'recipe')).not.toBe(trialSubject(payload, 'recipe'))
    expect(trialSubject({ ...payload, recipe: { version: 1, x: 1 } }, 'recipe')).not.toBe(trialSubject(payload, 'recipe'))
  })

  it('is the same recipe whatever order its keys were written in', () => {
    expect(trialSubject({ ...payload, recipe: { a: { y: 1, x: [{ q: 1, p: 2 }] }, b: 2 } }, 'recipe')).toBe(trialSubject({ ...payload, recipe: { b: 2, a: { x: [{ p: 2, q: 1 }], y: 1 } } }, 'recipe'))
  })
})

describe('the packages a run can buy', () => {
  const step = (read: Record<string, unknown> | null): CustomPanelStep => ({ step: 'packages', ok: true, skipped: false, request: null, status: 200, answer: null, cut: false, read, problem: null })

  it('are what a try of the catalogue read, each key once, one without a key left out', () => {
    const read = packagesRead(
      step({
        count: 4,
        packages: [
          { key: 7, title: 'Gold', total_bytes: 10 * 1024 ** 3, days: 30, ip_limit: 2, price: '150000' },
          { key: '7', title: 'Again', total_bytes: 0, days: 30, ip_limit: 0, price: null },
          { title: 'No key' },
          { key: 'u', title: '', total_bytes: 0, days: 0, ip_limit: 0 },
        ],
      }),
    )
    expect(read).toEqual([
      { key: '7', title: 'Gold', totalBytes: 10 * 1024 ** 3, days: 30, ipLimit: 2, price: '150000' },
      { key: 'u', title: 'u', totalBytes: 0, days: 0, ipLimit: 0, price: null },
    ])
  })

  it('are none when the try read none, or something else', () => {
    expect(packagesRead(step(null))).toEqual([])
    expect(packagesRead(step({ packages: 'x' }))).toEqual([])
    expect(packagesRead(null)).toEqual([])
  })

  it('come with one set to buy: the one picked while still listed, else a limited one when the run adds days', () => {
    const offers = packagesRead(
      step({
        packages: [
          { key: 'u', title: 'Unlimited', total_bytes: 0 },
          { key: 'l', title: 'Limited', total_bytes: 1024 },
        ],
      }),
    )
    expect(packageToTry(offers, 'u', true)?.key).toBe('u')
    expect(packageToTry(offers, null, true)?.key).toBe('l')
    expect(packageToTry(offers, 'gone', false)).toBeNull()
  })
})
