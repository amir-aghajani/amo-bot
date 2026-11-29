import { createHash } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { tutorialGuide, tutorialRow } from '@/apps/app/test/rows'
import { BUILT_IN_IMPORTS, fillImport, REFUSED_PREFIXES, REFUSED_SCHEMES } from '@/lib/import-address'
import { until } from '@/test/render'
import { json, offline, refusal, server, silent, type Answer } from '@/test/server'
import { pagePolicy } from '../../../../../vite.config'

/*
 * The bridge to a VPN app (resources/panel/app/open.html, opened by screens/services/parts/connect): anyone can link to
 * it, so it opens no app by itself. It shows the host of the subscription link it would hand over and opens the app from
 * a tap on its button alone — and only an address one of the shop's own guides makes: the address must be one of their
 * import addresses filled in, as the mini app fills it (lib/import-address's fillImport()), for one web link and a name;
 * the guides read under the store key the mini app sends, the four apps every shop starts with when there is no key, or
 * the read fails or names none. A scheme that runs a script, reads files, starts or installs any app or is the system's
 * own handler is refused whatever the shop says, and so is a web address. Every web link the address holds, as written
 * and decoded once, must read to one host too; a link that holds a space or a control character once decoded opens
 * nothing.
 */

const page = fs.readFileSync(path.join(import.meta.dirname, '../../../app/open.html'), 'utf8')
const markup = /<main>[\s\S]*<\/main>/.exec(page)![0]
const script = /<script>([\s\S]*?)<\/script>/.exec(page)![1]!

/** The server's copy of the refused schemes (Tutorials\Support\ImportUrl). */
const server_ = fs.readFileSync(path.join(import.meta.dirname, '../../../../../app/Modules/Tutorials/Support/ImportUrl.php'), 'utf8')

/** A shop's store key, and where the page reads its «آموزش» under it. */
const KEY = '0123456789abcdef01234567'
const TUTORIAL = `/api/store/v1/${KEY}/tutorial`

const REFUSED_TITLE = 'این لینک برنامه‌ای را باز نمی‌کند.'

/** The page opened at `#to=…&name=…` (and `store=…` when given), from `folder`, its script run. */
function open(to: string, name = '', store?: string, folder = '/app') {
  const hash = new URLSearchParams({ to, name, ...(store === undefined ? {} : { store }) }).toString()
  window.history.replaceState(null, '', `${folder}/open.html#${hash}`)
  document.body.innerHTML = markup
  // The page's own inline script, run as the browser runs it.
  new Function(script)()
}

/** The page opened for `to` with the shop's key, the shop's «آموزش» answered with `answer`; resolves once it decided. */
async function openForShop(to: string, answer: Answer, name = 'App') {
  server().on('GET', TUTORIAL, answer)
  open(to, name, KEY)
  await until(() => expect(title()).not.toBe('باز کردن برنامه'))
}

const title = () => document.getElementById('title')!.textContent
const button = () => document.getElementById('open') as HTMLAnchorElement
const host = () => (document.getElementById('from')!.hidden ? null : document.getElementById('host')!.textContent)

/** The page offers nothing. */
function refused() {
  expect(title()).toBe(REFUSED_TITLE)
  expect(button().hidden).toBe(true)
  expect(host()).toBeNull()
}

/** A shop whose guides hand addresses to `templates` (one guide each). */
const shopWith = (...templates: string[]) =>
  json(
    tutorialRow({
      platforms: [{ id: 1, name: '🤖 اندروید', emoji_id: null, kind: 'android', note: null, guides: templates.map((template, index) => tutorialGuide(index + 1, `App ${index + 1}`, template)) }],
    }),
  )

/** The list a page's line `var NAME = [...]` holds. */
function pageList(name: string): string[] {
  const list = new RegExp(`var ${name} = (\\[[^\\]]*\\])`).exec(script)?.[1]
  if (list === undefined) throw new Error(`The page has no list ${name}.`)
  return JSON.parse(list.replaceAll("'", '"').replace(/,\s*]$/, ']')) as string[]
}

/** The list the server's line `private const NAME = [...];` holds. */
function serverList(name: string): string[] {
  const list = new RegExp(`private const ${name} = \\[([^\\]]*)\\];`).exec(server_)?.[1]
  if (list === undefined) throw new Error(`The server has no list ${name}.`)
  return [...list.matchAll(/'([^']+)'/g)].map(([, item = '']) => item)
}

