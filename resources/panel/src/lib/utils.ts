import { clsx, type ClassValue } from 'clsx'
import { extendTailwindMerge } from 'tailwind-merge'

/*
 * tailwind-merge has to know the panels' and the mini app's own scales (index.css and apps/app/app.css @theme):
 * `text-footnote` is a size, not a colour, and `rounded-card` a radius. Unknown `text-*` names count as colours, so
 * without this a size and a colour on one element (`text-body` and `text-primary-foreground` on a button) would cancel
 * each other and the colour would be dropped; an unknown radius would not give way to a later one.
 */
const twMerge = extendTailwindMerge({
  extend: {
    theme: {
      text: ['micro', 'caption', 'footnote', 'body', 'heading', 'subtitle', 'title', 'stat', 'display'],
      radius: ['card', 'control'],
    },
  },
})

/** Class names joined, later Tailwind utilities winning over earlier ones of the same property. */
export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs))
}

/**
 * A web address's origin (scheme, host and port) — what the server compares a kept secret's address by
 * (Core\Http\Origin); the trimmed text itself when it is no address — «panel.example.com:2053» too, whose host a browser
 * reads as a scheme.
 */
export function originOf(address: string): string {
  const text = address.trim()
  try {
    const { origin } = new URL(text)
    return origin === 'null' ? text : origin
  } catch {
    return text
  }
}

/** Whether two pieces of JSON-shaped data (a form's values, an API answer) hold the same, whatever their identity. */
export function sameData(a: unknown, b: unknown): boolean {
  if (Object.is(a, b)) return true
  if (typeof a !== 'object' || typeof b !== 'object' || a === null || b === null || Array.isArray(a) !== Array.isArray(b)) return false
  const keys = Object.keys(a)
  return keys.length === Object.keys(b).length && keys.every((key) => key in b && sameData((a as Record<string, unknown>)[key], (b as Record<string, unknown>)[key]))
}
