import type {
  CustomPanelAuth,
  CustomPanelBalance,
  CustomPanelBody,
  CustomPanelFlag,
  CustomPanelMatch,
  CustomPanelNames,
  CustomPanelPackages,
  CustomPanelPair,
  CustomPanelRecipe,
  CustomPanelRequest,
  CustomPanelScalar,
  CustomPanelSecret,
  CustomPanelSend,
  CustomPanelValues,
} from '@/lib/api-types'
import { placeholdersIn } from '@/lib/custom-panel/placeholders'
import { sameData } from '@/lib/utils'

/*
 * «پنل سفارشی»'s recipe as the editor holds it: how the shop signs in to a panel none of the connectors speaks, the
 * request for each action, and where things are in its answers. The shape is the API's (`version: 1`), the one the
 * server checks and keeps under the server's `meta.recipe`; the editor never adds a key of its own. A terms panel's
 * recipe sends each user's traffic and term; a package panel's (`packages`) sells the panel's own packages.
 */

export type HttpMethod = CustomPanelRequest['method']

export const METHODS: readonly HttpMethod[] = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']

/** One row of a query, a header list or a form body: its name and its template. */
export type Pair = CustomPanelPair

/** A JSON scalar: what an `ok` test compares with, and what an enabled value is. */
export type Scalar = CustomPanelScalar

export type BodyType = CustomPanelBody['type']

const BODY_TYPES: readonly BodyType[] = ['none', 'json', 'form', 'multipart']

/** The bodies of rows: a form sent URL-encoded, or as multipart/form-data. */
const ROW_BODIES: readonly BodyType[] = ['form', 'multipart']

/** One HTTP request to the panel, its parts templates with `{{…}}` placeholders. */
export type RecipeRequest = CustomPanelRequest

/** Where one of a user's values is in an answer, and the unit it is in (none for a count). */
export interface RecipeValue {
  path: string
  unit?: string
}

/**
 * How an answer says something (no such user, a name taken): its status listed, the value at `path` holding `contains`
 * ("" the whole answer), or both — then both must hold.
 */
export type RecipeMatch = CustomPanelMatch

/** A yes or no an answer says by a value at a path (a user ended, an account blocked). */
export type RecipeFlag = CustomPanelFlag

export type AuthMode = CustomPanelAuth['mode']

const AUTH_MODES: readonly AuthMode[] = ['none', 'token', 'login', 'basic']

export type NameChars = CustomPanelNames['chars']

export const NAME_CHARS: readonly NameChars[] = ['a-z0-9_', 'a-zA-Z0-9_', 'a-zA-Z0-9_-', 'a-zA-Z0-9_.-']

/** The characters the shop's secret for a user (`{{secret}}`) is made of. */
export type SecretChars = CustomPanelSecret['chars']

export const SECRET_CHARS: readonly SecretChars[] = ['0-9', 'a-z0-9', 'a-zA-Z0-9']

/** How long the shop's secret for a user may be. */
export const SECRET_LENGTH = { min: 4, max: 64 } as const

/** How "no limit" is sent: as 0, as null, or with its key left out. */
export type Absent = CustomPanelValues['unlimited_traffic']

/** A terms panel's required requests. */
const REQUIRED_REQUESTS = ['create', 'get', 'update', 'delete'] as const

/** The requests a recipe may have beside them, in the order the server keeps them (Recipe::OPTIONAL). */
const OPTIONAL_REQUESTS = ['enable', 'disable', 'reset', 'list', 'rotate', 'configs', 'test', 'create_on_hold', 'update_on_hold', 'packages', 'renew', 'add_days', 'balance'] as const

type RequiredRequest = (typeof REQUIRED_REQUESTS)[number]

type OptionalRequest = (typeof OPTIONAL_REQUESTS)[number]

/** A request of the recipe by its action. */
export type RequestKey = RequiredRequest | OptionalRequest

/** Every request, in the order the server keeps them. */
export const ALL_REQUESTS: readonly RequestKey[] = [...REQUIRED_REQUESTS, ...OPTIONAL_REQUESTS]

/** A package panel's required requests: its update («ویرایش مشخصات») optional, its switch a request of its own. */
const PACKAGE_REQUIRED: readonly RequestKey[] = ['create', 'get', 'delete', 'enable', 'disable', 'packages', 'renew']

/** The requests only a package panel's recipe has. */
const PACKAGES_ONLY: readonly RequestKey[] = ['packages', 'renew', 'add_days']

/** The requests a package panel's recipe never has: its package sets a user's traffic and term. */
const TERMS_ONLY: readonly RequestKey[] = ['reset', 'create_on_hold', 'update_on_hold']

