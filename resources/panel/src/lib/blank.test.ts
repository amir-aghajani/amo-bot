import { describe, expect, it } from 'vitest'
import { blank } from '@/lib/blank'
import { phpPattern } from '@/test/php'

/** The cases of the server's own (tests/Unit/Support/TextTest.php). */
describe('a text empty of anything visible', () => {
  it('is spaces of any kind, zero-width characters and fillers alone, or nothing', () => {
    const invisible = ['', ' ', '\u00A0', '\u200B\u200C\u200D', '\u200F\u2063', '\uFEFF\u2060', '\u3164', '\u115F\u1160', '\uFFA0', '\u2800', '\u034F', '\u17B5', '\t\n\u2009\u3000']
    for (const text of invisible) expect(blank(text), JSON.stringify(text)).toBe(true)
  })

  it('is none with one character that shows', () => {
    for (const text of ['علی', '\u00A0Ali', 'نیما\u200C', '.', '😀']) expect(blank(text), text).toBe(false)
  })

  it('takes for invisible exactly the characters the server does', () => {
    const invisible = phpPattern('Support/Text', 'INVISIBLE')
    const apart: string[] = []
    for (let code = 0; code <= 0xffff; code++) {
      const char = String.fromCodePoint(code)
      if (blank(char) !== invisible.test(char)) apart.push(code.toString(16))
    }
    expect(apart).toEqual([])
  })
})
