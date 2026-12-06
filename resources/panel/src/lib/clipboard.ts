import { toast } from 'sonner'

/** What to say when neither way copied. */
export const NOT_COPIED = 'کپی انجام نشد؛ آن را دستی انتخاب کنید.'

/**
 * Copy text to the clipboard and say how it went: `done` on success, a hint to select it by hand otherwise. Without the
 * clipboard API (a shop served over plain http is no secure context), or when it refuses, the text is copied as a
 * selection instead (copyBySelection()).
 */
export async function copyText(text: string, done: string): Promise<void> {
  if (await copied(text)) toast.success(done)
  else toast.error(NOT_COPIED)
}

/**
 * Copy text to the clipboard as copyText() does, saying nothing: whether it was copied — by the clipboard API where
 * there is one, else (or refused) by a selection. For a caller that says it its own way (the mini app, with the phone's
 * touch).
 */
export async function copied(text: string): Promise<boolean> {
  const clipboard = navigator.clipboard as Clipboard | undefined
  // No API: copied at once, while the press still counts as the user's (nothing awaited before it).
  if (clipboard === undefined) return copyBySelection(text)
  try {
    await clipboard.writeText(text)
    return true
  } catch {
    return copyBySelection(text)
  }
}

/**
 * The old way: the text in a hidden field, selected and copied by `execCommand('copy')`, the field taken away and the
 * focus put back. The field goes inside the dialog on top while one is open (copyHost()): anywhere else the dialog's
 * focus trap keeps it from being selected.
 */
function copyBySelection(text: string): boolean {
  const focused = document.activeElement instanceof HTMLElement ? document.activeElement : null
  const field = document.createElement('textarea')
  field.value = text
  // Read-only: a phone opens no keyboard for it (12pt: iOS does not zoom in on it); fixed and see-through: the page
  // neither scrolls nor shows it.
  field.readOnly = true
  field.style.cssText = 'position: fixed; top: 0; left: 0; width: 1px; height: 1px; font-size: 12pt; opacity: 0; pointer-events: none;'
  copyHost(focused).append(field)
  try {
    field.focus({ preventScroll: true })
    field.select()
    field.setSelectionRange(0, text.length)
    return document.execCommand('copy')
  } catch {
    return false
  } finally {
    field.remove()
    focused?.focus({ preventScroll: true })
  }
}

/**
 * Where the hidden field goes: the dialog the focus is in (only the topmost modal dialog can hold it); else, the focus on
 * the page (Safari does not focus a pressed button), the last modal dialog open — a dialog opened over another comes
 * after it —; else the page's body.
 */
function copyHost(focused: Element | null): HTMLElement {
  const own = focused?.closest('dialog')
  if (own) return own
  let open: NodeListOf<HTMLDialogElement>
  try {
    open = document.querySelectorAll('dialog:modal')
  } catch {
    // A browser that does not know `:modal` yet: the dialogs open at all.
    open = document.querySelectorAll('dialog[open]')
  }
  return open[open.length - 1] ?? document.body
}
