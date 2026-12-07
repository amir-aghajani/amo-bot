import type { Scalar } from '@/lib/custom-panel/recipe'

/*
 * JSON scalars as the owner types them in one line — an `ok` test's value, the values meaning "on", a match's statuses:
 * `true`, `1` and `null` are what they say, a quoted word is that word, any other word is itself as text.
 */

/** One scalar as typed: `true`/`false`/`null`, a number, a "quoted" text, or the text itself. */
export function readScalar(typed: string): Scalar {
  const text = typed.trim()
  if (text === 'true') return true
  if (text === 'false') return false
  if (text === 'null') return null
  if (/^-?\d+(?:\.\d+)?$/.test(text)) return Number(text)
  if (text.length >= 2 && text.startsWith('"') && text.endsWith('"')) return text.slice(1, -1)
  return text
}

/** One scalar written so it reads back the same: a text that would read as something else is quoted. */
export function scalarText(value: Scalar): string {
  if (typeof value !== 'string') return String(value)
  const plain = readScalar(value)
  return plain === value && value.trim() === value && value !== '' && !value.includes(',') ? value : `"${value}"`
}

/** Several scalars as typed, between commas — a comma inside quotes is the text's own; none for blank. */
export function readScalars(typed: string): Scalar[] {
  if (typed.trim() === '') return []
  const parts: string[] = []
  let part = ''
  let quoted = false
  for (const char of typed) {
    if (char === '"') quoted = !quoted
    if (char === ',' && !quoted) {
      parts.push(part)
      part = ''
    } else {
      part += char
    }
  }
  return [...parts, part].map(readScalar)
}

/** Several scalars written to read back the same. */
export function scalarsText(values: readonly Scalar[]): string {
  return values.map(scalarText).join(', ')
}

/** A scalar spelled out, as the server compares them: true as "true", a number as its digits, null as nothing. */
function spelled(value: string | number | boolean): string {
  return typeof value === 'boolean' ? (value ? 'true' : 'false') : String(value)
}

/** Text PHP's is_numeric() takes: a sign, digits with or without a fraction (`.5`, `5.`), an exponent, spaces around. */
const NUMERIC = /^\s*[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?\s*$/

/** Whether text is a number as the server reads one (is_numeric): `1e3`, `+5` and ` .5 ` are. */
export function isNumericText(text: string): boolean {
  return NUMERIC.test(text)
}

/** A number, or text that is one: what the server reads as numeric. */
const numeric = (value: string | number | boolean): boolean => typeof value === 'number' || (typeof value === 'string' && isNumericText(value))

/**
 * Whether an answer's value is the recipe's, as the server tells (Paths::same): the same JSON value, or the same when
 * spelled out — 1 and "1", true and "TRUE" —, so a panel's loosely typed answer still reads.
 */
export function sameScalar(value: unknown, expected: Scalar): boolean {
  if (value === expected) return true
  if (value === null || expected === null || !['string', 'number', 'boolean'].includes(typeof value)) return false
  const actual = value as string | number | boolean
  if (numeric(actual) && numeric(expected)) return Number(actual) === Number(expected)
  return spelled(actual).toLowerCase() === spelled(expected).toLowerCase()
}

/** Whether text holds a control character (U+0000–U+001F, U+007F) — a line break or a tab among them, unless `breaks`. */
export function hasControl(text: string, breaks = false): boolean {
  for (const char of text) {
    const code = char.charCodeAt(0)
    if ((code < 0x20 || code === 0x7f) && !(breaks && (char === '\t' || char === '\n' || char === '\r'))) return true
  }
  return false
}

/** HTTP statuses as typed, between commas or spaces; undefined while one is no whole number. */
export function readStatuses(typed: string): number[] | undefined {
  const parts = typed.split(/[\s,،]+/).filter((part) => part !== '')
  return parts.every((part) => /^\d+$/.test(part)) ? parts.map(Number) : undefined
}
