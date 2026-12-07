import type { Delivery } from '@/lib/config-links'
import { VALUE_FIELD_ORDER, VALUE_FIELDS, type ValueField } from '@/lib/custom-panel/fields'
import { isPath } from '@/lib/custom-panel/paths'
import { allowedIn, isPlaceholder, placeholdersIn, TOKEN_ONLY, unquotedPlaceholder, written } from '@/lib/custom-panel/placeholders'
import {
  lacksEquals,
  OPTIONAL_REQUESTS,
  readsConfigs,
  recipeToSend,
  REQUEST_LABELS,
  REQUIRED_REQUESTS,
  type Absent,
  type Pair,
  type Recipe,
  type RecipeMatch,
  type RecipeRequest,
  type RequestSlot,
} from '@/lib/custom-panel/recipe'
import { hasControl } from '@/lib/custom-panel/scalars'
import { formatNumber } from '@/lib/format'

/*
 * The recipe's check as the editor runs it while it is typed: hints beside the fields, in the owner's words. The
 * server's own check (CustomPanelRecipe in the API description: as the recipe is saved, and before a test run) is the
 * one that counts — this one mirrors it to say early what it would refuse, and adds notes on what the shop will not be
 * able to do with what is described.
 */

/**
 * A hint: where it is (the recipe's own path to the part: `requests.create.body.json`; `recipe` for the whole), and
 * what it says. A `note` is no fault — something the shop will not do with the recipe as it is (no subscription link to
 * give).
 */
export interface Hint {
  at: string
  message: string
  note?: true
}

/** The most the shortest name may be: what a buyer can type for a service's name. */
export const MIN_MOST = 32

/** The most the longest name may be. */
export const MAX_MOST = 128

/** How long a sign-in may be kept, in minutes. */
export const MINUTES = { min: 1, max: 1440 } as const

/** The most rows a request's query, headers or form holds. */
export const ROWS_MOST = 30

/** The most values meaning "on", and statuses of a match. */
const ON_MOST = 20
const STATUSES_MOST = 20

/** The longest a request's path, a row's value, a row's name and a header's name may be. */
const PATH_MOST = 1000
const VALUE_MOST = 2000
const ROW_NAME_MOST = 200
const HEADER_NAME_MOST = 100

/** The longest a JSON body may be, and how deep it may nest (the server reads 63 levels of lists and objects). */
const JSON_MOST = 20000
const JSON_DEPTH_MOST = 63

/** The longest an answer's path, an on/off word, a match's words, a token's sent value and a link's prefix may be. */
const ANSWER_PATH_MOST = 200
const WORD_MOST = 100
const CONTAINS_MOST = 200
const SEND_VALUE_MOST = 500
const PREFIX_MOST = 255

/** The most a recipe may be, in bytes of its JSON as the server keeps it. */
const RECIPE_MOST = 64 * 1024

/** A header's name: an HTTP token. */
const HEADER_NAME = /^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/

/** Headers the HTTP client sets itself, which a request may not. */
const OWN_HEADERS = new Set(['host', 'content-length', 'transfer-encoding', 'connection'])

/** What a token's header, parameter or cookie may be called. */
const SEND_NAME = /^[A-Za-z0-9_.-]{1,100}$/

/** Headers whose values are credentials: a literal one would travel with the recipe's file. */
const CREDENTIAL_HEADER = /^(authorization|cookie|x-api-key|api-key|apikey|x-auth-token|token)$/i

/** Parameters, form fields and JSON keys whose values are credentials, as panels name them. */
const CREDENTIAL_NAME = /^(?:(?:api[_-]?)?(?:key|token|secret)|apikey|access[_-]?token|auth|authorization|password|passwd|pass)$/i

/** The requests that only read: the server refuses a write method for them. */
const READ_ONLY: readonly RequestSlot[] = ['get', 'list', 'configs', 'test']

/** The methods that write. */
const WRITE_METHODS: readonly string[] = ['PUT', 'PATCH', 'DELETE']

