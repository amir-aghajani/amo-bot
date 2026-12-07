import { formatNumber } from '@/lib/format'

/*
 * A service's config links (vless://, vmess://, trojan:// … — each one way in, as its panel gives it) as the panels and
 * the mini app show them: what a config calls itself (ConfigLinks::name() on the PHP side: its `#…` decoded, or a vmess
 * config's `ps`), its protocol in a word, and all of them as one text for an app that imports many at once. And what a
 * server hands its customers for a service («تحویل سرویس»), in the words of the server form.
 */

/** What a server hands its customers for a service: its subscription link, the client's configs, or both. */
export type Delivery = 'subscription' | 'configs' | 'both'

/** Each delivery as the server form names it (Providers\Enums\Delivery::label()). */
export const DELIVERY_LABELS: Record<Delivery, string> = {
  subscription: 'لینک اشتراک',
  configs: 'کانفیگ',
  both: 'لینک اشتراک و کانفیگ',
}

/** What the customer holds of a service by its delivery, as a phrase: «لینک اشتراک», «کانفیگ‌ها», «لینک اشتراک و کانفیگ‌ها». */
export const HANDED_WORDS: Record<Delivery, string> = {
  subscription: 'لینک اشتراک',
  configs: 'کانفیگ‌ها',
  both: 'لینک اشتراک و کانفیگ‌ها',
}

/** Whether the delivery hands over the subscription link. */
export const handsLink = (delivery: Delivery): boolean => delivery !== 'configs'

/** Whether the delivery hands over the configs. */
export const handsConfigs = (delivery: Delivery): boolean => delivery !== 'subscription'

/** Each scheme's protocol in its own spelling; any other scheme is shown in capitals. */
const PROTOCOLS: Record<string, string> = {
  vless: 'VLESS',
  vmess: 'VMess',
  trojan: 'Trojan',
  ss: 'Shadowsocks',
  ssr: 'ShadowsocksR',
  hysteria: 'Hysteria',
  hysteria2: 'Hysteria2',
  hy2: 'Hysteria2',
  tuic: 'TUIC',
  wireguard: 'WireGuard',
  wg: 'WireGuard',
  anytls: 'AnyTLS',
  socks: 'SOCKS',
  shadowtls: 'ShadowTLS',
  juicity: 'Juicity',
  mieru: 'Mieru',
}

/** Base64 in either alphabet, padded or not, read as UTF-8 text; null when it is neither. */
function base64Text(text: string): string | null {
  const bare = text
    .trim()
    .replace(/-/g, '+')
    .replace(/_/g, '/')
    .replace(/={1,2}$/, '')
  if (bare === '' || !/^[A-Za-z0-9+/]+$/.test(bare)) return null
  try {
    const binary = atob(bare + '='.repeat((4 - (bare.length % 4)) % 4))
    return new TextDecoder('utf-8', { fatal: true }).decode(Uint8Array.from(binary, (char) => char.charCodeAt(0)))
  } catch {
    return null
  }
}

/** A vmess config's JSON (base64 after its scheme); null for any other config, or one of the `uuid@host` form. */
function vmessOf(link: string): Record<string, unknown> | null {
  if (!/^vmess:\/\//i.test(link)) return null
  const body = link.slice('vmess://'.length).replace(/[?#][\s\S]*$/, '')
  if (body.includes('@')) return null
  const text = base64Text(body)
  if (text === null) return null
  try {
    const parsed: unknown = JSON.parse(text)
    return typeof parsed === 'object' && parsed !== null && !Array.isArray(parsed) ? (parsed as Record<string, unknown>) : null
  } catch {
    return null
  }
}

/**
 * Percent escapes decoded as PHP's rawurldecode() decodes them: a `%` that starts no escape (`100%`, `%zz`) kept as it is;
 * null — never a throw — when the escapes make no UTF-8 (half a character), where ConfigLinks::name() gives none.
 */
function decodeEscapes(text: string): string | null {
  let broken = false
  const decoded = text.replace(/(?:%[0-9A-Fa-f]{2})+/g, (run) => {
    try {
      return decodeURIComponent(run)
    } catch {
      broken = true
      return run
    }
  })
  return broken ? null : decoded
}

/** What the config calls itself — its `#…` decoded, or a vmess config's `ps` —; null for none. */
export function configName(link: string): string | null {
  const vmess = vmessOf(link)
  const raw = vmess !== null ? vmess.ps : link.indexOf('#') === -1 ? null : decodeEscapes(link.slice(link.indexOf('#') + 1))
  if (typeof raw !== 'string') return null
  // On one line, as ConfigLinks::name() reads it: control characters and runs of blanks are one space.
  const name = raw.replace(/[\p{Cc}\s]+/gu, ' ').trim()
  return name === '' ? null : name
}

/** The config's protocol in a word («VLESS», «Hysteria2»): its scheme's; empty for text that is no config. */
export function configProtocol(link: string): string {
  const scheme = /^([a-z][a-z0-9+.-]*):\/\//i.exec(link.trim())?.[1]?.toLowerCase()
  if (scheme === undefined) return ''
  return PROTOCOLS[scheme] ?? scheme.toUpperCase()
}

/** The config's title in a list: its own name, else its place («کانفیگ ۲», `index` counted from 0). */
export function configTitle(link: string, index: number): string {
  return configName(link) ?? `کانفیگ ${formatNumber(index + 1)}`
}

/** Every config as one text, a line each: what an app that imports several from the clipboard takes. */
export function configsText(configs: readonly string[]): string {
  return configs.join('\n')
}
