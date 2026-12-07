import { readPath } from '@/lib/custom-panel/paths'
import type { Recipe, RecipeValue } from '@/lib/custom-panel/recipe'
import { hasControl, isNumericText, sameScalar } from '@/lib/custom-panel/scalars'

/*
 * What the shop would read of a user from a sample answer, as the recipe says to read it (Custom\Reader on the server)
 * — the editor's live preview beside the mapping, so a wrong path or unit shows before any test run.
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

/** A scalar as the server spells it to compare (true "1", false ""); null for a list, an object or nothing. */
function spelled(value: unknown): string | null {
  if (typeof value === 'string' || typeof value === 'number') return String(value)
  if (typeof value === 'boolean') return value ? '1' : ''
  return null
}

/**
 * Where get's answer holds the user named `username` — the first one when no name is given. In a list it is the item of
 * that name as written, else in any case, as the server finds it.
 */
export function findUser(recipe: Recipe, answer: unknown, username = ''): UserFound {
  const root = readPath(answer, recipe.user.root)
  if (!root.found) return { found: false, problem: 'در این جواب چیزی در جای کاربر نیست.' }
  if (!recipe.user.many) return { found: true, user: root.value }
  if (!Array.isArray(root.value)) return { found: false, problem: 'جای کاربر لیست نیست، ولی گفته‌اید کاربرها در یک لیست هستند.' }
  const items = root.value
  if (username === '') return items.length > 0 ? { found: true, user: items[0] } : { found: false, problem: 'لیست کاربرها خالی است.' }
  const nameOf = (item: unknown): string | null => (typeof item === 'object' && item !== null ? spelled(readPath(item, recipe.user.name).value) : null)
  const exact = items.filter((item) => nameOf(item) === username)
  const named = exact.length > 0 ? exact : items.filter((item) => nameOf(item)?.toLowerCase() === username.toLowerCase())
  if (named.length === 0) return { found: false, problem: 'کاربری با این نام در لیست نیست.' }
  if (named.length > 1) return { found: false, problem: 'دو کاربر با این نام در لیست هستند.' }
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

function textOf(value: unknown): string | null {
  return typeof value === 'string' || typeof value === 'number' ? String(value) : null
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
  let url: string | null = null
  for (const [key, value] of new URLSearchParams(bare.slice(mark + 1))) if (key.toLowerCase() === 'url') url = value
  return url !== null && /^https?:\/\//i.test(phpTrim(url))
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

/** Config links from a list of strings, one string of lines, or base64 of lines; null for anything else. */
export function linesOf(value: unknown): string[] | null {
  if (Array.isArray(value)) return value.every((item) => typeof item === 'string') ? linksAmong(value) : null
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
 * prefix, else after the panel's origin — and the link then after the server's own links' address when it has one.
 */
export function previewUser(recipe: Recipe, user: unknown, { origin = '', subscriptionUrl = '' }: LinkBases = {}, now: Date = new Date()): UserPreview {
  const fields = recipe.user
  const usedOf = (value: RecipeValue | undefined) =>
    converted(user, value, (raw) => {
      const bytes = toBytes(raw, value?.unit)
      return bytes === null ? null : traffic(bytes)
    })
  const used: Read<number> = fields.used?.path ? usedOf(fields.used) : sumOf(usedOf(fields.upload), usedOf(fields.download))
  const expire = expireOf(user, fields.expire, now)
  const onHold = converted(user, fields.on_hold, (raw) => {
    const number = numberOf(raw)
    if (number === null) return null
    const seconds = fields.on_hold?.unit === 'days' ? number * 86_400 : number
    return seconds > 0 && seconds <= LATEST ? Math.round(seconds) : 0
  })
  const ownLinks = subscriptionUrl.trim().replace(/\/+$/, '')

  return {
    name: converted(user, { path: fields.name }, textOf),
    id: converted(user, fields.id === undefined ? undefined : { path: fields.id }, textOf),
    used,
    limit: limitOf(user, fields.limit),
    expire,
    // A term waiting for the first connection is read only while the user has no deadline.
    onHold: expire.state === 'ok' && expire.value !== null && onHold.state !== 'unmapped' ? { state: 'ok', value: 0 } : onHold,
    enabled: converted(user, { path: fields.enabled.path }, (raw) => fields.enabled.on.some((on) => sameScalar(raw, on))),
    link: converted(user, fields.link, (raw) => {
      const text = textOf(raw)?.trim() ?? ''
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