/** The requests that set a user's terms: what sends its device limit. */
const TERM_REQUESTS = ['create', 'update', 'create_on_hold', 'update_on_hold'] as const

/** «درخواست «ساخت کاربر»»: a request named as the owner reads it. */
function requestName(slot: RequestSlot): string {
  return `درخواست «${REQUEST_LABELS[slot]}»`
}

/** A text's length as the server counts it: in characters, never in UTF-16's halves. */
function lengthOf(text: string): number {
  return [...text].length
}

/** Whether a template holds a placeholder left unfinished (`{{username`, `id}}`), which the server refuses. */
function unfinished(template: string): boolean {
  const rest = template.replace(/\{\{[^{}]*\}\}/g, '')
  return rest.includes('{{') || rest.includes('}}')
}

const UNFINISHED = `جای‌نمایی ناقص است؛ هر جای‌نما به شکل ${written('username')} نوشته می‌شود.`

/** Why a request's path cannot be sent; null when it can. */
export function pathProblem(path: string): string | null {
  if (!path.startsWith('/')) return 'مسیر باید با / شروع شود.'
  if (path.startsWith('//') || path.includes('://')) return 'فقط مسیر بعد از آدرس پنل را بنویسید، نه یک آدرس کامل.'
  if (path.includes('//')) return 'دو / پشت سر هم در مسیر نیاید.'
  // A dot written as %2e is a dot all the same: the server reads each part decoded.
  if (path.split('/').some((segment) => ['.', '..'].includes(segment.replace(/%2e/gi, '.')))) return 'بخشی از مسیر نباید . یا .. باشد.'
  if (/\s/.test(path) || hasControl(path)) return 'فاصله یا حرف کنترلی در مسیر نیاید.'
  if (path.includes('?') || path.includes('#')) return 'پارامترها را در ردیف‌های query بنویسید، نه در مسیر.'
  if (lengthOf(path) > PATH_MOST) return `مسیر بلندتر از ${formatNumber(PATH_MOST)} حرف است.`
  if (unfinished(path)) return UNFINISHED
  return null
}

/** The keys of a JSON value, at every depth. */
function keysOf(value: unknown): string[] {
  if (Array.isArray(value)) return value.flatMap(keysOf)
  if (typeof value !== 'object' || value === null) return []
  return Object.entries(value).flatMap(([key, item]) => [key, ...keysOf(item)])
}

/** The strings of a JSON value, at every depth: where a body's placeholders are. */
function stringsOf(value: unknown): string[] {
  if (typeof value === 'string') return [value]
  if (Array.isArray(value)) return value.flatMap(stringsOf)
  return typeof value === 'object' && value !== null ? Object.values(value).flatMap(stringsOf) : []
}

/** How many lists and objects deep a JSON value nests. */
function depthOf(value: unknown): number {
  if (typeof value !== 'object' || value === null) return 0
  return 1 + Math.max(0, ...Object.values(value).map(depthOf))
}

/** A JSON body's text read, or undefined while it is none. */
function parsed(json: string): unknown {
  try {
    return JSON.parse(json)
  } catch {
    return undefined
  }
}

/** Why a JSON body cannot be sent; null when it can. A placeholder outside quotes is said by name. */
export function jsonProblem(json: string): string | null {
  if (json.trim() === '') return 'بدنه JSON خالی است.'
  if (lengthOf(json) > JSON_MOST) return `بدنه JSON بلندتر از ${formatNumber(JSON_MOST)} حرف است.`
  if (hasControl(json, true)) return 'بدنه JSON حرف کنترلی دارد؛ جز فاصله، تب و خط تازه چیزی از این دست نمی‌آید.'
  const bare = unquotedPlaceholder(json)
  if (bare !== null) return `جای‌نمای ${bare} باید داخل گیومه باشد: "${bare}" (عدد و true/false خودشان درست فرستاده می‌شوند).`
  const body = parsed(json)
  if (body === undefined) return 'متن JSON درست نیست؛ ویرگول‌ها، گیومه‌ها و آکولادها را بررسی کنید.'
  if (typeof body !== 'object' || body === null) return 'بدنه JSON باید یک شیء {…} یا لیست […] باشد.'
  if (depthOf(body) > JSON_DEPTH_MOST) return `بدنه JSON بیش از ${formatNumber(JSON_DEPTH_MOST)} لایه تو در تو دارد.`
  if (keysOf(body).some((key) => key.includes('{{'))) return 'جای‌نما در نام کلیدها نمی‌آید؛ فقط در مقدارها.'
  if (stringsOf(body).some(unfinished)) return UNFINISHED
  return null
}

