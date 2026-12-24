import { describe, expect, it } from 'vitest'
import { configName, configProtocol, configsText, configTitle, DELIVERY_LABELS, deliveryChoices, HANDED_WORDS, handsConfigs, handsCredentials, handsLink } from '@/lib/config-links'

/*
 * A service's config links as the panels and the mini app show them (lib/config-links): each named as the PHP side's
 * ConfigLinks::name() names it — its `#…` decoded, a vmess config's `ps` read from its base64 JSON in either alphabet,
 * padded or not, as UTF-8 —, never a throw on what a panel may write; its protocol in a word; and all of them as one text.
 */

/** Base64 of the text's UTF-8 bytes, standard alphabet, padded. */
const base64 = (text: string): string => btoa(String.fromCharCode(...new TextEncoder().encode(text)))

/** A vmess config of the old form: its JSON as base64 after the scheme. */
const vmess = (fields: Record<string, unknown>, encode: (json: string) => string = base64): string =>
  `vmess://${encode(JSON.stringify({ v: '2', add: 'de.example.com', port: '443', id: 'uuid', ...fields }))}`

describe('what a config calls itself', () => {
  it('is its #… decoded', () => {
    expect(configName('vless://uuid@de.example.com:443?security=reality#Berlin%20VLESS')).toBe('Berlin VLESS')
    expect(configName('trojan://secret@de.example.com:8443#%F0%9F%87%A9%F0%9F%87%AA%20%D8%A2%D9%84%D9%85%D8%A7%D9%86')).toBe('🇩🇪 آلمان')
    expect(configName('ss://YWVzLTI1Ni1nY206cGFzcw@de.example.com:8388#Paris')).toBe('Paris')
    // A `+` is no space in a fragment, as PHP's rawurldecode() reads it.
    expect(configName('hysteria2://pass@de.example.com:443#a+b')).toBe('a+b')
  })

  it('keeps a % that starts no escape as it is, is none for escapes that make no UTF-8, and never throws', () => {
    expect(configName('vless://uuid@de.example.com:443#100%')).toBe('100%')
    expect(configName('vless://uuid@de.example.com:443#bad%zz%20end')).toBe('bad%zz end')
    expect(configName('vless://uuid@de.example.com:443#half%E0%A4')).toBeNull()
  })

  it('is none without a #… or with an empty one', () => {
    expect(configName('vless://uuid@de.example.com:443?security=tls')).toBeNull()
    expect(configName('vless://uuid@de.example.com:443#')).toBeNull()
    expect(configName('vless://uuid@de.example.com:443#%20%20')).toBeNull()
  })

  it('is on one line: control characters and runs of blanks are one space', () => {
    expect(configName('vless://uuid@de.example.com:443#Berlin%0A%0Dbad%00%09%20name')).toBe('Berlin bad name')
    expect(configName(vmess({ ps: ' آلمان\n۱ ' }))).toBe('آلمان ۱')
    // A zero-width non-joiner is part of a Persian word, not a blank.
    expect(configName('vless://uuid@de.example.com:443#%D9%85%DB%8C%E2%80%8C%D8%B1%D9%88%D8%AF')).toBe('می‌رود')
  })

  it("is a vmess config's ps, Persian and emoji kept, in either base64 alphabet, padded or not", () => {
    const named = { ps: '🇩🇪 آلمان ۱' }
    expect(configName(vmess(named))).toBe('🇩🇪 آلمان ۱')
    expect(configName(vmess(named, (json) => base64(json).replace(/\+/g, '-').replace(/\//g, '_')))).toBe('🇩🇪 آلمان ۱')
    expect(configName(vmess(named, (json) => base64(json).replace(/=+$/, '')))).toBe('🇩🇪 آلمان ۱')
    // Its JSON names it, not a #… after it.
    expect(configName(`${vmess(named)}#other`)).toBe('🇩🇪 آلمان ۱')
  })

  it('is none for a vmess config without a ps, or whose base64 holds no JSON', () => {
    expect(configName(vmess({}))).toBeNull()
    expect(configName(vmess({ ps: '  ' }))).toBeNull()
    expect(configName(`vmess://${base64('not json')}`)).toBeNull()
    expect(configName('vmess://%%%')).toBeNull()
  })

  it('is the #… of a vmess config of the uuid@host form', () => {
    expect(configName('vmess://uuid@de.example.com:443?type=ws#Berlin')).toBe('Berlin')
  })
})

describe("a config's protocol and title", () => {
  it('is its scheme in its own spelling, or in capitals', () => {
    expect(['vless://a@b:1', 'VMESS://e30', 'ss://x@b:1', 'hy2://p@b:1', 'hysteria2://p@b:1', 'tuic://u:p@b:1', 'wireguard://k@b:1', 'naive+https://u:p@b:1'].map(configProtocol)).toEqual([
      'VLESS',
      'VMess',
      'Shadowsocks',
      'Hysteria2',
      'Hysteria2',
      'TUIC',
      'WireGuard',
      'NAIVE+HTTPS',
    ])
    // F-UI's own schemes: mieru's link, TrustTunnel's, and the Telegram proxy the shop hands as tg://proxy.
    expect(['mierus://u:p@b:1', 'tt://?h=b', 'tg://proxy?server=b&port=1&secret=ee'].map(configProtocol)).toEqual(['Mieru', 'TrustTunnel', 'Telegram'])
    expect(configProtocol('not a config')).toBe('')
    // A word every object knows is a scheme like any other.
    expect(configProtocol('constructor://a@b:1')).toBe('CONSTRUCTOR')
  })

  it('is its own name, else its place counted from one', () => {
    expect(configTitle('vless://uuid@de.example.com:443#Berlin', 0)).toBe('Berlin')
    expect(configTitle('vless://uuid@de.example.com:443', 1)).toBe('کانفیگ ۲')
  })
})

describe('the configs together', () => {
  it('are a line each', () => {
    expect(configsText(['vless://a@b:1#x', 'trojan://c@d:2#y'])).toBe('vless://a@b:1#x\ntrojan://c@d:2#y')
    expect(configsText([])).toBe('')
  })
})

describe("what a server's delivery hands over", () => {
  it('is the link, the configs, both, or the username and password — alone or beside the link', () => {
    const deliveries = ['subscription', 'configs', 'both', 'credentials', 'subscription_credentials'] as const
    expect(deliveries.map((delivery) => [handsLink(delivery), handsConfigs(delivery), handsCredentials(delivery)])).toEqual([
      [true, false, false],
      [false, true, false],
      [true, true, false],
      [false, false, true],
      [true, false, true],
    ])
  })

  it('is named as the server form names it', () => {
    expect(DELIVERY_LABELS).toEqual({
      subscription: 'لینک اشتراک',
      configs: 'کانفیگ',
      both: 'لینک اشتراک و کانفیگ',
      credentials: 'نام کاربری و رمز',
      subscription_credentials: 'لینک اشتراک و نام کاربری و رمز',
    })
    expect(HANDED_WORDS.both).toBe('لینک اشتراک و کانفیگ‌ها')
    expect(HANDED_WORDS.subscription_credentials).toBe('لینک اشتراک و نام کاربری و رمز')
  })

  it('offers the username and password only where the panel gives them, and the one held always', () => {
    const options = (['subscription', 'configs', 'both', 'credentials', 'subscription_credentials'] as const).map((value) => ({ value, label: DELIVERY_LABELS[value] }))
    const offered = (credentials: boolean, current: string) => deliveryChoices(options, credentials, current).map((option) => option.value)
    expect(offered(true, 'subscription')).toEqual(['subscription', 'configs', 'both', 'credentials', 'subscription_credentials'])
    expect(offered(false, 'subscription')).toEqual(['subscription', 'configs', 'both'])
    // A server saved with them whose panel no longer gives them keeps its choice in sight.
    expect(offered(false, 'credentials')).toEqual(['subscription', 'configs', 'both', 'credentials'])
  })
})
