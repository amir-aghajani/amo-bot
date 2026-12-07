import type {
  CustomPanelAuth,
  CustomPanelBody,
  CustomPanelMatch,
  CustomPanelNames,
  CustomPanelPair,
  CustomPanelRecipe,
  CustomPanelRequest,
  CustomPanelScalar,
  CustomPanelSend,
  CustomPanelValues,
} from '@/lib/api-types'

/*
 * «پنل سفارشی»'s recipe as the editor holds it: how the shop signs in to a panel none of the connectors speaks, the
 * request for each action, and where things are in its answers. The shape is the API's (`version: 1`), the one the
 * server checks and keeps under the server's `meta.recipe`; the editor never adds a key of its own.
 */

export type HttpMethod = CustomPanelRequest['method']

export const METHODS: readonly HttpMethod[] = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']

/** One row of a query, a header list or a form body: its name and its template. */
export type Pair = CustomPanelPair

/** A JSON scalar: what an `ok` test compares with, and what an enabled value is. */
export type Scalar = CustomPanelScalar

export type BodyType = CustomPanelBody['type']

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

export type AuthMode = CustomPanelAuth['mode']

export type NameChars = CustomPanelNames['chars']

export const NAME_CHARS: readonly NameChars[] = ['a-z0-9_', 'a-zA-Z0-9_', 'a-zA-Z0-9_-', 'a-zA-Z0-9_.-']

/** How "no limit" is sent: as 0, as null, or with its key left out. */
export type Absent = CustomPanelValues['unlimited_traffic']

export const OPTIONAL_REQUESTS = ['enable', 'disable', 'reset', 'list', 'rotate', 'configs', 'test', 'create_on_hold', 'update_on_hold'] as const

export const REQUIRED_REQUESTS = ['create', 'get', 'update', 'delete'] as const

type RequiredRequest = (typeof REQUIRED_REQUESTS)[number]

export type OptionalRequest = (typeof OPTIONAL_REQUESTS)[number]

/** A request of the recipe by its action. */
export type RequestKey = RequiredRequest | OptionalRequest

/** The sign-in request is no action of `requests`, but is a request all the same: its own placeholders, its own card. */
export type RequestSlot = RequestKey | 'login'

/** The recipe, as the API describes it (CustomPanelRecipe). */
export type Recipe = CustomPanelRecipe

/** How a sign-in's token is sent with every request. */
export type TokenSend = CustomPanelSend

/** Each request in the owner's words. */
export const REQUEST_LABELS: Record<RequestSlot, string> = {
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
}

