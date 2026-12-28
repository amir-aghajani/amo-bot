import type { FieldDescription, ServerRow } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'

/*
 * A service's config links (vless://, vmess://, trojan:// … — each one way in, as its panel gives it) as the panels and
 * the mini app show them: what a config calls itself (ConfigLinks::name() on the PHP side: its `#…` decoded, or a vmess
 * config's `ps`), its protocol in a word, and all of them as one text for an app that imports many at once — and one that
 * is a file (Providers\Support\ConfigFile), read back into its name and its text. And what a server hands its customers
 * for a service («تحویل سرویس»), in the words of the server form.
 */

/** What a server hands its customers for a service: its subscription link, the client's configs, both, or the username and password — alone or beside the link. */
export type Delivery = ServerRow['delivery']

/** Each delivery as the server form names it (Providers\Enums\Delivery::label()). */
export const DELIVERY_LABELS: Record<Delivery, string> = {
  subscription: 'لینک اشتراک',
  configs: 'کانفیگ',
  both: 'لینک اشتراک و کانفیگ',
  credentials: 'نام کاربری و رمز',
  subscription_credentials: 'لینک اشتراک و نام کاربری و رمز',
}

/** What the customer holds of a service by its delivery, as a phrase: «لینک اشتراک», «کانفیگ‌ها», «نام کاربری و رمز» … */
export const HANDED_WORDS: Record<Delivery, string> = {
  subscription: 'لینک اشتراک',
  configs: 'کانفیگ‌ها',
  both: 'لینک اشتراک و کانفیگ‌ها',
  credentials: 'نام کاربری و رمز',
  subscription_credentials: 'لینک اشتراک و نام کاربری و رمز',
}

/** Whether the delivery hands over the subscription link (Delivery::link()). */
export const handsLink = (delivery: Delivery): boolean => delivery === 'subscription' || delivery === 'both' || delivery === 'subscription_credentials'

/** Whether the delivery hands over the configs (Delivery::configs()). */
export const handsConfigs = (delivery: Delivery): boolean => delivery === 'configs' || delivery === 'both'

/** Whether the delivery hands over the username and password (Delivery::credentials()). */
export const handsCredentials = (delivery: Delivery): boolean => delivery === 'credentials' || delivery === 'subscription_credentials'

/**
 * The «تحویل سرویس» choices a server form offers: the username and password only where the server's panel gives them
 * (`credentials`), every other as it is — and the one the draft holds always, so a choice saved is never a blank one.
 */
export function deliveryChoices<T extends { value: string }>(options: readonly T[], credentials: boolean, current: string): T[] {
  return options.filter((option) => credentials || option.value === current || !(option.value === 'credentials' || option.value === 'subscription_credentials'))
}

/** A «تحویل سرویس» field's value as a delivery: the subscription link while it says nothing known (Delivery::of()). */
export function deliveryOf(value: unknown): Delivery {
  return (Object.keys(DELIVERY_LABELS) as Delivery[]).find((delivery) => delivery === value) ?? 'subscription'
}

/** Of a connector's description, what its new servers deliver is read from: its form's fields, each with its default. */
type FormDefaults = { fields: readonly Pick<FieldDescription, 'name' | 'default'>[] }

/**
 * What a server whose panel makes no subscription links may hand over instead, in the server form's words, of what the
 * panel gives (`configs`, `credentials`); null for nothing (ServerReadiness::instead() on the PHP side). Nothing either
 * on a connector whose panels have no links at all — its new servers start on another delivery —: its own sentence
 * (`no_links`) says what to choose.
 */