/** The sign-in request is no action of `requests`, but is a request all the same: its own placeholders, its own card. */
export type RequestSlot = RequestKey | 'login'

/** The recipe, as the API describes it (CustomPanelRecipe). */
export type Recipe = CustomPanelRecipe

/** Where a package panel's packages are in the «خواندن پکیج‌ها» answer, and each one's values. */
export type PackagesMap = CustomPanelPackages

/** Where the shop's credit is in the «اعتبار پنل» answer. */
type BalanceMap = CustomPanelBalance

/** How a sign-in's token is sent with every request. */
export type TokenSend = CustomPanelSend

/** Each request in the owner's words. */
const REQUEST_LABELS: Record<RequestSlot, string> = {
  login: 'ورود به پنل',
  create: 'ساخت کاربر',
  get: 'خواندن کاربر',
  update: 'ویرایش کاربر',
  delete: 'حذف کاربر',
  enable: 'روشن کردن کاربر',
  disable: 'خاموش کردن کاربر',
  reset: 'صفر کردن مصرف',
  list: 'لیست کاربرها',
  rotate: 'تغییر لینک',
  configs: 'خواندن کانفیگ‌ها',
  test: 'تست اتصال',
  create_on_hold: 'ساخت کاربر با شروع از اولین اتصال',
  update_on_hold: 'ویرایش کاربر با شروع از اولین اتصال',
  packages: 'خواندن پکیج‌ها',
  renew: 'تمدید با پکیج',
  add_days: 'افزودن روز',
  balance: 'اعتبار پنل',
}

/** A package panel's update: its details alone. */
const DETAILS = 'ویرایش مشخصات'

/** A request in the owner's words — a package panel's update named for what it changes there (`packages`). */
export function requestLabel(slot: RequestSlot, packages: boolean): string {
  return packages && slot === 'update' ? DETAILS : REQUEST_LABELS[slot]
}

/** What a request is for, and what the shop does without it — where its card or the add menu says so. */
const REQUEST_ABOUT: Partial<Record<RequestKey, string>> = {
  enable: 'بدون آن، همان درخواست ویرایش با وضعیت روشن فرستاده می‌شود.',
  disable: 'بدون آن، همان درخواست ویرایش با وضعیت خاموش فرستاده می‌شود.',
  reset: 'صفر کردن مصرف کاربر.',
  list: 'برای همگام‌سازی کاربرهای پنل با فروشگاه.',
  rotate: 'لینک یا کانفیگ‌های کاربر را عوض می‌کند (دکمه تغییر لینک).',
  configs: 'وقتی کانفیگ‌ها در جواب خواندن کاربر نیستند.',
  test: 'بدون آن، تست اتصال کاربری را می‌خواند که وجود ندارد و انتظار جواب «پیدا نشد» دارد.',
  create_on_hold: 'بدون آن، چنین سرویسی با مهلتی به همان اندازه از حالا ساخته می‌شود.',
  update_on_hold: 'بدون آن، چنین سرویسی با مهلتی به همان اندازه از حالا ویرایش می‌شود.',
  packages: 'پکیج‌هایی که پنل به فروشگاه می‌فروشد؛ هر کدام یکی از گزینه‌های پلن روی این سرور می‌شود.',
  renew: 'همان پکیج دوباره برای کاربر خریده می‌شود؛ پنل آن را همان وقت اضافه می‌کند یا پشت پکیج فعلی نگه می‌دارد.',
  add_days: 'روز اضافه و هدیه روز با آن انجام می‌شود؛ بدون آن، روی این سرور روزی اضافه نمی‌شود.',
  balance: 'اعتبار فروشگاه در پنل، هر ۱۵ دقیقه خوانده و در صفحه سرور نشان داده می‌شود؛ حساب مسدود فروش این سرور را می‌بندد.',
}

/** What a request is for in a recipe of its kind (`packages`); undefined where nothing is said of it. */
export function requestAbout(key: RequestKey, packages: boolean): string | undefined {
  if (packages && key === 'update') return 'یادداشت و مشخصات کاربر را بدون حجم و زمان عوض می‌کند؛ بدون آن، این مشخصات در پنل عوض نمی‌شود.'
  if (packages && (key === 'enable' || key === 'disable')) return undefined
  return REQUEST_ABOUT[key]
}

/** Whether it is a package panel's recipe: its plans sell the panel's packages (Recipe::sellsPackages()). */
export function sellsPackages(recipe: Recipe): boolean {
  return recipe.packages !== undefined
}

/** The requests a recipe of its kind must have. */
export function requiredRequests(packages: boolean): readonly RequestKey[] {
  return packages ? PACKAGE_REQUIRED : REQUIRED_REQUESTS
}

