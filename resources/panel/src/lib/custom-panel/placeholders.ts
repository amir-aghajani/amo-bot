import type { RequestSlot } from '@/lib/custom-panel/recipe'

/*
 * The `{{name}}` placeholders a recipe's templates may hold, and where each may stand — the server refuses an unknown
 * or misplaced one as the recipe is saved; the editor says so as it is typed and offers only the right ones.
 */

/** A placeholder and what it becomes, in the owner's words. */
export interface Placeholder {
  name: string
  about: string
}

const ALL: Record<string, string> = {
  username: 'نام کاربر در پنل',
  id: 'شناسه کاربر در پنل (اول با خواندن کاربر گرفته می‌شود)',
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
  uuid: 'یک UUID تازه برای هر درخواست',
  random: '۱۶ حرف تصادفی',
  now_unix: 'الان به ثانیه یونیکس',
  token: 'توکن ورود',
  password: 'رمز عبور فرم',
}

const pick = (...names: string[]): readonly string[] => names

/** Every placeholder about a user's values: what a create may send (an update the user's id too). */
const USER = pick(
  'username',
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
  'telegram_id',
  'comment',
  'enabled',
  'status',
  'uuid',
  'random',
  'now_unix',
)

/** What a request about one user that changes none of its values may send: its id too, read by get first. */
const NAMED = pick('username', 'id', 'uuid', 'random', 'now_unix')

/** What a request about no user may send. */
const NONE = pick('random', 'now_unix')

/** The placeholders each request may hold. */
const BY_SLOT: Record<RequestSlot, readonly string[]> = {
  login: pick('username', 'password', 'uuid', 'random', 'now_unix'),
  create: USER,
  create_on_hold: USER,
  update: ['username', 'id', ...USER.slice(1)],
  update_on_hold: ['username', 'id', ...USER.slice(1)],
  // get is what reads the id: it names the user by its name.
  get: pick('username', 'uuid', 'random', 'now_unix'),
  delete: NAMED,
  enable: NAMED,
  disable: NAMED,
  reset: NAMED,
  rotate: NAMED,
  configs: NAMED,
  list: NONE,
  test: NONE,
}

/** What a sign-in's token is sent as (`auth.token.value`, `auth.login.send.value`) may hold: the token alone. */
export const TOKEN_ONLY: readonly string[] = ['token']

/** The placeholders a request may hold, in order, with what each becomes. */
export function placeholdersOf(slot: RequestSlot): Placeholder[] {
  return BY_SLOT[slot].map((name) => ({ name, about: ALL[name] ?? '' }))
}

/** Whether a request may hold `name`. */
export function allowedIn(slot: RequestSlot, name: string): boolean {
  return BY_SLOT[slot].includes(name)
}

/** Whether `name` is a placeholder anywhere. */
export function isPlaceholder(name: string): boolean {
  return name in ALL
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
