import { describe, expect, it } from 'vitest'
import { BUILT_IN_IMPORTS, REFUSED_PREFIXES, REFUSED_SCHEMES } from '@/lib/import-address'
import BRIDGE from '../../app/open.html?raw'

/*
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

describe('the bridge page’s copy of the import address’s lists', () => {
  it('refuses the very schemes, and every scheme of the very prefixes', () => {
    expect(bridgeList('REFUSED')).toEqual([...REFUSED_SCHEMES])
    expect(bridgeList('REFUSED_PREFIXES')).toEqual([...REFUSED_PREFIXES])
  })

  it('opens the addresses of the apps every shop starts with when it cannot read the shop’s own', () => {
    expect(bridgeList('BUILT_IN')).toEqual(BUILT_IN_IMPORTS.map(({ template }) => template))
  })
})
