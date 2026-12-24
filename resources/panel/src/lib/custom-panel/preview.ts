import { readPath } from '@/lib/custom-panel/paths'
import { sends, type PackagesMap, type Recipe, type RecipeFlag, type RecipeValue } from '@/lib/custom-panel/recipe'
import { hasControl, isNumericText, sameScalar } from '@/lib/custom-panel/scalars'

/*
 * What the shop would read of a user — or of a package panel's packages and credit — from a sample answer, as the
 * recipe says to read it (Custom\Reader on the server): the editor's live preview beside the mapping, so a wrong path or
 * unit shows before any test run.
 */

/** A value read: nothing mapped, mapped but not in the answer, or what it came to. */
export type Read<T> = { state: 'unmapped' } | { state: 'missing' } | { state: 'bad'; raw: unknown } | { state: 'ok'; value: T }

const UNMAPPED = { state: 'unmapped' } as const
const MISSING = { state: 'missing' } as const

/** What a user's answer says, read the shop's way. */
export interface UserPreview {
  name: Read<string>
  id: Read<string>
  /** Bytes used. */
  used: Read<number>
  /** Bytes allowed; null = no limit. */
  limit: Read<number | null>
  /** When it ends; null = never. */
  expire: Read<Date | null>
  /** Seconds a term waits for the first connection; 0 = none (a user with a deadline waits for nothing). */
  onHold: Read<number>
  enabled: Read<boolean>
  link: Read<string>
  configs: Read<string[]>
  online: Read<boolean>
  /** Devices at once; 0 = no limit. */
  ipLimit: Read<number>
  secondId: Read<string>
  /** Whether the panel says the user has ended now. */
  ended: Read<boolean>
  /** The username and password the customer gets; null while the recipe reads none. */
  credentials: CredentialsPreview | null
}

/**
 * The username and password the customer gets: read at their paths — or, a path left blank, the shop's own name for the
 * user and the secret the shop sends (`{{secret}}`), when it sends one.
 */
interface CredentialsPreview {
  username: Read<string>
  /** The username is the shop's own name for the user (no path given). */
  ownName: boolean
  /** The password as read; never shown, only whether there is one. */
  password: Read<string>
  /** Where a password without a path comes from: the secret the shop sends, or nowhere. */
  passwordFrom: 'answer' | 'secret' | 'none'
}

/** Where the user is found in an answer — or why it is not. */
export type UserFound = { found: true; user: unknown } | { found: false; problem: string }

/** A number, or text that is one as the server reads it (is_numeric: `1e9`, `+5` too). */
function numberOf(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) return value
  if (typeof value === 'string' && isNumericText(value)) return Number(value.trim())
  return null
}

const BYTES_PER: Record<string, number> = { bytes: 1, kb: 1024, mb: 1024 ** 2, gb: 1024 ** 3 }

/** An amount of traffic in `unit` as bytes; null when it is no number. */
export function toBytes(value: unknown, unit: string | undefined): number | null {
  const number = numberOf(value)
  return number === null ? null : number * (BYTES_PER[unit ?? 'bytes'] ?? 1)
}

/** The most bytes the server takes as a number (2^62): past it, as at 0 or below, a quota is none and nothing used. */
const MOST_BYTES = 2 ** 62

/** Traffic as the server keeps it: whole bytes, and 0 for none — at 0 or below, or past MOST_BYTES. */
function traffic(bytes: number): number {
  return bytes > 0 && bytes < MOST_BYTES ? Math.round(bytes) : 0
}

const DAY_MS = 86_400_000

/** The latest moment the server takes from a number (9999-12-31T23:59:59Z), in seconds: one past it is none. */
const LATEST = 253_402_300_799

/** The largest device limit the server takes (its columns keep 32 bits): a larger one is no limit. */
const MOST_DEVICES = 0x7fffffff

/** An ISO moment written without a zone (`2026-12-08T12:00:00`): the server reads it in UTC, never the browser's zone. */
const ZONELESS = /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?$/

