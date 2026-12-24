import { describe, expect, it } from 'vitest'
import { keyedTo } from '@/lib/keyed-to'

const press = (key: string, modifier: Partial<Record<'altKey' | 'ctrlKey' | 'metaKey', boolean>> = {}) => ({ key, altKey: false, ctrlKey: false, metaKey: false, ...modifier })

const RTL = { rtl: true, vertical: true }

describe('keyedTo', () => {
  it('moves in the reading direction', () => {
    expect(keyedTo(press('ArrowLeft'), 0, 3, RTL)).toBe(1)
    expect(keyedTo(press('ArrowRight'), 1, 3, RTL)).toBe(0)
    expect(keyedTo(press('ArrowRight'), 0, 3, { rtl: false, vertical: true })).toBe(1)
    expect(keyedTo(press('ArrowLeft'), 1, 3, { rtl: false, vertical: true })).toBe(0)
  })

  it('goes round the ends', () => {
    expect(keyedTo(press('ArrowLeft'), 2, 3, RTL)).toBe(0)
    expect(keyedTo(press('ArrowRight'), 0, 3, RTL)).toBe(2)
    // One choice alone: an arrow picks it.
    expect([keyedTo(press('ArrowLeft'), 0, 1, RTL), keyedTo(press('ArrowUp'), 0, 1, RTL)]).toEqual([0, 0])
  })

  it('takes up and down only where the row is a radio group', () => {
    expect(keyedTo(press('ArrowDown'), 0, 3, RTL)).toBe(1)
    expect(keyedTo(press('ArrowUp'), 0, 3, RTL)).toBe(2)
    expect(keyedTo(press('ArrowDown'), 0, 3, { rtl: true, vertical: false })).toBeNull()
    expect(keyedTo(press('ArrowUp'), 0, 3, { rtl: true, vertical: false })).toBeNull()
  })

  it('goes to the ends with Home and End', () => {
    expect(keyedTo(press('Home'), 2, 3, RTL)).toBe(0)
    expect(keyedTo(press('End'), 0, 3, RTL)).toBe(2)
  })

  it('leaves any other key, and one with a modifier, to the browser', () => {
    expect(keyedTo(press('Enter'), 0, 3, RTL)).toBeNull()
    for (const modifier of ['altKey', 'ctrlKey', 'metaKey'] as const) {
      expect(keyedTo(press('ArrowLeft', { [modifier]: true }), 0, 3, RTL)).toBeNull()
    }
  })

  it('has nowhere to go in an empty row', () => {
    expect(keyedTo(press('End'), 0, 0, RTL)).toBeNull()
  })
})
