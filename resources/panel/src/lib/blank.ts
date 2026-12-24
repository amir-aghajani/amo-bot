/**
 * What draws nothing (Text::INVISIBLE): a space of any kind, a line break or other control, a zero-width or other format
 * character, and the letters and marks made to look empty — the Hangul fillers, the blank Braille pattern, the combining
 * grapheme joiner, the Khmer inherent vowels.
 */
const INVISIBLE = /[\p{Z}\p{Cc}\p{Cf}\u{034F}\u{115F}\u{1160}\u{17B4}\u{17B5}\u{2800}\u{3164}\u{FFA0}]+/gu

/** Whether a text is empty of anything visible, which the server refuses as empty where a name or words are asked (Text::blank()). */
export function blank(text: string): boolean {
  return text.replace(INVISIBLE, '') === ''
}