/** What an optional request is for, and what the shop does without it. */
export const REQUEST_ABOUT: Record<OptionalRequest, string> = {
  enable: 'بدون آن، همان درخواست ویرایش با وضعیت روشن فرستاده می‌شود.',
  disable: 'بدون آن، همان درخواست ویرایش با وضعیت خاموش فرستاده می‌شود.',
  reset: 'صفر کردن مصرف کاربر.',
  list: 'برای همگام‌سازی کاربرهای پنل با فروشگاه.',
  rotate: 'لینک یا کانفیگ‌های کاربر را عوض می‌کند (دکمه تغییر لینک).',
  configs: 'وقتی کانفیگ‌ها در جواب خواندن کاربر نیستند.',
  test: 'بدون آن، تست اتصال کاربری را می‌خواند که وجود ندارد و انتظار جواب «پیدا نشد» دارد.',
  create_on_hold: 'بدون آن، چنین سرویسی با مهلتی به همان اندازه از حالا ساخته می‌شود.',
  update_on_hold: 'بدون آن، چنین سرویسی با مهلتی به همان اندازه از حالا ویرایش می‌شود.',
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

/** Token sign-in's sending, as most panels take it. */
export function newToken(): NonNullable<Recipe['auth']['token']> {
  return { in: 'header', name: 'Authorization', value: 'Bearer {{token}}' }
}

/** A sign-in's token sent as most panels take it: a bearer header. */
export function newSend(): TokenSend {
  return { in: 'header', name: 'Authorization', value: 'Bearer {{token}}' }
}

/** Username-and-password sign-in, as most panels take it: a JSON login whose answer holds a bearer token. */
export function newLogin(): NonNullable<Recipe['auth']['login']> {
  return {
    request: withJson('POST', '/api/login', jsonText({ username: '{{username}}', password: '{{password}}' })),
    token_path: 'access_token',
    send: newSend(),
    minutes: 60,
  }
}

// ---------------------------------------------------------------- reading what came from elsewhere

type Loose = Record<string, unknown>

function isObject(value: unknown): value is Loose {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

const text = (value: unknown, fallback = ''): string => (typeof value === 'string' ? value : typeof value === 'number' ? String(value) : fallback)

function whole(value: unknown, fallback: number): number {
  return typeof value === 'number' && Number.isInteger(value) ? value : fallback
}

function oneOf<T extends string>(value: unknown, options: readonly T[], fallback: T): T {
  return options.includes(value as T) ? (value as T) : fallback
}

function isScalar(value: unknown): value is Scalar {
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
    body: { type: oneOf(body.type, ['none', 'json', 'form'] as const, 'none'), json: text(body.json), form: pairs(body.form) },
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

/** Puts `value` under `key` when it is there at all: an optional part stays out while missing. */
function put<T extends object, K extends keyof T>(target: T, key: K, value: T[K] | undefined): void {
  if (value !== undefined) target[key] = value
}

/**
 * A recipe read from what the server keeps or a file holds: every required part there (a missing one as a new recipe
 * has it), every part of the wrong kind dropped, no key the recipe does not have. What is right stays as it was; what
 * is no object at all (nothing kept yet) is a new recipe.
 */
export function readRecipe(value: unknown): Recipe {
  const base = newRecipe()
  if (!isObject(value)) return base
  const source = value
  const auth = isObject(source.auth) ? source.auth : {}
  const names = isObject(source.names) ? source.names : {}
  const values = isObject(source.values) ? source.values : {}
  const requests = isObject(source.requests) ? source.requests : {}
  const user = isObject(source.user) ? source.user : {}
  const errors = isObject(source.errors) ? source.errors : {}

  const recipe: Recipe = {
    version: 1,
    auth: { mode: oneOf(auth.mode, ['none', 'token', 'login'] as const, base.auth.mode) },
    names: {
      min: whole(names.min, base.names.min),
      max: whole(names.max, base.names.max),
      chars: oneOf(names.chars, NAME_CHARS, base.names.chars),
      lowercase: names.lowercase === true,
    },
    values: {
      unlimited_traffic: oneOf(values.unlimited_traffic, ['zero', 'null', 'omit'] as const, base.values.unlimited_traffic),
      never_expires: oneOf(values.never_expires, ['zero', 'null', 'omit'] as const, base.values.never_expires),
      on: text(values.on, base.values.on),
      off: text(values.off, base.values.off),
    },
    requests: {
      create: readRequest(requests.create, newRequest('POST')),
      get: readRequest(requests.get, newRequest('GET')),
      update: readRequest(requests.update, newRequest('PUT')),
      delete: readRequest(requests.delete, newRequest('DELETE')),
    },
    user: {
      root: text(user.root),
      many: user.many === true,
      name: text(user.name, base.user.name),
      limit: valueOf(user.limit, TRAFFIC_UNITS) ?? { path: '', unit: 'bytes' },
      expire: valueOf(user.expire, ['unix', 'unix_ms', 'iso', 'days_left'] as const) ?? { path: '', unit: 'unix' },
      enabled: isObject(user.enabled) ? { path: text(user.enabled.path), on: Array.isArray(user.enabled.on) ? user.enabled.on.filter(isScalar) : [] } : { path: '', on: [] },
    },
    errors: { not_found: match(errors.not_found) ?? {} },
  }

  if (isObject(auth.token)) recipe.auth.token = { in: oneOf(auth.token.in, ['header', 'query'] as const, 'header'), name: text(auth.token.name), value: text(auth.token.value) }
  if (isObject(auth.login)) {
    const login = auth.login
    recipe.auth.login = { request: readRequest(login.request, newRequest('POST')), token_path: text(login.token_path), minutes: whole(login.minutes, 60) }
    if (isObject(login.send)) {
      const send = login.send
      recipe.auth.login.send = { in: oneOf(send.in, ['header', 'query', 'cookie'] as const, 'header'), name: text(send.name), value: text(send.value) }
    }
  }
  for (const key of OPTIONAL_REQUESTS) if (isObject(requests[key])) recipe.requests[key] = readRequest(requests[key], newRequest())

  if (typeof user.id === 'string') recipe.user.id = user.id
  for (const key of ['used', 'upload', 'download'] as const) put(recipe.user, key, valueOf(user[key], TRAFFIC_UNITS))
  put(recipe.user, 'on_hold', valueOf(user.on_hold, ['seconds', 'days'] as const))
  put(recipe.user, 'online', valueOf(user.online, ['bool', 'unix', 'unix_ms', 'iso'] as const))
  if (isObject(user.ip_limit)) recipe.user.ip_limit = { path: text(user.ip_limit.path) }
  if (isObject(user.link)) recipe.user.link = typeof user.link.prefix === 'string' ? { path: text(user.link.path), prefix: user.link.prefix } : { path: text(user.link.path) }
  if (isObject(user.configs)) recipe.user.configs = { path: text(user.configs.path) }

  if (isObject(source.list)) recipe.list = typeof source.list.total === 'string' ? { items: text(source.list.items), total: source.list.total } : { items: text(source.list.items) }
  if (isObject(source.configs_answer)) recipe.configs_answer = { path: text(source.configs_answer.path), format: oneOf(source.configs_answer.format, ['json', 'text'] as const, 'json') }
  put(recipe.errors, 'taken', match(errors.taken))
  if (typeof errors.message === 'string') recipe.errors.message = errors.message

  // A sign-in mode whose part is left out has it as a new recipe has it: what the editor shows is what is sent.
  if (recipe.auth.mode === 'token') recipe.auth.token ??= newToken()
  if (recipe.auth.mode === 'login') {
    recipe.auth.login ??= newLogin()
    if (recipe.auth.login.token_path !== '') recipe.auth.login.send ??= newSend()
  }

  return recipe
}

/** A request as it is sent and kept: its body's other kinds empty. */
function requestToSend(request: RecipeRequest): RecipeRequest {
  const { type, json, form } = request.body
  return { ...request, body: { type, json: type === 'json' ? json : '', form: type === 'form' ? form : [] } }
}

/** A token's sending as it is kept: a query parameter is the token itself, whatever value the draft kept from a header. */
function sendToSend<T extends { in: string; name: string; value: string }>(send: T): T {
  return send.in === 'query' ? { ...send, value: '{{token}}' } : send
}

/** Whether the recipe reads a user's configs — in get's answer, or by the configs request (CustomDriver::capabilitiesOf()). */
export function readsConfigs(recipe: Recipe): boolean {
  return Boolean(recipe.user.configs?.path) || recipe.requests.configs !== undefined
}

/** A user's optional readings: read only with a path, the draft keeping one emptied with its unit (or prefix) for later. */
const OPTIONAL_READINGS = ['used', 'upload', 'download', 'on_hold', 'online', 'ip_limit', 'link', 'configs'] as const

/**
 * The recipe as it is sent, as the server keeps it: the sign-in parts of the modes not chosen left out (a query
 * parameter's token value `{{token}}` itself), each body's
 * other kinds empty (both kept in the draft, so switching back finds what was typed), the list and configs readings
 * dropped while their requests are not there, an optional reading without a path, a link's empty prefix and a match's
 * path without words beside a status left out, words without a path read in the whole answer — so a pass's recipe is
 * the one the server keeps.
 */
export function recipeToSend(recipe: Recipe): Recipe {
  const auth: Recipe['auth'] = { mode: recipe.auth.mode }
  if (recipe.auth.mode === 'token' && recipe.auth.token) auth.token = sendToSend(recipe.auth.token)
  if (recipe.auth.mode === 'login' && recipe.auth.login) {
    const { send, ...login } = recipe.auth.login
    auth.login = { ...login, request: requestToSend(login.request), ...(send ? { send: sendToSend(send) } : {}) }
  }
  const requests = Object.fromEntries(Object.entries(recipe.requests).map(([key, request]) => [key, requestToSend(request)])) as unknown as Recipe['requests']
  const user = { ...recipe.user }
  for (const key of OPTIONAL_READINGS) if (user[key]?.path === '') delete user[key]
  if (user.link) user.link = user.link.prefix ? { path: user.link.path, prefix: user.link.prefix } : { path: user.link.path }
  const errors = { ...recipe.errors, not_found: matchToSend(recipe.errors.not_found) }
  if (recipe.errors.taken) errors.taken = matchToSend(recipe.errors.taken)
  const sent: Recipe = { ...recipe, auth, requests, user, errors }
  if (!recipe.requests.list) delete sent.list
  if (!recipe.requests.configs) delete sent.configs_answer
  return sent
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