/** The placeholders a request's templates hold that it may not: unknown ones, and ones of another request. */
function placeholderHints(slot: RequestSlot, at: string, templates: string[]): Hint[] {
  const hints: Hint[] = []
  for (const name of new Set(templates.flatMap(placeholdersIn))) {
    if (!isPlaceholder(name)) hints.push({ at, message: `${written(name)} جای‌نمای شناخته‌شده‌ای نیست.` })
    else if (!allowedIn(slot, name)) hints.push({ at, message: `${written(name)} در ${requestName(slot)} به کار نمی‌آید.` })
  }
  return hints
}

/**
 * Every template of a request: its path, its rows' values, its body — a JSON body's strings as they are read, escapes
 * and all, as the server finds its placeholders (the text itself while it is no JSON).
 */
function templatesOf(request: RecipeRequest): string[] {
  const rows = [...request.query, ...request.headers, ...(request.body.type === 'form' ? request.body.form : [])]
  const body = request.body.type === 'json' ? parsed(request.body.json) : undefined
  const json = request.body.type !== 'json' ? [] : typeof body === 'object' && body !== null ? stringsOf(body) : [request.body.json]
  return [request.path, ...rows.map(([, value = '']) => value), ...json]
}

/**
 * A list of rows' faults: more than the server takes; a name empty, holding a placeholder (a name is never a template),
 * too long or with a control character; a value too long, broken over lines or left with a placeholder unfinished.
 */
function rowHints(label: string, rows: Pair[], nameMost = ROW_NAME_MOST): Hint[] {
  if (rows.length > ROWS_MOST) return [{ at: '', message: `${label} حداکثر ${formatNumber(ROWS_MOST)} ردیف دارد.` }]
  const names = rows.map(([name = '']) => name)
  const values = rows.map(([, value = '']) => value)
  const faults = [
    names.some((name) => name.trim() === '') && `نام یکی از ${label} خالی است.`,
    names.some((name) => name.includes('{{')) && `نام ${label} جای‌نما نمی‌گیرد؛ فقط مقدارشان.`,
    names.some((name) => lengthOf(name) > nameMost || hasControl(name)) && `نام یکی از ${label} بلندتر از ${formatNumber(nameMost)} حرف است یا حرف کنترلی دارد.`,
    values.some((value) => lengthOf(value) > VALUE_MOST || hasControl(value)) && `مقدار یکی از ${label} بلندتر از ${formatNumber(VALUE_MOST)} حرف است یا خط تازه یا حرف کنترلی دارد.`,
    values.some(unfinished) && UNFINISHED,
  ]
  return faults.filter((fault) => typeof fault === 'string').map((message) => ({ at: '', message }))
}

/** A literal credential among rows (`api_key` = the key itself): it would travel with the recipe's file. */
function credentialRows(rows: Pair[], noun: string): string[] {
  return rows.filter(([name = '', value = '']) => CREDENTIAL_NAME.test(name.trim()) && value.trim() !== '' && placeholdersIn(value).length === 0).map(([name = '']) => `مقدار ${noun} ${name.trim()}`)
}

/** A literal credential among a JSON body's keys, at every depth. */
function credentialKeys(value: unknown): string[] {
  if (Array.isArray(value)) return value.flatMap(credentialKeys)
  if (typeof value !== 'object' || value === null) return []
  return Object.entries(value).flatMap(([key, item]) =>
    typeof item === 'string' ? (CREDENTIAL_NAME.test(key) && item.trim() !== '' && placeholdersIn(item).length === 0 ? [`مقدار کلید ${key}`] : []) : credentialKeys(item),
  )
}

