import type { RequestSlot } from '@/lib/custom-panel/recipe'

/*
 * The `{{name}}` placeholders a recipe's templates may hold, and where each may stand (Templates::allowed()) — the
 * server refuses an unknown or misplaced one as the recipe is saved; the editor says so as it is typed and offers only
 * the right ones. A package panel's recipe (`packages`) sends no terms: its package sets them.
 */

/** A placeholder and what it becomes, in the owner's words. */
export interface Placeholder {
  name: string
  about: string
}

const ALL: Record<string, string> = {
  username: 'نام کاربر در پنل',
  id: 'شناسه کاربر در پنل (اول با خواندن کاربر گرفته می‌شود)',
  second_id: 'شناسه دوم کاربر در پنل (اول با خواندن کاربر گرفته می‌شود)',
  package: 'شناسه پکیج پلن، از خواندن پکیج‌ها',
  secret: 'یک رمز تصادفی تازه برای هر درخواست، با قاعده «رمز کاربرها»؛ همانی که فرستاده شود رمز مشتری می‌ماند',
  add_days: 'تعداد روزهایی که اضافه می‌شود (دست‌کم ۱)',
  traffic_bytes: 'حجم به بایت',
  traffic_kb: 'حجم به کیلوبایت',
  traffic_mb: 'حجم به مگابایت',
  traffic_gb: 'حجم به گیگابایت',
  expire_unix: 'زمان پایان به ثانیه یونیکس',
  expire_unix_ms: 'زمان پایان به میلی‌ثانیه یونیکس',
  expire_iso: 'زمان پایان به شکل ISO 8601',
  expire_date: 'روز پایان (Y-m-d)',
  expire_days: 'روزهای باقی‌مانده (گرد به بالا)',
  on_hold_seconds: 'مدت سرویسی که از اولین اتصال شروع می‌شود، به ثانیه',
  on_hold_days: 'مدت سرویسی که از اولین اتصال شروع می‌شود، به روز',
  ip_limit: 'تعداد کاربر هم‌زمان (۰ = نامحدود)',
  telegram_id: 'شناسه تلگرام مشتری',
  comment: 'توضیح سرویس',
  enabled: 'روشن بودن (true یا false)',
  status: 'وضعیت با کلمه‌های بخش مقدارها',
  page: 'شماره صفحه، از ۱',
  offset: 'تعداد موردهای پیش از این صفحه، از ۰',
  page_size: 'تعداد موردهای هر صفحه («کاربرهای هر صفحه» یا «پکیج‌های هر صفحه»)',
  uuid: 'یک UUID تازه برای هر درخواست',
  random: '۱۶ حرف تصادفی',
  now_unix: 'الان به ثانیه یونیکس',
  token: 'توکن ورود',
  password: 'رمز عبور فرم',
}

const pick = (...names: string[]): readonly string[] => names

/** A user's terms: what a package panel's create and update never send, its package setting them (Templates::TERMS). */
export const TERMS = pick(
  'traffic_bytes',
  'traffic_kb',
  'traffic_mb',
  'traffic_gb',
  'expire_unix',
  'expire_unix_ms',
  'expire_iso',
  'expire_date',
  'expire_days',
  'on_hold_seconds',
  'on_hold_days',
  'ip_limit',
)

/** What a create or an update says of the user beside its name: its terms, contact, note and switch. */
const DETAILS = pick(...TERMS, 'telegram_id', 'comment', 'enabled', 'status')

/** What every request about a user may send beside it. */
const COMMON = pick('uuid', 'random', 'now_unix')

/** What a request about no user may send. */
const NONE = pick('random', 'now_unix')

/** What pages a list or a catalogue. */
const PAGING = pick('page', 'offset', 'page_size')

/** The placeholders each request may hold, in a recipe of its kind (`packages`), in the order they are offered. */
function namesOf(slot: RequestSlot, packages: boolean): readonly string[] {
  const details = packages ? DETAILS.filter((name) => !TERMS.includes(name)) : DETAILS
  switch (slot) {
    case 'login':
      return pick('username', 'password', ...COMMON)
    // A create names no id (the user is not made yet); it sets the user's password when it sends a secret.
    case 'create':
    case 'create_on_hold':
      return pick('username', ...(packages ? ['package'] : []), 'secret', ...details, ...COMMON)
    case 'update':
    case 'update_on_hold':
      return pick('username', 'id', 'second_id', ...details, ...COMMON)
    // get is what reads the id: it names the user by its name.
    case 'get':
      return pick('username', ...COMMON)
    case 'rotate':
      return pick('username', 'id', 'second_id', 'secret', ...COMMON)
    case 'renew':
      return pick('username', 'id', 'second_id', 'package', ...COMMON)
    case 'add_days':
      return pick('username', 'id', 'second_id', 'add_days', ...COMMON)
    case 'list':
    case 'packages':
      return pick(...PAGING, ...NONE)
    case 'test':
    case 'balance':
      return NONE
    default:
      return pick('username', 'id', 'second_id', ...COMMON)
  }
}

/** What a sign-in's token is sent as (`auth.token.value`, `auth.login.send.value`) may hold: the token alone. */
export const TOKEN_ONLY: readonly string[] = ['token']

/** The placeholders a request may hold in a recipe of its kind (`packages`), in order, with what each becomes. */
export function placeholdersOf(slot: RequestSlot, packages = false): Placeholder[] {
  return namesOf(slot, packages).map((name) => ({ name, about: ALL[name] ?? '' }))
}

/** Whether a request may hold `name` in a recipe of its kind (`packages`). */
export function allowedIn(slot: RequestSlot, name: string, packages = false): boolean {
  return namesOf(slot, packages).includes(name)
}

/** Whether `name` is a placeholder anywhere. */
export function isPlaceholder(name: string): boolean {
  return Object.hasOwn(ALL, name)
}

/** `{{x}}` as written in a template. */
export function written(name: string): string {
  return `{{${name}}}`
}

/** The placeholders a template holds, each once, in order: the text between `{{` and `}}` as written. */
export function placeholdersIn(template: string): string[] {
  return [...new Set([...template.matchAll(/\{\{([^{}]*)\}\}/g)].map(([, name = '']) => name))]
}

/**
 * Whether the caret at `at` in a JSON text stands inside a string: a placeholder inserted there needs no quotes of its
 * own; anywhere else it is inserted quoted ("{{x}}"), as a JSON body holds it.
 */
export function insideString(json: string, at: number): boolean {
  let inside = false
  for (let i = 0; i < at && i < json.length; i++) {
    const char = json[i]
    if (inside && char === '\\') i++
    else if (char === '"') inside = !inside
  }
  return inside
}

/** What inserting placeholder `name` at `at` puts into a JSON body: quoted unless the caret is inside a string already. */
export function jsonInsertion(json: string, at: number, name: string): string {
  return insideString(json, at) ? written(name) : `"${written(name)}"`
}

/** A placeholder written outside every string of a JSON text (`"a": {{x}}`), which leaves it no JSON; null when none is. */
export function unquotedPlaceholder(json: string): string | null {
  let inside = false
  for (let i = 0; i < json.length; i++) {
    const char = json[i]
    if (inside && char === '\\') i++
    else if (char === '"') inside = !inside
    else if (!inside && char === '{' && json[i + 1] === '{') {
      const end = json.indexOf('}}', i)
      return end === -1 ? null : json.slice(i, end + 2)
    }
  }
  return null
}
