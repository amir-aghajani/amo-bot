import { handsConfigs, handsCredentials, handsLink, type Delivery } from '@/lib/config-links'
import { CREDENTIAL_LABELS, PACKAGE_FIELDS, USER_LABELS, VALUE_FIELD_ORDER, VALUE_FIELDS, type ValueField } from '@/lib/custom-panel/fields'
import { isPath } from '@/lib/custom-panel/paths'
import { allowedIn, isPlaceholder, placeholdersIn, TERMS, TOKEN_ONLY, unquotedPlaceholder, written } from '@/lib/custom-panel/placeholders'
import {
  ALL_REQUESTS,
  hasRows,
  lacksEquals,
  pages,
  parsedJson,
  readsConfigs,
  readsCredentials,
  recipeToSend,
  refusedRequest,
  requestLabel,
  requiredRequests,
  SECRET_CHARS,
  SECRET_LENGTH,
  sellsPackages,
  sends,
  stringsOf,
  templatesOf,
  type Absent,
  type Pair,
  type Recipe,
  type RecipeFlag,
  type RecipeMatch,
  type RecipeRequest,
  type RequestSlot,
} from '@/lib/custom-panel/recipe'
import { hasControl } from '@/lib/custom-panel/scalars'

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

/** How many users or packages a page of a paged list or catalogue may hold. */
export const PAGE_SIZE = { min: 1, max: 500 } as const

/** The most rows a request's query, headers or form holds. */
export const ROWS_MOST = 30

/** The most values meaning "on" (or ended, or blocked), statuses of a match, and words meaning unlimited traffic. */
const ON_MOST = 20
const STATUSES_MOST = 20
const UNLIMITED_MOST = 20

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
const READ_ONLY: readonly RequestSlot[] = ['get', 'list', 'configs', 'test', 'packages', 'balance']

/** The methods that write. */
const WRITE_METHODS: readonly string[] = ['PUT', 'PATCH', 'DELETE']

/** The requests that set a user's terms: what sends its traffic limit and its device limit (CustomDriver::TERMS). */
const TERM_REQUESTS = ['create', 'update', 'create_on_hold', 'update_on_hold'] as const