/** Whether a recipe of its kind never has the request: the other kind's alone. */
export function refusedRequest(key: RequestKey, packages: boolean): boolean {
  return (packages ? TERMS_ONLY : PACKAGES_ONLY).includes(key)
}

/** The requests a recipe of its kind may add: neither the required ones nor the other kind's. */
export function optionalRequests(packages: boolean): RequestKey[] {
  const required = requiredRequests(packages)
  return ALL_REQUESTS.filter((key) => !required.includes(key) && !refusedRequest(key, packages))
}

/**
 * What an optional request starts as once added in the editor: its likely method and a blank path — a fault the editor
 * shows and the server refuses until it is written, never a «/» that would go live as written —; the term-on-hold ones
 * as a copy of their twin.
 */
export function addedRequest(recipe: Recipe, key: RequestKey): RecipeRequest {
  switch (key) {
    case 'create_on_hold':
      return structuredClone(recipe.requests.create)
    case 'update_on_hold':
      return structuredClone(recipe.requests.update ?? newRequest('PUT', ''))
    case 'list':
    case 'configs':
    case 'test':
    case 'balance':
      return newRequest('GET', '')
    default:
      return newRequest('POST', '')
  }
}

/** A request with nothing in it but its method and path. */
export function newRequest(method: HttpMethod = 'GET', path = '/'): RecipeRequest {
  return { method, path, query: [], headers: [], body: { type: 'none', json: '', form: [] } }
}

/** A JSON body as text, two spaces deep. */
function jsonText(value: unknown): string {
  return JSON.stringify(value, null, 2)
}

/** What a user's create and update send: a common REST panel's shape, for the owner to change to the panel's own. */
const USER_BODY = jsonText({ username: '{{username}}', data_limit: '{{traffic_bytes}}', expire: '{{expire_unix}}', status: '{{status}}' })

/** What a package panel's create sends: the user's name and the package it is made on. */
const PACKAGE_BODY = jsonText({ username: '{{username}}', package: '{{package}}' })

/** A request with a JSON body. */
function withJson(method: HttpMethod, path: string, json: string): RecipeRequest {
  return { ...newRequest(method, path), body: { type: 'json', json, form: [] } }
}

/**
 * A new recipe: the shape of a common REST panel (a bearer token, /api/user/{{username}}, a user's fields at the
 * answer's root) as an example to change to the panel's own — every required part present.
 */
export function newRecipe(): Recipe {
  return {
    version: 1,
    auth: { mode: 'token', token: newToken() },
    names: { min: 3, max: 32, chars: 'a-z0-9_', lowercase: false },
    values: { unlimited_traffic: 'zero', never_expires: 'zero', on: 'active', off: 'disabled' },
    requests: {
      create: withJson('POST', '/api/user', USER_BODY),
      get: newRequest('GET', '/api/user/{{username}}'),
      update: withJson('PUT', '/api/user/{{username}}', USER_BODY),
      delete: newRequest('DELETE', '/api/user/{{username}}'),
    },
    user: {
      root: '',
      many: false,
      name: 'username',
      used: { path: 'used_traffic', unit: 'bytes' },
      limit: { path: 'data_limit', unit: 'bytes' },
      expire: { path: 'expire', unit: 'unix' },
      enabled: { path: 'status', on: ['active'] },
      link: { path: 'subscription_url' },
    },
    // A 404 alone is any web server's page too: the panel's own words beside it say the user is gone.
    errors: { not_found: { status: [404], path: 'detail', contains: 'user not found' } },
  }
}

/** A token's sending as most panels take it — the form's API token, or a sign-in's —: a bearer header. */
export function newToken(): NonNullable<Recipe['auth']['token']> {
  return { in: 'header', name: 'Authorization', value: 'Bearer {{token}}' }
}

/** Username-and-password sign-in, as most panels take it: a JSON login whose answer holds a bearer token. */
export function newLogin(): NonNullable<Recipe['auth']['login']> {
  return {
    request: withJson('POST', '/api/login', jsonText({ username: '{{username}}', password: '{{password}}' })),
    token_path: 'access_token',
    send: newToken(),
    minutes: 60,
  }
}

/** The shop's secret for a user as it starts once turned on: eight letters of both cases and digits. */
export function newSecret(): CustomPanelSecret {
  return { length: 8, chars: 'a-zA-Z0-9' }
}

/** Where a package panel's packages are, as it starts: a list of them under `packages`, for the owner to change. */
function newPackages(): PackagesMap {
  return { items: 'packages', key: 'id', title: 'title', traffic: { path: 'traffic', unit: 'gb' }, days: 'days' }
}

