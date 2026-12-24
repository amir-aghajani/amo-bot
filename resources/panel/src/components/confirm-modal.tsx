import { useId, useState, type ReactNode } from 'react'
import type { LucideIcon } from 'lucide-react'
import { FormError } from '@/components/form-footer'
import { Modal, useHoldOpen } from '@/components/modal'
import { NoteInput } from '@/components/note-input'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import { messageOf } from '@/lib/failure'
import { usePressHold } from '@/lib/use-press-hold'

/** A decision's note — what the customer reads beside it (a rejection's reason, why an agency ended), or a ledger line. */
export interface NoteSpec {
  label: string
  placeholder: string
  /** What the server takes of it, when that is not a decision's note's: a refund's, which its wallet line carries (LEDGER_NOTE_MAX). */
  max?: number
}

interface ConfirmModalProps {
  open: boolean
  onClose: () => void
  title: string
  description?: ReactNode
  /** Extra explanation under the description (consequences, what stays). */
  children?: ReactNode
  confirmLabel?: string
  /** The cancel button's label (the default: «انصراف»). */
  cancelLabel?: string
  /** Red button for things that delete or discard. */
  destructive?: boolean
  /** True while the request runs: buttons lock and the dialog cannot be dismissed. */
  pending?: boolean
  /** The decision takes a note; it may stay empty. */
  note?: NoteSpec
  /** What the decision failed with (a note too long, decided meanwhile): said above the buttons, a 429's wait counting down. */
  failure?: unknown
  /** The screen's own words of it, in place of the failure's. */
  error?: string | null
  onConfirm: (note: string) => void
}

/** "Are you sure?" — cancel gets the initial focus so Enter never confirms by accident. */
export function ConfirmModal({
  open,
  onClose,
  title,
  description,
  children,
  confirmLabel = 'تایید',
  cancelLabel,
  destructive = false,
  pending = false,
  note,
  failure,
  error,
  onConfirm,
}: ConfirmModalProps) {
  const [text, setText] = useState('')
  // Every opening starts with an empty note (state adjusted during render, React's way to follow a prop).
  const [wasOpen, setWasOpen] = useState(open)
  if (wasOpen !== open) {
    setWasOpen(open)
    if (open) setText('')
  }

  return (
    <Modal open={open} onClose={onClose} size="sm" title={title} description={description}>
      <div className="grid gap-5">
        {children !== undefined && (typeof children === 'string' ? <p className="text-body text-muted-foreground">{children}</p> : children)}
        {note && <NoteField note={note} value={text} onChange={setText} />}
        <FormError message={error ?? (failure ? messageOf(failure, 'note', 'status') : null)} failure={failure} />
        <ConfirmActions confirmLabel={confirmLabel} cancelLabel={cancelLabel} destructive={destructive} busy={pending} onCancel={onClose} onConfirm={() => onConfirm(text.trim())} />
      </div>
    </Modal>
  )
}

/** A decision's note field: held to what the server takes, with how much of it is used (NoteInput). */
export function NoteField({ note, value, onChange, autoFocus = false }: { note: NoteSpec; value: string; onChange: (value: string) => void; autoFocus?: boolean }) {
  const id = useId()

  return (
    <div className="grid gap-1.5">
      <Label htmlFor={id}>{note.label}</Label>
      <NoteInput id={id} rows={2} max={note.max} value={value} onChange={(event) => onChange(event.target.value)} placeholder={note.placeholder} autoFocus={autoFocus} />
    </div>
  )
}

interface ConfirmActionsProps {
  confirmLabel: string
  cancelLabel?: string
  /** The confirm's icon (an operation's own). */
  icon?: LucideIcon
  destructive?: boolean
  busy?: boolean
  /** Another way out of the same strip runs (an operation's alternative): both buttons wait, neither spins. */
  waiting?: boolean
  /** The confirm alone waits, taking no press, while back stays free: what it would send is still being read (a refund's quote). */
  held?: boolean
  /** The buttons of an inline strip are a size down. */
  size?: 'sm' | 'default'
  /** Inline (a strip that takes the place of the button pressed), cancel takes the focus as it appears; in a dialog, the dialog gives it. */
  focusCancel?: boolean
  onCancel: () => void
  onConfirm: () => void
}

/**
 * The second look's row — cancel, then the confirm (red when it takes something away) — of every "are you sure" in the
 * panels. A confirm whose press starts a write is held from that press until the write settles (usePressHold), so a
 * double click sends it once; while the decision runs, the dialog it is in waits for it.
 */
export function ConfirmActions({
  confirmLabel,
  cancelLabel = 'انصراف',
  icon,
  destructive = false,
  busy = false,
  waiting = false,
  held = false,
  size = 'default',
  focusCancel = false,
  onCancel,
  onConfirm,
}: ConfirmActionsProps) {
  const pressed = usePressHold()
  const running = busy || pressed.held
  useHoldOpen(running || waiting)

  // A finger's 44px on a phone, either size.
  return (
    <div className="flex flex-wrap items-center justify-end gap-2">
      <Button variant="secondary" size={size} onClick={onCancel} disabled={running || waiting} data-autofocus autoFocus={focusCancel} className="max-md:h-11">
        {cancelLabel}
      </Button>
      <Button
        variant={destructive ? 'destructive' : 'default'}
        size={size}
        icon={icon}
        busy={running}
        aria-disabled={waiting || held || undefined}
        onClick={() => pressed.press(onConfirm)}
        className="max-md:h-11"
      >
        {confirmLabel}
      </Button>
    </div>
  )
}
