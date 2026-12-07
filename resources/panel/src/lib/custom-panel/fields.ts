import { under, underItem } from '@/lib/custom-panel/paths'
import type { Recipe, RecipeValue, Scalar } from '@/lib/custom-panel/recipe'

/*
 * The places of a panel's answers a recipe reads, in the owner's words: a user's fields (from get's answer, each item
 * of list's), the list's, the configs request's, the sign-in's token — and what a node of an answer the owner clicks
 * can fill, its path written as the server reads it: a user's field under the user's place, the others whole.
 */

/** A unit a value may be in, with its words. */
export interface Unit {
  value: string
  label: string
}

const TRAFFIC: Unit[] = [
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

/** A value field as it starts once a path is given it: in its first unit. */
function newValue(field: ValueField, path: string): RecipeValue {
  const unit = VALUE_FIELDS[field].units[0]
  return unit === undefined ? { path } : { path, unit: unit.value }
}

/** Which request's answer is shown to map: the user's (get), the list's, the configs request's, the sign-in's. */
export type AnswerKind = 'get' | 'list' | 'configs' | 'login'

/** A place of the recipe a clicked node can fill. */
type Target =
  | { kind: 'root'; many: boolean }
  | { kind: 'name' }
  | { kind: 'id' }
  | { kind: 'value'; field: ValueField }
  | { kind: 'enabled' }
  | { kind: 'link' }
  | { kind: 'configs' }
  | { kind: 'list_items' }
  | { kind: 'list_total' }
  | { kind: 'configs_answer' }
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

function isRecord(value: unknown): boolean {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

/** A list of strings, or one string: what config links come as. */
function linesLike(value: unknown): boolean {
  return typeof value === 'string' || (isList(value) && value.every((item) => typeof item === 'string'))
}

/** The user's own fields, for a node at `path` (relative to the user) holding `value`. */
function userChoices(path: string, value: unknown): Choice[] {
  const choices: Choice[] = []
  if (path === '') return choices
  if (!isRecord(value) && !isList(value)) {
    choices.push({ target: { kind: 'name' }, label: 'نام کاربر', path }, { target: { kind: 'id' }, label: 'شناسه کاربر', path })
    for (const field of VALUE_FIELD_ORDER) choices.push({ target: { kind: 'value', field }, label: VALUE_FIELDS[field].label, path })
    choices.push({ target: { kind: 'enabled' }, label: 'روشن بودن', path }, { target: { kind: 'link' }, label: 'لینک اشتراک', path })
  }
  if (linesLike(value)) choices.push({ target: { kind: 'configs' }, label: 'کانفیگ‌ها', path })
  return choices
}

/** Where a user is in get's answer: its root, or its items when the root is a list. */
function userPath(recipe: Recipe, path: string): string | null {
  return recipe.user.many ? underItem(path, recipe.user.root) : under(path, recipe.user.root)
}

/**
 * What a node of an answer can fill — `path` its path in the answer (null when it cannot be written), `value` what it
 * holds —, by which request's answer it is: get's (the user's place, then the user's fields under it), list's (its
 * items and total, the user's fields in an item), the configs request's, the sign-in's token.
 */
export function choicesFor(recipe: Recipe, kind: AnswerKind, path: string | null, value: unknown): Choice[] {
  if (path === null) return []
  switch (kind) {
    case 'get': {
      const choices: Choice[] = []
      if (isRecord(value)) choices.push({ target: { kind: 'root', many: false }, label: 'خود کاربر اینجاست', path })
      if (isList(value) && value.some(isRecord)) choices.push({ target: { kind: 'root', many: true }, label: 'لیست کاربرها؛ کاربر با نامش پیدا می‌شود', path })
      const inUser = userPath(recipe, path)
      return inUser === null ? choices : [...choices, ...userChoices(inUser, value)]
    }
    case 'list': {
      const choices: Choice[] = []
      if (isList(value)) choices.push({ target: { kind: 'list_items' }, label: 'کاربرهای لیست', path })
      if (typeof value === 'number' || (typeof value === 'string' && /^\d+$/.test(value))) choices.push({ target: { kind: 'list_total' }, label: 'تعداد کل کاربرها', path })
      const inItem = recipe.list?.items === undefined ? null : underItem(path, recipe.list.items)
      return inItem === null ? choices : [...choices, ...userChoices(inItem, value)]
    }
    case 'configs':
      return linesLike(value) ? [{ target: { kind: 'configs_answer' }, label: 'کانفیگ‌ها', path }] : []
    case 'login':
      return typeof value === 'string' && path !== '' ? [{ target: { kind: 'token' }, label: 'توکن ورود', path }] : []
  }
}

/** The user's fields whose path is `path` (relative to the user), by their words. */
function userFieldsAt(recipe: Recipe, path: string): string[] {
  if (path === '') return []
  const user = recipe.user
  const labels: string[] = []
  if (user.name === path) labels.push('نام کاربر')
  if (user.id === path) labels.push('شناسه کاربر')
  for (const field of VALUE_FIELD_ORDER) if (user[field]?.path === path) labels.push(VALUE_FIELDS[field].label)
  if (user.enabled.path === path) labels.push('روشن بودن')
  if (user.link?.path === path) labels.push('لینک اشتراک')
  if (user.configs?.path === path) labels.push('کانفیگ‌ها')
  return labels
}

/** The places of the recipe that read the node at `path` of an answer of `kind`, by their words: the tree's marks. */
export function mappedAt(recipe: Recipe, kind: AnswerKind, path: string | null): string[] {
  if (path === null) return []
  switch (kind) {
    case 'get': {
      const labels = path === recipe.user.root ? [recipe.user.many ? 'لیست کاربرها' : 'جای کاربر'] : []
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
    case 'login':
      return recipe.auth.login?.token_path === path && path !== '' ? ['توکن ورود'] : []
  }
}

/**
 * The recipe with a choice made: its path written in its place — a value field keeping the unit it had, the user's
 * place switching `many` as the node is a user or a list of them, an enabled value taking the node's value as the
 * one meaning "on" while none is said yet.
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
    case 'value': {
      const kept = user[target.field]
      return { ...recipe, user: { ...user, [target.field]: kept ? { ...kept, path } : newValue(target.field, path) } }
    }
    case 'enabled': {
      const on: Scalar[] = user.enabled.on.length > 0 || !isScalarValue(value) ? user.enabled.on : [value]
      return { ...recipe, user: { ...user, enabled: { path, on } } }
    }
    case 'link':
      return { ...recipe, user: { ...user, link: { ...user.link, path } } }
    case 'configs':
      return { ...recipe, user: { ...user, configs: { path } } }
    case 'list_items':
      return { ...recipe, list: { ...recipe.list, items: path } }
    case 'list_total':
      return { ...recipe, list: { items: recipe.list?.items ?? '', total: path } }
    case 'configs_answer':
      return { ...recipe, configs_answer: { path, format: recipe.configs_answer?.format ?? 'json' } }
    case 'token':
      return recipe.auth.login ? { ...recipe, auth: { ...recipe.auth, login: { ...recipe.auth.login, token_path: path } } } : recipe
  }
}

function isScalarValue(value: unknown): value is Scalar {
  return value === null || ['string', 'number', 'boolean'].includes(typeof value)
}
