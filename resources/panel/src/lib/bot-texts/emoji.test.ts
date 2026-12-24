import { describe, expect, it } from 'vitest'
import type { CustomEmojiRow, PremiumTextsResponse } from '@/lib/api-types'
import { graphemes, iconPrefix, leadingEmoji, withButtonIcon, withLeadingEmoji, withoutButtonIcon } from '@/lib/bot-texts/button-icon'
import { drawnAsEmoji, emojiKey, emojiLookup, mapLabel, mapWording, untailed } from '@/lib/bot-texts/emoji-map'
import { fillSamples } from '@/lib/bot-texts/samples'
import { isEmoji, premiumEmojiTag } from '@/lib/bot-texts/wording-problem'
import { fixture, phpPattern } from '@/test/php'

/** The bot's own cases of these: tests/Feature/PremiumTextsTest.php, tests/Unit/Telegram/PlainWordingTest.php. */

const tag = (id: string, emoji: string) => premiumEmojiTag({ id, emoji })
const fire = { id: '7', emoji: '🔥' } as CustomEmojiRow

/** The contract the bot is held to as well (tests/Unit/Telegram/BotTextReadingTest.php): tests/Fixtures/bot-texts.json. */
const contract = fixture('bot-texts') as { emoji: { text: string; one: boolean; drawn: boolean | null; leading: string | null }[] }

describe('an emoji', () => {
  it('is told from words and signs, and at the start of a name, as the bot tells it', () => {
    for (const { text, one, drawn, leading } of contract.emoji) {
      expect([isEmoji(text), one ? drawnAsEmoji(text) : null, leadingEmoji(text)], JSON.stringify(text)).toEqual([one, drawn, leading])
    }
  })

  it('is drawn as one exactly where the bot takes it for drawn', () => {
    const drawn = phpPattern('Modules/Telegram/Emoji/EmojiMap', 'DRAWN')
    const apart: string[] = []
    for (let code = 0; code <= 0x1ffff; code++) {
      const char = String.fromCodePoint(code)
      if (drawnAsEmoji(char) !== drawn.test(char)) apart.push(code.toString(16))
    }
    expect(apart).toEqual([])
  })
})

describe('a text’s characters as a reader sees them', () => {
  it('keep an emoji whole with its modifiers and joiners, and end a flag where it ends', () => {
    expect([...graphemes('👨‍💻👍🏽1️⃣ا')]).toEqual(['👨‍💻', '👍🏽', '1️⃣', 'ا'])
    expect([...graphemes('🇮🇷🇩🇪')]).toEqual(['🇮🇷', '🇩🇪'])
    // As PCRE splits them, where the browser's segmenter keeps each pair as one.
    expect([...graphemes('🇮🇷\uFE0F')]).toEqual(['🇮🇷', '\uFE0F'])
    expect([...graphemes('\u0600👍')]).toEqual(['\u0600', '👍'])
  })
})

describe('a button’s icon', () => {
  it('goes before the label, in place of the icon or the plain emoji it started with', () => {
    expect(withButtonIcon('خرید', fire)).toBe(`${tag('7', '🔥')} خرید`)
    expect(withButtonIcon('🛒 خرید', fire)).toBe(`${tag('7', '🔥')} خرید`)
    expect(withButtonIcon(`${tag('5', '⭐')}  خرید`, fire)).toBe(`${tag('7', '🔥')} خرید`)
    // Run into the words, the emoji is theirs.
    expect(withButtonIcon('🛒خرید', fire)).toBe(`${tag('7', '🔥')} 🛒خرید`)
  })

  it('is told from the label, and taken off to its plain emoji', () => {
    expect(iconPrefix(`${tag('5', '⭐')}  خرید`)).toBe(`${tag('5', '⭐')}  `)
    expect(iconPrefix('⭐ خرید')).toBe('')
    expect(withoutButtonIcon(`${tag('5', '⭐')} خرید`)).toBe('⭐ خرید')
  })

  it('of a name is the emoji it starts with, whole', () => {
    expect([leadingEmoji('🇩🇪 آلمان'), leadingEmoji('آلمان 🇩🇪'), leadingEmoji('')]).toEqual(['🇩🇪', null, null])
    expect([withLeadingEmoji('🇩🇪 آلمان', '🌍'), withLeadingEmoji('آلمان', '🌍')]).toEqual(['🌍 آلمان', '🌍 آلمان'])
  })
})

