import type { BotTextVariable } from '@/lib/api-types'
import { VARIABLE } from '@/lib/bot-texts/wording-problem'

function escapeHtml(text: string): string {
  return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')
}

/** U+200E LEFT-TO-RIGHT MARK, invisible. */
const LRM = '\u{200E}'

/** A value that starts with a handle or a row's number («@my_shop_bot», «#12»). */
const LEFT_TO_RIGHT = /^(?:@|#[0-9۰-۹])/u

/** Whether the last line of `before` has a word in it — a letter outside markup (a tag, an entity, a variable). An emoji is no word. */
function wordsBefore(before: string): boolean {
  const line = before.slice(before.lastIndexOf('\n') + 1)
  return /\p{L}/u.test(line.replace(/<[^<>]*>|&#?\w+;|%[A-Za-z_][A-Za-z0-9_]*%/g, ''))
}

/**
 * The wording with each variable replaced by its sample in one pass, as the bot fills a real value: in a text Telegram
 * reads as HTML, a plain one escaped and one the bot fills with HTML (another text's wording, `html`) as it is; one that
 * starts with a handle or a row's number after a left-to-right mark where words come before it on its line, unless one
 * is there — right to left, «ربات شما: @my_shop_bot» would read «my_shop_bot@». A name the text has no variable of
 * stays as typed — `%constructor%` too, which every object would otherwise answer.
 */
export function fillSamples(template: string, samples: Record<string, Pick<BotTextVariable, 'sample' | 'html'>>, html: boolean): string {
  return template.replace(VARIABLE, (token, name: string, at: number) => {
    const variable = Object.hasOwn(samples, name) ? samples[name] : undefined
    if (variable === undefined) return token
    const value = html && !variable.html ? escapeHtml(variable.sample) : variable.sample
    const before = template.slice(0, at)
    return LEFT_TO_RIGHT.test(value) && !before.endsWith(LRM) && wordsBefore(before) ? LRM + value : value
  })
}
