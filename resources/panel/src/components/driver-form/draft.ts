import type { CustomPanelRecipe, DriverDescription, DriverValues, FieldDescription, SecretState } from '@/lib/api-types'
import { readRecipe, recipeToSend } from '@/lib/custom-panel/recipe'
import { digitsOnly, toLatinDigits, tomanOf, wholesOf } from '@/lib/format'
import { originOf } from '@/lib/utils'

/*
 * A driver's form as a screen holds it, read the way the server's Core\Forms reads it: a field is shown (and sent) only
 * while the fields its `when` names hold one of the listed values; a secret is sent only when typed, else the kept one
 * stays — as long as the fields it is bound to have not moved.
 */

/**
 * A driver's form as typed: each field's text by name (a switch true or false), and each secret's `clear_<name>`.
 * «پنل سفارشی»'s recipe is held as its JSON text (its editor writes it whole), and sent as the object.
 */
export type DriverDraft = Record<string, string | boolean>

/** What a driver's form sends: the shown fields by name, as typed; the API holds it to the driver's own request shape. */
export type DriverPayload = Record<string, string | boolean | CustomPanelRecipe>

/** A kept field as the server presents it: a secret's state, or the stored value. */
type Kept = DriverValues[string]

/** Nothing kept of a secret (the installer's, a driver other than the one saved). */
export const NOTHING_KEPT: SecretState = { set: false, hint: '' }

/** A secret's state among what is kept — not «پنل سفارشی»'s recipe, the one other object a form keeps. */
export function isSecretState(value: Kept | undefined): value is SecretState {
  return typeof value === 'object' && !Array.isArray(value) && 'set' in value
}

/** «پنل سفارشی»'s recipe field (`panel_recipe`): an object its own editor draws. */
export function isRecipeField(field: FieldDescription): boolean {
  return field.type === 'panel_recipe'
}

/** A recipe draft's text read back as the recipe; a text that is none (never, as the editor writes it) a new one. */
export function recipeOfDraft(text: string): CustomPanelRecipe {
  try {
    return readRecipe(JSON.parse(text))
  } catch {
    return readRecipe(null)
  }
}

/**
 * The draft a driver's form starts from: what the server keeps for it (`stored`), else each field's default — a list
 * typed out ("50, 100"), a switch on or off, a recipe as its JSON (a new one's example when none is kept) — and every
 * secret blank, not cleared.
 */
export function driverDraft(driver: DriverDescription, stored?: DriverValues): DriverDraft {
  const draft: DriverDraft = {}
  for (const field of driver.fields) {
    if (field.secret) {
      draft[field.name] = ''
      draft[`clear_${field.name}`] = false
      continue
    }
    const kept = stored?.[field.name]
    if (isRecipeField(field)) {
      draft[field.name] = JSON.stringify(readRecipe(kept))
      continue
    }
    const value = kept === undefined || (typeof kept === 'object' && !Array.isArray(kept)) ? field.default : kept
    draft[field.name] = field.type === 'toggle' ? value === true : Array.isArray(value) ? value.join(', ') : value === null ? '' : String(value)
  }
  return draft
}

/**
 * The fields shown, in order: each whose `when` holds — every field it names is shown before it and holds one of the
 * listed values (a switch as "true"/"false", a number as its Latin digits — «۵» is "5" —, read trimmed as the server
 * reads it). As on the server, a field not shown is neither read nor refused.
 */
export function shownFields(driver: DriverDescription, draft: DriverDraft): FieldDescription[] {
  const shown = new Set<string>()
  return driver.fields.filter((field) => {
    const holds = Object.entries(field.when).every(([name, values]) => shown.has(name) && values.includes(toLatinDigits(String(draft[name] ?? '')).trim()))
    if (holds) shown.add(field.name)
    return holds
  })
}

/**
 * What a driver's form sends: its fields shown, as typed — a secret only when typed, beside its clear flag; a recipe as
 * the object, as it is sent (recipeToSend).
 */
export function driverPayload(driver: DriverDescription, draft: DriverDraft): DriverPayload {
  const payload: DriverPayload = {}
  for (const field of shownFields(driver, draft)) {
    const value = draft[field.name] ?? (field.type === 'toggle' ? false : '')
    if (isRecipeField(field)) {
      payload[field.name] = recipeToSend(recipeOfDraft(String(value)))
    } else if (field.secret) {
      if (value !== '') payload[field.name] = value
      payload[`clear_${field.name}`] = draft[`clear_${field.name}`] === true
    } else {
      payload[field.name] = value
    }
  }
  return payload
}

/**
 * Whether a blank secret — spaces alone are blank, as the server trims them — would keep the stored one although a shown
 * field it is bound to (`bound_to`) moved, which the server refuses in the field's `moved` words. Values are compared as
 * the server compares them: a number by its digits, an address by its origin, a proxy's host in lower case.
 */
export function leftBehind(driver: DriverDescription, field: FieldDescription, draft: DriverDraft, stored?: DriverValues): boolean {
  if (!field.secret) return false
  const kept = stored?.[field.name]
  if (!isSecretState(kept) || !kept.set || String(draft[field.name] ?? '').trim() !== '' || draft[`clear_${field.name}`] === true) return false

  const shown = shownFields(driver, draft)
  return field.bound_to.some((name) => {
    const bound = shown.find((candidate) => candidate.name === name)
    const was = stored?.[name]
    return bound !== undefined && was !== undefined && (typeof was !== 'object' || Array.isArray(was)) && identity(bound, draft[name] ?? '') !== identity(bound, was)
  })
}

/** A panel's proxy host, a text field the server keeps in a form of its own (Providers\Forms\ProxyHost::read()). */
const PROXY_HOST = 'proxy_host'

/**
 * A host as the server keeps it: its digits (and «٫») Latin, in lower case, an IPv6 address without its brackets —
 * «Proxy.Example.com» is the proxy.example.com kept.
 */
function hostOf(text: string): string {
  const host = toLatinDigits(text).replace(/٫/g, '.').replace(/٬/g, '').toLowerCase()
  return host.startsWith('[') && host.endsWith(']') ? host.slice(1, -1) : host
}

/**
 * What identifies a field's value, as the server compares a bound secret's fields — by what it reads: a number its
 * digits, an amount its Toman, a list its numbers («50, 100» is what [50, 100] was), an address its origin, a proxy's
 * host as it keeps it.
 */
function identity(field: FieldDescription, value: string | boolean | number | number[]): string {
  const text = Array.isArray(value) ? value.join(', ') : String(value).trim()
  if (field.name === PROXY_HOST) return hostOf(text)
  switch (field.type) {
    case 'number':
      return digitsOnly(text)
    case 'amount':
      return String(tomanOf(text) ?? text)
    case 'list':
      return (wholesOf(text) ?? [text]).join(',')
    case 'url':
      return originOf(text)
    default:
      return text
  }
}