/** The note on a credential written into the recipe itself. */
function credentialNote(what: string): string {
  return `${what} در خود دستورها نوشته شده و در فایل خروجی هم می‌آید؛ برای توکن یا رمز، بخش «ورود به پنل» و فیلدهای همین فرم را به کار ببرید.`
}

/** A request's own faults: its method, path, rows, body, ok test and the placeholders it holds — and credentials in it. */
function requestHints(slot: RequestSlot, request: RecipeRequest, at: string): Hint[] {
  const name = requestName(slot)
  const hints: Hint[] = []
  const said = (part: string, faults: Hint[]) => faults.map((hint) => ({ ...hint, at: `${at}.${part}`, message: `${name}: ${hint.message}` }))
  const noted = (part: string, what: string[]) => what.map((one): Hint => ({ at: `${at}.${part}`, message: `${name}: ${credentialNote(one)}`, note: true }))
  if (READ_ONLY.includes(slot) && WRITE_METHODS.includes(request.method))
    hints.push({ at: `${at}.method`, message: `${name} › متد: این درخواست فقط می‌خواند: متدش GET یا POST است، نه PUT، PATCH یا DELETE.` })
  const path = pathProblem(request.path)
  if (path !== null) hints.push({ at: `${at}.path`, message: `${name}: ${path}` })
  hints.push(...said('query', rowHints('پارامترهای query', request.query)), ...said('headers', rowHints('هدرها', request.headers, HEADER_NAME_MOST)))
  for (const [header = '', value = ''] of request.headers) {
    if (header.trim() === '' || header.includes('{{')) continue
    if (!HEADER_NAME.test(header)) hints.push({ at: `${at}.headers`, message: `${name}: «${header}» نام درستی برای هدر نیست.` })
    else if (OWN_HEADERS.has(header.toLowerCase())) hints.push({ at: `${at}.headers`, message: `${name}: هدر ${header} را خود فروشگاه می‌فرستد.` })
    else if (CREDENTIAL_HEADER.test(header) && value.trim() !== '' && placeholdersIn(value).length === 0) hints.push(...noted('headers', [`مقدار هدر ${header}`]))
  }
  hints.push(...noted('query', credentialRows(request.query, 'پارامتر')))
  if (request.body.type === 'json') {
    const json = jsonProblem(request.body.json)
    if (json !== null) hints.push({ at: `${at}.body.json`, message: `${name}: ${json}` })
    else hints.push(...noted('body.json', credentialKeys(parsed(request.body.json))))
  }
  if (request.body.type === 'form') {
    if (request.body.form.length === 0) hints.push({ at: `${at}.body.form`, message: `${name}: بدنه فرم ردیفی ندارد؛ دست‌کم یک فیلد بنویسید.` })
    hints.push(...said('body.form', rowHints('فیلدهای فرم', request.body.form)), ...noted('body.form', credentialRows(request.body.form, 'فیلد')))
  }
  if (request.ok) {
    hints.push(...said('ok', answerPathHint('', 'آزمون موفقیت', request.ok.path)))
    if (lacksEquals(request.ok)) hints.push({ at: `${at}.ok`, message: `${name} › آزمون موفقیت: «برابر با» داده نشده است (equals).` })
  }
  return [...hints, ...placeholderHints(slot, at, templatesOf(request))]
}

/** Why an answer's path is written wrong ("a..b", ".a", too long); none when it is right. */
function answerPathHint(at: string, label: string, path: string | undefined): Hint[] {
  if (path === undefined) return []
  if (!isPath(path)) return [{ at, message: `مسیر «${label}» درست نوشته نشده؛ بخش‌ها با یک نقطه جدا می‌شوند (data.user.name).` }]
  if (lengthOf(path) > ANSWER_PATH_MOST || hasControl(path)) return [{ at, message: `مسیر «${label}» بلندتر از ${formatNumber(ANSWER_PATH_MOST)} حرف است یا حرف کنترلی دارد.` }]
  return []
}

