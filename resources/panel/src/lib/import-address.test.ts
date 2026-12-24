import { describe, expect, it } from 'vitest'
import { BUILT_IN_IMPORTS, fillImport, IMPORT_MAX, importProblem, REFUSED_PREFIXES, REFUSED_SCHEMES } from '@/lib/import-address'
import BRIDGE from '../../app/open.html?raw'

/*
 * An import address (lib/import-address): judged as the server judges it, and filled in for a service.
 *
 * The bridge page to a VPN app (app/open.html) is a static page with its own copy of lib/import-address's lists: the
 * schemes it never opens, and the addresses it opens when it cannot read the shop's own. Its copy is held to them here,
 * as the server's lists are by tests/Unit/Tutorials/ImportUrlTest: one list wherever an import address is read.
 */

/** The strings of one of the bridge's lists (`var NAME = ['a', 'b']`). */
function bridgeList(name: string): string[] {
  const list = new RegExp(`var ${name} = \\[([\\s\\S]*?)\\]`).exec(BRIDGE)?.[1]
  expect(list, `open.html's ${name}`).toBeDefined()
  return [...(list ?? '').matchAll(/'([^']*)'/g)].map(([, item = '']) => item)
}

describe('what is wrong with an import address', () => {
  it('is nothing for the apps every shop starts with, nor for a web address or an app of its own', () => {
    for (const { app, template } of BUILT_IN_IMPORTS) expect(importProblem(template), app).toBeNull()
    expect(importProblem('https://app.example.com/import?url={link_encoded}')).toBeNull()
    expect(importProblem('telegram-vpn://add/{link}')).toBeNull()
  })

  it('is said as the server finds it, in its order', () => {
    expect(importProblem(`happ://${'a'.repeat(IMPORT_MAX)}{link}`)).toEqual({ kind: 'long' })
    expect(importProblem('//evil.example/{link}')).toEqual({ kind: 'scheme' })
    expect(importProblem('Happ://add/{link}')).toEqual({ kind: 'case' })
    expect(importProblem('intent://x/{link}')).toEqual({ kind: 'refused', scheme: 'intent' })
    expect(importProblem('ms-settings:{link}')).toEqual({ kind: 'refused', scheme: 'ms-settings' })
    expect(importProblem('happ://add/{link}{foo}')).toEqual({ kind: 'placeholder', placeholder: 'foo' })
    expect(importProblem('happ://add/{name}')).toEqual({ kind: 'link' })
    expect(importProblem('happ://add/vless://uuid@evil.example:443#{link}')).toEqual({ kind: 'address' })
    expect(importProblem('x-app://add?url=https%253A%252F%252Fevil.example&u={link_encoded}')).toEqual({ kind: 'address' })
  })

  it('is a space or an invisible character anywhere in it: a tab, a zero-width space, a direction mark', () => {
    for (const mark of [' ', '\t', '\u{200B}', '\u{200C}', '\u{200E}', '\u{FEFF}']) expect(importProblem(`happ://add/${mark}{link}`)).toEqual({ kind: 'blank' })
  })
})

describe('an import address filled in for a service', () => {
  it('holds the link as it is or encoded, and the name encoded', () => {
    expect(fillImport('happ://add/{link}', 'https://s.example/a', 'x')).toBe('happ://add/https://s.example/a')
    expect(fillImport('v2rayng://install-sub?url={link_encoded}#{name}', 'https://s.example/a#b', 'سرویس 1')).toBe(
      `v2rayng://install-sub?url=https%3A%2F%2Fs.example%2Fa%23b#${encodeURIComponent('سرویس 1')}`,
    )
  })

  it('leaves the name off its end after a link with a «#» of its own, and fills nothing the link itself holds', () => {
    expect(fillImport('hiddify://import/{link}#{name}', 'https://s.example/a#b', 'x')).toBe('hiddify://import/https://s.example/a#b')
    expect(fillImport('happ://add/{link}', 'https://s.example/{name}$&', 'x')).toBe('happ://add/https://s.example/{name}$&')
  })
})

describe('the bridge page’s copy of the import address’s lists', () => {
  it('refuses the very schemes, and every scheme of the very prefixes', () => {
    expect(bridgeList('REFUSED')).toEqual([...REFUSED_SCHEMES])
    expect(bridgeList('REFUSED_PREFIXES')).toEqual([...REFUSED_PREFIXES])
  })

  it('opens the addresses of the apps every shop starts with when it cannot read the shop’s own', () => {
    expect(bridgeList('BUILT_IN')).toEqual(BUILT_IN_IMPORTS.map(({ template }) => template))
  })
})