/** Whether two requests send the same. */
function sameRequest(a: RecipeRequest | undefined, b: RecipeRequest): boolean {
  return a !== undefined && JSON.stringify(requestToSend(a)) === JSON.stringify(requestToSend(b))
}

/**
 * The recipe made a package panel's: the packages part and the requests that kind needs added as they start, the terms
 * panel's own requests (reset, the on-hold ones) gone — and a create or update left as a new recipe has them, which
 * send terms, replaced by the package's create and no update.
 */
export function withPackages(recipe: Recipe): Recipe {
  const requests: Recipe['requests'] = { ...recipe.requests }
  for (const key of TERMS_ONLY) delete requests[key]
  const fresh = newRecipe().requests
  if (sameRequest(requests.create, fresh.create)) requests.create = withJson('POST', '/api/user', PACKAGE_BODY)
  if (fresh.update && sameRequest(requests.update, fresh.update)) delete requests.update
  requests.enable ??= newRequest('POST', '/api/user/{{username}}/enable')
  requests.disable ??= newRequest('POST', '/api/user/{{username}}/disable')
  requests.packages ??= newRequest('GET', '/api/packages')
  requests.renew ??= withJson('POST', '/api/user/{{username}}/renew', jsonText({ package: '{{package}}' }))
  return { ...recipe, requests, packages: recipe.packages ?? newPackages() }
}

/**
 * The recipe made a terms panel's: the packages part and the package panel's own requests gone, an update there again
 * (as a new recipe has it, when there was none) — and a create left as the package's starts, as a new recipe's.
 */
export function withoutPackages(recipe: Recipe): Recipe {
  const requests: Recipe['requests'] = { ...recipe.requests }
  for (const key of PACKAGES_ONLY) delete requests[key]
  const fresh = newRecipe().requests
  if (sameRequest(requests.create, withJson('POST', '/api/user', PACKAGE_BODY))) requests.create = fresh.create
  requests.update ??= fresh.update
  const terms: Recipe = { ...recipe, requests }
  delete terms.packages
  return terms
}

/**
 * What of the recipe its other kind (`next`) drops for good, in the owner's words: each request — and the packages' places
 * — that switching back would not bring as it is now. A new recipe's own example loses nothing.
 */
export function lostWith(recipe: Recipe, next: Recipe): string[] {
  const packages = sellsPackages(recipe)
  const back = packages ? withPackages(next) : withoutPackages(next)
  const requests = ALL_REQUESTS.filter((key) => recipe.requests[key] !== undefined && !sameData(recipe.requests[key], back.requests[key]))
  return [...requests.map((key) => `«${requestLabel(key, packages)}»`), ...(sameData(recipe.packages, back.packages) ? [] : ['جای پکیج‌ها در جواب'])]
}

// ---------------------------------------------------------------- reading what came from elsewhere

type Loose = Record<string, unknown>