/**
 * A match's faults: it says nothing (no status, no words), its words are too long, a status is out of HTTP's or there
 * are too many. Words without a path are looked for in the whole answer; with statuses too, both must hold.
 */
function matchHints(at: string, label: string, match: RecipeMatch): Hint[] {
  const statuses = match.status ?? []
  const contains = match.contains ?? ''
  if (statuses.length > STATUSES_MOST) return [{ at, message: `${label}: حداکثر ${formatNumber(STATUSES_MOST)} کد وضعیت.` }]
  if (statuses.some((code) => code < 100 || code > 599)) return [{ at, message: `${label}: کد وضعیت باید بین ۱۰۰ و ۵۹۹ باشد.` }]
  if (lengthOf(contains) > CONTAINS_MOST || hasControl(contains)) return [{ at, message: `${label}: متن بلندتر از ${formatNumber(CONTAINS_MOST)} حرف است یا حرف کنترلی دارد.` }]
  if (statuses.length === 0 && contains === '')
    return [{ at, message: (match.path ?? '') !== '' ? `${label}: متنی را که در آن مسیر می‌آید بنویسید.` : `${label}: کدهای وضعیت، یا متنی را که جواب باید داشته باشد بنویسید.` }]
  return answerPathHint(at, label, match.path)
}

/** The unit of a value field when it is none of the field's. */
function unitHint(field: ValueField, unit: string | undefined): Hint[] {
  const units = VALUE_FIELDS[field].units
  if (units.length === 0 || units.some((each) => each.value === unit)) return []
  return [{ at: `user.${field}`, message: `واحد «${VALUE_FIELDS[field].label}» را انتخاب کنید.` }]
}

/** A token's header, parameter or cookie: its name, and its value holding the token alone (unless a parameter is the token). */
function sendHints(at: string, send: { in: string; name: string; value: string }): Hint[] {
  const hints: Hint[] = []
  if (send.name.trim() === '') hints.push({ at, message: 'نام هدر، پارامتر یا کوکی که توکن با آن فرستاده می‌شود خالی است.' })
  else if (!SEND_NAME.test(send.name)) hints.push({ at, message: 'نام هدر، پارامتر یا کوکی توکن فقط حرف انگلیسی، عدد و - _ . دارد (حداکثر ۱۰۰ حرف).' })
  if (send.in === 'query') return hints
  if (!send.value.includes(written('token'))) hints.push({ at, message: `مقدار فرستاده‌شده باید ${written('token')} را داشته باشد.` })
  if (lengthOf(send.value) > SEND_VALUE_MOST || hasControl(send.value)) hints.push({ at, message: `مقدار فرستاده‌شده بلندتر از ${formatNumber(SEND_VALUE_MOST)} حرف است یا حرف کنترلی دارد.` })
  if (unfinished(send.value)) hints.push({ at, message: UNFINISHED })
  for (const name of placeholdersIn(send.value)) if (!TOKEN_ONLY.includes(name)) hints.push({ at, message: `${written(name)} در فرستادن توکن به کار نمی‌آید؛ فقط ${written('token')}.` })
  return hints
}

/** The sign-in's faults: the token's sending, the login request and where its answer holds the token. */
function authHints(recipe: Recipe): Hint[] {
  const { mode, token, login } = recipe.auth
  if (mode === 'token') return token ? sendHints('auth.token', token) : [{ at: 'auth.token', message: 'گفته نشده توکن چطور فرستاده شود.' }]
  if (mode !== 'login') return []
  if (!login) return [{ at: 'auth.login', message: 'درخواست ورود نوشته نشده.' }]
  const hints = [...requestHints('login', login.request, 'auth.login.request'), ...answerPathHint('auth.login.token_path', 'جای توکن در جواب', login.token_path)]
  if (!sends(login.request, 'password'))
    hints.push({
      at: 'auth.login.request',
      message: `درخواست ورود ${written('password')} را نمی‌فرستد؛ رمز را در فیلد «رمز عبور» همین فرم بنویسید و جایش ${written('password')} بگذارید — رمزی که در خود دستورها نوشته شود در فایل خروجی هم می‌آید.`,
      note: true,
    })
  if (login.token_path !== '') hints.push(...(login.send ? sendHints('auth.login.send', login.send) : [{ at: 'auth.login.send', message: 'گفته نشده توکن ورود چطور فرستاده شود.' }]))
  if (!Number.isInteger(login.minutes) || login.minutes < MINUTES.min || login.minutes > MINUTES.max)
    hints.push({ at: 'auth.login.minutes', message: `مدت نگه داشتن ورود باید بین ${formatNumber(MINUTES.min)} و ${formatNumber(MINUTES.max)} دقیقه باشد.` })
  return hints
}

