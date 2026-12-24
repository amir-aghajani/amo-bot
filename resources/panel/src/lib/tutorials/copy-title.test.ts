import { describe, expect, it } from 'vitest'
import { freeTitle, TITLE_MAX } from '@/lib/tutorials/copy-title'

/*
 * A guide's copy's title as «کپی آموزش» suggests it (lib/tutorials/copy-title), by the server's candidates
 * (GuideCopier::candidates()): the guide's own while free on the device, else the first free numbered copy, cut to fit.
 */

/** A title's length as the server counts it (mb_strlen): code points. */
const length = (text: string) => Array.from(text).length

describe('a copy’s title', () => {
  it('is the guide’s own on a device that has no guide by that name', () => {
    expect(freeTitle('v2rayNG', [])).toBe('v2rayNG')
    expect(freeTitle('v2rayNG', ['Hiddify', 'Happ'])).toBe('v2rayNG')
  })

  it('is «(کپی)», then «(کپی ۲)» on, in Persian digits, while the ones before are taken', () => {
    expect(freeTitle('v2rayNG', ['v2rayNG'])).toBe('v2rayNG (کپی)')
    expect(freeTitle('v2rayNG', ['v2rayNG', 'v2rayNG (کپی)'])).toBe('v2rayNG (کپی ۲)')
    expect(freeTitle('v2rayNG', ['v2rayNG', 'v2rayNG (کپی)', 'v2rayNG (کپی ۲)', 'v2rayNG (کپی ۴)'])).toBe('v2rayNG (کپی ۳)')
  })

  it('goes up to «(کپی ۹)», and is none once that is taken too', () => {
    const taken = ['Happ', 'Happ (کپی)', ...['۲', '۳', '۴', '۵', '۶', '۷', '۸'].map((digit) => `Happ (کپی ${digit})`)]
    expect(freeTitle('Happ', taken)).toBe('Happ (کپی ۹)')
    expect(freeTitle('Happ', [...taken, 'Happ (کپی ۹)'])).toBeNull()
  })

  it('compares the titles case-insensitively, Latin and Persian alike', () => {
    expect(freeTitle('v2rayNG', ['V2RAYNG'])).toBe('v2rayNG (کپی)')
    expect(freeTitle('v2rayNG', ['v2rayng', 'V2RAYNG (کپی)'])).toBe('v2rayNG (کپی ۲)')
    expect(freeTitle('Streisand', ['streisand', 'STREISAND (کپی)', 'Streisand (کپی ۲)'])).toBe('Streisand (کپی ۳)')
    expect(freeTitle('آموزش نصب', ['آموزش نصب'])).toBe('آموزش نصب (کپی)')
    expect(freeTitle('آموزش نصب', ['آموزش'])).toBe('آموزش نصب')
  })

  it('cuts a long title so the whole is at most 64 characters, the suffix whole', () => {
    const long = 'a'.repeat(TITLE_MAX)
    expect(freeTitle(long, [long])).toBe(`${'a'.repeat(58)} (کپی)`)
    expect(length(freeTitle(long, [long]) ?? '')).toBe(TITLE_MAX)
    expect(freeTitle(long, [long, `${'a'.repeat(58)} (کپی)`])).toBe(`${'a'.repeat(56)} (کپی ۲)`)
    // Compared once cut: a taken copy in other letters' case is taken.
    expect(freeTitle(long, [long, `${'A'.repeat(58)} (کپی)`])).toBe(`${'a'.repeat(56)} (کپی ۲)`)
  })

  it('takes the space a cut ends on off before the suffix, as the server does', () => {
    const title = `${'a'.repeat(57)} ${'b'.repeat(6)}`
    expect(length(title)).toBe(TITLE_MAX)
    expect(freeTitle(title, [title])).toBe(`${'a'.repeat(57)} (کپی)`)
  })

  it('takes a half-space (ZWNJ) or a joiner a cut ends on off too — with a space before it —, not every Unicode space', () => {
    // «… می‌شود»: the cut, 58 characters, ends on the half-space inside «می‌شود».
    const halfSpace = `${'ب'.repeat(54)} می\u200cشود ها`
    expect(freeTitle(halfSpace, [halfSpace])).toBe(`${'ب'.repeat(54)} می (کپی)`)
    const joiner = `${'a'.repeat(57)}\u200d${'b'.repeat(6)}`
    expect(freeTitle(joiner, [joiner])).toBe(`${'a'.repeat(57)} (کپی)`)
    const both = `${'a'.repeat(56)} \u200c${'b'.repeat(6)}`
    expect(freeTitle(both, [both])).toBe(`${'a'.repeat(56)} (کپی)`)
    // A no-break space is a character of the title's: it stays.
    const noBreak = `${'a'.repeat(57)}\u00a0${'b'.repeat(6)}`
    expect(freeTitle(noBreak, [noBreak])).toBe(`${'a'.repeat(57)}\u00a0 (کپی)`)
  })

  it('counts characters, not UTF-16 units: an emoji is one', () => {
    const emoji = '🤖'.repeat(TITLE_MAX)
    const copy = freeTitle(emoji, [emoji]) ?? ''
    expect(copy).toBe(`${'🤖'.repeat(58)} (کپی)`)
    expect(length(copy)).toBe(TITLE_MAX)
    expect(freeTitle('🤖 v2rayNG', ['🤖 v2rayNG'])).toBe('🤖 v2rayNG (کپی)')
  })
})