/** A moment in `unit` as a date; null when it cannot be read as one. */
export function toMoment(value: unknown, unit: string | undefined, now: Date = new Date()): Date | null {
  if (unit === 'iso') {
    if (typeof value !== 'string' || value === '') return null
    const time = Date.parse(ZONELESS.test(value) ? `${value.replace(' ', 'T')}Z` : value)
    return Number.isNaN(time) ? null : new Date(time)
  }
  const number = numberOf(value)
  if (number === null) return null
  switch (unit) {
    case 'unix_ms':
      return new Date(number)
    case 'days_left':
      return new Date(now.getTime() + number * DAY_MS)
    default:
      return new Date(number * 1000)
  }
}

/** Says nothing: what a deadline or a limit of "none" is sent as (0, null, ""). */
function isNone(value: unknown): boolean {
  return value === null || value === 0 || value === '' || value === '0'
}

/** A scalar as PHP casts it to text (true "1", false ""); null for a list, an object or nothing. */
function spelled(value: unknown): string | null {
  if (typeof value === 'string' || typeof value === 'number') return String(value)
  if (typeof value === 'boolean') return value ? '1' : ''
  return null
}

const NO_USER = 'در این جواب کاربری در جای گفته‌شده نیست.'

/**
 * Where get's answer holds the user named `username` — the first one when no name is given. In a list it is the item of
 * that name as written, else in any case, as the server finds it.
 */
export function findUser(recipe: Recipe, answer: unknown, username = ''): UserFound {
  const root = readPath(answer, recipe.user.root)
  if (!root.found) return { found: false, problem: NO_USER }
  if (!recipe.user.many) {
    // A user is an object: a word or a number there is none, as the server finds it.
    return typeof root.value === 'object' && root.value !== null ? { found: true, user: root.value } : { found: false, problem: NO_USER }
  }
  if (!Array.isArray(root.value)) return { found: false, problem: 'جای کاربر لیست نیست، ولی گفته‌اید کاربرها در یک لیست هستند.' }
  const items = root.value
  if (username === '') return items.length > 0 ? { found: true, user: items[0] } : { found: false, problem: 'لیست کاربرها خالی است.' }
  const nameOf = (item: unknown): string | null => (typeof item === 'object' && item !== null ? spelled(readPath(item, recipe.user.name).value) : null)
  const exact = items.filter((item) => nameOf(item) === username)
  const named = exact.length > 0 ? exact : items.filter((item) => nameOf(item)?.toLowerCase() === username.toLowerCase())
  if (named.length === 0) return { found: false, problem: 'کاربری با این نام در لیست نیست.' }
  if (named.length > 1) return { found: false, problem: 'بیش از یک کاربر با این نام در لیست هست.' }
  return { found: true, user: named[0] }
}

/** The value at a mapped path, or why there is none. */
function at(user: unknown, path: string | undefined): Read<unknown> {
  if (path === undefined || path === '') return UNMAPPED
  const reading = readPath(user, path)
  return reading.found ? { state: 'ok', value: reading.value } : MISSING
}

/** A value read, then converted (`convert` null = it is not the kind it should be). */
function converted<T>(user: unknown, value: RecipeValue | undefined, convert: (raw: unknown) => T | null | undefined): Read<T> {
  const raw = at(user, value?.path)
  if (raw.state !== 'ok') return raw
  const result = convert(raw.value)
  return result === null || result === undefined ? { state: 'bad', raw: raw.value } : { state: 'ok', value: result }
}

/** A scalar as text, trimmed — a name, an id, a key or a title as the server reads one —; null for anything else. */
function textOf(value: unknown): string | null {
  const text = spelled(value)
  return text === null ? null : phpTrim(text)
}

/** A config link, as the server keeps one: `scheme://` and no blank (PHP's `\S`: ASCII blanks alone). */
const LINK = /^[a-z][a-z0-9+.-]*:\/\/[^ \t\n\v\f\r]+$/i

/** The most configs the server keeps of a user, and the longest one, in bytes of UTF-8. */
const LINKS_MOST = 30
const LINK_LONGEST = 4000

