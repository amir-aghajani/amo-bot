import { useId, useMemo, useRef, useState, type ReactNode } from 'react'
import { Bold, Code, EyeOff, Italic, Link2, Quote, Sparkles, Strikethrough, TriangleAlert, Underline, type LucideIcon } from 'lucide-react'
import { flushSync } from 'react-dom'
import { PremiumEmojiPicker } from '@/components/bot-texts/premium-emoji-picker'
import { Field } from '@/components/field'
import { IconButton } from '@/components/icon-button'
import { Button } from '@/components/ui/button'
import { Textarea } from '@/components/ui/textarea'
import { premiumEmojiTag, telegramHtmlProblem, visibleLength } from '@/lib/bot-texts/wording-problem'
import { isolateMarkup } from '@/lib/direction'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/utils'

/** Telegram's formatting, as the toolbar wraps a selection in it. */
const FORMATS: { icon: LucideIcon; label: string; open: string; close: string }[] = [
  { icon: Bold, label: 'پررنگ', open: '<b>', close: '</b>' },
  { icon: Italic, label: 'کج', open: '<i>', close: '</i>' },
  { icon: Underline, label: 'زیرخط', open: '<u>', close: '</u>' },
  { icon: Strikethrough, label: 'خط‌خورده', open: '<s>', close: '</s>' },
  { icon: Code, label: 'کد (با یک لمس کپی می‌شود)', open: '<code>', close: '</code>' },
  { icon: EyeOff, label: 'مخفی (با لمس نمایان می‌شود)', open: '<tg-spoiler>', close: '</tg-spoiler>' },
  { icon: Quote, label: 'نقل‌قول', open: '<blockquote>', close: '</blockquote>' },
  { icon: Link2, label: 'لینک', open: '<a href="">', close: '</a>' },
]

/**
 * Write `open` and `close` around a field's selection — the selection, or the caret, stays between them —, or, with
 * `replace`, write `open` in its place, the caret after it: the toolbars of the bot texts' editor and of HtmlField.
 * `write` is drawn at once, so the caret is set in the text as it now is.
 */
export function wrapSelection(textarea: HTMLTextAreaElement | null, value: string, write: (value: string) => void, open: string, close = '', replace = false): void {
  const start = textarea?.selectionStart ?? value.length
  const end = textarea?.selectionEnd ?? value.length
  const selected = replace ? '' : value.slice(start, end)
  flushSync(() => write(value.slice(0, start) + open + selected + close + value.slice(end)))
  textarea?.focus()
  textarea?.setSelectionRange(start + open.length, start + open.length + selected.length)
}

interface WordingToolbarProps {
  /** Telegram's formatting too; without it (a popup's text) the premium emoji alone. */
  formatting?: boolean
  /** Write the two around the field's selection. */
  onWrap: (open: string, close: string) => void
  /** Write this in the selection's place: a premium emoji's tag. */
  onInsert: (text: string) => void
}

/** What is written into a wording by a press, over its field: Telegram's formatting, and the shop's premium emoji in a picker that opens under it. */
export function WordingToolbar({ formatting = true, onWrap, onInsert }: WordingToolbarProps) {
  const pickerId = useId()
  const [emojiOpen, setEmojiOpen] = useState(false)

  return (
    <>
      <div className="flex flex-wrap items-center gap-0.5 rounded-lg border border-border p-0.5" role="toolbar" aria-label={formatting ? 'قالب‌بندی' : 'ایموجی'}>
        {formatting &&
          FORMATS.map(({ icon: Icon, label, open, close }) => (
            <IconButton key={label} aria-label={label} title={label} className="size-7 max-md:size-11" onClick={() => onWrap(open, close)}>
              <Icon className="size-3.5" aria-hidden />
            </IconButton>
          ))}
        <Button
          variant={emojiOpen ? 'secondary' : 'ghost'}
          size="sm"
          icon={Sparkles}
          className="ms-auto h-7 gap-1.5 px-2 text-footnote max-md:h-11"
          aria-expanded={emojiOpen}
          aria-controls={emojiOpen ? pickerId : undefined}
          onClick={() => setEmojiOpen((open) => !open)}
        >
          ایموجی پرمیوم
        </Button>
      </div>
      {emojiOpen && (
        <div id={pickerId}>
          <PremiumEmojiPicker onPick={(emoji) => onInsert(premiumEmojiTag(emoji))} />
        </div>
      )}
    </>
  )
}

/** What a save would refuse in a wording, said under its field as it is typed; its tags kept whole and as typed in the Persian sentence (isolateMarkup). */
export function WordingWarning({ problem }: { problem: string }) {
  return (
    <p className="flex items-start gap-1.5 text-footnote text-warning">
      <TriangleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden />
      <span>
        <span className="sr-only">پیش از ذخیره: </span>
        {isolateMarkup(problem)}
      </span>
    </p>
  )
}

interface HtmlFieldProps {
  id: string
  label: ReactNode
  value: string
  onChange: (value: string) => void
  /** The most characters the customer may see (as Telegram counts them, the tags' markup costing nothing). */
  limit: number
  /** The server's refusal. */
  error?: string
  hint?: ReactNode
  optional?: boolean
  /** The fewest lines the field shows; it grows with its text. */
  rows?: number
  placeholder?: string
}

/**
 * A Telegram HTML text that is not a bot text — a tutorial's steps, a device's note, a picture's caption —, written as
 * the bot texts are: the formatting toolbar, the shop's premium emoji to insert, a count of what the customer sees
 * against its limit and a live warning of what Telegram would refuse (telegramHtmlProblem(), the server's own words).
 * Empty is allowed: it shows nothing.
 */
export function HtmlField({ id, label, value, onChange, limit, error, hint, optional, rows = 4, placeholder }: HtmlFieldProps) {
  const field = useRef<HTMLTextAreaElement>(null)
  const length = visibleLength(value.trim())
  const tooLong = length > limit
  const problem = useMemo(() => (value.trim() === '' ? null : telegramHtmlProblem(value.trim())), [value])

  /** Write `open` and `close` around the selection (or the caret), or with `replace` write `open` in its place. */
  const replaceSelection = (open: string, close = '', replace = false) => wrapSelection(field.current, value, onChange, open, close, replace)

  return (
    <Field id={id} label={label} optional={optional} error={error && isolateMarkup(error)} hint={hint}>
      {(control) => (
        <div className="grid gap-1.5">
          <WordingToolbar onWrap={replaceSelection} onInsert={(text) => replaceSelection(text, '', true)} />
          <Textarea
            {...control}
            ref={field}
            dir="rtl"
            value={value}
            placeholder={placeholder}
            onChange={(event) => onChange(event.target.value)}
            rows={Math.min(18, Math.max(rows, value.split('\n').length + 1))}
            // Fixed sizing, each line in the direction of its first letter: as the bot texts' editor (text-modal).
            className="field-sizing-fixed min-h-0 text-right leading-relaxed [unicode-bidi:plaintext]"
          />
          <p className={cn('text-end text-caption tabular', tooLong ? 'text-danger' : 'text-muted-foreground')}>
            {formatNumber(length)} از {formatNumber(limit)} کاراکتر، بدون تگ‌ها
          </p>
          {problem && !error && <WordingWarning problem={problem} />}
        </div>
      )}
    </Field>
  )
}
