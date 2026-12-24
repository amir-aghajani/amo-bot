import { under, underItem } from '@/lib/custom-panel/paths'
import { isObject, isScalar, type PackagesMap, type Recipe, type RecipeFlag, type RecipeValue, type Scalar } from '@/lib/custom-panel/recipe'

/*
 * The places of a panel's answers a recipe reads, in the owner's words: a user's fields (from get's answer, each item
 * of list's), the list's, the configs request's, a package panel's packages and credit, the sign-in's token — and what
 * a node of an answer the owner clicks can fill, its path written as the server reads it: a user's field under the
 * user's place, a package's under its item, the others whole.
 */

/** A unit a value may be in, with its words. */
export interface Unit {
  value: string
  label: string
}

export const TRAFFIC: Unit[] = [
  { value: 'bytes', label: 'بایت' },
  { value: 'kb', label: 'کیلوبایت' },
  { value: 'mb', label: 'مگابایت' },
  { value: 'gb', label: 'گیگابایت' },
]

/** A user's field read as a value in a unit (Value). */
export type ValueField = 'used' | 'upload' | 'download' | 'limit' | 'expire' | 'on_hold' | 'online' | 'ip_limit'

/** Each value field: its words, its units (none for a count), and whether the recipe must have it. */
export const VALUE_FIELDS: Record<ValueField, { label: string; units: Unit[]; required?: true; about?: string }> = {
  used: { label: 'مصرف', units: TRAFFIC, about: 'یا آپلود و دانلود جدا' },
  upload: { label: 'آپلود', units: TRAFFIC },
  download: { label: 'دانلود', units: TRAFFIC },
  limit: { label: 'حجم', units: TRAFFIC, required: true, about: 'مقدار نامحدود همان است که در بخش مقدارها گفته شده' },
  expire: {
    label: 'انقضا',
    units: [
      { value: 'unix', label: 'ثانیه یونیکس' },
      { value: 'unix_ms', label: 'میلی‌ثانیه یونیکس' },
      { value: 'iso', label: 'تاریخ ISO' },
      { value: 'days_left', label: 'روز باقی‌مانده' },
    ],
    required: true,
    about: '۰، null یا خالی یعنی بدون پایان',
  },
  on_hold: {
    label: 'مدت در انتظار اولین اتصال',
    units: [
      { value: 'seconds', label: 'ثانیه' },
      { value: 'days', label: 'روز' },
    ],
  },
  online: {
    label: 'آنلاین بودن',
    units: [
      { value: 'bool', label: 'true یا false' },
      { value: 'unix', label: 'آخرین اتصال، ثانیه یونیکس' },
      { value: 'unix_ms', label: 'آخرین اتصال، میلی‌ثانیه یونیکس' },
      { value: 'iso', label: 'آخرین اتصال، تاریخ ISO' },
    ],
    about: 'آخرین اتصال تا ۱۲۰ ثانیه پیش یعنی آنلاین',
  },
  ip_limit: { label: 'تعداد کاربر هم‌زمان', units: [], about: '۰ یعنی نامحدود' },
}

export const VALUE_FIELD_ORDER: ValueField[] = ['used', 'upload', 'download', 'limit', 'expire', 'on_hold', 'online', 'ip_limit']

/** A user's other fields in the owner's words. */
export const USER_LABELS = {
  name: 'نام کاربر',
  id: 'شناسه کاربر',
  second_id: 'شناسه دوم',
  enabled: 'روشن بودن',
  ended: 'تمام شده',
  link: 'لینک اشتراک',
  configs: 'کانفیگ‌ها',
} as const

/** A package's value in the «خواندن پکیج‌ها» answer (PackagesMap). */
export type PackageField = 'key' | 'title' | 'traffic' | 'days' | 'devices' | 'price'

/** Each package value in the owner's words. */
export const PACKAGE_FIELDS: Record<PackageField, string> = {
  key: 'شناسه پکیج',
  title: 'نام پکیج',
  traffic: 'حجم پکیج',
  days: 'روزهای پکیج',
  devices: 'تعداد کاربر پکیج',
  price: 'قیمت پکیج',
}

const PACKAGE_FIELD_ORDER: PackageField[] = ['key', 'title', 'traffic', 'days', 'devices', 'price']

/** The two places of a user's username and password, in the owner's words. */
export const CREDENTIAL_LABELS = { username: 'نام کاربری', password: 'رمز' } as const

