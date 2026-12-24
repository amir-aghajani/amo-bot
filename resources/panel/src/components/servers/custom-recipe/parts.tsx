import { useId, useState, type ComponentProps, type ReactNode } from 'react'
import { ChevronDown, CircleAlert, Info } from 'lucide-react'
import { FOLD } from '@/components/form-footer'
import { Input } from '@/components/ui/input'
import type { ApiError } from '@/lib/api'
import type { Hint } from '@/lib/custom-panel/check'
import { isolate } from '@/lib/direction'
import { messageOf } from '@/lib/failure'
import { formatNumber, wholeNumberOf } from '@/lib/format'
import { cn, sameData } from '@/lib/utils'

/*
 * The small pieces every part of the recipe editor is drawn with: Latin code-like inputs, values typed as text and
 * kept parsed, the hints beside a part, and a card that folds.
 */

/**
 * How code-like text is drawn — an input, a JSON text, an answer's tree, a request shown: digits of one width, in the
 * page's one face (index.css drops every other, a monospace one too). A monospace face, should the panels get one,
 * goes here.
 */
export const CODE_FACE = 'tabular'

/** A code-like value (a path, a header, a template): Latin, left to right, no spelling or filling in. */
export function CodeInput({ className, ...props }: ComponentProps<typeof Input>) {
  return <Input dir="ltr" autoComplete="off" autoCapitalize="off" spellCheck={false} className={cn(CODE_FACE, 'text-start text-footnote', className)} {...props} />
}

/** A refusal of a run or a try in words: a 422's every field message, one a line; anything else as the panels word failures. */
export function refusalWords(failure: ApiError): string {
  return failure.status === 422 && Object.keys(failure.errors).length > 0 ? Object.values(failure.errors).flat().join('\n') : messageOf(failure)
}

interface ParsedInputProps<T> extends Omit<ComponentProps<typeof Input>, 'value' | 'onChange'> {
  value: T
  /** The value as typed text. */
  format: (value: T) => string
  /** The typed text as a value; undefined while it is none (a number half typed). */
  parse: (text: string) => T | undefined
  onChange: (value: T) => void
}

/**
 * A value typed as text and kept parsed (a number, a list of statuses): what is typed stays as typed while it reads as a
 * value — which goes to the recipe at once —, and comes back to the value's own text when the field is left.
 */
export function ParsedInput<T>({ value, format, parse, onChange, onBlur, ...props }: ParsedInputProps<T>) {
  const [text, setText] = useState(() => format(value))
  const [shown, setShown] = useState(value)
  // Changed elsewhere (an import, a revert): the field shows the new value.
  if (!sameData(shown, value)) {
    setShown(value)
    setText(format(value))
  }

  return (
    <CodeInput
      {...props}
      value={text}
      onChange={(event) => {
        setText(event.target.value)
        const parsed = parse(event.target.value)
        if (parsed === undefined) return
        setShown(parsed)
        onChange(parsed)
      }}
      onBlur={(event) => {
        setText(format(value))
        onBlur?.(event)
      }}
    />
  )
}

interface WholeInputProps extends Omit<ParsedInputProps<number | undefined>, 'format' | 'parse' | 'onChange'> {
  onChange: (value: number) => void
}

/** A whole number as the panels read one typed (wholeNumberOf); blank or half typed keeps the last one, none while none was. */
export function WholeInput({ value, onChange, ...props }: WholeInputProps) {
  return (
    <ParsedInput
      {...props}
      inputMode="numeric"
      value={value}
      format={(number) => (number === undefined ? '' : String(number))}
      parse={(text) => wholeNumberOf(text) ?? undefined}
      onChange={(number) => {
        if (number !== undefined) onChange(number)
      }}
    />
  )
}

/** A quoted value or a placeholder in a sentence: isolated, or right to left `{{token}}` reads `}}token{{`. */
const CODE_RUN = /"[^"]*"|\{\{[^{}]*\}\}/g