export function isObject(value: unknown): value is Loose {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

const text = (value: unknown, fallback = ''): string => (typeof value === 'string' ? value : typeof value === 'number' ? String(value) : fallback)

/** A whole number as written; anything else is `fallback`. */
function whole<F extends number | undefined>(value: unknown, fallback: F): number | F {
  return typeof value === 'number' && Number.isInteger(value) ? value : fallback
}

function oneOf<T extends string>(value: unknown, options: readonly T[], fallback: T): T {
  return options.includes(value as T) ? (value as T) : fallback
}

export function isScalar(value: unknown): value is Scalar {
  return value === null || ['string', 'number', 'boolean'].includes(typeof value)
}

function pairs(value: unknown): Pair[] {
  if (!Array.isArray(value)) return []
  return value.filter((row): row is unknown[] => Array.isArray(row)).map((row) => [text(row[0]), text(row[1])])
}

function readRequest(value: unknown, fallback: RecipeRequest): RecipeRequest {
  if (!isObject(value)) return fallback
  const body = isObject(value.body) ? value.body : {}
  const read: RecipeRequest = {
    method: oneOf(value.method, METHODS, fallback.method),
    path: text(value.path, fallback.path),
    query: pairs(value.query),
    headers: pairs(value.headers),
    body: { type: oneOf(body.type, BODY_TYPES, 'none'), json: text(body.json), form: pairs(body.form) },
  }
  if (isObject(value.ok)) {
    // An `equals` missing (or no scalar) stays missing — never a guessed `true` —: the check says so, as the server refuses it.
    read.ok = (isScalar(value.ok.equals) ? { path: text(value.ok.path), equals: value.ok.equals } : { path: text(value.ok.path) }) as RecipeOk
  }
  return read
}

/** A request's `ok` test as the editor holds it: its `equals` missing while a file read gave none (lacksEquals()). */
type RecipeOk = NonNullable<RecipeRequest['ok']>

/** Whether an `ok` test lacks its `equals`, which the server refuses: «برابر با» to be given. */
export function lacksEquals(ok: RecipeOk): boolean {
  return !Object.hasOwn(ok, 'equals')
}

/** A user's value in one of `units` (its first when it names none of them); undefined when there is none. */
function valueOf<U extends string>(value: unknown, units: readonly U[]): { path: string; unit: U } | undefined {
  if (!isObject(value)) return undefined
  return { path: text(value.path), unit: oneOf(value.unit, units, units[0] as U) }
}

const TRAFFIC_UNITS = ['bytes', 'kb', 'mb', 'gb'] as const

function match(value: unknown): RecipeMatch | undefined {
  if (!isObject(value)) return undefined
  const read: RecipeMatch = {}
  if (Array.isArray(value.status)) read.status = value.status.filter((code): code is number => typeof code === 'number' && Number.isInteger(code))
  if (typeof value.path === 'string') read.path = value.path
  if (typeof value.contains === 'string') read.contains = value.contains
  return read
}

function flag(value: unknown): RecipeFlag | undefined {
  if (!isObject(value)) return undefined
  return { path: text(value.path), values: Array.isArray(value.values) ? value.values.filter(isScalar) : [] }
}

/** Puts `value` under `key` when it is there at all: an optional part stays out while missing. */
function put<T extends object, K extends keyof T>(target: T, key: K, value: T[K] | undefined): void {
  if (value !== undefined) target[key] = value
}

/** The method a request read without a usable one takes: a read's GET, an update's PUT, a delete's DELETE, else POST. */
function usualMethod(key: RequestKey): HttpMethod {
  if (key === 'get' || key === 'packages') return 'GET'
  if (key === 'update') return 'PUT'
  return key === 'delete' ? 'DELETE' : 'POST'
}

function readPackages(value: Loose): PackagesMap {
  const packages: PackagesMap = {
    items: text(value.items),
    key: text(value.key),
    title: text(value.title),
    traffic: valueOf(value.traffic, TRAFFIC_UNITS) ?? { path: '', unit: 'gb' },
    days: text(value.days),
  }
  // The words meaning no limit are texts: anything else is no word of the panel's (PackagesMap::words()).
  if (Array.isArray(value.unlimited)) packages.unlimited = value.unlimited.filter((word): word is string => typeof word === 'string')
  if (typeof value.devices === 'string') packages.devices = value.devices
  if (typeof value.price === 'string') packages.price = value.price
  put(packages, 'page_size', whole(value.page_size, undefined))
  return packages
}

function readBalance(value: Loose): BalanceMap {
  const balance: BalanceMap = {}
  if (typeof value.available === 'string') balance.available = value.available
  put(balance, 'blocked', flag(value.blocked))
  return balance
}

/**
 * A recipe read from what the server keeps or a file holds: every required part there (a missing one as a new recipe
 * has it — a package panel's required requests too, and an update only for a terms panel's), every part of the wrong
 * kind dropped, no key the recipe does not have. What is right stays as it was; what is no object at all (nothing kept
 * yet) is a new recipe.
 */
export function readRecipe(source: unknown): Recipe {
  const base = newRecipe()
  if (!isObject(source)) return base
  const auth = isObject(source.auth) ? source.auth : {}
  const names = isObject(source.names) ? source.names : {}
  const values = isObject(source.values) ? source.values : {}
  const requests = isObject(source.requests) ? source.requests : {}
  const user = isObject(source.user) ? source.user : {}
  const errors = isObject(source.errors) ? source.errors : {}
  const packaged = isObject(source.packages)

  // Each request in the server's order; a required one missing — or a path missing — blank, of its usual method: a
  // fault the editor shows and the server refuses, never a «/» that reads as written (a built recipe's gaps).
  const required = requiredRequests(packaged)
  const read: Partial<Record<RequestKey, RecipeRequest>> = {}
  for (const key of ALL_REQUESTS) {
    if (isObject(requests[key])) read[key] = readRequest(requests[key], newRequest(usualMethod(key), ''))
    else if (required.includes(key)) read[key] = newRequest(usualMethod(key), '')
  }

  const recipe: Recipe = {
    version: 1,
    auth: { mode: oneOf(auth.mode, AUTH_MODES, base.auth.mode) },
    names: {
      min: whole(names.min, base.names.min),
      max: whole(names.max, base.names.max),
      chars: oneOf(names.chars, NAME_CHARS, base.names.chars),
      lowercase: names.lowercase === true,
    },
    values: {
      unlimited_traffic: oneOf(values.unlimited_traffic, ['zero', 'null', 'omit'] as const, base.values.unlimited_traffic),
      never_expires: oneOf(values.never_expires, ['zero', 'null', 'omit'] as const, base.values.never_expires),
      // Words left out stay blank: a fault, never a guess at the panel's own.
      on: text(values.on),
      off: text(values.off),
    },
    requests: read as Recipe['requests'],
    user: {
      root: text(user.root),
      many: user.many === true,
      name: text(user.name),
      limit: valueOf(user.limit, TRAFFIC_UNITS) ?? { path: '', unit: 'bytes' },
      expire: valueOf(user.expire, ['unix', 'unix_ms', 'iso', 'days_left'] as const) ?? { path: '', unit: 'unix' },
      enabled: isObject(user.enabled) ? { path: text(user.enabled.path), on: Array.isArray(user.enabled.on) ? user.enabled.on.filter(isScalar) : [] } : { path: '', on: [] },
    },
    errors: { not_found: match(errors.not_found) ?? {} },
  }

  if (isObject(auth.token)) recipe.auth.token = { in: oneOf(auth.token.in, ['header', 'query'] as const, 'header'), name: text(auth.token.name), value: text(auth.token.value) }
  if (isObject(auth.login)) {
    const login = auth.login
    recipe.auth.login = { request: readRequest(login.request, newRequest('POST', '')), token_path: text(login.token_path), minutes: whole(login.minutes, 60) }
    if (isObject(login.send)) {
      const send = login.send
      recipe.auth.login.send = { in: oneOf(send.in, ['header', 'query', 'cookie'] as const, 'header'), name: text(send.name), value: text(send.value) }
    }
  }
  if (isObject(source.secret)) recipe.secret = { length: whole(source.secret.length, newSecret().length), chars: oneOf(source.secret.chars, SECRET_CHARS, newSecret().chars) }

  for (const key of ['total', 'id', 'second_id'] as const) {
    const path = user[key]
    if (typeof path === 'string') recipe.user[key] = path
  }
  for (const key of ['used', 'upload', 'download'] as const) put(recipe.user, key, valueOf(user[key], TRAFFIC_UNITS))
  put(recipe.user, 'on_hold', valueOf(user.on_hold, ['seconds', 'days'] as const))
  put(recipe.user, 'online', valueOf(user.online, ['bool', 'unix', 'unix_ms', 'iso'] as const))
  if (isObject(user.ip_limit)) recipe.user.ip_limit = { path: text(user.ip_limit.path) }
  if (isObject(user.link)) recipe.user.link = typeof user.link.prefix === 'string' ? { path: text(user.link.path), prefix: user.link.prefix } : { path: text(user.link.path) }
  if (isObject(user.configs)) recipe.user.configs = { path: text(user.configs.path) }
  put(recipe.user, 'ended', flag(user.ended))
  if (isObject(user.credentials)) recipe.user.credentials = { username: text(user.credentials.username), password: text(user.credentials.password) }

  if (isObject(source.list)) {
    const list = source.list
    recipe.list = typeof list.total === 'string' ? { items: text(list.items), total: list.total } : { items: text(list.items) }
    put(recipe.list, 'page_size', whole(list.page_size, undefined))
  }
  if (isObject(source.configs_answer)) recipe.configs_answer = { path: text(source.configs_answer.path), format: oneOf(source.configs_answer.format, ['json', 'text'] as const, 'json') }
  if (isObject(source.packages)) recipe.packages = readPackages(source.packages)
  if (isObject(source.balance)) recipe.balance = readBalance(source.balance)
  put(recipe.errors, 'taken', match(errors.taken))
  put(recipe.errors, 'no_credit', match(errors.no_credit))
  if (typeof errors.message === 'string') recipe.errors.message = errors.message

  // A sign-in mode whose part is left out has it blank — what the editor shows is what is sent, its blanks faults the
  // editor shows and the server refuses, never a usual shape that reads as the panel's own.
  if (recipe.auth.mode === 'token') recipe.auth.token ??= { in: 'header', name: '', value: '' }
  if (recipe.auth.mode === 'login') {
    recipe.auth.login ??= { request: newRequest('POST', ''), token_path: '', minutes: 60 }
    if (recipe.auth.login.token_path !== '') recipe.auth.login.send ??= { in: 'header', name: '', value: '' }
  }

  return recipe
}

// ---------------------------------------------------------------- what a request holds

/** A JSON body's text read, or undefined while it is none. */
export function parsedJson(json: string): unknown {
  try {
    return JSON.parse(json)
  } catch {
    return undefined
  }
}

/**
 * The strings of a JSON value, at every depth and in their order: where a body's placeholders are. Read with a stack of
 * its own: a body is read as it is typed, before it is refused for its depth, and any depth may be pasted.
 */
export function stringsOf(value: unknown): string[] {
  const strings: string[] = []
  const left = [value]
  while (left.length > 0) {
    const item = left.pop()
    if (typeof item === 'string') strings.push(item)
    if (typeof item !== 'object' || item === null) continue
    // The last first, so the first is taken off next.
    const inner: unknown[] = Object.values(item)
    for (let at = inner.length - 1; at >= 0; at--) left.push(inner[at])
  }
  return strings
}

/** Whether a request's body is rows (a form, URL-encoded or multipart). */
export function hasRows(request: RecipeRequest): boolean {
  return ROW_BODIES.includes(request.body.type)
}

/**
 * Every template of a request: its path, its rows' values, its body — a JSON body's strings as they are read, escapes
 * and all, as the server finds its placeholders (the text itself while it is no JSON).
 */
export function templatesOf(request: RecipeRequest): string[] {
  const rows = [...request.query, ...request.headers, ...(hasRows(request) ? request.body.form : [])]
  const body = request.body.type === 'json' ? parsedJson(request.body.json) : undefined
  const json = request.body.type !== 'json' ? [] : typeof body === 'object' && body !== null ? stringsOf(body) : [request.body.json]
  return [request.path, ...rows.map(([, value = '']) => value), ...json]
}

/** Whether a request sends a placeholder anywhere. */
export function sends(request: RecipeRequest, name: string): boolean {
  return templatesOf(request).some((template) => placeholdersIn(template).includes(name))
}

/** Whether a list's or a catalogue's request pages (holds `{{page}}` or `{{offset}}`): asked page after page. */
export function pages(request: RecipeRequest | undefined): boolean {
  return request !== undefined && (sends(request, 'page') || sends(request, 'offset'))
}

/** Whether the recipe reads a user's configs — in get's answer, or by the configs request (CustomDriver::capabilitiesOf()). */
export function readsConfigs(recipe: Recipe): boolean {
  return Boolean(recipe.user.configs?.path) || recipe.requests.configs !== undefined
}

/**
 * Whether the recipe gives a user's username and password — read where `user.credentials` says, or the secret the shop
 * sends (`secret`) — so a server on it may hand them over (CustomDriver::capabilitiesOf()).
 */
export function readsCredentials(recipe: Recipe): boolean {
  return recipe.user.credentials !== undefined || recipe.secret !== undefined
}

// ---------------------------------------------------------------- what is sent

/** A request as it is sent and kept: its body's other kinds empty. */
function requestToSend(request: RecipeRequest): RecipeRequest {
  const { method, path, query, headers, body, ok } = request
  const sent: RecipeRequest = { method, path, query, headers, body: { type: body.type, json: body.type === 'json' ? body.json : '', form: hasRows(request) ? body.form : [] } }
  if (ok) sent.ok = ok
  return sent
}

/** A token's sending as it is kept: a query parameter is the token itself, whatever value the draft kept from a header. */
function sendToSend<T extends { in: string; name: string; value: string }>(send: T): T {
  return send.in === 'query' ? { ...send, value: '{{token}}' } : send
}

/** The parts of `kept` that are there, in the server's order: `keys` names every one. */
function inOrder<T extends object>(kept: Partial<T>, keys: readonly (keyof T)[]): T {
  return Object.fromEntries(keys.filter((key) => kept[key] !== undefined).map((key) => [key, kept[key]])) as T
}

/** A user's optional readings: read only with a path, the draft keeping one emptied with its unit (or prefix) for later. */
const OPTIONAL_READINGS = ['used', 'upload', 'download', 'on_hold', 'online', 'ip_limit', 'link', 'configs'] as const

/** The user's readings as they are kept: in the server's order, those left without a path out. */
function userToSend(user: Recipe['user']): Recipe['user'] {
  const kept: Partial<Recipe['user']> = { ...user }
  for (const key of OPTIONAL_READINGS) if (kept[key]?.path === '') delete kept[key]
  for (const key of ['total', 'id', 'second_id'] as const) if (kept[key] === '') delete kept[key]
  if (kept.link) kept.link = kept.link.prefix ? { path: kept.link.path, prefix: kept.link.prefix } : { path: kept.link.path }
  // A flag emptied of its path is no flag: the draft keeps its values for when one comes back.
  if (kept.ended?.path === '') delete kept.ended
  if (kept.credentials) kept.credentials = { username: kept.credentials.username ?? '', password: kept.credentials.password ?? '' }
  return inOrder<Recipe['user']>(kept, [
    'root',
    'many',
    'total',
    'name',
    'id',
    'second_id',
    'used',
    'upload',
    'download',
    'limit',
    'expire',
    'on_hold',
    'enabled',
    'ended',
    'link',
    'configs',
    'online',
    'ip_limit',
    'credentials',
  ])
}

/** The packages part as it is kept: no empty list of words, no blank device or price place, a page size only when its request pages. */
function packagesToSend(packages: PackagesMap, paged: boolean): PackagesMap {
  const { items, key, title, traffic, unlimited = [], days, devices, price, page_size } = packages
  return {
    items: items ?? '',
    key,
    title,
    traffic,
    ...(unlimited.length > 0 ? { unlimited } : {}),
    days,
    ...(devices ? { devices } : {}),
    ...(price ? { price } : {}),
    ...(paged && page_size !== undefined ? { page_size } : {}),
  }
}

/** The credit's answer map as it is kept: a blank place and a flag without its path left out. */
function balanceToSend(balance: BalanceMap): BalanceMap {
  const sent: BalanceMap = {}
  if (balance.available) sent.available = balance.available
  if (balance.blocked?.path) sent.blocked = balance.blocked
  return sent
}

/**
 * The recipe as it is sent, as the server keeps it, in its order: the sign-in parts of the modes not chosen left out (a
 * query parameter's token value `{{token}}` itself), each body's other kinds empty (both kept in the draft, so
 * switching back finds what was typed), the list, configs and credit readings dropped while their requests are not
 * there, a page size while its request does not page, an optional reading without a path, a link's empty prefix and a
 * match's path without words beside a status left out, words without a path read in the whole answer — so a pass's
 * recipe is the one the server keeps.
 */
export function recipeToSend(recipe: Recipe): Recipe {
  const auth: Recipe['auth'] = { mode: recipe.auth.mode }
  if (recipe.auth.mode === 'token' && recipe.auth.token) auth.token = sendToSend(recipe.auth.token)
  if (recipe.auth.mode === 'login' && recipe.auth.login) {
    const { request, token_path, send, minutes } = recipe.auth.login
    auth.login = { request: requestToSend(request), token_path, ...(send ? { send: sendToSend(send) } : {}), minutes }
  }
  const requests = Object.fromEntries(ALL_REQUESTS.flatMap((key) => (recipe.requests[key] ? [[key, requestToSend(recipe.requests[key])]] : []))) as unknown as Recipe['requests']
  const errors: Recipe['errors'] = { not_found: matchToSend(recipe.errors.not_found) }
  if (recipe.errors.taken) errors.taken = matchToSend(recipe.errors.taken)
  if (recipe.errors.no_credit) errors.no_credit = matchToSend(recipe.errors.no_credit)
  if (recipe.errors.message) errors.message = recipe.errors.message

  const sent: Recipe = { version: 1, auth, names: recipe.names, values: recipe.values, requests, user: userToSend(recipe.user), errors }
  if (recipe.secret) sent.secret = recipe.secret
  if (recipe.requests.list && recipe.list) {
    const { items, total, page_size } = recipe.list
    sent.list = { items, ...(total !== undefined ? { total } : {}), ...(page_size !== undefined && pages(recipe.requests.list) ? { page_size } : {}) }
  }
  if (recipe.requests.configs && recipe.configs_answer) sent.configs_answer = recipe.configs_answer
  if (recipe.packages) sent.packages = packagesToSend(recipe.packages, pages(recipe.requests.packages))
  if (recipe.requests.balance && recipe.balance) sent.balance = balanceToSend(recipe.balance)
  return inOrder<Recipe>(sent, ['version', 'auth', 'names', 'values', 'secret', 'requests', 'user', 'list', 'configs_answer', 'packages', 'balance', 'errors'])
}

/**
 * A match as the editor keeps it while it is typed: its statuses while there are some; its words with their path — ""
 * (the whole answer) while none is typed —; a path typed before its words, kept for them. Words cleared take a blank
 * path with them.
 */
export function keptMatch(typed: RecipeMatch): RecipeMatch {
  const kept: RecipeMatch = {}
  if ((typed.status ?? []).length > 0) kept.status = typed.status
  if ((typed.contains ?? '') !== '') return { ...kept, path: typed.path ?? '', contains: typed.contains }
  if ((typed.path ?? '') !== '') kept.path = typed.path
  return kept
}

/** A match as it is kept: a path without its words is left out beside a status, which says it alone. */
function matchToSend(answer: RecipeMatch): RecipeMatch {
  const kept = keptMatch(answer)
  return kept.status !== undefined && kept.contains === undefined ? { status: kept.status } : kept
}