describe('the shop’s mapped emoji', () => {
  const answer = (enabled: boolean) =>
    ({
      premium_texts: {
        enabled,
        items: [
          { emoji: '✅', emoji_id: '111' },
          { emoji: '❤️', emoji_id: '222' },
          { emoji: '⬅️', emoji_id: '333' },
          { emoji: '🌍', emoji_id: '444' },
        ],
      },
    }) as unknown as PremiumTextsResponse
  const map = emojiLookup(answer(true))

  it('are looked up while the map is on, a variation selector no difference', () => {
    expect([map.get(emojiKey('❤')), map.get(emojiKey('❤️')), map.get('🎁')]).toEqual(['222', '222', undefined])
    expect([emojiLookup(answer(false)).size, emojiLookup(undefined).size]).toEqual([0, 0])
  })

  it('are drawn premium in a message’s words, never inside code, a link or a premium emoji', () => {
    const kept = '<code>✅</code> و <a href="https://x.test">✅</a> و <tg-emoji emoji-id="999">✅</tg-emoji>'
    expect(mapWording(`ثبت شد ✅ و ${kept}`, 'message', map)).toBe(`ثبت شد ${tag('111', '✅')} و ${kept}`)
    expect(mapWording('<b>❤️</b>\u200C', 'message', map)).toBe(`<b>${tag('222', '❤️')}</b>\u200C`)
    expect(mapWording('✅\u200Cها', 'part', map)).toBe(`${tag('111', '✅')}\u200Cها`)
  })

  it('leave a popup, a button’s wording and HTML that Telegram would not take as they are', () => {
    for (const kind of ['popup', 'button'] as const) expect(mapWording('✅', kind, map)).toBe('✅')
    expect(mapWording('<b>✅', 'message', map)).toBe('<b>✅')
  })

  it('become a button’s icon, unless a name’s own premium emoji follows or no words do', () => {
    expect(mapLabel('⬅️ بازگشت', '⬅️ بازگشت', map)).toBe(`${tag('333', '⬅️')} بازگشت`)
    expect(mapLabel('🌍 %server%', '🌍 \u200F🇩🇪 آلمان', map)).toBe(`${tag('444', '🌍')} \u200F🇩🇪 آلمان`)
    for (const label of [`🌍 \u200F${tag('555', '🇩🇪')} آلمان`, `🌍 ${tag('555', '🇩🇪')} آلمان`, '🌍', '🌍 ']) expect(mapLabel('🌍 %server%', label, map), label).toBe(label)
  })

  it('list only what is drawn as an emoji, a half-space after one apart from it', () => {
    for (const emoji of ['✅', '❤️', '1️⃣', '🎁', '⭐']) expect(drawnAsEmoji(emoji), emoji).toBe(true)
    for (const sign of ['━', '★', '✓', '●', '№']) expect(drawnAsEmoji(sign), sign).toBe(false)
    expect([untailed('✅\u200C'), untailed('✅'), untailed('\u200C')]).toEqual([
      ['✅', '\u200C'],
      ['✅', ''],
      ['\u200C', ''],
    ])
  })
})

describe('a wording filled with its samples', () => {
  const samples = { name: { sample: 'A & <b>', html: false }, bot: { sample: '@my_shop_bot', html: false }, configs: { sample: '<code>x</code>', html: true } }

  it('escapes a plain value in HTML, not one the bot fills with tags, nor in a popup', () => {
    expect(fillSamples('%name% %configs%', samples, true)).toBe('A &amp; &lt;b&gt; <code>x</code>')
    expect(fillSamples('%name%', samples, false)).toBe('A & <b>')
  })

  it('sets a left-to-right mark before a handle that words come before on its line', () => {
    expect(fillSamples('ربات شما: %bot%', samples, true)).toBe('ربات شما: \u200E@my_shop_bot')
    expect(fillSamples('ربات شما: \u200E%bot%', samples, true)).toBe('ربات شما: \u200E@my_shop_bot')
    for (const template of ['%bot%', 'ربات\n🤖 %bot%', '<b>%bot%</b>']) expect(fillSamples(template, samples, true), template).not.toContain('\u200E')
  })

  it('leaves a name it has no variable of as typed, one every object answers too', () => {
    expect(fillSamples('%constructor% %nothing%', samples, true)).toBe('%constructor% %nothing%')
  })
})