/** «درخواست «ساخت کاربر»»: a request named as the owner reads it, in a recipe of its kind (`packages`). */
function requestName(slot: RequestSlot, packages = false): string {
  return `درخواست «${requestLabel(slot, packages)}»`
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

/**
 * Whether a path has a `.` or `..` part as any server may read it (Templates::climbs()): its dots and slashes
 * percent-encoded or not, a backslash a slash.
 */
function climbs(path: string): boolean {
  const read = path.replace(/%(?:2e|2f|5c)/gi, decodeURIComponent)
  return read.split(/[\\/]/).some((part) => part === '.' || part === '..')
}

/** Why a request's path cannot be sent; null when it can. */
export function pathProblem(path: string): string | null {
  if (path === '') return 'مسیر خالی است.'
  if (!path.startsWith('/')) return 'مسیر باید با / شروع شود.'
  if (path.startsWith('//') || path.includes('://')) return 'فقط مسیر بعد از آدرس پنل را بنویسید، نه یک آدرس کامل.'
  if (path.includes('//')) return 'دو / پشت سر هم در مسیر نیاید.'
  if (climbs(path)) return 'بخشی از مسیر نباید . یا .. باشد.'
  if (/\s/.test(path) || hasControl(path)) return 'فاصله یا حرف کنترلی در مسیر نیاید.'
  if (path.includes('?') || path.includes('#')) return 'پارامترها را در ردیف‌های query بنویسید، نه در مسیر.'
  if (lengthOf(path) > PATH_MOST) return `مسیر بلندتر از ${PATH_MOST} حرف است.`
  if (unfinished(path)) return UNFINISHED
  return null
}

/** The keys of a JSON value, at every depth. */
function keysOf(value: unknown): string[] {
  if (Array.isArray(value)) return value.flatMap(keysOf)
  if (typeof value !== 'object' || value === null) return []
  return Object.entries(value).flatMap(([key, item]) => [key, ...keysOf(item)])
}

/** The lists and objects among JSON values. */
const nested = (values: unknown[]) => values.filter((value) => typeof value === 'object' && value !== null)

/** Whether a JSON value nests more than `most` lists and objects deep — read a level at a time: any depth may be typed. */
function deeperThan(value: unknown, most: number): boolean {
  let level = nested([value])
  for (let depth = 0; level.length > 0; depth++) {
    if (depth === most) return true
    level = nested(level.flatMap((item): unknown[] => Object.values(item)))
  }
  return false
}

/** Why a JSON body cannot be sent; null when it can. A placeholder outside quotes is said by name. */
export function jsonProblem(json: string): string | null {
  if (json.trim() === '') return 'بدنه JSON خالی است.'
  if (lengthOf(json) > JSON_MOST) return `بدنه JSON بلندتر از ${JSON_MOST} حرف است.`
  if (hasControl(json, true)) return 'بدنه JSON حرف کنترلی دارد؛ جز فاصله، تب و خط تازه چیزی از این دست نمی‌آید.'
  const bare = unquotedPlaceholder(json)
  if (bare !== null) return `جای‌نمای ${bare} باید داخل گیومه باشد: "${bare}" (عدد و true/false خودشان درست فرستاده می‌شوند).`
  const body = parsedJson(json)
  if (body === undefined) return 'متن JSON درست نیست؛ ویرگول‌ها، گیومه‌ها و آکولادها را بررسی کنید.'
  if (typeof body !== 'object' || body === null) return 'بدنه JSON باید یک شیء {…} یا لیست […] باشد.'
  if (deeperThan(body, JSON_DEPTH_MOST)) return `بدنه JSON بیش از ${JSON_DEPTH_MOST} لایه تو در تو دارد.`
  if (keysOf(body).some((key) => key.includes('{{'))) return 'جای‌نما در نام کلیدها نمی‌آید؛ فقط در مقدارها.'
  if (stringsOf(body).some(unfinished)) return UNFINISHED
  return null
}

/**
 * The placeholders a request's templates hold that it may not: unknown ones, ones of another request — and a term in a
 * package panel's recipe (`packages`), said to be the package's.
 */
function placeholderHints(slot: RequestSlot, at: string, templates: string[], packages: boolean): Hint[] {
  const hints: Hint[] = []
  for (const name of new Set(templates.flatMap(placeholdersIn))) {
    if (!isPlaceholder(name)) hints.push({ at, message: `${written(name)} جای‌نمای شناخته‌شده‌ای نیست.` })
    else if (!allowedIn(slot, name, packages))
      hints.push({
        at,
        message:
          packages && TERMS.includes(name)
            ? `${written(name)} در دستورهای پنل پکیجی به کار نمی‌رود: حجم، زمان و تعداد کاربر را پکیج تعیین می‌کند.`
            : `${written(name)} در ${requestName(slot, packages)} به کار نمی‌آید.`,
      })
  }
  return hints
}

/**
 * A list of rows' faults: more than the server takes; a name empty, holding a placeholder (a name is never a template),
 * too long or with a control character; a value too long, broken over lines or left with a placeholder unfinished.
 */
function rowHints(label: string, rows: Pair[], nameMost = ROW_NAME_MOST): Hint[] {
  if (rows.length > ROWS_MOST) return [{ at: '', message: `${label} حداکثر ${ROWS_MOST} ردیف دارد.` }]
  const names = rows.map(([name = '']) => name)
  const values = rows.map(([, value = '']) => value)
  const faults = [
    names.some((name) => name.trim() === '') && `نام یکی از ${label} خالی است.`,
    names.some((name) => name.includes('{{')) && `نام ${label} جای‌نما نمی‌گیرد؛ فقط مقدارشان.`,
    names.some((name) => lengthOf(name) > nameMost || hasControl(name)) && `نام یکی از ${label} بلندتر از ${nameMost} حرف است یا حرف کنترلی دارد.`,
    values.some((value) => lengthOf(value) > VALUE_MOST || hasControl(value)) && `مقدار یکی از ${label} بلندتر از ${VALUE_MOST} حرف است یا خط تازه یا حرف کنترلی دارد.`,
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

/**
 * A request's own faults: its method, path, rows, body, ok test and the placeholders it holds — in a recipe of its
 * kind (`packages`) — and credentials in it.
 */
function requestHints(slot: RequestSlot, request: RecipeRequest, at: string, packages = false): Hint[] {
  const name = requestName(slot, packages)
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
    else hints.push(...noted('body.json', credentialKeys(parsedJson(request.body.json))))
  }
  if (hasRows(request)) {
    if (request.body.form.length === 0) hints.push({ at: `${at}.body.form`, message: `${name}: بدنه فرم ردیفی ندارد؛ دست‌کم یک فیلد بنویسید.` })
    hints.push(...said('body.form', rowHints('فیلدهای فرم', request.body.form)), ...noted('body.form', credentialRows(request.body.form, 'فیلد')))
  }
  if (request.ok) {
    hints.push(...said('ok', answerPathHint('', 'آزمون موفقیت', request.ok.path)))
    if (lacksEquals(request.ok)) hints.push({ at: `${at}.ok`, message: `${name} › آزمون موفقیت: «برابر با» داده نشده است (equals).` })
  }
  return [...hints, ...placeholderHints(slot, at, templatesOf(request), packages)]
}

/** Why an answer's path is written wrong ("a..b", ".a", too long); none when it is right. */
function answerPathHint(at: string, label: string, path: string | undefined): Hint[] {
  if (path === undefined) return []
  if (!isPath(path)) return [{ at, message: `مسیر «${label}» درست نوشته نشده؛ بخش‌ها با یک نقطه جدا می‌شوند (data.user.name).` }]
  if (lengthOf(path) > ANSWER_PATH_MOST || hasControl(path)) return [{ at, message: `مسیر «${label}» بلندتر از ${ANSWER_PATH_MOST} حرف است یا حرف کنترلی دارد.` }]
  return []
}

/** A path the server requires: said missing while blank, else written right. */
function requiredPathHint(at: string, label: string, path: string | undefined): Hint[] {
  return (path ?? '') === '' ? [{ at, message: `جای «${label}» در جواب گفته نشده.` }] : answerPathHint(at, label, path)
}

/**
 * A match's faults: it says nothing (no status, no words), its words are too long, a status is out of HTTP's or there
 * are too many. Words without a path are looked for in the whole answer; with statuses too, both must hold.
 */
function matchHints(at: string, label: string, match: RecipeMatch): Hint[] {
  const statuses = match.status ?? []
  const contains = match.contains ?? ''
  if (statuses.length > STATUSES_MOST) return [{ at, message: `${label}: حداکثر ${STATUSES_MOST} کد وضعیت.` }]
  if (statuses.some((code) => code < 100 || code > 599)) return [{ at, message: `${label}: کد وضعیت باید بین ۱۰۰ و ۵۹۹ باشد.` }]
  if (lengthOf(contains) > CONTAINS_MOST || hasControl(contains)) return [{ at, message: `${label}: متن بلندتر از ${CONTAINS_MOST} حرف است یا حرف کنترلی دارد.` }]
  if (statuses.length === 0 && contains === '')
    return [{ at, message: (match.path ?? '') !== '' ? `${label}: متنی را که در آن مسیر می‌آید بنویسید.` : `${label}: کدهای وضعیت، یا متنی را که جواب باید داشته باشد بنویسید.` }]
  return answerPathHint(at, label, match.path)
}

/**
 * A flag's faults (a user ended, an account blocked) once it has a path — without one it is not sent: the path written
 * right, and 1 to 20 values meaning yes.
 */
function flagHints(at: string, label: string, word: string, flag: RecipeFlag | undefined): Hint[] {
  if (!flag?.path) return []
  if (flag.values.length === 0) return [{ at, message: `دست‌کم یک مقدار که یعنی «${word}» بنویسید.` }]
  if (flag.values.length > ON_MOST) return [{ at, message: `حداکثر ${ON_MOST} مقدار برای «${word}».` }]
  return answerPathHint(at, label, flag.path)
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
  if (lengthOf(send.value) > SEND_VALUE_MOST || hasControl(send.value)) hints.push({ at, message: `مقدار فرستاده‌شده بلندتر از ${SEND_VALUE_MOST} حرف است یا حرف کنترلی دارد.` })
  if (unfinished(send.value)) hints.push({ at, message: UNFINISHED })
  for (const name of placeholdersIn(send.value)) if (!TOKEN_ONLY.includes(name)) hints.push({ at, message: `${written(name)} در فرستادن توکن به کار نمی‌آید؛ فقط ${written('token')}.` })
  return hints
}

/** The sign-in's faults: the token's sending, the login request and where its answer holds the token. HTTP Basic has none. */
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
    hints.push({ at: 'auth.login.minutes', message: `مدت نگه داشتن ورود باید بین ${MINUTES.min} و ${MINUTES.max} دقیقه باشد.` })
  return hints
}

/** The requests of the recipe's kind that use a placeholder, by key (one of the other kind is refused, never read). */
function usersOf(recipe: Recipe, name: string): RequestSlot[] {
  const packages = sellsPackages(recipe)
  return ALL_REQUESTS.filter((key) => {
    const request = recipe.requests[key]
    return request !== undefined && !refusedRequest(key, packages) && sends(request, name)
  })
}

/** What reading a user needs: its name, its limit and deadline, whether it is on, what it used — and what the requests read back. */
function userHints(recipe: Recipe, packages: boolean): Hint[] {
  const user = recipe.user
  const hints: Hint[] = []
  if (user.name.trim() === '') hints.push({ at: 'user.name', message: 'جای نام کاربر در جواب گفته نشده.' })
  if (user.limit.path === '') hints.push({ at: 'user.limit', message: 'جای حجم کاربر در جواب گفته نشده.' })
  if (user.expire.path === '') hints.push({ at: 'user.expire', message: 'جای انقضای کاربر در جواب گفته نشده.' })
  if (user.enabled.path === '') hints.push({ at: 'user.enabled', message: 'جای روشن یا خاموش بودن کاربر در جواب گفته نشده.' })
  else if (user.enabled.on.length === 0) hints.push({ at: 'user.enabled', message: 'دست‌کم یک مقدار که یعنی «روشن» بنویسید.' })
  else if (user.enabled.on.length > ON_MOST) hints.push({ at: 'user.enabled', message: `حداکثر ${ON_MOST} مقدار برای «روشن».` })
  if (!user.used?.path && !(user.upload?.path && user.download?.path)) hints.push({ at: 'user.used', message: 'جای مصرف کاربر (یا آپلود و دانلودش) در جواب گفته نشده.' })
  for (const field of VALUE_FIELD_ORDER) {
    const value: { path: string; unit?: string } | undefined = user[field]
    if (value === undefined || value.path === '') continue
    hints.push(...unitHint(field, value.unit), ...answerPathHint(`user.${field}`, VALUE_FIELDS[field].label, value.path))
  }
  hints.push(...answerPathHint('user.root', 'جای کاربر در جواب', user.root), ...answerPathHint('user.name', USER_LABELS.name, user.name), ...answerPathHint('user.id', USER_LABELS.id, user.id))
  hints.push(...answerPathHint('user.second_id', USER_LABELS.second_id, user.second_id))
  if ((user.total ?? '') !== '') {
    hints.push(...answerPathHint('user.total', 'تعداد کل در جواب', user.total))
    if (!user.many) hints.push({ at: 'user.total', message: '«تعداد کل در جواب» فقط با «در این جا لیستی از کاربرهاست» به کار می‌رود.' })
  }
  hints.push(
    ...answerPathHint('user.enabled', USER_LABELS.enabled, user.enabled.path),
    ...answerPathHint('user.link', USER_LABELS.link, user.link?.path),
    ...answerPathHint('user.configs', USER_LABELS.configs, user.configs?.path),
    ...flagHints('user.ended', USER_LABELS.ended, 'تمام شده', user.ended),
    ...answerPathHint('user.credentials', CREDENTIAL_LABELS.username, user.credentials?.username),
    ...answerPathHint('user.credentials', CREDENTIAL_LABELS.password, user.credentials?.password),
  )
  const prefix = user.link?.prefix ?? ''
  if (user.link?.path && prefix !== '' && (!/^https?:\/\/[^/\s?#]+/i.test(prefix) || lengthOf(prefix) > PREFIX_MOST || hasControl(prefix)))
    hints.push({ at: 'user.link', message: 'پیشوند لینک نسبی باید آدرس کامل باشد (مثل https://sub.example.com).' })
  // A request holding an id get reads first could never be sent while get reads none (Recipe::readBack()).
  if (usersOf(recipe, 'id').length > 0 && !user.id) hints.push({ at: 'user.id', message: `${written('id')} به کار رفته، ولی جای شناسه کاربر در جواب گفته نشده.` })
  if (usersOf(recipe, 'second_id').length > 0 && !user.second_id) hints.push({ at: 'user.second_id', message: `${written('second_id')} به کار رفته، ولی جای شناسه دوم در جواب گفته نشده.` })
  if (!packages && (recipe.requests.create_on_hold || recipe.requests.update_on_hold) && !user.on_hold?.path) {
    hints.push({ at: 'user.on_hold', message: 'درخواست ساخت یا ویرایش با شروع از اولین اتصال هست، ولی جای «مدت در انتظار اولین اتصال» در جواب گفته نشده.' })
  }
  return hints
}

/** An on/off word's faults: empty, too long, or with a control character. */
function wordHints(at: string, label: string, word: string): Hint[] {
  if (word.trim() === '') return [{ at, message: `کلمه ${label} خالی است.` }]
  if (lengthOf(word) > WORD_MOST || hasControl(word)) return [{ at, message: `کلمه ${label} بلندتر از ${WORD_MOST} حرف است یا حرف کنترلی دارد.` }]
  return []
}

/** The rule of the shop's secret for a user — and the requests that send `{{secret}}` without one, which the server refuses. */
function secretHints(recipe: Recipe, packages: boolean): Hint[] {
  const { secret } = recipe
  if (!secret) return usersOf(recipe, 'secret').map((key) => ({ at: 'secret', message: `${requestName(key, packages)}: ${written('secret')} به کار رفته، ولی «رمز کاربرها» روشن نیست.` }))
  const hints: Hint[] = []
  if (!Number.isInteger(secret.length) || secret.length < SECRET_LENGTH.min || secret.length > SECRET_LENGTH.max)
    hints.push({ at: 'secret', message: `طول رمز باید بین ${SECRET_LENGTH.min} و ${SECRET_LENGTH.max} حرف باشد.` })
  if (!SECRET_CHARS.includes(secret.chars)) hints.push({ at: 'secret', message: 'حرف‌های مجاز رمز را انتخاب کنید.' })
  return hints
}

/**
 * A list's or a catalogue's paging (Recipe::pages()): `{{page_size}}` only beside `{{page}}` or `{{offset}}`, and a
 * request that pages with its page size (`at`, «`label`») — 1 to 500.
 */
function pagingHints(slot: 'list' | 'packages', request: RecipeRequest, pageSize: number | undefined, at: string, label: string, packages: boolean): Hint[] {
  if (!pages(request))
    return sends(request, 'page_size')
      ? [{ at: `requests.${slot}`, message: `${requestName(slot, packages)}: ${written('page_size')} فقط همراه ${written('page')} یا ${written('offset')} به کار می‌رود.` }]
      : []
  if (pageSize === undefined) return [{ at, message: `${requestName(slot, packages)} صفحه‌به‌صفحه می‌خواند؛ «${label}» را بنویسید.` }]
  if (!Number.isInteger(pageSize) || pageSize < PAGE_SIZE.min || pageSize > PAGE_SIZE.max) return [{ at, message: `«${label}» باید بین ${PAGE_SIZE.min} و ${PAGE_SIZE.max} باشد.` }]
  return []
}

/** Where a package panel's packages are and each one's values: its key, title, traffic and days required. */
function packagesHints(recipe: Recipe): Hint[] {
  const map = recipe.packages
  if (!map) return []
  const unlimited = map.unlimited ?? []
  const hints = [
    ...answerPathHint('packages.items', 'جای پکیج‌ها', map.items),
    ...requiredPathHint('packages.key', PACKAGE_FIELDS.key, map.key),
    ...requiredPathHint('packages.title', PACKAGE_FIELDS.title, map.title),
    ...requiredPathHint('packages.traffic', PACKAGE_FIELDS.traffic, map.traffic.path),
    ...requiredPathHint('packages.days', PACKAGE_FIELDS.days, map.days),
    ...answerPathHint('packages.devices', PACKAGE_FIELDS.devices, map.devices),
    ...answerPathHint('packages.price', PACKAGE_FIELDS.price, map.price),
  ]
  if (unlimited.length > UNLIMITED_MOST || unlimited.some((word) => word.trim() === '' || lengthOf(word) > WORD_MOST || hasControl(word)))
    hints.push({ at: 'packages.unlimited', message: `«مقدارهای حجم نامحدود» حداکثر ${UNLIMITED_MOST} کلمه است، هر کدام تا ${WORD_MOST} حرف.` })
  return hints
}

/** Where the credit is in the «اعتبار پنل» answer, with its request: one of what is left and whether it is blocked. */
function balanceHints(recipe: Recipe): Hint[] {
  if (!recipe.requests.balance) return []
  const balance = recipe.balance
  if (!balance) return [{ at: 'balance', message: 'درخواست اعتبار پنل هست، ولی جای اعتبار در جواب آن گفته نشده.' }]
  if (!balance.available && !balance.blocked?.path) return [{ at: 'balance', message: '«اعتبار مانده» یا «مسدود بودن» را بنویسید؛ یکی از این دو لازم است.' }]
  return [...answerPathHint('balance.available', 'اعتبار مانده', balance.available || undefined), ...flagHints('balance.blocked', 'مسدود بودن', 'مسدود', balance.blocked)]
}

/**
 * The requests' faults: those the recipe's kind requires and lacks, those of the other kind (refused, not read), and
 * each request's own — then what create, get and a package panel's renewal must send.
 */
function requestsHints(recipe: Recipe, packages: boolean): Hint[] {
  const { requests } = recipe
  const hints: Hint[] = []
  for (const key of requiredRequests(packages)) {
    if (!requests[key])
      hints.push({
        at: 'requests',
        message: `درخواست «${requestLabel(key, packages)}» داده نشده است${packages && !['create', 'get', 'delete'].includes(key) ? '؛ دستورهای پنل پکیجی آن را لازم دارند.' : '.'}`,
      })
  }
  for (const key of ALL_REQUESTS) {
    const request = requests[key]
    if (!request) continue
    if (refusedRequest(key, packages))
      hints.push({
        at: `requests.${key}`,
        message: packages
          ? `${requestName(key, packages)}: در دستورهای پنل پکیجی به کار نمی‌رود: حجم و زمان کاربر را پکیج تعیین می‌کند.`
          : `${requestName(key, packages)}: فقط در دستورهای پنل پکیجی به کار می‌رود.`,
      })
    else hints.push(...requestHints(key, request, `requests.${key}`, packages))
  }
  if (!sends(requests.create, 'username')) hints.push({ at: 'requests.create', message: `${requestName('create')}: نام کاربر (${written('username')}) فرستاده نمی‌شود.` })
  if (!recipe.user.many && !sends(requests.get, 'username'))
    hints.push({ at: 'requests.get', message: `${requestName('get')}: نام کاربر (${written('username')}) فرستاده نمی‌شود؛ مگر جوابش لیست کاربرها باشد.` })
  if (packages) {
    const why = { create: 'پنل باید بداند کاربر روی کدام پکیج ساخته شود.', renew: 'پنل باید بداند کدام پکیج دوباره خریده شود.' } as const
    for (const key of ['create', 'renew'] as const) {
      const request = requests[key]
      if (request && !sends(request, 'package')) hints.push({ at: `requests.${key}`, message: `${requestName(key, packages)}: ${written('package')} به کار نرفته؛ ${why[key]}` })
    }
  }
  return hints
}

/**
 * The recipe's hints, every part at once: the sign-in, the name rule, the values and the secret, each request, the
 * readings of a user, the list, configs, packages and credit answers, the errors and the recipe's size — then the notes
 * on what the shop cannot do with it for the server's `delivery`.
 */
export function recipeHints(recipe: Recipe, delivery?: Delivery): Hint[] {
  const packages = sellsPackages(recipe)
  const hints: Hint[] = [...authHints(recipe)]
  const { names, values, requests } = recipe

  if (!Number.isInteger(names.min) || names.min < 1 || names.min > MIN_MOST) hints.push({ at: 'names.min', message: `کوتاه‌ترین نام باید بین 1 و ${MIN_MOST} حرف باشد.` })
  if (!Number.isInteger(names.max) || names.max < names.min || names.max > MAX_MOST) hints.push({ at: 'names.max', message: `بلندترین نام باید بین کوتاه‌ترین و ${MAX_MOST} حرف باشد.` })
  hints.push(...wordHints('values.on', 'وضعیت روشن', values.on), ...wordHints('values.off', 'وضعیت خاموش', values.off))
  if (values.on.trim() !== '' && values.on === values.off) hints.push({ at: 'values.off', message: 'کلمه‌های روشن و خاموش یکی هستند.' })
  hints.push(...secretHints(recipe, packages))

  hints.push(...requestsHints(recipe, packages))
  hints.push(...userHints(recipe, packages))

  if (requests.list) {
    // Blank, the list is the whole answer (a bare JSON list).
    if (!recipe.list) hints.push({ at: 'list.items', message: 'جای کاربرها در جواب لیست گفته نشده.' })
    else {
      const listed = [...answerPathHint('list.items', 'جای کاربرها', recipe.list.items), ...answerPathHint('list.total', 'تعداد کل کاربرها', recipe.list.total)]
      // A list map the server cannot read is not paged at all (Recipe::parse()).
      hints.push(...listed, ...(listed.length === 0 ? pagingHints('list', requests.list, recipe.list.page_size, 'list.page_size', 'کاربرهای هر صفحه', packages) : []))
    }
  }
  if (requests.configs) {
    if (!recipe.configs_answer) hints.push({ at: 'configs_answer.path', message: 'جای کانفیگ‌ها در جواب درخواست کانفیگ‌ها گفته نشده.' })
    else if (recipe.configs_answer.format === 'text' && recipe.configs_answer.path !== '')
      hints.push({ at: 'configs_answer.path', message: 'جواب «متن خط‌به‌خط یا base64» همه بدنه است؛ جای کانفیگ‌ها را خالی بگذارید.' })
    else hints.push(...answerPathHint('configs_answer.path', 'جای کانفیگ‌ها در جواب', recipe.configs_answer.path))
  }
  const catalogue = packagesHints(recipe)
  hints.push(...catalogue)
  if (recipe.packages && requests.packages && catalogue.length === 0)
    hints.push(...pagingHints('packages', requests.packages, recipe.packages.page_size, 'packages.page_size', 'پکیج‌های هر صفحه', packages))
  hints.push(...balanceHints(recipe))

  hints.push(...matchHints('errors.not_found', '«کاربر پیدا نشد»', recipe.errors.not_found))
  if (recipe.errors.taken) hints.push(...matchHints('errors.taken', '«نام تکراری است»', recipe.errors.taken))
  if (recipe.errors.no_credit) hints.push(...matchHints('errors.no_credit', '«اعتبار کافی نیست»', recipe.errors.no_credit))
  hints.push(...answerPathHint('errors.message', 'جای متن خطای پنل', recipe.errors.message))

  if (new TextEncoder().encode(JSON.stringify(recipeToSend(recipe))).length > RECIPE_MOST) hints.push({ at: 'recipe', message: `دستورها بزرگ‌تر از ${RECIPE_MOST / 1024} کیلوبایت است.` })

  return [...hints, ...notes(recipe, delivery, packages)]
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

/** A user's traffic limit as a request may send it, in each unit (Vars::TRAFFIC on the PHP side). */
const TRAFFIC = ['traffic_gb', 'traffic_mb', 'traffic_kb', 'traffic_bytes'] as const

/**
 * What follows of the requests that set a user's terms and send no traffic limit (`keys`, one at least): one is enough
 * for the shop to take the panel for one that holds none (CustomDriver::limitsTraffic()).
 */
function limitlessWords(keys: readonly RequestSlot[]): string {
  const names = keys.map((key) => `«${requestLabel(key, false)}»`).join(' و ')
  const which = keys.length === 1 ? 'این درخواست سقف حجم را به پنل نمی‌فرستد' : 'این درخواست‌ها سقف حجم را به پنل نمی‌فرستند'
  const units = TRAFFIC.map(written).join('، ')
  return `${which}: ${names}. پس فروشگاه این پنل را بدون محدودیت حجم می‌شناسد: روی سرورش پلن حجم‌دار و حجم اضافه فروخته نمی‌شود، اکانت تست و سرویس دلخواه ساخته نمی‌شود و سرویس‌ها فقط با پلن حجم نامحدود تمدید می‌شوند. اگر پنل حجم را محدود می‌کند، یکی از این جای‌نماها را در ${keys.length === 1 ? 'آن' : 'هر کدام'} بگذارید: ${units}`
}

/**
 * What the shop will not do with the recipe as it is: give the link, the configs or the username and password the
 * delivery hands over, or find a new password again once its answer is lost — and, on a terms panel, sell a traffic
 * limit, keep to a device limit, or change a limit or an end to none by an update that leaves the key out. A package
 * panel's terms are its package's: no note on them.
 */
function notes(recipe: Recipe, delivery: Delivery | undefined, packages: boolean): Hint[] {
  const said: Hint[] = []
  const user = recipe.user
  if (!user.link?.path)
    said.push({
      at: 'user.link',
      message: delivery !== undefined && !handsLink(delivery) ? 'جای لینک اشتراک گفته نشده.' : 'جای لینک اشتراک گفته نشده؛ تا وقتی تحویل سرویس لینک اشتراک دارد، این سرور قابل فروش نیست.',
      note: true,
    })
  if (!readsConfigs(recipe) && delivery !== undefined && handsConfigs(delivery))
    said.push({ at: 'user.configs', message: 'جای کانفیگ‌ها گفته نشده (نه در جواب خواندن کاربر، نه با درخواست کانفیگ‌ها)؛ تحویل سرویس کانفیگ دارد.', note: true })
  const credentials = delivery === undefined || handsCredentials(delivery)
  if (!readsCredentials(recipe) && delivery !== undefined && handsCredentials(delivery))
    said.push({ at: 'user.credentials', message: 'نام کاربری و رمز نه از جواب خوانده می‌شود و نه فروشگاه رمزی می‌سازد؛ تحویل سرویس نام کاربری و رمز دارد.', note: true })
  // A password read from nowhere: no path, and no request that sends the shop's own (Reader::user()).
  if (credentials && user.credentials && !user.credentials.password && usersOf(recipe, 'secret').length === 0)
    said.push({ at: 'user.credentials', message: `جای رمز گفته نشده و هیچ درخواستی ${written('secret')} نمی‌فرستد؛ مشتری رمزی نمی‌گیرد.`, note: true })
  // A new link whose answer never comes loses the password it sent, unless a read of the user says it.
  if (credentials && !user.credentials?.password && usersOf(recipe, 'secret').includes('rotate'))
    said.push({
      at: 'user.credentials',
      message: `«تغییر لینک» رمز تازه می‌فرستد، ولی جای رمز در جواب خواندن کاربر گفته نشده؛ اگر جواب پنل به تغییر لینک نرسد، رمز تازه گم می‌شود و مشتری باید دوباره لینکش را تغییر دهد.`,
      note: true,
    })
  if (packages) return said
  const limitless = TERM_REQUESTS.filter((key) => {
    const request = recipe.requests[key]
    return request !== undefined && !TRAFFIC.some((name) => sends(request, name))
  })
  if (limitless.length > 0) said.push({ at: 'requests', message: limitlessWords(limitless), note: true })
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
