import type { BotTextKind, BotTextRow, CustomEmojiRow } from '@/lib/api-types'
import { blank } from '@/lib/blank'
import { trimmedAscii } from '@/lib/format'

/*
 * What the server would refuse in a bot text's wording, worked out as the admin types — a mirror of BotTexts::problem()
 * and TelegramHtml::problem() that uses the server's messages, so the editor warns before a save is refused. The server
 * stays the judge: this only warns, and leaves the length (which the editor counts) to the save.
 */

/** A `%name%` the bot fills in, the name captured (BotTexts::VARIABLE). */
export const VARIABLE = /%([A-Za-z_][A-Za-z0-9_]*)%/g

/** A tag in a text Telegram shows as typed (a popup, a button). */
const ANY_TAG = /<\/?[a-z][a-z-]*[^>]*>/i

/**
 * A premium emoji as a popup or a button carries it, written as the picker writes it (PlainWording::TAG): its id, and the
 * plain emoji Telegram shows where the premium one cannot be — a notice; a button's leading one is its icon. Digits that
 * are no id (isPremiumId()) show their plain emoji, and are refused at a save.
 */
const PLAIN_PREMIUM = /<tg-emoji emoji-id="([0-9]{1,20})">([^<]*)<\/tg-emoji>/gu

/**
 * Whether `id` is a premium emoji's id as Telegram reads one (PremiumText::isId()): a signed 64-bit number above zero, in
 * ASCII digits, written without a leading zero. Any other makes Telegram refuse the whole message.
 */
export function isPremiumId(id: string): boolean {
  return /^[1-9][0-9]{0,18}$/.test(id) && BigInt(id) <= 9223372036854775807n
}

/** A premium emoji as a text carries it: its id, and the plain emoji Telegram shows where the premium one cannot be. */
export function premiumEmojiTag(emoji: Pick<CustomEmojiRow, 'id' | 'emoji'>): string {
  return `<tg-emoji emoji-id="${emoji.id}">${emoji.emoji}</tg-emoji>`
}

/** What a notice shows of a popup's or a button's wording (PlainWording::shown()): each premium emoji's plain one. */
export function plainShown(text: string): string {
  return text.replace(PLAIN_PREMIUM, '$2')
}

/** A button label's leading premium emoji — its icon: the id, its plain emoji and the tag as written; null without one. */
export function leadingPremium(label: string): { id: string; emoji: string; tag: string } | null {
  const [tag, id, emoji] = new RegExp(PLAIN_PREMIUM.source, 'u').exec(label) ?? []
  return tag !== undefined && id !== undefined && emoji !== undefined && isPremiumId(id) && label.startsWith(tag) ? { id, emoji, tag } : null
}

/** What PHP's rtrim() takes off: ASCII spaces (not the form feed) and NUL — a no-break space stays. */
const TRIMMED_END = /[ \t\n\r\0\v]+$/

/** A wording as the server keeps it (BotTexts::save()): newlines normalised and trimmed — a part only at its end, its leading breaks being its spacing. */
export function keptWording(kind: BotTextKind, input: string): string {
  const value = input.replace(/\r\n?/g, '\n')
  return kind === 'part' ? value.replace(TRIMMED_END, '') : trimmedAscii(value)
}

/**
 * A tag as PHP's strip_tags() takes it out: from its «<» to its «>» (or the end), a «>» inside a quoted value not ending
 * it — a quote left open runs to the end —; a «<» before a space is the words'. PHP also pairs a «<» inside a tag with a
 * «>» of its own, which is not followed here: no wording meant to be read has one.
 */
const TAG = /<(?![ \t\n\r\v\f])(?:"[^"]*(?:"|$)|'[^']*(?:'|$)|[^'">])*>?/g

/** What the customer sees of an HTML wording (TelegramHtml::visible()): its tags out, its entities read as Telegram reads them. */
export function visibleText(html: string): string {
  return telegramDecode(html.replace(TAG, ''))
}

/**
 * The visible length of a wording as the server counts it (TelegramHtml::visibleLength(), which the save checks): UTF-16
 * units of the text without its markup, its entities read as Telegram reads them — `&nbsp;` is six, as the customer
 * sees it —, never as a browser would.
 */
export function visibleLength(html: string): number {
  return visibleText(html).length
}