/** Every quoted value and placeholder of a Persian sentence isolated, so each reads as typed. */
function isolateCode(text: string): string {
  return text.replace(CODE_RUN, (run) => isolate(run))
}

/**
 * The hints at a part, under it: a fault in the warning's ink — never marked invalid, which is the server's refusal's
 * mark —, a note in secondary ink.
 */
export function Hints({ hints, className }: { hints: readonly Hint[]; className?: string }) {
  if (hints.length === 0) return null
  return (
    <ul className={cn('grid gap-1 text-footnote leading-relaxed', className)}>
      {hints.map((hint, index) => (
        // By its place: two rows of one name say the same of themselves.
        <li key={index} className={cn('flex items-start gap-1.5', hint.note ? 'text-muted-foreground' : 'text-warning')}>
          {hint.note ? <Info className="mt-[3px] size-3.5 shrink-0" aria-hidden /> : <CircleAlert className="mt-[3px] size-3.5 shrink-0" aria-hidden />}
          <span className="min-w-0 wrap-anywhere">{isolateCode(hint.message)}</span>
        </li>
      ))}
    </ul>
  )
}

/** A block of code-like text: left to right, kept as written, scrolled within its height rather than stretching the page. */
export function CodeBlock({ label, children }: { label: string; children: string }) {
  return (
    <div className="grid gap-1">
      <span className="text-caption text-muted-foreground">{label}</span>
      <pre dir="ltr" className={cn(CODE_FACE, 'max-h-64 overflow-auto rounded-lg border border-border bg-fill/40 px-3 py-2 text-start text-caption leading-relaxed break-all whitespace-pre-wrap')}>
        {children}
      </pre>
    </div>
  )
}

/** A section's opening line: what it sets, in a sentence or two. */
export function SectionIntro({ children }: { children: ReactNode }) {
  return <p className="text-footnote leading-relaxed text-muted-foreground">{children}</p>
}

interface FoldCardProps {
  /** What the closed card says of itself (a request's method and path). */
  title: ReactNode
  /** Beside the title: a count of faults, a mark. */
  aside?: ReactNode
  /** At the end of the head, outside its toggle (a remove button). */
  action?: ReactNode
  open: boolean
  onOpenChange: (open: boolean) => void
  children: ReactNode
}

/**
 * A framed part that folds (a request's card): a head that toggles it, the rest hidden while folded — kept in the page,
 * as a Disclosure's is, so a field the form marks invalid in it opens it (`FOLD`).
 */
export function FoldCard({ title, aside, action, open, onOpenChange, children }: FoldCardProps) {
  const id = useId()

  return (
    <div className="grid rounded-xl border border-border">
      <div className="flex min-w-0 items-center gap-1 pe-1">
        <button
          type="button"
          aria-expanded={open}
          aria-controls={id}
          onClick={() => onOpenChange(!open)}
          className="flex min-h-11 min-w-0 flex-1 items-center gap-2 rounded-xl px-3 py-2 text-start outline-none focus-visible:focus-ring"
        >
          <ChevronDown className={cn('size-4 shrink-0 text-muted-foreground transition-transform duration-150', open && 'rotate-180')} aria-hidden />
          <span className="grid min-w-0 flex-1 gap-0.5">{title}</span>
          {aside}
        </button>
        {action}
      </div>
      <div id={id} hidden={!open} {...{ [FOLD]: '' }} className="grid gap-4 border-t border-border p-3 sm:p-4">
        {children}
      </div>
    </div>
  )
}

/** A count of faults beside a section's or a card's name; nothing while there are none. */
export function FaultCount({ count, label }: { count: number; label: string }) {
  if (count === 0) return null
  return (
    <span className="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-warning-soft px-1.5 text-caption font-medium text-warning tabular">
      <span aria-hidden>{formatNumber(count)}</span>
      <span className="sr-only">{label}</span>
    </span>
  )
}
