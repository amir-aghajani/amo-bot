import type { CustomPanelStep } from '@/lib/api-types'
import { requestLabel } from '@/lib/custom-panel/recipe'

/*
 * «آزمایش کامل» and «دریافت جواب نمونه» as the editor shows them: the steps a run on the real panel took (secrets masked
 * by the server), and what makes a passing run's token stand for the draft it ran on.
 */

/** Each step in the owner's words. */
const STEP_LABELS: Record<CustomPanelStep['step'], string> = {
  login: 'ورود به پنل',
  packages: 'خواندن پکیج‌ها',
  create: 'ساخت کاربر آزمایشی',
  get: 'خواندن کاربر',
  configs: 'خواندن کانفیگ‌ها',
  update: 'ویرایش کاربر',
  get_updated: 'خواندن بعد از ویرایش',
  add_days: 'افزودن روز',
  get_extended: 'خواندن بعد از افزودن روز',
  renew: 'تمدید با پکیج',
  get_renewed: 'خواندن بعد از تمدید',
  disable: 'خاموش کردن',
  get_disabled: 'خواندن بعد از خاموش کردن',
  enable: 'روشن کردن',
  get_enabled: 'خواندن بعد از روشن کردن',
  reset: 'صفر کردن مصرف',
  rotate: 'تغییر لینک',
  get_rotated: 'خواندن بعد از تغییر لینک',
  list: 'لیست کاربرها',
  delete: 'حذف کاربر آزمایشی',
  get_deleted: 'خواندن بعد از حذف (نباید پیدا شود)',
  test: 'تست اتصال',
  balance: 'اعتبار پنل',
}

/** A step's name — a package panel's update named for what it changes there (`packages`); one the API adds later by its key. */
export function stepLabel(step: string, packages = false): string {
  if (packages && step === 'update') return requestLabel('update', packages)
  return STEP_LABELS[step as CustomPanelStep['step']] ?? step
}

/** How a secret is shown: never itself. */
export const MASK = '••••'

/**
 * What a step read, a password in it — at any depth (a credential read, a list's first user) — shown as MASK whatever
 * the server sent: the customer's password is never drawn on the owner's screen.
 */
export function maskedRead(read: unknown): unknown {
  if (Array.isArray(read)) return read.map(maskedRead)
  if (typeof read !== 'object' || read === null) return read
  return Object.fromEntries(Object.entries(read).map(([key, value]) => [key, key === 'password' && value !== null && value !== '' ? MASK : maskedRead(value)]))
}

/** A package of the panel's catalogue a test run can buy: its key, and its terms to show the owner. */
export interface PackageOffer {
  key: string
  title: string
  /** Bytes; 0 = unlimited. */
  totalBytes: number
  /** Whole days; 0 = a term without end. */
  days: number
  /** Devices at once; 0 = none kept. */
  ipLimit: number
  price: string | null
}

const wholeOf = (value: unknown): number => (typeof value === 'number' && Number.isFinite(value) && value > 0 ? Math.round(value) : 0)

/**
 * The packages a try of «خواندن پکیج‌ها» read (`read.packages`: each its key, title, total_bytes, days, ip_limit and
 * price); none when it read none — an item without a key left out, each key once.
 */
export function packagesRead(step: CustomPanelStep | null | undefined): PackageOffer[] {
  const listed = step?.read?.packages
  if (!Array.isArray(listed)) return []
  const offers = new Map<string, PackageOffer>()
  for (const item of listed) {
    if (typeof item !== 'object' || item === null) continue
    const { key, title, total_bytes, days, ip_limit, price } = item as Record<string, unknown>
    const id = typeof key === 'string' || typeof key === 'number' ? String(key).trim() : ''
    if (id === '' || offers.has(id)) continue
    offers.set(id, {
      key: id,
      title: typeof title === 'string' && title.trim() !== '' ? title : id,
      totalBytes: wholeOf(total_bytes),
      days: wholeOf(days),
      ipLimit: wholeOf(ip_limit),
      price: typeof price === 'string' && price !== '' ? price : typeof price === 'number' ? String(price) : null,
    })
  }
  return [...offers.values()]
}

/**
 * The package a run is set to buy once the catalogue is read: the one picked before while it is still listed — else,
 * when the run adds days (`addsDays`), the first of limited traffic, as some panels add no days to an
 * unlimited one; else none, for the owner to pick.
 */
export function packageToTry(offers: readonly PackageOffer[], picked: string | null, addsDays: boolean): PackageOffer | null {
  return offers.find((offer) => offer.key === picked) ?? (addsDays ? offers.find((offer) => offer.totalBytes > 0) : undefined) ?? null
}

/** An answer's text as JSON when it is (pretty, two spaces deep), with the value; else as it came (a page, plain text). */
export function answerShown(answer: string): { json: unknown; text: string } {
  try {
    const json: unknown = JSON.parse(answer)
    return { json, text: JSON.stringify(json, null, 2) }
  } catch {
    return { json: undefined, text: answer }
  }
}

/**
 * What a passing run stands for: the recipe, the panel's address and what the customers get, as the form sends them
 * (`payload`) — the server's fingerprint covers these three. A pass is sent with a save only while they are as it ran.
 */
export function trialSubject(payload: Record<string, unknown>, recipeField: string): string {
  const address = trimmed(payload.base_url)
  // The address as the server's fingerprint reads it: without a trailing slash.
  return JSON.stringify(canonical([payload[recipeField] ?? null, typeof address === 'string' ? address.replace(/\/+$/, '') : address, trimmed(payload.delivery)]))
}

/** A JSON value with every object's keys in one order: the same recipe edited in another order says the same. */
function canonical(value: unknown): unknown {
  if (Array.isArray(value)) return value.map(canonical)
  if (typeof value !== 'object' || value === null) return value
  const keys = Object.keys(value)
  keys.sort()
  return Object.fromEntries(keys.map((key) => [key, canonical((value as Record<string, unknown>)[key])]))
}

/** A typed value as the server reads it: text trimmed, nothing as null. */
function trimmed(value: unknown): unknown {
  return typeof value === 'string' ? value.trim() : (value ?? null)
}