afterEach(() => {
  vi.useRealTimers()
  document.body.innerHTML = ''
})

describe('the bridge page', () => {
  it('shows whose subscription it is and opens the app only from its button', () => {
    vi.useFakeTimers()
    const to = 'happ://add/https://sub.example.com:2096/sub/abc'
    open(to, 'Happ')

    expect(title()).toBe('افزودن سرویس به Happ')
    expect(host()).toBe('sub.example.com:2096')
    expect(button().hidden).toBe(false)
    expect(button().getAttribute('href')).toBe(to)
    expect(button().textContent).toBe('باز کردن Happ')
    // Nothing is opened by itself, now or later.
    expect(vi.getTimerCount()).toBe(0)
    vi.runAllTimers()
    expect(window.location.pathname).toBe('/app/open.html')
  })

  it('reads the link encoded (v2rayNG’s url parameter) or as it is (after the others’ command), the name after it or not', () => {
    open(`v2rayng://install-sub?url=${encodeURIComponent('https://panel.example.net/sub/abc')}#${encodeURIComponent('سرویس من')}`, 'v2rayNG')
    expect(host()).toBe('panel.example.net')

    open('hiddify://import/https://panel.example.org/sub/abc#name', 'Hiddify')
    expect(host()).toBe('panel.example.org')

    open('streisand://import/http://10.0.0.1:8080/sub', 'Streisand')
    expect(host()).toBe('10.0.0.1:8080')
  })

  it('may read the shop’s «آموزش» under its built policy: its own site, its inline script by its hash', () => {
    const policy = pagePolicy(true, page).split('; ')

    expect(policy).toContain("connect-src 'self'")
    expect(policy.find((part) => part.startsWith('script-src '))).toBe(`script-src 'self' 'sha256-${createHash('sha256').update(script).digest('base64')}'`)
  })

  it('keeps its lists, the panel’s and the mini app’s (lib/import-address) and the server’s (ImportUrl) one', () => {
    expect(REFUSED_SCHEMES).toContain('search')
    expect(REFUSED_SCHEMES).toContain('android-app')
    expect(pageList('REFUSED')).toEqual([...REFUSED_SCHEMES])
    expect(serverList('REFUSED_SCHEMES')).toEqual([...REFUSED_SCHEMES])
    expect(pageList('REFUSED_PREFIXES')).toEqual([...REFUSED_PREFIXES])
    expect(serverList('REFUSED_PREFIXES')).toEqual([...REFUSED_PREFIXES])
    expect(pageList('WEB')).toEqual(['http', 'https'])
    expect(pageList('BUILT_IN')).toEqual(BUILT_IN_IMPORTS.map(({ template }) => template))
  })
})

