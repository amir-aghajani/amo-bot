import { createContext, use, useId, type InputHTMLAttributes, type ReactNode, type TextareaHTMLAttributes } from 'react'
import { Copy } from 'lucide-react'
import { selection, tap } from '@/apps/app/telegram/haptics'
import { reveal } from '@/apps/app/ui/reveal'
import { copyText } from '@/apps/app/ui/toaster'
import { cn } from '@/lib/utils'

/*
 * What a customer types and picks: a labelled field with its hint and its refusal under it, a text box, a box of a few
 * lines, segments to choose one of, chips, and a value with its copy button.
 */

/** The id of the line under a field (its hint or its refusal), for the box in it to be described by. */
const NoteId = createContext<string | undefined>(undefined)

/** Why the shop — or the screen — refuses what is above it, scrolled to as it appears. */
export function FieldError({ id, className, children }: { id?: string; className?: string; children: ReactNode }) {
  return (
    <p ref={reveal} id={id} className={cn('px-4 text-caption text-danger', className)} role="alert">
      {children}
    </p>
  )
}

interface FieldProps {
  label?: ReactNode
  hint?: ReactNode
  /** The API's refusal of it (its field's first message). */
  error?: string
  children: (id: string) => ReactNode
}

/** A field: its label, the control (given its id), and its hint or its refusal under it, which describes the control. */
export function Field({ label, hint, error, children }: FieldProps) {
  const id = useId()
  const noteId = `${id}-note`

  return (
    <div className="flex flex-col gap-2">
      {label !== undefined && (
        <label htmlFor={id} className="text-section-header px-4 text-footnote font-semibold">
          {label}
        </label>
      )}
      <NoteId value={error !== undefined || hint !== undefined ? noteId : undefined}>{children(id)}</NoteId>
      {error !== undefined ? (
        <FieldError id={noteId}>{error}</FieldError>
      ) : (
        hint !== undefined && (
          <p id={noteId} className="text-hint px-4 text-caption">
            {hint}
          </p>
        )
      )}
    </div>
  )
}

/**
 * The size of what is typed: the body's 15px — 16px, on the same 24px line, where it is typed by touch: an iPhone zooms
 * the page in on a field of smaller text as it takes focus, and leaves it so.
 */
export const TYPED_TEXT = 'text-body pointer-coarse:text-base'

const BOX = 'w-full rounded-control bg-section px-4 text-text shadow-card outline-none transition-shadow placeholder:text-hint/70 focus:ring-2 focus:ring-accent'

/** A line to type; `ltr` for what reads left to right (a link, an email, a number). */
export function TextInput({ className, ltr = false, invalid = false, ...rest }: InputHTMLAttributes<HTMLInputElement> & { ltr?: boolean; invalid?: boolean }) {
  return (
    <input className={cn(BOX, TYPED_TEXT, 'h-12', ltr && 'ltr text-left', invalid && 'ring-2 ring-danger', className)} aria-invalid={invalid || undefined} aria-describedby={use(NoteId)} {...rest} />
  )
}

/**
 * A line to type an amount in, its unit after it in the same box — side by side, so a long unit («هزار تومان», up to 16
 * letters) never covers what is typed; cut short past half the box. The box rings as the line takes focus. A Latin unit
 * reads after its number left to right, as a price shows it.
 */
export function AmountInput({ unit, ltr = false, invalid = false, className, ...rest }: InputHTMLAttributes<HTMLInputElement> & { unit: string; ltr?: boolean; invalid?: boolean }) {
  return (
    <div
      className={cn(
        'rounded-control bg-section focus-within:ring-accent flex h-12 w-full items-center gap-2 px-4 shadow-card transition-shadow focus-within:ring-2',
        ltr && 'ltr',
        invalid && 'ring-2 ring-danger',
        className,
      )}
    >
      <input
        className={cn('text-text placeholder:text-hint/70 h-full min-w-0 flex-1 bg-transparent outline-none', TYPED_TEXT)}
        aria-invalid={invalid || undefined}
        aria-describedby={use(NoteId)}
        {...rest}
      />
      {unit !== '' && <bdi className="text-hint max-w-[50%] shrink-0 truncate text-footnote">{unit}</bdi>}
    </div>
  )
}

/** A few lines to type. */
export function TextArea({ className, invalid = false, ...rest }: TextareaHTMLAttributes<HTMLTextAreaElement> & { invalid?: boolean }) {
  return (
    <textarea className={cn(BOX, TYPED_TEXT, 'min-h-28 resize-none py-3', invalid && 'ring-2 ring-danger', className)} aria-invalid={invalid || undefined} aria-describedby={use(NoteId)} {...rest} />
  )
}

interface SegmentedProps<T extends string> {
  /** What is chosen between, for a screen reader. */
  label: string
  value: T
  options: readonly { value: T; label: ReactNode }[]
  onChange: (value: T) => void
  className?: string
}

/**
 * One of a few, side by side (iOS's segmented control); each tapped over the control's whole height. A single choice:
 * a radio group to a screen reader, its choice checked.
 */
export function Segmented<T extends string>({ label, value, options, onChange, className }: SegmentedProps<T>) {
  return (
    <div className={cn('flex h-11 rounded-xl bg-fill p-1', className)} role="radiogroup" aria-label={label}>
      {options.map((option) => (
        <button
          key={option.value}
          type="button"
          role="radio"
          aria-checked={option.value === value}
          onClick={() => {
            if (option.value !== value) selection()
            onChange(option.value)
          }}
          className={cn(
            'tap-target relative h-9 flex-1 rounded-[9px] px-2 text-footnote leading-none font-semibold transition-[background-color,color,box-shadow]',
            option.value === value ? 'bg-section text-text shadow-[0_1px_3px_rgb(0_0_0/0.12)]' : 'text-hint',
          )}
        >
          {option.label}
        </button>
      ))}
    </div>
  )
}

/** A pill to pick among many (a category, an amount): 36px drawn, 44px to tap. */
export function Chip({ active, onClick, children }: { active: boolean; onClick: () => void; children: ReactNode }) {
  return (
    <button
      type="button"
      aria-pressed={active}
      onClick={() => {
        selection()
        onClick()
      }}
      className={cn(
        'press tap-target relative inline-flex h-9 shrink-0 items-center rounded-full px-4 text-footnote leading-none font-semibold whitespace-nowrap transition-colors',
        active ? 'bg-accent text-on-accent' : 'bg-section text-text shadow-card',
      )}
    >
      {children}
    </button>
  )
}

/** A value to copy (a link, a card number, an amount): shown as it reads, copied as given. */
export function CopyValue({ label, value, shown, done = 'کپی شد' }: { label?: ReactNode; value: string; shown?: ReactNode; done?: string }) {
  return (
    <button
      type="button"
      onClick={() => {
        tap()
        void copyText(value, done)
      }}
      className="press rounded-control flex min-h-14 w-full items-center gap-3 bg-fill px-4 py-2.5 text-start"
    >
      <span className="flex min-w-0 flex-1 flex-col gap-0.5">
        {label !== undefined && <span className="text-hint text-caption">{label}</span>}
        <span className="ltr truncate text-left text-body font-medium">{shown ?? value}</span>
      </span>
      <span className="text-accent-text grid size-9 shrink-0 place-items-center rounded-[10px] bg-[color-mix(in_srgb,var(--app-accent-text)_12%,transparent)]">
        <Copy className="size-4.5" />
      </span>
    </button>
  )
}