/** A value field as it starts once a path is given it: in its first unit. */
function newValue(field: ValueField, path: string): RecipeValue {
  const unit = VALUE_FIELDS[field].units[0]
  return unit === undefined ? { path } : { path, unit: unit.value }
}

/** Which request's answer is shown to map: the user's (get), the list's, the configs request's, the packages', the credit's, the sign-in's. */
export type AnswerKind = 'get' | 'list' | 'configs' | 'packages' | 'balance' | 'login'

/** A place of the recipe a clicked node can fill. */
type Target =
  | { kind: 'root'; many: boolean }
  | { kind: 'name' }
  | { kind: 'id' }
  | { kind: 'second_id' }
  | { kind: 'value'; field: ValueField }
  | { kind: 'enabled' }
  | { kind: 'ended' }
  | { kind: 'link' }
  | { kind: 'configs' }
  | { kind: 'credentials'; part: 'username' | 'password' }
  | { kind: 'user_total' }
  | { kind: 'list_items' }
  | { kind: 'list_total' }
  | { kind: 'configs_answer' }
  | { kind: 'packages_items' }
  | { kind: 'package'; field: PackageField }
  | { kind: 'balance_available' }
  | { kind: 'balance_blocked' }
  | { kind: 'token' }

/** What a click on a node offers: the place, its words, and the path it writes there. */
export interface Choice {
  target: Target
  label: string
  path: string
}

function isList(value: unknown): value is unknown[] {
  return Array.isArray(value)
}

/** A count as a panel writes one: a number, or digits. */
function countLike(value: unknown): boolean {
  return typeof value === 'number' || (typeof value === 'string' && /^\d+$/.test(value))
}

/** A list of strings, or one string: what config links come as. */
function linesLike(value: unknown): boolean {
  return typeof value === 'string' || (isList(value) && value.every((item) => typeof item === 'string'))
}

/** A credential's place in the owner's words, under its group's. */
const credentialLabel = (part: 'username' | 'password') => `نام کاربری و رمز › ${CREDENTIAL_LABELS[part]}`

/** The user's own fields, for a node at `path` (relative to the user) holding `value`. */
function userChoices(path: string, value: unknown): Choice[] {
  const choices: Choice[] = []
  if (path === '') return choices
  if (!isObject(value) && !isList(value)) {
    choices.push(
      { target: { kind: 'name' }, label: USER_LABELS.name, path },
      { target: { kind: 'id' }, label: USER_LABELS.id, path },
      { target: { kind: 'second_id' }, label: USER_LABELS.second_id, path },
    )
    for (const field of VALUE_FIELD_ORDER) choices.push({ target: { kind: 'value', field }, label: VALUE_FIELDS[field].label, path })
    choices.push(
      { target: { kind: 'enabled' }, label: USER_LABELS.enabled, path },
      { target: { kind: 'ended' }, label: USER_LABELS.ended, path },
      { target: { kind: 'link' }, label: USER_LABELS.link, path },
      { target: { kind: 'credentials', part: 'username' }, label: credentialLabel('username'), path },
      { target: { kind: 'credentials', part: 'password' }, label: credentialLabel('password'), path },
    )
  }
  if (linesLike(value)) choices.push({ target: { kind: 'configs' }, label: USER_LABELS.configs, path })
  return choices
}

/** Where a user is in get's answer: its root, or its items when the root is a list. */
function userPath(recipe: Recipe, path: string): string | null {
  return recipe.user.many ? underItem(path, recipe.user.root) : under(path, recipe.user.root)
}

/** A package's own values, for a scalar node at `path` (relative to the package). */
function packageChoices(path: string, value: unknown): Choice[] {
  if (path === '' || isObject(value) || isList(value)) return []
  return PACKAGE_FIELD_ORDER.map((field) => ({ target: { kind: 'package', field }, label: PACKAGE_FIELDS[field], path }))
}

/**
 * What a node of an answer can fill — `path` its path in the answer (null when it cannot be written), `value` what it
 * holds —, by which request's answer it is: get's (the user's place, the count of a list of users, then the user's
 * fields under it), list's (its items and total, the user's fields in an item), the configs request's, the packages'
 * (their list, a package's values in an item), the credit's, the sign-in's token.
 */