/**
 * Whether a kept wording (keptWording()) is blank as Telegram reads it, which the server refuses as empty: nothing the
 * customer sees is left once what shows nothing is taken out — a no-break or zero-width space alone passes trim(). A
 * part may be blank: it then shows nothing in the text that takes it in.
 */
export function blankWording(text: Pick<BotTextRow, 'kind' | 'html'>, kept: string): boolean {
  return text.kind !== 'part' && blank(text.html ? visibleText(kept) : plainShown(kept))
}

/** The server's refusal of a wording with nothing in it (BotTexts::EMPTY). */
const EMPTY = 'متن نمی‌تواند خالی باشد.'

/**
 * What the server would refuse in a wording, or null — the first of, in the server's order (the length aside): empty, a
 * button on two lines, an unknown or missing required variable, a tag but a premium emoji where there is no formatting
 * (or a premium emoji there where it cannot be) or Telegram HTML that Telegram would not take — a variable carrying tags
 * inside `<code>` or `<pre>` too (tagsInCode()) —, then blank as Telegram reads it (blankWording()) — the HTML before it, so an unfinished tag,
 * which strip_tags() swallows, is told as what it is.
 */
export function wordingProblem(text: Pick<BotTextRow, 'kind' | 'html' | 'variables'>, input: string): string | null {
  const value = keptWording(text.kind, input)
  if (value === '' && text.kind !== 'part') return EMPTY
  if (text.kind === 'button' && value.includes('\n')) return 'متن دکمه باید یک خط باشد.'

  const used = [...value.matchAll(VARIABLE)].map((match) => match[1] ?? '')
  for (const name of new Set(used)) {
    if (!text.variables.some((variable) => variable.name === name)) {
      return text.variables.length === 0 ? `این متن متغیری ندارد؛ %${name}% را بردارید.` : `متغیر %${name}% در این متن وجود ندارد.`
    }
  }
  const missing = text.variables.find((variable) => variable.required && !used.includes(variable.name))
  if (missing) return `متغیر %${missing.name}% باید در متن بماند.`

  const markup = text.html ? (telegramHtmlProblem(value) ?? tagsInCode(text.variables, value)) : plainProblem(text.kind, value)
  if (markup !== null) return markup

  return blankWording(text, value) ? EMPTY : null
}

/** A `<code>` or `<pre>` and what it holds up to its close, its tag captured (BotTexts::tagsInCode()). */
const VERBATIM_SPAN = /<(code|pre)\b[^>]*>([\s\S]*?)<\/\1\s*>/gi

/**
 * A variable the bot fills with tags (`html`: `%configs%`'s own `<code>`) inside `<code>` or `<pre>`, in the server's
 * words (BotTexts::tagsInCode()), as a tag typed there is told; null for none.
 */
function tagsInCode(variables: BotTextRow['variables'], value: string): string | null {
  for (const [, tag = '', inside = ''] of value.matchAll(VERBATIM_SPAN)) {
    for (const [, name = ''] of inside.matchAll(VARIABLE)) {
      if (variables.some((variable) => variable.name === name && variable.html)) {
        const verbatim = tag.toLowerCase()
        return `متغیر %${name}% خودش تگ دارد و داخل <${verbatim}> تگ دیگری نمی‌شود گذاشت؛ آن را بیرون از <${verbatim}> بگذارید.`
      }
    }
  }
  return null
}

/** The tags Telegram reads; `span` only as a spoiler. */
const TAGS = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'tg-spoiler', 'span', 'a', 'code', 'pre', 'blockquote', 'tg-emoji', 'tg-time']

/** The attributes Telegram reads of a tag, by these names alone: written in capitals, it passes them by (TelegramHtml::ATTRIBUTES). */
const ATTRIBUTES: Partial<Record<string, string[]>> = {
  a: ['href'],
  span: ['class'],
  code: ['class'],
  'tg-emoji': ['emoji-id'],
  blockquote: ['expandable'],
  'tg-time': ['unix', 'format'],
}

/** What holds no other entity but formatting, as the refusal names it, and what may not go inside one (TelegramHtml::WHOLE). */
const WHOLE: Record<string, string> = { a: 'لینک (<a>)', 'tg-time': 'زمان (<tg-time>)' }
const NOT_IN_WHOLE = ['a', 'code', 'pre', 'blockquote', 'tg-emoji', 'tg-time']