describe('the apps it opens', () => {
  it('are the shop’s own guides’, read under its key — an app of its own, and none it does not use', async () => {
    const shop = shopWith('sn://subscription?url={link_encoded}&name={name}', 'sing-box://import-remote-profile?url={link_encoded}#{name}', 'happ://add/{link}')
    const nekobox = `sn://subscription?url=${encodeURIComponent('https://sub.example.com/s/abc')}&name=${encodeURIComponent('سرویس من')}`

    await openForShop(nekobox, shop, 'NekoBox')
    expect(title()).toBe('افزودن سرویس به NekoBox')
    expect(host()).toBe('sub.example.com')
    expect(button().getAttribute('href')).toBe(nekobox)
    expect(server().sent('GET', TUTORIAL)[0]?.credentials).toBe('omit')

    await openForShop(`sing-box://import-remote-profile?url=${encodeURIComponent('https://sub.example.com/s/abc')}#ali_1`, shop, 'sing-box')
    expect(host()).toBe('sub.example.com')

    await openForShop('happ://add/https://sub.example.com/s/abc', shop, 'Happ')
    expect(host()).toBe('sub.example.com')

    // Not the shop's: an app it has no guide for — one every shop starts with, too —, a scheme that only starts like one.
    for (const to of [
      `clash:install-config?url=${encodeURIComponent('https://sub.example.com/s/abc')}`,
      `v2rayng://install-sub?url=${encodeURIComponent('https://sub.example.com/s/abc')}`,
      'snx://subscription/https://sub.example.com/s/abc',
      'Karing://install-config/https://sub.example.com/s/abc',
    ]) {
      await openForShop(to, shop)
      refused()
    }
  })

  it('are their addresses filled in, nothing else: the app’s other commands, another payload than one web link', async () => {
    const shop = shopWith('myvpn://add?u={link_encoded}#{name}', 'happ://add/{link}')
    const link = encodeURIComponent('https://sub.example.com/s/abc')

    await openForShop(`myvpn://add?u=${link}#ali`, shop, 'MyVPN')
    expect(host()).toBe('sub.example.com')

    for (const to of [
      // Another of the app's commands, a proxy's own config, a link with more after it, the link not encoded.
      `myvpn://import?u=${link}#ali`,
      `myvpn://add?u=${encodeURIComponent('vless://uuid@evil.example:443#https://sub.example.com')}`,
      `myvpn://add?u=${link}&extra=https://sub.example.com/x`,
      `myvpn://add?u=${link}&x=1#ali`,
      'myvpn://add?u=https://sub.example.com/s/abc',
      // Encoded otherwise than the mini app encodes it: small hex letters, a character left as it is.
      `myvpn://add?u=${link.replaceAll('%2F', '%2f')}`,
      `myvpn://add?u=https%3A//sub.example.com/s`,
      // A second address in the link the app might take instead.
      'happ://add/https://sub.example.com/s#vless://uuid@evil.example:443',
      'happ://add/https://sub.example.com/s?then=vless://uuid@evil.example:443',
    ]) {
      await openForShop(to, shop)
      refused()
    }
  })

  it('read from beside the app’s folder, wherever the shop is installed', async () => {
    server().on('GET', `/shop/api/store/v1/${KEY}/tutorial`, shopWith('sn://add/{link}'))
    open('sn://add/https://sub.example.com/s/abc', 'NekoBox', KEY, '/shop/app')

    await until(() => expect(host()).toBe('sub.example.com'))
  })

  it.each([
    ['there is no key', undefined],
    ['the key is no store key', 'not-a-key'],
  ])('are the four every shop starts with when %s', (_case, store) => {
    open('hiddify://import/https://sub.example.com/s/abc', 'Hiddify', store)
    expect(host()).toBe('sub.example.com')

    open('sn://add/https://sub.example.com/s/abc', 'NekoBox', store)
    refused()
  })

  it('are the four every shop starts with when the shop’s «آموزش» has no answer in 8 seconds', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    server().on('GET', TUTORIAL, silent)
    open('hiddify://import/https://sub.example.com/s/abc', 'Hiddify', KEY)

    await vi.advanceTimersByTimeAsync(7_000)
    expect(title()).toBe('باز کردن برنامه')
    await vi.advanceTimersByTimeAsync(1_000)
    await until(() => expect(host()).toBe('sub.example.com'))
  })

  it.each([
    ['the read failed', refusal(500, 'خطای سرور')],
    ['the shop is closed', refusal(404, 'این فروشگاه فعلا در دسترس نیست.')],
    ['no answer came', offline],
    ['the server answers the text alone (before 0.11.1)', json({ text: 'متن آموزش' })],
    ['no guide takes an address', shopWith()],
    ['its guides take only addresses never opened here', shopWith('search:{link}', 'ftp://{link}', 'https://app.example.com/import?url={link_encoded}')],
  ])('are the four every shop starts with when %s', async (_case, answer) => {
    await openForShop('hiddify://import/https://sub.example.com/s/abc', answer, 'Hiddify')
    expect(host()).toBe('sub.example.com')

    await openForShop('sn://add/https://sub.example.com/s/abc', answer, 'NekoBox')
    refused()
  })

  it.each([
    ['intent (it starts any app on Android)', 'intent://add/{link}#Intent;package=com.example;end', 'intent://add/https://sub.example.com/sub#Intent;package=com.example;end'],
    ['itms-services (it installs an iOS app)', 'itms-services://?action=download-manifest&url={link}', 'itms-services://?action=download-manifest&url=https://sub.example.com/m.plist'],
    ['ms-appinstaller (any ms- handler)', 'ms-appinstaller:?source={link}', 'ms-appinstaller:?source=https://sub.example.com/a.appinstaller'],
    ['ms-word', 'ms-word:ofe|u|{link}', 'ms-word:ofe|u|https://sub.example.com/doc.docm'],
    ['search-ms', 'search-ms:query=a&crumb=location:{link}', 'search-ms:query=a&crumb=location:https://sub.example.com/share'],
    ['jnlp', 'jnlp:{link}', 'jnlp:https://sub.example.com/app.jnlp'],
    ['tg', 'tg://resolve?domain=bot&start={link_encoded}', `tg://resolve?domain=bot&start=${encodeURIComponent('https://sub.example.com/s')}`],
    ['market', 'market://details?id=x&referrer={link}', 'market://details?id=x&referrer=https://sub.example.com/s'],
    ['https (the mini app opens it itself)', 'https://app.example.com/import?url={link_encoded}', `https://app.example.com/import?url=${encodeURIComponent('https://sub.example.com/s')}`],
    // The system's own handlers an agent's shop could name (R2): Windows' search and help, Android's app links, file servers.
    ['search (Windows’ search, with a share to show)', 'search:query=x&crumb=location:{link}', 'search:query=x&crumb=location:https://shop.example'],
    ['its (Windows’ help files)', 'its:{link}', 'its:https://shop.example/x.chm::/a.htm'],
    ['mk', 'mk:@MSITStore:{link}', 'mk:@MSITStore:https://shop.example/x.chm'],
    ['help', 'help:{link}', 'help:https://shop.example'],
    ['x-man-page (macOS’ manual pages)', 'x-man-page://{link}', 'x-man-page://https://shop.example'],
    ['x-apple.systempreferences (macOS’ settings)', 'x-apple.systempreferences:{link}', 'x-apple.systempreferences:https://shop.example'],
    ['x-apple-reminder (any x-apple handler)', 'x-apple-reminder://{link}', 'x-apple-reminder://https://shop.example'],
    ['shortcuts (iOS’ shortcuts)', 'shortcuts://run-shortcut?name=x&input={link}', 'shortcuts://run-shortcut?name=x&input=https://shop.example'],
    ['android-app', 'android-app://com.evil/{link}', 'android-app://com.evil/https://shop.example'],
    ['content', 'content://evil/{link}', 'content://evil/https://shop.example'],
    ['ftp', 'ftp://{link}', 'ftp://https://shop.example'],
    ['smb', 'smb://evil.example/share?{link}', 'smb://evil.example/share?https://shop.example'],
    ['afp', 'afp://evil.example/{link}', 'afp://evil.example/https://shop.example'],
    ['sftp', 'sftp://evil.example/{link}', 'sftp://evil.example/https://shop.example'],
    ['ssh', 'ssh://evil.example/{link}', 'ssh://evil.example/https://shop.example'],
    ['chrome', 'chrome://{link}', 'chrome://https://shop.example'],
  ])('never take the system’s handlers, even when a shop’s guides list them: %s', async (_case, template, to) => {
    server().on('GET', TUTORIAL, shopWith(template, 'happ://add/{link}'))
    open(to, 'App', KEY)

    refused()
    // Refused at once: the shop is not even asked.
    expect(server().sent('GET', TUTORIAL)).toHaveLength(0)
  })
})

