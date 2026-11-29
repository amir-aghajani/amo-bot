import { describe, expect, it, vi } from 'vitest'
import { deviceFirst, deviceKind, importable, importAddress, splitEmoji } from '@/apps/app/parts/tutorial'
import * as app from '@/apps/app/test/app'
import { tutorialRow } from '@/apps/app/test/rows'

vi.mock('@/apps/app/config', () => import('@/apps/app/test/config'))

/*
 * The shop's «آموزش» as the app reads it (apps/app/parts/tutorial): the customer's device, by Telegram's word for its
 * client or the browser's; its platforms first; and a guide's import address filled in with a service's link and name —
 * the apps every shop starts with exactly as «اتصال سریع» opened them before 0.11.1 —, an address of a scheme that runs a
 * script, reads files or starts any app refused whatever the server let through.
 */

const LINK = 'https://sub.example.net/sub/3d9e6b1f0a72'

/** The browser says it is `agent`, on a screen of `touches` touch points. */
function browser(agent: string, touches = 0) {
  vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue(agent)
  vi.spyOn(navigator, 'maxTouchPoints', 'get').mockReturnValue(touches)
}

describe('the customer’s device', () => {
  it.each([
    ['android', 'android'],
    ['android_x', 'android'],
    ['ios', 'ios'],
    ['macos', 'macos'],
    ['unigram', 'windows'],
  ] as const)('is Telegram’s word for its client: %s', (platform, kind) => {
    browser('Mozilla/5.0 (X11; Linux x86_64)')
    app.telegram({ platform })

    expect(deviceKind()).toBe(kind)
  })

  it.each([
    ['an Android phone (it says Linux too)', 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36', 0, 'android'],
    ['an iPhone', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148', 5, 'ios'],
    ['an iPad that says Macintosh', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.1 Safari/605.1.15', 5, 'ios'],
    ['a Mac', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.1 Safari/605.1.15', 0, 'macos'],
    ['Windows', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36', 0, 'windows'],
    ['Linux', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36', 0, 'linux'],
    ['nothing it knows', 'Mozilla/5.0 (PlayStation 5) AppleWebKit/605.1.15', 0, null],
  ] as const)('else the browser’s: %s', (_case, agent, touches, kind) => {
    browser(agent, touches)

    expect(deviceKind()).toBe(kind)
  })

  it('reads the browser where Telegram’s client runs on several systems (Telegram Desktop, the web)', () => {
    browser('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15')
    app.telegram({ platform: 'tdesktop' })

    expect(deviceKind()).toBe('macos')
  })

  it('puts its platforms first, the rest after them, each in the shop’s order', () => {
    const platforms = tutorialRow().platforms

    expect(deviceFirst(platforms, 'windows').map((platform) => platform.id)).toEqual([3, 1, 2, 4])
    expect(deviceFirst(platforms, 'linux').map((platform) => platform.id)).toEqual([1, 2, 3, 4])
    expect(deviceFirst(platforms, null).map((platform) => platform.id)).toEqual([1, 2, 3, 4])
  })
})

describe('an import address', () => {
  it('fills in the apps every shop starts with as «اتصال سریع» opened them before', () => {
    expect(importAddress('v2rayng://install-sub?url={link_encoded}#{name}', LINK, 'ali_1')).toBe(`v2rayng://install-sub?url=${encodeURIComponent(LINK)}#ali_1`)
    expect(importAddress('happ://add/{link}', LINK, 'ali_1')).toBe(`happ://add/${LINK}`)
    expect(importAddress('hiddify://import/{link}#{name}', LINK, 'ali_1')).toBe(`hiddify://import/${LINK}#ali_1`)
    expect(importAddress('streisand://import/{link}#{name}', LINK, 'ali_1')).toBe(`streisand://import/${LINK}#ali_1`)
  })

  it('encodes the service’s name, and the link where asked', () => {
    expect(importAddress('app://add?url={link_encoded}&name={name}', 'https://sub.example.net/s?a=1&b=2', 'سرویس من')).toBe(
      `app://add?url=${encodeURIComponent('https://sub.example.net/s?a=1&b=2')}&name=${encodeURIComponent('سرویس من')}`,
    )
  })

  it('leaves off a trailing #{name} when what comes before it has a # of its own — not when the link is encoded', () => {
    const link = `${LINK}#Germany`

    expect(importAddress('hiddify://import/{link}#{name}', link, 'ali_1')).toBe(`hiddify://import/${link}`)
    expect(importAddress('v2rayng://install-sub?url={link_encoded}#{name}', link, 'ali_1')).toBe(`v2rayng://install-sub?url=${encodeURIComponent(link)}#ali_1`)
    // A #{name} elsewhere is filled in all the same.
    expect(importAddress('app://add/{link}?label=#{name}&x=1', link, 'ali_1')).toBe(`app://add/${link}?label=#ali_1&x=1`)
  })

  it('fills in each placeholder once: a link that holds one, or a replacement pattern, is handed over as it is', () => {
    const link = 'https://sub.example.net/{name}/$&/$1'

    expect(importAddress('happ://add/{link}', link, 'ali_1')).toBe(`happ://add/${link}`)
    expect(importAddress('app://{link_encoded}/{name}', link, '$&')).toBe(`app://${encodeURIComponent(link)}/${encodeURIComponent('$&')}`)
  })

  it.each([
    ['javascript', 'javascript:alert(1)//{link}'],
    ['javascript in capitals', 'JavaScript:alert(1)//{link}'],
    ['data', 'data:text/html,<script>alert(1)</script>{link}'],
    ['vbscript', 'vbscript:msgbox({link})'],
    ['file', 'file:///etc/passwd?{link}'],
    ['blob', 'blob:https://evil.example/{link}'],
    ['about', 'about:blank#{link}'],
    ['intent (it starts any app on Android)', 'intent://add/{link}#Intent;scheme=happ;package=com.example;end'],
    ['no scheme', '//evil.example/{link}'],
    ['a one-letter scheme (a drive)', 'c:/{link}'],
    ['no link in it', 'happ://add/{name}'],
    // The server's rules, held here too (lib/import-address): one list of schemes for the panel, the app and its bridge.
    ['an iOS app install', 'itms-services://?action=download-manifest&url={link}'],
    ['a Windows handler (ms-)', 'ms-appinstaller:?source={link}'],
    ['Windows search', 'search-ms:query=a&crumb=location:{link}'],
    ['a Java app', 'jnlp:{link}'],
    ['Telegram', 'tg://resolve?domain=bot&start={link_encoded}'],
    ['a scheme in capitals', 'Happ://add/{link}'],
    ['a space in it', 'happ://add/ {link}'],
    ['a placeholder it does not fill', 'happ://add/{link}{foo}'],
  ])('refuses one of %s', (_case, template) => {
    expect(importable(template)).toBe(false)
    expect(importAddress(template, LINK, 'ali_1')).toBeNull()
  })

  it('takes an app’s own web address', () => {
    expect(importAddress('https://app.example.com/import?url={link_encoded}', LINK, 'ali_1')).toBe(`https://app.example.com/import?url=${encodeURIComponent(LINK)}`)
  })
})

describe('a name’s leading emoji', () => {
  it('is told apart from its words', () => {
    expect(splitEmoji('🤖 اندروید')).toEqual({ emoji: '🤖', words: 'اندروید' })
    expect(splitEmoji('🖥️ ویندوز')).toEqual({ emoji: '🖥️', words: 'ویندوز' })
    expect(splitEmoji('v2rayNG')).toEqual({ emoji: '', words: 'v2rayNG' })
  })
})
