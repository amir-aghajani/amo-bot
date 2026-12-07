import { describe, expect, it } from 'vitest'
import { answerShown, stepLabel, trialSubject } from '@/lib/custom-panel/trial'

describe('a test run’s steps', () => {
  it('names each step, and one it does not know by its key', () => {
    expect(stepLabel('create')).toBe('ساخت کاربر آزمایشی')
    expect(stepLabel('get_updated')).toBe('خواندن بعد از ویرایش')
    expect(stepLabel('mystery')).toBe('mystery')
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