/** A date and time's `format` Telegram reads: «r» alone, or «w», «d»/«D», «t»/«T» in that order — or none (TelegramHtml::TIME_FORMAT). */
const TIME_FORMAT = /^(?:r|w?[dD]?[tT]?)$/

/** The latest Unix time Telegram's dates hold (a signed 32-bit number). */
const TIME_MOST = 2_147_483_647

/**
 * The named entities Telegram reads, by the character each stands for; any other it shows as typed. A Map, not an
 * object: a name typed as `&constructor;` must find nothing, not what every object inherits.
 */
const NAMED = new Map([
  ['lt', 0x3c],
  ['gt', 0x3e],
  ['amp', 0x26],
  ['quot', 0x22],
])

/** An entity as Telegram reads one from its «&»: a number (a lowercase x before hex digits) or letters, «;» optional. */
const ENTITY = '&(?:#x[0-9a-fA-F]*|#[0-9]*|[A-Za-z]*);?'

/** What an admin means as an entity: a number, or a name closed by «;» — unlike the «&» of «R&D». */
const LOOKS_LIKE_ENTITY = /&(?:#[xX]?[0-9a-fA-F]+;?|[A-Za-z][A-Za-z0-9]*;)/y

const ALLOWED = 'b، i، u، s، code، pre، a، blockquote، tg-spoiler، tg-emoji و tg-time'
const STRAY = 'نماد < فقط برای شروع تگ است؛ برای نوشتن خودش &lt; بنویسید.'
const EMOJI_ID = 'تگ <tg-emoji> باید شناسه عددی ایموجی پرمیوم را داشته باشد؛ مثلا <tg-emoji emoji-id="5368324170671202286">👍</tg-emoji>.'
const EMOJI_CONTENT = 'داخل <tg-emoji> فقط یک ایموجی معمولی می‌آید — همانی که جاهایی که ایموجی پرمیوم نشان داده نمی‌شود دیده می‌شود.'
const TIME_UNIX = 'تگ <tg-time> باید زمان را به ثانیه‌های یونیکس در unix داشته باشد؛ مثلا <tg-time unix="1767225600" format="D">۱۱ دی ۱۴۰۴</tg-time>.'
const TIME_FORMAT_REFUSED = 'مقدار format در تگ <tg-time> یا r است، یا از w، سپس d یا D، سپس t یا T ساخته می‌شود (مثلا wDT)؛ یا format را ننویسید تا متن همان‌طور که هست نشان داده شود.'
const TIME_FORMAT_BARE = 'مقدار format در تگ <tg-time> را داخل "…" بنویسید؛ بدون آن تلگرام حروف بزرگ آن را کوچک می‌خواند.'
const TIME_CONTENT = 'داخل <tg-time> متنی بنویسید؛ همان است که جاهایی که زمان نشان داده نمی‌شود دیده می‌شود.'

const NO_TAGS = 'این متن قالب‌بندی ندارد و تگ‌ها همان‌طور که نوشته شده‌اند نشان داده می‌شوند؛ آن‌ها را بردارید. تنها تگی که پذیرفته می‌شود ایموجی پرمیوم (<tg-emoji>) است.'
const FORM = 'ایموجی پرمیوم را همان‌طور بنویسید که «ایموجی پرمیوم» می‌گذارد؛ مثلا <tg-emoji emoji-id="5368324170671202286">👍</tg-emoji>.'
const BUTTON_PLACE = 'دکمه فقط یک ایموجی پرمیوم می‌گیرد، آن هم اول متن: تلگرام آن را آیکون دکمه، پیش از متن آن، نشان می‌دهد.'
const BUTTON_WORDS = 'کنار ایموجی پرمیوم، متنی هم برای دکمه بنویسید.'

/**
 * What is wrong with the premium emoji of a popup's or a button's wording, or null (PlainWording::problem()): a tag but a
 * premium emoji, one written otherwise than the picker writes it, one that holds no single plain emoji — and a button's:
 * more than one, one anywhere but at the start of the label, or one with no words beside it.
 */
function plainProblem(kind: BotTextKind, value: string): string | null {
  const tags = [...value.matchAll(PLAIN_PREMIUM)].filter(([, id = '']) => isPremiumId(id))
  if (tags.some((tag) => !isEmoji(tag[2] ?? ''))) return EMOJI_CONTENT
  const rest = value.replace(PLAIN_PREMIUM, (tag, id: string) => (isPremiumId(id) ? '' : tag))
  if (/<\/?tg-emoji\b/i.test(rest)) return FORM
  if (ANY_TAG.test(rest)) return NO_TAGS
  const first = tags[0]
  if (kind !== 'button' || first === undefined) return null
  if (tags.length > 1 || first.index !== 0) return BUTTON_PLACE
  return blank(value.slice(first[0].length)) ? BUTTON_WORDS : null
}

/** PHP's ctype_space: the ASCII spaces. */
const isSpace = (char: string | undefined): boolean => char !== undefined && ' \t\n\r\v\f'.includes(char)

/** A bare attribute value's characters: ASCII letters and digits, «.» and «-». */
const isBare = (char: string | undefined): boolean => char !== undefined && /^[A-Za-z0-9.-]$/.test(char)

/** Half of a character written as a number: Telegram refuses a message with one. */
const isSurrogate = (code: number): boolean => code >= 0xd800 && code <= 0xdfff

/**
 * The character an entity (ENTITY) stands for as Telegram reads it (TelegramHtml::codePoint()) — one of NAMED, or a
 * number: decimal, or hex after a lowercase x —; null where it reads none and shows it as typed: an unknown name, no
 * digits, zero, past the last character, or too long to be one.
 */
function codePoint(entity: string): number | null {
  if (!entity.startsWith('&#')) return NAMED.get(entity.replace(/^&+|;+$/g, '')) ?? null
  const number = entity.replace(/;+$/, '')
  const hex = number[2] === 'x'
  const digits = number.slice(hex ? 3 : 2)
  if (digits === '' || number.length >= 10) return null
  const code = Number.parseInt(digits, hex ? 16 : 10)
  return code === 0 || code >= 0x10ffff ? null : code
}

/**
 * The text with the entities Telegram reads decoded — its four names and numbers (TelegramHtml::decode()); any other «&»
 * stays as typed, as Telegram shows it (`&nbsp;`, `&#X41;`), and so does half a character.
 */
function telegramDecode(text: string): string {
  return text.replace(new RegExp(ENTITY, 'g'), (entity) => {
    const code = codePoint(entity)
    return code === null || isSurrogate(code) ? entity : String.fromCodePoint(code)
  })
}

/**
 * The «&» at `at` as Telegram reads it (TelegramHtml::entity()): an entity it reads — its length, to step over —, a «&» of
 * the words (1) — or what is wrong: a number that is half a character (Telegram refuses the whole message), or what an
 * admin meant as an entity and Telegram shows as typed (`&nbsp;`, `&#X41;`).
 */
function entityAt(text: string, at: number): { length: number } | { problem: string } {
  const read = new RegExp(ENTITY, 'y')
  read.lastIndex = at
  const entity = read.exec(text)?.[0] ?? '&'
  const code = codePoint(entity)
  if (code !== null && !isSurrogate(code)) return { length: entity.length }
  if (code !== null) return { problem: `«${entity}» نیمی از یک کاراکتر است و تلگرام پیامی با آن را نمی‌پذیرد؛ خود کاراکتر را بنویسید، یا عدد کامل آن را مثل &#128512;.` }
  LOOKS_LIKE_ENTITY.lastIndex = at
  const meant = LOOKS_LIKE_ENTITY.exec(text)?.[0]
  if (meant !== undefined) {
    return {
      problem: `تلگرام «${meant}» را نمی‌شناسد و همان‌طور که نوشته شده نشان می‌دهد؛ فقط &lt; و &gt; و &amp; و &quot; و نمادهای عددی مثل &#128512; یا &#x1F600; خوانده می‌شوند. برای خود نماد & بنویسید &amp;.`,
    }
  }
  return { length: 1 }
}

/** A tag of an HTML text as it was read: from its «<» to its «>» (both its own), its name in lower case, and whether it closes one. */
export interface HtmlTag {
  start: number
  end: number
  name: string
  closing: boolean
}

/** A tag's or an attribute's name as PHP's strtolower() reads it: ASCII capitals alone — the Kelvin sign (U+212A) is no «k». */
const lower = (name: string): string => name.replace(/[A-Z]+/g, (capitals) => capitals.toLowerCase())

/**
 * The first thing Telegram would not take in an HTML text, or null — mirroring TelegramHtml::problem(), which reads it
 * as Telegram's parser does (tag names in any case, attribute names exactly as written): Bot API tags only,
 * `name="value"` attributes, tags closed in order, no stray «<», entities Telegram reads, nothing Telegram would silently
 * drop, and a premium emoji as a numeric id around one plain emoji. Each tag read goes into `tags`, in order — those of a
 * text with nothing wrong are where TelegramHtml::mapWords() finds them, for it reads them the same way.
 */
export function telegramHtmlProblem(text: string, tags: HtmlTag[] = []): string | null {
  const open: string[] = []
  let i = 0

  /** The tag name from `i`: up to a space or «>» (`i` ends there). */
  const word = (): string => {
    const start = i
    while (i < text.length && !isSpace(text[i]) && text[i] !== '>') i++
    return text.slice(start, i)
  }
  const skipSpaces = () => {
    while (i < text.length && isSpace(text[i])) i++
  }

  /** The attributes up to the tag's «>» (`i` ends on it), or what is wrong with them. */
  const attributes = (tag: string): Map<string, string> | string => {
    const found = new Map<string, string>()
    const unclosed = `تگ <${tag}> با > بسته نشده است.`
    for (;;) {
      skipSpaces()
      const char = text[i]
      if (char === undefined) return unclosed
      if (char === '>') return found

      const start = i
      while (i < text.length && !isSpace(text[i]) && text[i] !== '=' && text[i] !== '>') i++
      // As written: Telegram reads `href`, not `HREF`.
      const name = text.slice(start, i)
      if (name === '') return `در تگ <${tag}> پیش از = نام ویژگی نیامده است.`
      const read = lower(name)
      if (name !== read && (ATTRIBUTES[tag] ?? []).includes(read)) {
        return `در تگ <${tag}> نام «${name}» را با حروف کوچک بنویسید: ${read}؛ تلگرام آن را با حروف بزرگ نمی‌خواند.`
      }
      skipSpaces()
      const next = text[i]
      if (next === undefined) return unclosed
      if (next !== '=') {
        if (tag === 'blockquote' && name === 'expandable') continue
        return `در تگ <${tag}>، بعد از «${name}» باید = و مقدار بیاید؛ مثلا href="…".`
      }
      i++
      skipSpaces()

      const quote = text[i]
      if (quote === '"' || quote === "'") {
        const end = text.indexOf(quote, i + 1)
        if (end === -1) return `مقدار ${name} در تگ <${tag}> با ${quote} بسته نشده است.`
        found.set(name, telegramDecode(text.slice(i + 1, end)))
        i = end + 1
        continue
      }

      const valueStart = i
      while (i < text.length && isBare(text[i])) i++
      const after = text[i]
      if (after === undefined) return unclosed
      if (!isSpace(after) && after !== '>') return `مقدار ${name} در تگ <${tag}> را داخل "…" بنویسید.`
      // A bare value is read in lower case: a date's format would mean another (D, a long date, read as d).
      const value = text.slice(valueStart, i)
      if (tag === 'tg-time' && name === 'format' && value !== value.toLowerCase()) return TIME_FORMAT_BARE
      found.set(name, value.toLowerCase())
    }
  }

  for (; i < text.length; i++) {
    if (text[i] === '&') {
      const entity = entityAt(text, i)
      if ('problem' in entity) return entity.problem
      i += entity.length - 1
      continue
    }
    if (text[i] !== '<') continue

    const start = i
    if (text[i + 1] === '/') {
      i += 2
      const name = lower(word())
      skipSpaces()
      if (text[i] !== '>') return `تگ </${name}> با > بسته نشده است.`
      const current = open.pop()
      if (current === undefined) return `تگ </${name}> بسته شده ولی پیش از آن باز نشده است.`
      if (name !== '' && name !== current) {
        return open.includes(name) ? `پیش از </${name}> باید </${current}> بسته شود.` : `تگ </${name}> بسته شده ولی پیش از آن باز نشده است.`
      }
      tags.push({ start, end: i, name, closing: true })
      continue
    }

    i++
    const name = lower(word())
    if (!/^[a-z]/.test(name)) return STRAY
    if (!TAGS.includes(name)) {
      return name === 'br' || name === 'br/' ? 'تلگرام تگ <br> ندارد؛ برای رفتن به خط بعد فقط Enter بزنید.' : `تلگرام تگ <${name}> را نمی‌شناسد؛ تگ‌های مجاز: ${ALLOWED}.`
    }

    const found = attributes(name)
    if (typeof found === 'string') return found
    if (name === 'span' && found.get('class') !== 'tg-spoiler') return 'تگ <span> فقط به صورت <span class="tg-spoiler"> پذیرفته می‌شود.'
    const content = name === 'tg-emoji' ? premiumEmoji(text, i, found) : name === 'tg-time' ? time(text, i, found) : null
    if (content !== null) return content

    const problem = nesting(name, open)
    if (problem !== null) return problem
    open.push(name)
    tags.push({ start, end: i, name, closing: false })
  }

  const last = open.at(-1)
  return last === undefined ? null : `تگ <${last}> بسته نشده است؛ آخر آن </${last}> بگذارید.`
}

/**
 * What Telegram would drop: formatting inside <code>/<pre> (a <code> right inside a <pre> is its language block); a link,
 * code, a quote, a premium emoji or a date inside a link or a date (WHOLE); a quote inside a quote.
 */
function nesting(tag: string, open: string[]): string | null {
  for (const verbatim of ['code', 'pre']) {
    if (open.includes(verbatim) && !(tag === 'code' && open.at(-1) === 'pre')) {
      return `داخل <${verbatim}> تگ دیگری نمی‌شود گذاشت؛ متن آن همان‌طور که هست نشان داده می‌شود.`
    }
  }
  for (const [whole, words] of Object.entries(WHOLE)) {
    if (open.includes(whole) && NOT_IN_WHOLE.includes(tag)) return `داخل ${words} تگ <${tag}> نمی‌شود گذاشت.`
  }
  if (tag === 'blockquote' && open.includes('blockquote')) return 'نقل‌قول (<blockquote>) داخل نقل‌قول دیگر نمی‌شود.'
  return null
}

/**
 * A date and time's tag, whose «>» is at `end` (TelegramHtml::time()): a Unix time in `unix`, a `format` Telegram reads,
 * and words up to its </tg-time> — what the customer sees where the time cannot be shown.
 */
function time(text: string, end: number, found: Map<string, string>): string | null {
  const unix = found.get('unix') ?? ''
  if (!/^[0-9]{1,10}$/.test(unix) || Number(unix) < 1 || Number(unix) > TIME_MOST) return TIME_UNIX
  if (!TIME_FORMAT.test(found.get('format') ?? '')) return TIME_FORMAT_REFUSED
  const rest = text.slice(end + 1)
  // Spaces as the server's pattern reads them, ASCII only.
  const close = /<\/tg-time[ \t\n\r\v\f]*>/i.exec(rest)
  // No end tag: told at the end, like any tag left open.
  if (close === null) return null

  return trimmedAscii(visibleText(rest.slice(0, close.index))) === '' ? TIME_CONTENT : null
}

/** A premium emoji's tag, whose «>» is at `end`: a numeric id, and one plain emoji up to its </tg-emoji>. */
function premiumEmoji(text: string, end: number, found: Map<string, string>): string | null {
  if (!isPremiumId(found.get('emoji-id') ?? '')) return EMOJI_ID
  const rest = text.slice(end + 1)
  // Spaces as the server's pattern reads them, ASCII only (a no-break space is not one).
  const close = /<\/tg-emoji[ \t\n\r\v\f]*>/i.exec(rest)
  // No end tag: told at the end, like any tag left open.
  if (close === null) return null

  return isEmoji(telegramDecode(rest.slice(0, close.index))) ? null : EMOJI_CONTENT
}

/**
 * What no emoji holds: a letter, a space — those PCRE's `\s` takes, not JavaScript's, which takes the byte order mark
 * (U+FEFF) and leaves U+0085 and U+180E —, or markup. ℹ (U+2139) is a letter to Unicode, and an emoji.
 */
const NOT_OF_EMOJI = /(?!\u2139)[\t-\r\u0085\u180E\p{Z}\p{L}<>&]/u

/** One emoji — a pictograph with its modifiers and joiners, a flag, a keycap — rather than text (TelegramHtml::isEmoji()). */
export function isEmoji(text: string): boolean {
  if (text === '' || [...text].length > 16 || NOT_OF_EMOJI.test(text)) return false
  // A digit, a sign or a bare arrow is text; a keycap (1️⃣) and an emoji arrow (↔️) carry their marks.
  if (/^[\p{N}\p{P}\p{Sm}]+$/u.test(text)) return false
  return /[\u00A9\u00AE\u203C-\u3299\u{1F000}-\u{1FAFF}]/u.test(text)
}
