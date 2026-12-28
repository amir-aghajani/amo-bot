import { describe, expect, it } from 'vitest'
import {
  configFile,
  configName,
  configProtocol,
  configsText,
  configTitle,
  DELIVERY_LABELS,
  deliveryChoices,
  deliveryOf,
  HANDED_WORDS,
  handsConfigs,
  handsCredentials,
  handsLink,
  insteadOfLinks,
  isConfigFile,
  linksAmong,
} from '@/lib/config-links'
import { phpTest } from '@/test/php'

/*
 * A service's config links as the panels and the mini app show them (lib/config-links): each named as the PHP side's
 * ConfigLinks::name() names it — its `#…` decoded, a vmess config's `ps` read from its base64 JSON in either alphabet,
 * padded or not, as UTF-8 —, never a throw on what a panel may write; its protocol in a word; and all of them as one text.
 * One that is a file comes back as PHP's ConfigFile wrote it: its name, and its text to the letter.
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

describe('a config that is a file', () => {
  /** The line ConfigFile::line() writes: base64 of the text in the URL-safe alphabet, not padded, then the name. */
  const line = (text: string, name = 'amir_1.conf') => `conf://${base64(text).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')}#${encodeURIComponent(name)}`
  const TEXT = '# سرویس امیر ÿ?>\n[Interface]\nPrivateKey = bm90LWEtcmVhbC1rZXk=\nAddress = 10.8.0.2/32\n'

  it('is its name and its text', () => {
    expect(line(TEXT)).toMatch(/^conf:\/\/[\w-]+#amir_1\.conf$/)
    expect(configFile(line(TEXT))).toEqual({ name: 'amir_1.conf', text: TEXT })
    // As PHP wrote it (ConfigFile::line('a.conf', "[Interface]\n")).
    expect(configFile('conf://W0ludGVyZmFjZV0K#a.conf')).toEqual({ name: 'a.conf', text: '[Interface]\n' })
    expect(configFile('conf://W0ludGVyZmFjZV0')).toEqual({ name: 'config.conf', text: '[Interface]\n' })
    expect(configFile('CONF://W0ludGVyZmFjZV0K#a.conf')).toEqual({ name: 'a.conf', text: '[Interface]\n' })
    expect(isConfigFile('CONF://W0ludGVyZmFjZV0K#a.conf')).toBe(true)
    expect(configProtocol(line(TEXT))).toBe('فایل کانفیگ')
    expect(configTitle(line(TEXT), 0)).toBe('amir_1.conf')
  })

  it('reads a line ConfigFile::line() did not make as PHP does', () => {
    // Each name as ConfigFile::read() gives it for the same line.
    const named = (escaped: string) => configFile(`conf://W0ludGVyZmFjZV0K#${escaped}`)?.name
    expect(named('wg0-amir_1.conf')).toBe('wg0-amir_1.conf')
    expect(named('%20%20amir%201.conf%20')).toBe('amir_1.conf')
    expect(named('../../etc/passwd')).toBe('_.._etc_passwd.conf')
    expect(named('%D8%B3%D8%B1%D9%88%DB%8C%D8%B3%201.conf')).toBe('_1.conf')
    expect([named('سرویس.conf'), named('سرویس')]).toEqual(['config.conf', 'config.conf'])
    expect([named('update.bat'), named('x.conf.'), named('X.CONF')]).toEqual(['update.bat.conf', 'x.conf', 'X.conf'])
    expect(named('%FF%zz%20a')).toBe('_zz_a.conf')
    expect(named('a\u00a0b')).toBe('a_b.conf')
    expect([named('___'), named('')]).toEqual(['config.conf', 'config.conf'])
    // The title is the name it is saved under, not the one typed in the line.
    expect(configTitle('conf://W0ludGVyZmFjZV0K#../a.conf', 0)).toBe('_a.conf')
  })

  it('keeps the start and the end of a name longer than a tunnel’s, so that two services’ files stay two', () => {
    const named = (name: string) => configFile(line(TEXT, name))?.name
    expect(named('amir_1234567890.conf')).toBe('amir_1234567890.conf')
    expect([named('amir_12345678901234567890.conf'), named('amir_12345678901234567890.CONF')]).toEqual(['amir_1234567890.conf', 'amir_1234567890.conf'])
    expect(named('amir_123456789.xyz.conf')).toBe('amir_126789.xyz.conf')
    expect([named('shopname_12345678_1.conf'), named('shopname_12345678_2.conf')]).toEqual(['shopnam345678_1.conf', 'shopnam345678_2.conf'])
    expect(named('a'.repeat(200))).toBe(`${'a'.repeat(15)}.conf`)
    expect(named(`${'_'.repeat(7)}a${'_'.repeat(8)}`)).toBe('config.conf')
  })

  it('is a .conf however its line names it, never a program: the names of the server’s own test', () => {
    const text = String.raw`'((?:[^'\\]|\\.)*)'`
    const source = phpTest('Unit/Providers/ConfigFileTest')
    const cases = [...source.matchAll(new RegExp(String.raw`yield ${text} => \[${text}, ${text}\];`, 'g'))]
    // Every row of the PHP test is read: one written another way would otherwise be skipped unseen.
    expect(cases).toHaveLength(source.split('yield ').length - 1)
    expect(cases.map(([, , given]) => given)).toContain('update.bat')
    for (const [, why, given = '', kept] of cases) {
      expect(configFile(line(TEXT, given))?.name, why).toBe(kept)
    }
  })

  it('is its text with the lines ended alike, held to what a line may carry', () => {
    expect(configFile(line('\r\n [Peer]\r\nA = 1\r\n\r\n'))?.text).toBe('[Peer]\nA = 1\n')
    expect(configFile(line('\uFEFF[Peer]'))?.text).toBe('\uFEFF[Peer]\n')
    expect(configFile(line('a'.repeat(2800)))?.text).toHaveLength(2801)
    expect(configFile(line('a'.repeat(2801)))).toBeNull()
    expect(configFile(line('س'.repeat(1401)))).toBeNull()
    expect(configFile(line('a\0b'))).toBeNull()
  })

  it('is none for a link, or a line that holds no whole file — which is no link either', () => {
    expect(configFile('vless://a@b:1#x')).toBeNull()
    for (const broken of [
      'conf://',
      'conf://IAo#a.conf',
      'conf://not base64#a.conf',
      'conf://AAAA#a.conf',
      'conf://wyg#a.conf',
      'conf://A#a.conf',
      'conf://W0ludGVyZmFjZV0==#a.conf',
      'conf://W0ludGVyZmFjZV0 #a.conf',
      'conf://W0ludGVyZmFjZV0#a b',
    ]) {
      expect(configFile(broken), broken).toBeNull()
      expect(isConfigFile(broken), broken).toBe(true)
    }
    expect(isConfigFile('vless://a@b:1#x')).toBe(false)
  })

  it('is left out of the links and of the configs as one text', () => {
    expect(linksAmong(['vless://a@b:1#x', line(TEXT)])).toEqual(['vless://a@b:1#x'])
    expect(configsText(['vless://a@b:1#x', line(TEXT), 'trojan://c@d:2#y'])).toBe('vless://a@b:1#x\ntrojan://c@d:2#y')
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

  it('is the subscription link while it says nothing known, as Delivery::of() reads it', () => {
    expect([deliveryOf('credentials'), deliveryOf('both'), deliveryOf('toString'), deliveryOf(''), deliveryOf(null), deliveryOf(undefined)]).toEqual([
      'credentials',
      'both',
      'subscription',
      'subscription',
      'subscription',
      'subscription',
    ])
  })

  it('may be another where no links are made, of what the panel gives — never on a connector without links, whose own words say what to choose', () => {
    const starting = (value: string) => ({ fields: [{ name: 'delivery', default: value }] })
    expect(insteadOfLinks(starting('subscription'), true, false)).toBe('«کانفیگ»')
    expect(insteadOfLinks(starting('subscription'), true, true)).toBe('«کانفیگ» یا «نام کاربری و رمز»')
    expect(insteadOfLinks(starting('subscription'), false, false)).toBeNull()
    // WGDashboard's, wg-easy's and X-Panel's or IBSng's: a new server of theirs starts on what they give.
    expect(insteadOfLinks(starting('configs'), true, false)).toBeNull()
    expect(insteadOfLinks(starting('credentials'), true, true)).toBeNull()
    // Its connector's description not read yet: as one with links.
    expect(insteadOfLinks(undefined, true, false)).toBe('«کانفیگ»')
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