export function choicesFor(recipe: Recipe, kind: AnswerKind, path: string | null, value: unknown): Choice[] {
  if (path === null) return []
  switch (kind) {
    case 'get': {
      const choices: Choice[] = []
      if (isObject(value)) choices.push({ target: { kind: 'root', many: false }, label: 'خود کاربر اینجاست', path })
      if (isList(value) && value.some(isObject)) choices.push({ target: { kind: 'root', many: true }, label: 'لیست کاربرها؛ کاربر با نامش پیدا می‌شود', path })
      const inUser = userPath(recipe, path)
      // A search's count stands beside its list of users, never in one.
      if (recipe.user.many && inUser === null && countLike(value)) choices.push({ target: { kind: 'user_total' }, label: 'تعداد کل در جواب', path })
      return inUser === null ? choices : [...choices, ...userChoices(inUser, value)]
    }
    case 'list': {
      const choices: Choice[] = []
      if (isList(value)) choices.push({ target: { kind: 'list_items' }, label: 'کاربرهای لیست', path })
      if (countLike(value)) choices.push({ target: { kind: 'list_total' }, label: 'تعداد کل کاربرها', path })
      const inItem = recipe.list?.items === undefined ? null : underItem(path, recipe.list.items)
      return inItem === null ? choices : [...choices, ...userChoices(inItem, value)]
    }
    case 'configs':
      return linesLike(value) ? [{ target: { kind: 'configs_answer' }, label: 'کانفیگ‌ها', path }] : []
    case 'packages': {
      const choices: Choice[] = isList(value) ? [{ target: { kind: 'packages_items' }, label: 'جای پکیج‌ها', path }] : []
      const inItem = recipe.packages === undefined ? null : underItem(path, recipe.packages.items ?? '')
      return inItem === null ? choices : [...choices, ...packageChoices(inItem, value)]
    }
    case 'balance':
      return isScalar(value) && path !== ''
        ? [
            { target: { kind: 'balance_available' }, label: 'اعتبار مانده', path },
            { target: { kind: 'balance_blocked' }, label: 'مسدود بودن', path },
          ]
        : []
    case 'login':
      return typeof value === 'string' && path !== '' ? [{ target: { kind: 'token' }, label: 'توکن ورود', path }] : []
  }
}

/** The user's fields whose path is `path` (relative to the user), by their words. */
function userFieldsAt(recipe: Recipe, path: string): string[] {
  if (path === '') return []
  const user = recipe.user
  const labels: string[] = []
  if (user.name === path) labels.push(USER_LABELS.name)
  if (user.id === path) labels.push(USER_LABELS.id)
  if (user.second_id === path) labels.push(USER_LABELS.second_id)
  for (const field of VALUE_FIELD_ORDER) if (user[field]?.path === path) labels.push(VALUE_FIELDS[field].label)
  if (user.enabled.path === path) labels.push(USER_LABELS.enabled)
  if (user.ended?.path === path) labels.push(USER_LABELS.ended)
  if (user.link?.path === path) labels.push(USER_LABELS.link)
  if (user.configs?.path === path) labels.push(USER_LABELS.configs)
  if (user.credentials?.username === path) labels.push(CREDENTIAL_LABELS.username)
  if (user.credentials?.password === path) labels.push(CREDENTIAL_LABELS.password)
  return labels
}

/** A package's values whose path is `path` (relative to the package), by their words. */
function packageFieldsAt(map: PackagesMap, path: string): string[] {
  if (path === '') return []
  const paths: Record<PackageField, string | undefined> = { key: map.key, title: map.title, traffic: map.traffic.path, days: map.days, devices: map.devices, price: map.price }
  return PACKAGE_FIELD_ORDER.filter((field) => paths[field] === path).map((field) => PACKAGE_FIELDS[field])
}

