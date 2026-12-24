import fs from 'node:fs'
import path from 'node:path'

/* The server's own source and fixtures, for the tests that hold a mirror in lib/ to what it mirrors. */

const ROOT = path.join(import.meta.dirname, '../../../..')

/** A contract both sides are tested against: tests/Fixtures/<name>.json. */
export function fixture(name: string): unknown {
  return JSON.parse(fs.readFileSync(path.join(ROOT, `tests/Fixtures/${name}.json`), 'utf8'))
}

/** The source of a class under app/ («Support/Text»). */
export function phpSource(file: string): string {
  return fs.readFileSync(path.join(ROOT, `app/${file}.php`), 'utf8')
}

/** The source of the server's own test under tests/ («Unit/Telegram/TelegramHtmlTest»), whose cases a mirror takes too. */
export function phpTest(file: string): string {
  return fs.readFileSync(path.join(ROOT, `tests/${file}.php`), 'utf8')
}

/** A constant whose value is text in single quotes, its pieces joined. Throws where the class has none of that name. */
export function phpText(file: string, name: string): string {
  const literal = String.raw`'(?:[^'\\]|\\.)*'`
  const [, value] = new RegExp(String.raw`const ${name} = (${literal}(?:\s*\.\s*${literal})*);`).exec(phpSource(file)) ?? []
  if (value === undefined) throw new Error(`${file} has no text constant ${name}`)
  return [...value.matchAll(new RegExp(literal, 'g'))].map(([piece]) => piece.slice(1, -1).replace(/\\(['\\])/g, '$1')).join('')
}

/** A constant that is a PCRE pattern under `u`, as JavaScript writes it: `\x{34F}` is `\u{34F}`. */
export function phpPattern(file: string, name: string): RegExp {
  return new RegExp(
    phpText(file, name)
      .replace(/^\/|\/u$/g, '')
      .replaceAll(String.raw`\x{`, String.raw`\u{`),
    'u',
  )
}
