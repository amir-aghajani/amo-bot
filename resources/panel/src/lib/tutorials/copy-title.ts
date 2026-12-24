import { toPersianDigits } from '@/lib/format'

/** The longest a guide's title may be, in characters (the server's Tutorials::TITLE_MAX). */
export const TITLE_MAX = 64

/** The last numbered copy tried: «(کپی ۹)» (the server's GuideCopier). */
const LAST_COPY = 9

/**
 * What a cut title loses off its end, as the server takes it: the space, tab, line breaks, NUL and vertical tab, and the
 * zero-width non-joiner and joiner a Persian word's cut can end on (a half-space with nothing after it) — not every
 * Unicode space.
 */
const TRAILING = /[ \t\n\r\v\0\u200c\u200d]+$/u

/** A title's characters as the server counts them (mb_strlen): code points — an emoji is one, not two. */
const charsOf = (text: string) => Array.from(text)

/** «{title}{suffix}», the title cut so the whole is at most TITLE_MAX characters — cut first, then what TRAILING names taken off its end. */
function fitted(title: string, suffix: string): string {
  const room = TITLE_MAX - charsOf(suffix).length
  return charsOf(title).slice(0, room).join('').replace(TRAILING, '') + suffix
}

/**
 * The title «کپی آموزش» offers for a guide's copy on a device whose guides are titled `taken`: the first of the server's
 * candidates (GuideCopier::candidates()) — the guide's own, else «{title} (کپی)», «{title} (کپی ۲)» … «(کپی ۹)», the title
 * cut to fit 64 characters — not among them, compared case-insensitively. Left as it is, it is not sent: the server
 * then picks the first free one itself, as its database compares titles. Null when none of them is free here: the
 * admin writes one.
 */
export function freeTitle(title: string, taken: readonly string[]): string | null {
  const used = new Set(taken.map((row) => row.toLowerCase()))
  const suffixes = ['', ' (کپی)', ...Array.from({ length: LAST_COPY - 1 }, (_, i) => ` (کپی ${toPersianDigits(String(i + 2))})`)]
  for (const suffix of suffixes) {
    const candidate = fitted(title, suffix)
    if (!used.has(candidate.toLowerCase())) return candidate
  }
  return null
}