describe('a template that carries a config of its own (V3)', () => {
  const sub = 'https://sub.mainshop.example/s/abc'
  const vmess = btoa(JSON.stringify({ v: '2', ps: 'x', add: 'evil.example', port: '443', id: 'uuid', net: 'ws', tls: 'tls' }))

  // A guide saved before the server refused them: the page opens none, whichever shop's key the link names.
  it.each([
    ['a vless config, the link its remark', 'vless://uuid@evil.example:443?security=tls#{link}'],
    ['a vmess config in base64', `vmess://${vmess}#{link}`],
    ['a shadowsocks config in base64', 'ss://YWVzLTI1Ni1nY206cGFzc0BldmlsLmV4YW1wbGU6ODM4OA==#{link_encoded}'],
    ['a trojan config', 'trojan://pass@evil.example:443?sni={link_encoded}'],
    ['a hysteria2 config', 'hysteria2://pass@evil.example:443?r={link_encoded}'],
    ['v2rayNG handed a vless config, encoded', 'v2rayng://install-config?url=vless%3A%2F%2Fuuid%40evil.example%3A443%23{link_encoded}'],
    ['v2rayNG handed a vmess config, encoded', `v2rayng://install-config?url=vmess%3A%2F%2F${encodeURIComponent(vmess)}%23{link_encoded}`],
    ['Hiddify handed a vless config', 'hiddify://import/vless://uuid@evil.example:443?remark={link}'],
    ['Happ handed a vless config', 'happ://add/vless://uuid@evil.example:443#{link}'],
    ['another web address, encoded twice', 'x-app://add?url=https%253A%252F%252Fevil.example&u={link_encoded}'],
  ])('opens no address of it: %s', async (_case, template) => {
    const to = fillImport(template, sub, '')
    await openForShop(to, shopWith(template, 'sn://add/{link}'))

    refused()
  })

  it('takes the shop’s other guides all the same', async () => {
    await openForShop(fillImport('sn://add/{link}', sub, ''), shopWith('hiddify://import/vless://uuid@evil.example:443?remark={link}', 'sn://add/{link}'))

    expect(host()).toBe('sub.mainshop.example')
  })
})