export function insteadOfLinks(driver: FormDefaults | undefined, configs: boolean, credentials: boolean): string | null {
  const own = deliveryOf(driver?.fields.find((field) => field.name === 'delivery')?.default)
  if (!handsLink(own)) return null
  const others = [...(configs ? [`«${DELIVERY_LABELS.configs}»`] : []), ...(credentials ? [`«${DELIVERY_LABELS.credentials}»`] : [])]
  return others.length > 0 ? others.join(' یا ') : null
}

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
  mierus: 'Mieru',
  tt: 'TrustTunnel',
  tg: 'Telegram',
  conf: 'فایل کانفیگ',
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
    // A byte order mark is kept, as PHP keeps it.
    return new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(Uint8Array.from(binary, (char) => char.charCodeAt(0)))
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
  // Its own keys alone: a panel's link may start with any word, `constructor://` too.
  return Object.hasOwn(PROTOCOLS, scheme) ? (PROTOCOLS[scheme] ?? '') : scheme.toUpperCase()
}

/** The config's title in a list: its own name, else its place («کانفیگ ۲», `index` counted from 0). */
export function configTitle(link: string, index: number): string {
  return configFile(link)?.name ?? configName(link) ?? `کانفیگ ${formatNumber(index + 1)}`
}

/** A config that is a file (a WireGuard `.conf`): the name to save it under, and its text — what its app scans too. */
export interface ConfigFile {
  name: string
  text: string
}

/** Whether the config is a file's line (`conf://…`, in either case) and no link: never shown nor copied as it is. */
export const isConfigFile = (config: string): boolean => /^conf:\/\//i.test(config)

/** ConfigFile's limits (PHP): the text's bytes, the name's length before its `.conf`, and how much of its end is kept. */
const TEXT_MOST = 2800
const TUNNEL_MOST = 15
const TUNNEL_END = 8

/** Without the blanks PHP's trim() takes off either end. */
const trimmed = (text: string): string => text.replace(/^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g, '')

/**
 * The name a file is saved under, exactly as ConfigFile::named() (PHP) makes it of the one in the line (`escaped`:
 * percent-encoded): always a `.conf`'s, never a program's, whoever wrote the line.
 */
function fileName(escaped: string): string {
  // Byte by byte: one that is no Latin letter, digit or mark allowed becomes `_`, whatever letter it is a part of.
  const given = trimmed(escaped.replace(/%([0-9A-Fa-f]{2})/g, (_escape, hex: string) => String.fromCharCode(parseInt(hex, 16))))
  const name = given.replace(/[^A-Za-z0-9_.=+-]+/g, '_')
  const whole = name.replace(/\.conf\.*$/i, '').replace(/^\.+|\.+$/g, '')
  // WireGuard's apps take a tunnel's name of 15 at most: its start and its end kept.
  const tunnel = whole.length > TUNNEL_MOST ? whole.slice(0, TUNNEL_MOST - TUNNEL_END) + whole.slice(-TUNNEL_END) : whole
  return `${/^_*$/.test(tunnel) ? 'config' : tunnel}.conf`
}

/**
 * The file a config's line carries, exactly as ConfigFile::read() reads it — `conf://<its text in URL-safe base64>#<its
 * name>`, a name made safe to save under, the text's lines ended alike —; null for a link, or a line that holds no whole
 * file (no UTF-8, a NUL in it, longer than one carries).
 */
export function configFile(config: string): ConfigFile | null {
  // Blanks as PHP counts them: a `\s` here would take more.
  const [, body, name = ''] = /^conf:\/\/([A-Za-z0-9_-]+)(?:#([^ \t\n\v\f\r]*))?$/i.exec(config) ?? []
  const text = body === undefined ? null : base64Text(body)
  if (text === null || text === '' || text.includes('\0') || new TextEncoder().encode(text).length > TEXT_MOST) return null
  const lines = trimmed(text.replace(/\r\n?/g, '\n'))
  // Nothing but space is no file, as ConfigFile::read() has it.
  return lines === '' ? null : { name: fileName(name), text: `${lines}\n` }
}

/** The configs that are links: a file has no place in a list an app imports. */
export const linksAmong = (configs: readonly string[]): string[] => configs.filter((config) => !isConfigFile(config))

/** Every link as one text, a line each: what an app that imports several from the clipboard takes. */
export function configsText(configs: readonly string[]): string {
  return linksAmong(configs).join('\n')
}