/** The places of the recipe that read the node at `path` of an answer of `kind`, by their words: the tree's marks. */
export function mappedAt(recipe: Recipe, kind: AnswerKind, path: string | null): string[] {
  if (path === null) return []
  switch (kind) {
    case 'get': {
      const labels = path === recipe.user.root ? [recipe.user.many ? 'لیست کاربرها' : 'جای کاربر'] : []
      if (recipe.user.total !== undefined && recipe.user.total === path) labels.push('تعداد کل در جواب')
      const inUser = userPath(recipe, path)
      return inUser === null ? labels : [...labels, ...userFieldsAt(recipe, inUser)]
    }
    case 'list': {
      const list = recipe.list
      const labels = [...(list?.items === path ? ['کاربرهای لیست'] : []), ...(list?.total === path ? ['تعداد کل کاربرها'] : [])]
      const inItem = list?.items === undefined ? null : underItem(path, list.items)
      return inItem === null ? labels : [...labels, ...userFieldsAt(recipe, inItem)]
    }
    case 'configs':
      return recipe.configs_answer?.path === path ? ['کانفیگ‌ها'] : []
    case 'packages': {
      const map = recipe.packages
      if (map === undefined) return []
      const labels = (map.items ?? '') === path ? ['جای پکیج‌ها'] : []
      const inItem = underItem(path, map.items ?? '')
      return inItem === null ? labels : [...labels, ...packageFieldsAt(map, inItem)]
    }
    case 'balance': {
      const balance = recipe.balance
      if (path === '' || balance === undefined) return []
      return [...(balance.available === path ? ['اعتبار مانده'] : []), ...(balance.blocked?.path === path ? ['مسدود بودن'] : [])]
    }
    case 'login':
      return recipe.auth.login?.token_path === path && path !== '' ? ['توکن ورود'] : []
  }
}

/** A flag pointed at a node: its values as they were, or the node's value as the one meaning yes while none is said. */
function flagAt(flag: RecipeFlag | undefined, path: string, value: unknown): RecipeFlag {
  const values = flag?.values ?? []
  return { path, values: values.length > 0 || !isScalar(value) ? values : [value] }
}

/**
 * The recipe with a choice made: its path written in its place — a value field keeping the unit it had, the user's
 * place switching `many` as the node is a user or a list of them, a switch's or a flag's value taking the node's value
 * as the one meaning yes while none is said yet.
 */
export function applyChoice(recipe: Recipe, choice: Choice, value: unknown): Recipe {
  const { target, path } = choice
  const user = recipe.user
  switch (target.kind) {
    case 'root':
      return { ...recipe, user: { ...user, root: path, many: target.many } }
    case 'name':
      return { ...recipe, user: { ...user, name: path } }
    case 'id':
      return { ...recipe, user: { ...user, id: path } }
    case 'second_id':
      return { ...recipe, user: { ...user, second_id: path } }
    case 'value': {
      const kept = user[target.field]
      return { ...recipe, user: { ...user, [target.field]: kept ? { ...kept, path } : newValue(target.field, path) } }
    }
    case 'enabled': {
      const on: Scalar[] = user.enabled.on.length > 0 || !isScalar(value) ? user.enabled.on : [value]
      return { ...recipe, user: { ...user, enabled: { path, on } } }
    }
    case 'ended':
      return { ...recipe, user: { ...user, ended: flagAt(user.ended, path, value) } }
    case 'link':
      return { ...recipe, user: { ...user, link: { ...user.link, path } } }
    case 'configs':
      return { ...recipe, user: { ...user, configs: { path } } }
    case 'credentials':
      return { ...recipe, user: { ...user, credentials: { username: user.credentials?.username ?? '', password: user.credentials?.password ?? '', [target.part]: path } } }
    case 'user_total':
      return { ...recipe, user: { ...user, total: path } }
    case 'list_items':
      return { ...recipe, list: { ...recipe.list, items: path } }
    case 'list_total':
      return { ...recipe, list: { ...recipe.list, items: recipe.list?.items ?? '', total: path } }
    case 'configs_answer':
      return { ...recipe, configs_answer: { path, format: recipe.configs_answer?.format ?? 'json' } }
    case 'packages_items':
      return recipe.packages ? { ...recipe, packages: { ...recipe.packages, items: path } } : recipe
    case 'package': {
      const map = recipe.packages
      if (!map) return recipe
      return { ...recipe, packages: target.field === 'traffic' ? { ...map, traffic: { ...map.traffic, path } } : { ...map, [target.field]: path } }
    }
    case 'balance_available':
      return { ...recipe, balance: { ...recipe.balance, available: path } }
    case 'balance_blocked':
      return { ...recipe, balance: { ...recipe.balance, blocked: flagAt(recipe.balance?.blocked, path, value) } }
    case 'token':
      return recipe.auth.login ? { ...recipe, auth: { ...recipe.auth, login: { ...recipe.auth.login, token_path: path } } } : recipe
  }
}