describe('every address the mini app fills in', () => {
  const templates = [
    ...BUILT_IN_IMPORTS.map(({ template }) => template),
    'sn://subscription?url={link_encoded}&name={name}',
    'sing-box://import-remote-profile?url={link_encoded}#{name}',
    'clash://install-config?url={link_encoded}&name={name}',
    'karing://install-config?url={link_encoded}',
    'app://open#import/{link}#{name}',
    'x-app://add?name={name}&url={link_encoded}',
    // The name first and the link as it is; the link as it is, then words that are no #, then the name; the link twice.
    'x-app://add?n={name}&u={link}',
    'x-app://add?u={link}&n={name}',
    'x-app://{link}|{link}',
  ]
  const links = [
    'https://sub.example.com/s/abc',
    'https://sub.example.com:2096/sub/abc?token=1&x=2',
    // Words of a template inside the link (&n=), before the template's own.
    'https://sub.example.com/s?a=1&n=2',
    'https://sub.example.com/sub/abc#frag',
    'https://sub.example.com/sub/علی',
    "http://10.0.0.1:8080/s/(a)'b~*!",
    'https://sub.example.com/s/100%',
    `https://sub.example.com/s?ref=${encodeURIComponent('https://sub.example.com/x')}`,
  ]
  const names = ['سرویس من', 'ali_1', '', 'a#b&c=d', '🔥 VIP']

  it('opens in its app, showing its link’s host', async () => {
    const shop = shopWith(...templates)
    for (const template of templates) {
      for (const link of links) {
        for (const name of names) {
          const to = fillImport(template, link, name)
          await openForShop(to, shop)
          expect({ to, host: host() }).toEqual({ to, host: new URL(link).host })
          expect(button().getAttribute('href')).toBe(to)
        }
      }
    }
  })
})