/** Whether any request uses a placeholder. */
function usesAnywhere(recipe: Recipe, name: string): boolean {
  return Object.values(recipe.requests).some((request) => request !== undefined && templatesOf(request).some((template) => placeholdersIn(template).includes(name)))
}

/** Whether a request sends a placeholder anywhere. */
function sends(request: RecipeRequest, name: string): boolean {
  return templatesOf(request).some((template) => placeholdersIn(template).includes(name))
}

/** What reading a user needs: its name, its limit and deadline, whether it is on, what it used. */
function userHints(recipe: Recipe): Hint[] {
  const user = recipe.user
  const hints: Hint[] = []
  if (user.name.trim() === '') hints.push({ at: 'user.name', message: 'جای نام کاربر در جواب گفته نشده.' })
  if (user.limit.path === '') hints.push({ at: 'user.limit', message: 'جای حجم کاربر در جواب گفته نشده.' })
  if (user.expire.path === '') hints.push({ at: 'user.expire', message: 'جای انقضای کاربر در جواب گفته نشده.' })
  if (user.enabled.path === '') hints.push({ at: 'user.enabled', message: 'جای روشن یا خاموش بودن کاربر در جواب گفته نشده.' })
  else if (user.enabled.on.length === 0) hints.push({ at: 'user.enabled', message: 'دست‌کم یک مقدار که یعنی «روشن» بنویسید.' })
  else if (user.enabled.on.length > ON_MOST) hints.push({ at: 'user.enabled', message: `حداکثر ${formatNumber(ON_MOST)} مقدار برای «روشن».` })
  if (!user.used?.path && !(user.upload?.path && user.download?.path)) hints.push({ at: 'user.used', message: 'جای مصرف کاربر (یا آپلود و دانلودش) در جواب گفته نشده.' })
  for (const field of VALUE_FIELD_ORDER) {
    const value: { path: string; unit?: string } | undefined = user[field]
    if (value === undefined || value.path === '') continue
    hints.push(...unitHint(field, value.unit), ...answerPathHint(`user.${field}`, VALUE_FIELDS[field].label, value.path))
  }
  hints.push(...answerPathHint('user.root', 'جای کاربر در جواب', user.root), ...answerPathHint('user.name', 'نام کاربر', user.name), ...answerPathHint('user.id', 'شناسه کاربر', user.id))
  hints.push(
    ...answerPathHint('user.enabled', 'روشن بودن', user.enabled.path),
    ...answerPathHint('user.link', 'لینک اشتراک', user.link?.path),
    ...answerPathHint('user.configs', 'کانفیگ‌ها', user.configs?.path),
  )
  const prefix = user.link?.prefix ?? ''
  if (user.link?.path && prefix !== '' && (!/^https?:\/\/[^/\s?#]+/i.test(prefix) || lengthOf(prefix) > PREFIX_MOST || hasControl(prefix)))
    hints.push({ at: 'user.link', message: 'پیشوند لینک نسبی باید آدرس کامل باشد (مثل https://sub.example.com).' })
  if (usesAnywhere(recipe, 'id') && !user.id) hints.push({ at: 'user.id', message: `${written('id')} به کار رفته، ولی جای شناسه کاربر در جواب گفته نشده.` })
  if ((recipe.requests.create_on_hold || recipe.requests.update_on_hold) && !user.on_hold?.path) {
    hints.push({ at: 'user.on_hold', message: 'درخواست ساخت یا ویرایش با شروع از اولین اتصال هست، ولی جای «مدت در انتظار اولین اتصال» در جواب گفته نشده.' })
  }
  return hints
}

/** An on/off word's faults: empty, too long, or with a control character. */
function wordHints(at: string, label: string, word: string): Hint[] {
  if (word.trim() === '') return [{ at, message: `کلمه ${label} خالی است.` }]
  if (lengthOf(word) > WORD_MOST || hasControl(word)) return [{ at, message: `کلمه ${label} بلندتر از ${formatNumber(WORD_MOST)} حرف است یا حرف کنترلی دارد.` }]
  return []
}

/**
 * The recipe's hints, every part at once: the sign-in, the name rule, the values, each request, the readings of a
 * user, the list and configs answers, the errors and the recipe's size — then the notes on what the shop cannot do with
 * it for the server's `delivery`.
 */
export function recipeHints(recipe: Recipe, delivery?: Delivery): Hint[] {
  const hints: Hint[] = [...authHints(recipe)]
  const { names, values, requests, user } = recipe

  if (!Number.isInteger(names.min) || names.min < 1 || names.min > MIN_MOST) hints.push({ at: 'names.min', message: `کوتاه‌ترین نام باید بین ۱ و ${formatNumber(MIN_MOST)} حرف باشد.` })
  if (!Number.isInteger(names.max) || names.max < names.min || names.max > MAX_MOST) hints.push({ at: 'names.max', message: `بلندترین نام باید بین کوتاه‌ترین و ${formatNumber(MAX_MOST)} حرف باشد.` })
  hints.push(...wordHints('values.on', 'وضعیت روشن', values.on), ...wordHints('values.off', 'وضعیت خاموش', values.off))
  if (values.on.trim() !== '' && values.on === values.off) hints.push({ at: 'values.off', message: 'کلمه‌های روشن و خاموش یکی هستند.' })

  for (const key of REQUIRED_REQUESTS) hints.push(...requestHints(key, requests[key], `requests.${key}`))
  for (const key of OPTIONAL_REQUESTS) {
    const request = requests[key]
    if (request) hints.push(...requestHints(key, request, `requests.${key}`))
  }
  if (!sends(requests.create, 'username')) hints.push({ at: 'requests.create', message: `${requestName('create')}: نام کاربر (${written('username')}) فرستاده نمی‌شود.` })
  if (!user.many && !sends(requests.get, 'username'))
    hints.push({ at: 'requests.get', message: `${requestName('get')}: نام کاربر (${written('username')}) فرستاده نمی‌شود؛ مگر جوابش لیست کاربرها باشد.` })

  hints.push(...userHints(recipe))

  if (requests.list) {
    // Blank, the list is the whole answer (a bare JSON list).
    if (!recipe.list) hints.push({ at: 'list.items', message: 'جای کاربرها در جواب لیست گفته نشده.' })
    else hints.push(...answerPathHint('list.items', 'جای کاربرها', recipe.list.items), ...answerPathHint('list.total', 'تعداد کل کاربرها', recipe.list.total))
  }
  if (requests.configs) {
    if (!recipe.configs_answer) hints.push({ at: 'configs_answer.path', message: 'جای کانفیگ‌ها در جواب درخواست کانفیگ‌ها گفته نشده.' })
    else if (recipe.configs_answer.format === 'text' && recipe.configs_answer.path !== '')
      hints.push({ at: 'configs_answer.path', message: 'جواب «متن خط‌به‌خط یا base64» همه بدنه است؛ جای کانفیگ‌ها را خالی بگذارید.' })
    else hints.push(...answerPathHint('configs_answer.path', 'جای کانفیگ‌ها در جواب', recipe.configs_answer.path))
  }

  hints.push(...matchHints('errors.not_found', '«کاربر پیدا نشد»', recipe.errors.not_found))
  if (recipe.errors.taken) hints.push(...matchHints('errors.taken', '«نام تکراری است»', recipe.errors.taken))
  hints.push(...answerPathHint('errors.message', 'جای متن خطای پنل', recipe.errors.message))

  if (new TextEncoder().encode(JSON.stringify(recipeToSend(recipe))).length > RECIPE_MOST) hints.push({ at: 'recipe', message: `دستورها بزرگ‌تر از ${formatNumber(RECIPE_MOST / 1024)} کیلوبایت است.` })

  return [...hints, ...notes(recipe, delivery)]
}

/** The placeholders that come out "no limit" for each value, sent as the recipe's `values` say. */
const ABSENT_OF: { value: 'unlimited_traffic' | 'never_expires'; prefix: string; words: string }[] = [
  { value: 'unlimited_traffic', prefix: 'traffic_', words: 'حجم نامحدود «کلید فرستاده نشود» است؛ پنل در ویرایش حجم قبلی را نگه می‌دارد و سرویسی که نامحدود می‌شود در پنل محدود می‌ماند.' },
  {
    value: 'never_expires',
    prefix: 'expire_',
    words: 'بدون تاریخ پایان «کلید فرستاده نشود» است؛ پنل در ویرایش تاریخ پایان قبلی را نگه می‌دارد و سرویسی که بدون پایان می‌شود در پنل همان پایان را دارد.',
  },
]

/**
 * What the shop will not do with the recipe as it is: give the link or the configs, keep to a device limit, change a
 * limit or an end to none by an update that leaves the key out.
 */
function notes(recipe: Recipe, delivery: Delivery | undefined): Hint[] {
  const said: Hint[] = []
  const user = recipe.user
  const configs = readsConfigs(recipe)
  if (!user.link?.path)
    said.push({
      at: 'user.link',
      message: delivery === 'configs' ? 'جای لینک اشتراک گفته نشده.' : 'جای لینک اشتراک گفته نشده؛ تا وقتی تحویل سرویس لینک اشتراک دارد، این سرور قابل فروش نیست.',
      note: true,
    })
  if (!configs && delivery !== undefined && delivery !== 'subscription')
    said.push({ at: 'user.configs', message: 'جای کانفیگ‌ها گفته نشده (نه در جواب خواندن کاربر، نه با درخواست کانفیگ‌ها)؛ تحویل سرویس کانفیگ دارد.', note: true })
  // A device limit is kept only when it is read and every request setting a user's terms sends it (an extra device goes by an update).
  const terms = TERM_REQUESTS.flatMap((key) => recipe.requests[key] ?? [])
  const mapped = Boolean(user.ip_limit?.path)
  if ((mapped || terms.some((request) => sends(request, 'ip_limit'))) && !(mapped && terms.every((request) => sends(request, 'ip_limit'))))
    said.push({
      at: 'user.ip_limit',
      message: `تعداد کاربر هم‌زمان وقتی کار می‌کند که جایش در جواب گفته شود و ${written('ip_limit')} در درخواست‌های ساخت و ویرایش کاربر (و شکل شروع از اولین اتصالشان) فرستاده شود.`,
      note: true,
    })
  for (const { value, prefix, words } of ABSENT_OF) {
    const omitted: Absent = recipe.values[value]
    const updates = (['update', 'update_on_hold'] as const).filter((key) => {
      const request = recipe.requests[key]
      return request !== undefined && templatesOf(request).some((template) => placeholdersIn(template).some((name) => name.startsWith(prefix)))
    })
    if (omitted === 'omit' && updates.length > 0) said.push({ at: `values.${value}`, message: `${requestName(updates[0] ?? 'update')}: ${words}`, note: true })
  }
  return said
}

/** The hints at a part of the recipe and under it (`requests.create` holds `requests.create.path`). */
export function hintsAt(hints: readonly Hint[], at: string): Hint[] {
  return hints.filter((hint) => hint.at === at || hint.at.startsWith(`${at}.`))
}

/** The faults among the hints (no notes). */
export function faultsOf(hints: readonly Hint[]): Hint[] {
  return hints.filter((hint) => hint.note !== true)
}
