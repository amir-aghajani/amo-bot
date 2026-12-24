import { describe, expect, it } from 'vitest'
import type { BotTextKind, BotTextRow } from '@/lib/api-types'
import { blankWording, isEmoji, isPremiumId, keptWording, leadingPremium, plainShown, telegramHtmlProblem, visibleLength, visibleText, wordingProblem } from '@/lib/bot-texts/wording-problem'
import { fixture, phpTest, phpText } from '@/test/php'

const STAR = '<tg-emoji emoji-id="5368324170671202286">⭐</tg-emoji>'

/** A PHP string literal's text: double-quoted with its escapes, or single-quoted. */
const literal = (source: string): string => (source.startsWith('"') ? (JSON.parse(source.replace(/\\\$/g, '$')) as string) : source.slice(1, -1).replace(/\\(['\\])/g, '$1'))

/** The cases of a data provider of the server's own test (tests/Unit/Telegram/TelegramHtmlTest.php): each `yield`'s strings. */
function cases(provider: 'accepted' | 'refused'): string[][] {
  const source = phpTest('Unit/Telegram/TelegramHtmlTest')
  const body = new RegExp(`function ${provider}\\(\\)[^{]*\\{\\n([\\s\\S]*?)\\n    \\}`).exec(source)?.[1] ?? ''
  const string = `'(?:[^'\\\\]|\\\\.)*'|"(?:[^"\\\\]|\\\\.)*"`
  return [...body.matchAll(new RegExp(`^ +yield (?:${string}) => \\[(.*)\\];$`, 'gm'))].map((row) => [...(row[1] ?? '').matchAll(new RegExp(string, 'g'))].map(([each]) => literal(each)))
}

describe('Telegram HTML', () => {
  it('is taken where the server takes it', () => {
    expect(cases('accepted').length).toBeGreaterThanOrEqual(25)
    for (const [text = ''] of cases('accepted')) expect(telegramHtmlProblem(text), text).toBeNull()
  })

  it('is refused where the server refuses it, in its words', () => {
    expect(cases('refused').length).toBeGreaterThanOrEqual(60)
    for (const [text = '', says = ''] of cases('refused')) expect(telegramHtmlProblem(text), text).toContain(says)
  })

  it('gives each tag it read, for whoever rewrites the words between them', () => {
    const tags: Parameters<typeof telegramHtmlProblem>[1] = []
    expect(telegramHtmlProblem('<B>a</b>', tags)).toBeNull()
    expect(tags).toEqual([
      { start: 0, end: 2, name: 'b', closing: false },
      { start: 4, end: 7, name: 'b', closing: true },
    ])
  })

  it('shows the customer what the bot’s shows, an unfinished tag swallowing the rest', () => {
    const { shows } = fixture('bot-texts') as { shows: { html: string; text: string }[] }
    for (const { html, text } of shows) expect(visibleText(html), html).toBe(text)
  })

  it('is counted by what the customer sees, in UTF-16 units', () => {
    expect(visibleLength(`<b>سلام</b> <tg-emoji emoji-id="5368324170671202286">👍</tg-emoji> &lt;`)).toBe(9)
    expect(visibleLength('⚠️')).toBe(2)
    expect(visibleLength('&nbsp;a')).toBe(7)
    expect(visibleLength('&lt&#65&#x42;')).toBe(3)
    expect(visibleText('تمدید تا <tg-time unix="1647531900" format="D">۲۶ اسفند</tg-time> &amp; بعد')).toBe('تمدید تا ۲۶ اسفند & بعد')
    // Every object's inherited names are no entities.
    expect(visibleText('&constructor;')).toBe('&constructor;')
  })
})

describe('a popup’s and a button’s wording', () => {
  const problem = (kind: BotTextKind, value: string) => wordingProblem({ kind, html: false, variables: [{ name: 'rating', required: false, html: false } as BotTextRow['variables'][number]] }, value)

  it('takes a premium emoji as the picker writes it: anywhere in a popup, at the start of a button', () => {
    expect(problem('button', `${STAR} انصراف`)).toBeNull()
    expect(problem('button', `${STAR} %rating%`)).toBeNull()
    expect(problem('button', '⭐ انصراف')).toBeNull()
    expect(problem('popup', `ثبت شد ${STAR} ممنون ${STAR}`)).toBeNull()
    expect(problem('popup', '۸ < ۹ & <3 و ۱۰ > ۹')).toBeNull()
  })

  it('says what of it is refused (PlainWording::problem())', () => {
    for (const value of [`انصراف ${STAR}`, `${STAR}${STAR} انصراف`]) expect(problem('button', value), value).toContain('دکمه فقط یک ایموجی پرمیوم می‌گیرد')
    for (const value of [STAR, `${STAR}\u00A0`]) expect(problem('button', value), value).toContain('متنی هم برای دکمه بنویسید')
    for (const value of ['<tg-emoji emoji-id="5">ستاره</tg-emoji>', '<tg-emoji emoji-id="5"></tg-emoji> انصراف']) expect(problem('popup', value), value).toContain('فقط یک ایموجی معمولی')
    for (const value of ['<tg-emoji emoji-id="x">⭐</tg-emoji> انصراف', '<tg-emoji emoji-id="۵۳۶۸">⭐</tg-emoji> انصراف', '<TG-EMOJI emoji-id="5">⭐</TG-EMOJI>', '<tg-emoji emoji-id="5">⭐ ثبت شد']) {
      expect(problem('popup', value), value).toContain('ایموجی پرمیوم را همان‌طور بنویسید')
    }
    for (const value of ['<b>ثبت شد</b>', `${STAR} <i>انصراف</i>`]) expect(problem('popup', value), value).toContain('قالب‌بندی ندارد')
  })

  it('shows each premium emoji’s plain one in a notice, and gives a label’s leading one as its icon', () => {
    expect(plainShown(`${STAR} ثبت شد ${STAR}`)).toBe('⭐ ثبت شد ⭐')
    expect(plainShown(`<b>همان</b> <tg-emoji emoji-id='1'>⭐</tg-emoji>`)).toBe(`<b>همان</b> <tg-emoji emoji-id='1'>⭐</tg-emoji>`)
    expect(leadingPremium(`${STAR} انصراف`)).toEqual({ id: '5368324170671202286', emoji: '⭐', tag: STAR })
    expect(leadingPremium(`انصراف ${STAR}`)).toBeNull()
  })

  it('shows one whose id Telegram does not read plain, as the server sends it', () => {
    for (const id of ['0', '007', '9223372036854775808']) {
      const kept = `<tg-emoji emoji-id="${id}">⭐</tg-emoji> انصراف`
      expect([isPremiumId(id), plainShown(kept), leadingPremium(kept)], id).toEqual([false, '⭐ انصراف', null])
    }
    expect(isPremiumId('9223372036854775807')).toBe(true)
  })
})

describe('any wording', () => {
  const variable = (name: string, required: boolean, html = false) => ({ name, required, html }) as BotTextRow['variables'][number]
  const message = { kind: 'message' as BotTextKind, html: true, variables: [variable('link', true), variable('configs', false, true)] }

  it('is kept as the server keeps it: its breaks one kind, trimmed — a part at its end alone', () => {
    expect(keptWording('button', ' \r\nالف\r\nب \n')).toBe('الف\nب')
    expect(keptWording('part', '\n\nالف \n')).toBe('\n\nالف')
    expect(keptWording('button', '\u00A0الف')).toBe('\u00A0الف')
  })

  it('is refused empty, or blank as Telegram reads it — a part may be', () => {
    const plain = { ...message, variables: [] }
    for (const value of ['', ' \n', '\u200B', '<b> </b>', '&#160;']) expect(wordingProblem(plain, value), JSON.stringify(value)).toBe('متن نمی‌تواند خالی باشد.')
    expect(wordingProblem({ ...plain, kind: 'part' }, '')).toBeNull()
    expect(blankWording({ kind: 'part', html: true }, '\u200B')).toBe(false)
  })

  it('holds the variables the text has, and each one it needs', () => {
    expect(wordingProblem(message, 'لینک: %link%')).toBeNull()
    expect(wordingProblem(message, 'لینک')).toContain('%link%')
    expect(wordingProblem(message, '%link% %nothing%')).toContain('%nothing%')
    expect(wordingProblem({ ...message, variables: [] }, '%link%')).toContain('متغیری ندارد')
    // One the bot fills with tags has no place inside code; a plain one does.
    expect(wordingProblem(message, '%link% <code>%configs%</code>')).toContain('بیرون از <code>')
    expect(wordingProblem(message, '<code>%link%</code> %configs%')).toBeNull()
  })

  it('is refused in the server’s very words', () => {
    const [html, plain, texts] = ['TelegramHtml', 'PlainWording', 'BotTexts'].map((name) => `Modules/Telegram/Texts/${name}`) as [string, string, string]
    const refusals: [kind: BotTextKind, value: string, file: string, constant: string][] = [
      ['message', '', texts, 'EMPTY'],
      ['message', 'کمتر از < ۵', html, 'STRAY'],
      ['message', '<tg-emoji>👍</tg-emoji>', html, 'EMOJI_ID'],
      ['message', '<tg-emoji emoji-id="5">لایک</tg-emoji>', html, 'EMOJI_CONTENT'],
      ['message', '<tg-time>x</tg-time>', html, 'TIME_UNIX'],
      ['message', '<tg-time unix="1" format="x">x</tg-time>', html, 'TIME_FORMAT_REFUSED'],
      ['message', '<tg-time unix="1" format=D>x</tg-time>', html, 'TIME_FORMAT_BARE'],
      ['message', '<tg-time unix="1"> </tg-time>', html, 'TIME_CONTENT'],
      ['popup', '<b>ثبت شد</b>', plain, 'NO_TAGS'],
      ['popup', '<tg-emoji emoji-id="0">⭐</tg-emoji>', plain, 'FORM'],
      ['popup', '<tg-emoji emoji-id="5">لایک</tg-emoji>', html, 'EMOJI_CONTENT'],
      ['button', `انصراف ${STAR}`, plain, 'BUTTON_PLACE'],
      ['button', STAR, plain, 'BUTTON_WORDS'],
    ]
    for (const [kind, value, file, constant] of refusals) expect(wordingProblem({ kind, html: kind === 'message', variables: [] }, value), constant).toBe(phpText(file, constant))
    expect(telegramHtmlProblem('<p>')).toContain(phpText(html, 'ALLOWED'))
  })

  it('of a button is one line', () => {
    expect(wordingProblem({ kind: 'button', html: false, variables: [] }, 'الف\nب')).toContain('یک خط')
  })
})

describe('one emoji', () => {
  it('is a pictograph with its modifiers, a flag, a keycap or an emoji arrow — no text, sign or digit', () => {
    for (const emoji of ['👍', '👍🏽', '👨‍💻', '🇮🇷', '1️⃣', '⬅️', 'ℹ️', '⭐', '❤️']) expect(isEmoji(emoji), emoji).toBe(true)
    for (const text of ['', 'الف', '1', '+', '→', '👍 👍', '<', '&', 'a👍']) expect(isEmoji(text), text).toBe(false)
  })
})