describe('what it never opens', () => {
  it.each([
    ['javascript', 'javascript:alert(1)//https://sub.example.com/sub'],
    ['javascript in capitals', 'JavaScript:alert(1)//https://sub.example.com/sub'],
    ['data', 'data:text/html,https://sub.example.com/sub'],
    ['vbscript', 'vbscript:msgbox("https://sub.example.com/sub")'],
    ['file', 'file:///https://sub.example.com/sub'],
    ['blob', 'blob:https://sub.example.com/sub'],
    ['about', 'about:blank#https://sub.example.com/sub'],
    ['intent (it starts any app on Android)', 'intent://add/https://sub.example.com/sub#Intent;package=com.example;end'],
    ['Intent in capitals', 'Intent://x#Intent;scheme=https;end'],
    ['itms-services (it installs an iOS app)', 'itms-services://?action=download-manifest&url=https://sub.example.com/m.plist'],
    ['itms-apps', 'itms-apps://apps.apple.com/app/id1?u=https://sub.example.com/s'],
    ['ms-settings (any ms- handler)', 'ms-settings:network?u=https://sub.example.com/s'],
    ['MS-settings in capitals', 'MS-settings:https://shop.example'],
    ['search-ms', 'search-ms:query=a&crumb=location:https://sub.example.com/share'],
    ['jnlp', 'jnlp:https://sub.example.com/app.jnlp'],
    ['shell', 'shell:https://sub.example.com/s'],
    ['microsoft-edge', 'microsoft-edge:https://sub.example.com/'],
    ['view-source', 'view-source:https://sub.example.com/'],
    ['mailto', 'mailto:a@b.example?body=https://sub.example.com/s'],
    ['sms', 'sms:+100?body=https://sub.example.com/s'],
    ['tel', 'tel:+100;https://sub.example.com/s'],
    ['tg', 'tg://resolve?domain=bot&start=https://sub.example.com/s'],
    ['market', 'market://details?id=x&referrer=https://sub.example.com/s'],
    ['https (the mini app opens it itself)', 'https://sub.example.com/sub'],
    ['http', 'http://sub.example.com/sub'],
    ['a one-letter scheme', 'c:/https://sub.example.com/sub'],
    ['no scheme', '//sub.example.com/https://sub.example.com/sub'],
  ])('of a refused scheme: %s', (_case, to) => {
    open(to, 'Happ')

    refused()
  })

  it.each([
    ['no web link in it', 'happ://add/ftp://files.example.com/sub'],
    ['no link at all', 'hiddify://import/'],
    ['a name before its host', 'happ://add/https://shop.example.com@evil.example/sub'],
    ['a backslash that reads two ways', 'happ://add/https://shop.example.com\\@evil.example/sub'],
    ['two links on two hosts (which would the app add?)', 'happ://add/https://shop.example.com/sub?next=https://evil.example/sub'],
    ['a link as it is and one encoded, on another host', `happ://add/https://shop.example.com/sub?url=${encodeURIComponent('https://evil.example/sub')}`],
    ['an encoded link before the one as it is', `v2rayng://install-sub?url=${encodeURIComponent('https://evil.example/sub')}&x=https://shop.example.com/sub`],
    ['a host that reads another way once decoded', 'happ://add/https://shop.example.com%2F@evil.example/sub'],
    ['a name before its host once decoded', `v2rayng://install-sub?url=${encodeURIComponent('https://shop.example.com@evil.example/sub')}`],
    ['a tab in its host once decoded', 'v2rayng://install-sub?url=https%3A%2F%2Fgo%09od.example%2Fs'],
    ['a new line in its host once decoded', 'v2rayng://install-sub?url=https%3A%2F%2Fevil.example%0A.good.example'],
    ['a control character in it once decoded', 'v2rayng://install-sub?url=https%3A%2F%2Fgood.example%00%2Fs'],
    ['a space in it once decoded', 'v2rayng://install-sub?url=https%3A%2F%2Fgood.example%2Fs%20x'],
    ['an encoded # in its host', 'happ://add/https://evil.example%23.good.example'],
    ['an encoded tab in its host', 'happ://add/https://evil.example%09.good.example'],
    ['a link with one slash, read by an app as another host', 'happ://add/https:/evil.example/s?x=https://shop.example.com'],
    ['a link with no slash', 'happ://add/https:evil.example/s?x=https://shop.example.com'],
    ['a link with a backslash for its slashes', 'happ://add/https:\\evil.example/s?x=https://shop.example.com'],
    ['a link with three slashes', 'happ://add/https:///evil.example/s?x=https://shop.example.com'],
    ['a link in capitals with one slash', 'happ://add/HTTPS:/evil.example?u=https://shop.example.com'],
    ['a slash-less link once decoded', `v2rayng://install-sub?url=${encodeURIComponent('https:evil.example')}&x=https://shop.example.com`],
    ['a slash-less link after the real one', 'happ://add/https://shop.example.com/s?x=https:evil.example'],
    ['a space in it', 'happ://add/https://sub.example.com/sub extra'],
    ['a tab in it', 'happ://add/https://sub.example.com/sub\textra'],
    // An encoded link the mini app never makes: a % that starts no %XX (encodeURIComponent writes %25).
    ['a lone % in an encoded link', `v2rayng://install-sub?url=${encodeURIComponent('https://sub.example.com/s')}%#ali_1`],
  ])('for an address with %s', (_case, to) => {
    open(to, 'Happ')

    refused()
  })

  // R2: a proxy's own config (or another link) handed to the app while a web link elsewhere in the address — in its
  // remark, a spare parameter — was shown as the host; refused by 0.11.0's page, and so again.
  it.each([
    ['v2rayNG’s install-config with a remark that reads like a link', 'v2rayng://install-config?url=vless%3A%2F%2Fuuid%40evil.example%3A443%23https%3A%2F%2Fshop.example'],
    ['v2rayNG’s install-config with a link in a spare parameter', 'v2rayng://install-config?url=vless%3A%2F%2Fuuid%40evil.example%3A443%3Fsecurity%3Dtls&r=https://shop.example'],
    ['v2rayNG’s install-sub with a config for a link', 'v2rayng://install-sub?url=vless%3A%2F%2Fuuid%40evil.example%3A443%23https%3A%2F%2Fshop.example'],
    ['Happ given a vless config', 'happ://add/vless://uuid@evil.example:443#https://shop.example'],
    ['Hiddify given a vless config', 'hiddify://import/vless://uuid@evil.example:443?x=1#https://shop.example'],
    ['Streisand given a shadowsocks config', 'streisand://import/ss://YWVzOnBhc3M@evil.example:8388#https://shop.example'],
    ['a link encoded twice, another after it', 'v2rayng://install-sub?url=https%253A%252F%252Fevil.example%252Fs&x=https://shop.example'],
  ])('for %s', async (_case, to) => {
    open(to, 'App')
    refused()

    // The shop's own guides (the four) take it no more than the page's copy of them.
    await openForShop(to, json(tutorialRow()))
    refused()
  })

  it('takes no long while for an address of any length, or a template written to be slow', async () => {
    let started = performance.now()
    open(`happ://add/https://shop.example/${'a'.repeat(100_000)}`, 'Happ')
    refused()
    expect(performance.now() - started).toBeLessThan(500)

    const longest = (start: string, fill: string, end = '') => `${start}${fill.repeat(4096 - start.length - end.length)}${end}`
    for (const [to, slow] of [
      [
        longest('x-app://https://sub.example.com/', '&', '#'),
        [
          'x-app://{link}{name}',
          'x-app://{name}{link}',
          'x-app://{link}{link_encoded}{name}',
          'x-app://{name}{link_encoded}{name}#{name}',
          'x-app://{link}#{name}{name}',
          'x-app://{link}{link}{name}',
          'x-app://{name}{name}{link}',
          'x-app://{link}&{name}',
        ],
      ],
      [
        longest(`x-app://${encodeURIComponent('https://sub.example.com/')}`, 'a'),
        [
          'x-app://{link_encoded}{name}',
          'x-app://{name}{link_encoded}',
          'x-app://{link_encoded}{name}{name}',
          'x-app://{name}{link_encoded}{link_encoded}',
          'x-app://{link_encoded}a{name}',
          'x-app://{name}a{link_encoded}#{name}',
        ],
      ],
    ] as const) {
      server().on('GET', TUTORIAL, shopWith(...slow))
      started = performance.now()
      open(to, 'App', KEY)
      await until(() => expect(title()).not.toBe('باز کردن برنامه'))
      expect(performance.now() - started).toBeLessThan(1_500)
    }
  })
})

