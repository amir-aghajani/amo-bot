/*
 * Paths into a panel's JSON answers, as the recipe writes them and the server reads them: dot segments, a segment of
 * digits indexing a list (`data.items.0.name`), "" the whole answer — no wildcards, no expressions.
 */

/** What a path reads in an answer: whether something is there, and what. */
export interface Reading {
  found: boolean
  value: unknown
}

const NOTHING: Reading = { found: false, value: undefined }

/** A path's segments; "" (the whole answer) has none. */
function segmentsOf(path: string): string[] {
  return path === '' ? [] : path.split('.')
}

/**
 * What is at `path` in `answer`: a list indexed by a segment of digits, an object by its key — a segment of digits
 * being the number it writes there too, as the server reads it (`01` finds the key "1", never "01").
 */
export function readPath(answer: unknown, path: string): Reading {
  let value = answer
  for (const segment of segmentsOf(path)) {
    const digits = /^\d+$/.test(segment)
    if (Array.isArray(value)) {
      if (!digits) return NOTHING
      const index = Number(segment)
      if (index >= value.length) return NOTHING
      value = value[index]
      continue
    }
    const key = digits ? String(Number(segment)) : segment
    if (typeof value !== 'object' || value === null || !Object.hasOwn(value, key)) return NOTHING
    value = (value as Record<string, unknown>)[key]
  }
  return { found: true, value }
}

/** Whether a path is written as one: segments joined by single dots, none empty ("" alone is the whole answer). */
export function isPath(path: string): boolean {
  return path === '' || segmentsOf(path).every((segment) => segment !== '')
}

/**
 * The path of a key under `parent` — null when it cannot be written: under a parent that cannot, or a key empty or
 * holding a dot, which a path of dot segments has no way to say, or digits read as another number ("01" reads 1).
 */
export function childPath(parent: string | null, key: string | number): string | null {
  if (parent === null) return null
  const segment = String(key)
  if (segment === '' || segment.includes('.') || (/^\d+$/.test(segment) && String(Number(segment)) !== segment)) return null
  return parent === '' ? segment : `${parent}.${segment}`
}

/** What is left of `path` under `base`: "" for `base` itself, null when it is not under it. */
export function under(path: string, base: string): string | null {
  if (base === '') return path
  if (path === base) return ''
  return path.startsWith(`${base}.`) ? path.slice(base.length + 1) : null
}

/** What is left of `path` under an item of the list at `list` (`list.3.name` → `name`); null when not in an item. */
export function underItem(path: string, list: string): string | null {
  const rest = under(path, list)
  if (rest === null || rest === '') return null
  const [index = '', ...inside] = rest.split('.')
  return /^\d+$/.test(index) ? inside.join('.') : null
}