/** A web address, plain or percent-encoded, after an `import/` or `install-config/` of a link's path (installs()). */
const INSTALLS_BY_PATH = /(?::\/\/|\/)(?:import|install-config)\/https?(?::\/\/|%3A%2F%2F)/i

const UTF8 = new TextEncoder()

/** Text trimmed as PHP's trim() trims it: ASCII blanks and NUL alone, never a no-break space or a BOM. */
function phpTrim(text: string): string {
  return text.replace(/^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g, '')
}

/** Whether text is whole — no half of a UTF-16 pair alone —, so UTF-8 can write it, as the server needs a link to be. */
function isWhole(text: string): boolean {
  return !/[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/.test(text)
}

/** Bytes (a character each, as atob() gives them) read as UTF-8 text; null when they are none. */
function utf8(bytes: string): string | null {
  try {
    return new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(Uint8Array.from(bytes, (char) => char.charCodeAt(0)))
  } catch {
    return null
  }
}

/** The link with its remark's spaces (after `#`) written `%20`, as a link writes them (ConfigLinks::remarked()). */
function remarked(link: string): string {
  const hash = link.indexOf('#')
  return hash === -1 ? link : link.slice(0, hash + 1) + link.slice(hash + 1).replaceAll(' ', '%20')
}

/**
 * Whether the link only installs a subscription in an app (ConfigLinks::installs()): a web address in its path right
 * after `import/` or `install-config/`, or as its `url` option.
 */
function installs(link: string): boolean {
  if (INSTALLS_BY_PATH.test(link.replace(/[?#][\s\S]*$/, ''))) return true
  const bare = link.replace(/#[\s\S]*$/, '')
  const mark = bare.indexOf('?')
  if (mark === -1) return false
  return [...new URLSearchParams(bare.slice(mark + 1))].some(([key, value]) => key.toLowerCase() === 'url' && /^https?:\/\//i.test(phpTrim(value)))
}

/**
 * The configs among `lines`, as the server keeps them (ConfigLinks::clean): trimmed, a remark's spaces written `%20`,
 * comment lines, text that is no UTF-8 and anything that is no link left out, a web address (a subscription, never a
 * config) and a link that installs one in an app left out, each once, 30 at most. The panels' pseudo configs (a remark
 * on a host no one connects to) are not told apart here.
 */
function linksAmong(lines: readonly unknown[]): string[] {
  const links: string[] = []
  for (const line of lines) {
    const trimmed = typeof line === 'string' ? phpTrim(line) : ''
    if (trimmed === '' || trimmed.startsWith('#') || !isWhole(trimmed)) continue
    const link = remarked(trimmed)
    if (UTF8.encode(link).length > LINK_LONGEST || !LINK.test(link) || hasControl(link)) continue
    if (/^https?:\/\//i.test(link) || installs(link) || links.includes(link)) continue
    links.push(link)
    if (links.length === LINKS_MOST) break
  }
  return links
}

/**
 * Config links from a list (or an object's values), one string of lines, or base64 of lines; what is no text in a list is
 * passed over, as on the server. Null for anything else, a list with no text in it among them.
 */
export function linesOf(value: unknown): string[] | null {
  if (typeof value === 'object' && value !== null) {
    const items: unknown[] = Object.values(value)
    return items.length === 0 || items.some((item) => typeof item === 'string') ? linksAmong(items) : null
  }
  if (typeof value !== 'string') return null
  const body = phpTrim(value)
  if (body !== '' && !body.includes('://') && /^[A-Za-z0-9+/=_ \t\n\r\v\f-]+$/.test(body)) {
    try {
      const bytes = atob(
        body
          .replace(/[ \t\n\r\v\f]/g, '')
          .replace(/-/g, '+')
          .replace(/_/g, '/'),
      )
      // Text that only looks like base64 stays as it was, as on the server; a line of bytes that is no UTF-8 is left out.
      if (bytes.includes('://')) return linksAmong(bytes.split(/\r\n|\r|\n/).map(utf8))
    } catch {
      // Not base64 after all: the text as it is.
    }
  }
  return linksAmong(body.split(/\r\n|\r|\n/))
}

/** How long ago counts as online: the panel's last connection within two minutes. */
const ONLINE_MS = 120_000

/** A switch as the server reads one (Raw::bool): true/false, a whole number not 0, or 1, true, yes, on in any case. */
function switchOf(raw: unknown): boolean {
  if (typeof raw === 'boolean') return raw
  if (typeof raw === 'string') return ['1', 'true', 'yes', 'on'].includes(raw.toLowerCase())
  return typeof raw === 'number' && Number.isInteger(raw) && raw !== 0
}

/** The last part of a link's path: what follows the server's own links' address (PanelConnection::subscriptionLink()). */
function lastPart(link: string): string {
  const path = link.replace(/^[a-z][a-z0-9+.-]*:\/\/[^/?#]*/i, '').replace(/[?#][\s\S]*$/, '')
  return path.replace(/\/+$/, '').split('/').pop() ?? ''
}

/** Where a link is put: the panel's address's origin, and the server's own links' address («آدرس اشتراک») when it has one. */
export interface LinkBases {
  origin?: string
  subscriptionUrl?: string
}

/**
 * The user's values, read from the user's own part of an answer (`findUser`): a relative link put after the link's
 * prefix, else after the panel's origin (one that starts with `//` too: a panel's empty address joined to a path, never
 * another host to send the customer to) — and the link then after the server's own links' address when it has one.
 */
export function previewUser(recipe: Recipe, user: unknown, { origin = '', subscriptionUrl = '' }: LinkBases = {}, now: Date = new Date()): UserPreview {
  const fields = recipe.user
  const usedOf = (value: RecipeValue | undefined) =>
    converted(user, value, (raw) => {
      const bytes = toBytes(raw, value?.unit)
      return bytes === null ? null : traffic(bytes)
    })
  const used: Read<number> = fields.used?.path ? usedOf(fields.used) : sumOf(usedOf(fields.upload), usedOf(fields.download))
  const ended = flagOf(user, fields.ended)
  const read = expireOf(user, fields.expire, now)
  // Ended now: its deadline gone by kept, any other read as now (Reader::user()).
  const expire: Read<Date | null> =
    ended.state === 'ok' && ended.value && read.state !== 'unmapped' && !(read.state === 'ok' && read.value !== null && read.value <= now) ? { state: 'ok', value: now } : read
  const onHold = converted(user, fields.on_hold, (raw) => {
    const number = numberOf(raw)
    if (number === null) return null
    const seconds = fields.on_hold?.unit === 'days' ? number * 86_400 : number
    return seconds > 0 && seconds <= LATEST ? Math.round(seconds) : 0
  })
  const ownLinks = subscriptionUrl.trim().replace(/\/+$/, '')
  const name = converted(user, { path: fields.name }, textOf)

  return {
    name,
    id: converted(user, fields.id === undefined ? undefined : { path: fields.id }, textOf),
    used,
    limit: limitOf(user, fields.limit),
    expire,
    // A term waiting for the first connection is read only while the user has no deadline.
    onHold: expire.state === 'ok' && expire.value !== null && onHold.state !== 'unmapped' ? { state: 'ok', value: 0 } : onHold,
    enabled: converted(user, { path: fields.enabled.path }, (raw) => fields.enabled.on.some((on) => sameScalar(raw, on))),
    link: converted(user, fields.link, (raw) => {
      const text = textOf(raw) ?? ''
      if (text === '') return null
      const base = fields.link?.prefix || origin
      const link = /^https?:\/\//i.test(text) ? text : `${base.replace(/\/+$/, '')}/${text.replace(/^\/+/, '')}`
      return ownLinks === '' ? link : `${ownLinks}/${lastPart(link)}`
    }),
    configs: converted(user, fields.configs, linesOf),
    online: converted(user, fields.online, (raw) => {
      const unit = fields.online?.unit ?? 'bool'
      if (unit === 'bool') return switchOf(raw)
      if (isNone(raw)) return false
      const moment = toMoment(raw, unit, now)
      if (moment === null) return null
      // A number at or before 1970, or past the year 9999, is no moment: never online.
      const time = moment.getTime()
      return time > 0 && (unit === 'iso' || time <= LATEST * 1000) && now.getTime() - time <= ONLINE_MS
    }),
    ipLimit: converted(user, fields.ip_limit, (raw) => {
      const devices = numberOf(raw)
      return devices === null ? null : devices > 0 && devices <= MOST_DEVICES ? Math.trunc(devices) : 0
    }),
    secondId: converted(user, fields.second_id ? { path: fields.second_id } : undefined, textOf),
    ended,
    credentials: credentialsOf(recipe, user, name),
  }
}

/** Whether a flag holds for `item` — one of its values at its path; nothing there is no (Flag::holds()). */
function flagOf(item: unknown, flag: RecipeFlag | undefined): Read<boolean> {
  if (!flag?.path) return UNMAPPED
  const reading = readPath(item, flag.path)
  if (!reading.found) return MISSING
  return { state: 'ok', value: flag.values.some((value) => sameScalar(reading.value, value)) }
}

/** A value as text the server's way (Vars::spelled(), trimmed): true/false spelled, a fraction to six places; null for a blank or no scalar. */
function spelledText(value: unknown): string | null {
  let text: string
  if (typeof value === 'boolean') text = value ? 'true' : 'false'
  else if (typeof value === 'number') text = Number.isInteger(value) ? String(value) : value.toFixed(6).replace(/0+$/, '').replace(/\.$/, '')
  else if (typeof value === 'string') text = value
  else return null
  const trimmed = phpTrim(text)
  return trimmed === '' ? null : trimmed
}

/** The username and password as the shop reads them for the customer (Reader::user()); null while the recipe reads none. */
function credentialsOf(recipe: Recipe, user: unknown, name: Read<string>): CredentialsPreview | null {
  const map = recipe.user.credentials
  if (!map) return null
  const atPath = (path: string): Read<string> => {
    const reading = readPath(user, path)
    if (!reading.found) return MISSING
    const text = spelledText(reading.value)
    return text === null ? { state: 'bad', raw: reading.value } : { state: 'ok', value: text }
  }
  const secret =
    recipe.secret !== undefined &&
    (['create', 'rotate'] as const).some((key) => {
      const request = recipe.requests[key]
      return request !== undefined && sends(request, 'secret')
    })
  return {
    username: map.username ? atPath(map.username) : name,
    ownName: !map.username,
    password: map.password ? atPath(map.password) : UNMAPPED,
    passwordFrom: map.password ? 'answer' : secret ? 'secret' : 'none',
  }
}

/** Upload and download together, as the shop counts what was used. */
function sumOf(upload: Read<number>, download: Read<number>): Read<number> {
  if (upload.state === 'ok' && download.state === 'ok') return { state: 'ok', value: upload.value + download.value }
  if (upload.state === 'unmapped' || download.state === 'unmapped') return UNMAPPED
  return upload.state === 'ok' ? download : upload
}

/**
 * A limit read: 0, null, "" or below 0 is none, and so is one past 2^62 (a panel's "no limit" written as a huge
 * number). Missing, the shop reads none too — said apart (`missing`), as a path written wrong reads the same.
 */
function limitOf(user: unknown, value: RecipeValue): Read<number | null> {
  if (value.path === '') return UNMAPPED
  const reading = readPath(user, value.path)
  if (!reading.found) return MISSING
  if (isNone(reading.value)) return { state: 'ok', value: null }
  const bytes = toBytes(reading.value, value.unit)
  if (bytes === null) return { state: 'bad', raw: reading.value }
  return { state: 'ok', value: traffic(bytes) || null }
}

/**
 * A deadline read: 0, null, "" or a moment at or before 1970 is never, and so is a number's past the year 9999 (days
 * left below 0 is a deadline gone by). Missing, the shop reads never too — said apart (`missing`).
 */
function expireOf(user: unknown, value: RecipeValue, now: Date): Read<Date | null> {
  if (value.path === '') return UNMAPPED
  const reading = readPath(user, value.path)
  if (!reading.found) return MISSING
  if (isNone(reading.value)) return { state: 'ok', value: null }
  const moment = toMoment(reading.value, value.unit, now)
  if (moment === null) return { state: 'bad', raw: reading.value }
  // A moment no date can hold (a number too large either way) is never too.
  const time = moment.getTime()
  return { state: 'ok', value: !(time > 0) || (value.unit !== 'iso' && time > LATEST * 1000) ? null : moment }
}

/** A package as the shop reads it from the «خواندن پکیج‌ها» answer: an inbound of the server, its terms the package's. */
export interface PackagePreview {
  key: string
  title: string
  /** Bytes; null = unlimited. */
  totalBytes: number | null
  /** Whole days; 0 = a term without end. */
  days: number
  /** Devices at once; 0 = none kept. */
  ipLimit: number
  /** In the panel's own currency, as it writes it; null when it says none. */
  price: string | null
}

/** The most characters the server keeps of a package's price, and of the credit left. */
const PRICE_MOST = 64

/** A price or a credit as the server keeps it: as the panel writes it, cut to PRICE_MOST; null for a blank or no scalar. */
function priceText(value: unknown): string | null {
  const text = spelledText(value)
  return text === null ? null : [...text].slice(0, PRICE_MOST).join('')
}

/**
 * The packages an answer of «خواندن پکیج‌ها» holds, as the shop reads them (CustomProvider::packages(), Reader::package()):
 * each object of the list with a key, once by its key — its traffic none at 0, past 2^62 or written as one of the
 * words meaning unlimited; its days and devices whole, 0 for none; its price as the panel writes it.
 */
export function previewPackages(map: PackagesMap, answer: unknown): { found: true; packages: PackagePreview[] } | { found: false; problem: string } {
  const list = readPath(answer, map.items ?? '')
  if (!list.found || !Array.isArray(list.value)) return { found: false, problem: 'در جای پکیج‌ها لیستی نیست.' }
  const packages = new Map<string, PackagePreview>()
  for (const item of list.value) {
    if (typeof item !== 'object' || item === null) continue
    const key = textOf(readPath(item, map.key).value) ?? ''
    if (key === '' || packages.has(key)) continue
    const amount = readPath(item, map.traffic.path).value
    const unlimited = typeof amount === 'string' && (map.unlimited ?? []).some((word) => phpTrim(amount).toLowerCase() === word.toLowerCase())
    const bytes = unlimited ? 0 : traffic(toBytes(amount, map.traffic.unit) ?? 0)
    const days = numberOf(readPath(item, map.days).value) ?? 0
    const devices = map.devices ? (numberOf(readPath(item, map.devices).value) ?? 0) : 0
    packages.set(key, {
      key,
      title: textOf(readPath(item, map.title).value) ?? '',
      totalBytes: bytes || null,
      days: days >= 1 && days * 86_400 <= LATEST ? Math.round(days) : 0,
      ipLimit: devices >= 1 && devices <= MOST_DEVICES ? Math.round(devices) : 0,
      price: map.price ? priceText(readPath(item, map.price).value) : null,
    })
  }
  return { found: true, packages: [...packages.values()] }
}

/** The shop's credit as read from the «اعتبار پنل» answer (CustomProvider::balance()). */
export interface BalancePreview {
  /** What is left, as the panel writes it. */
  available: Read<string>
  blocked: Read<boolean>
}

/** What the shop reads of its credit from an answer of «اعتبار پنل»: what is left, cut to 64 characters, and whether it is blocked. */
export function previewBalance(recipe: Recipe, answer: unknown): BalancePreview {
  const balance = recipe.balance
  return { available: converted(answer, balance?.available ? { path: balance.available } : undefined, priceText), blocked: flagOf(answer, balance?.blocked) }
}