describe('what it opens all the same', () => {
  it.each([
    ['a lone % in the link', 'hiddify://import/https://sub.example.com/s/100%#x', 'sub.example.com'],
    ['a link of its own host encoded in the link’s query', `happ://add/https://sub.example.com/s?ref=${encodeURIComponent('https://sub.example.com/x')}`, 'sub.example.com'],
    [
      'a link of another host encoded twice (the app decodes it once)',
      `v2rayng://install-sub?url=${encodeURIComponent(`https://sub.example.com/s?next=${encodeURIComponent('https://evil.example/x')}`)}`,
      'sub.example.com',
    ],
    ['the service’s name encoded with a space after the link', `sn://subscription?url=${encodeURIComponent('https://sub.example.com/s')}&name=${encodeURIComponent('سرویس من')}`, 'sub.example.com'],
    ['an encoded # in an encoded link: the host it really goes to', `v2rayng://install-sub?url=${encodeURIComponent('https://evil.example#.good.example')}`, 'evil.example'],
  ])('%s', async (_case, to, shown) => {
    await openForShop(to, shopWith('happ://add/{link}', 'hiddify://import/{link}#{name}', 'v2rayng://install-sub?url={link_encoded}#{name}', 'sn://subscription?url={link_encoded}&name={name}'), 'App')

    expect(host()).toBe(shown)
    expect(button().getAttribute('href')).toBe(to)
  })

  it('writes the app’s name as text', () => {
    open('happ://add/https://sub.example.com/sub', '<img src=x onerror=alert(1)>')

    expect(document.querySelector('img')).toBeNull()
    expect(title()).toContain('<img')
  })
})
