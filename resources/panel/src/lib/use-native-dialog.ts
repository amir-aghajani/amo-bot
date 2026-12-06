import { useEffect, useRef, type DialogHTMLAttributes, type RefObject } from 'react'
import { PHONE } from '@/lib/use-media-query'

/** The fields a dialog's initial focus may go to: ones the keyboard reaches (not a hidden input behind a custom control). */
const FIELDS = ['input:not([type="hidden"]):not([readonly])', 'textarea:not([readonly])', 'select', 'button[role="combobox"]'].map((field) => `${field}:not(:disabled):not([tabindex="-1"])`).join(', ')

/** The inputs that take no typing: focused, they bring up no keyboard. */
const UNTYPED = new Set(['checkbox', 'radio', 'button', 'submit', 'reset', 'range', 'color', 'file', 'image'])

/** Whether the focus on `element` brings up a phone's keyboard: a field typed into. */
function typedInto(element: HTMLElement): boolean {
  if (element instanceof HTMLTextAreaElement || element.isContentEditable) return true
  return element instanceof HTMLInputElement && !UNTYPED.has(element.type)
}

interface NativeDialogOptions {
  /** Typing is the dialog's whole point (a text to write): its first field takes the focus on a phone too, keyboard and all. */
  typing?: boolean
}

/**
 * Drives a native <dialog> (a Modal, the phone's drawer) from React state:
 * - showModal()/close() follow `open`, so the browser provides the focus trap, Escape and the top layer;
 * - the initial focus goes to a `[data-autofocus]` control, else the first field, else the browser's choice — but on a
 *   phone, where a field's focus brings up the keyboard over half the sheet, to the dialog itself instead of a field
 *   typed into (unless `typing`): it is read out by its name, and the admin sees the whole sheet before choosing;
 * - the page behind stops scrolling meanwhile, without shifting sideways as its scrollbar goes;
 * - closed, the focus returns to what had it when the dialog opened (for a menu item, the menu's trigger).
 * The handlers it returns turn Escape and a backdrop click into `onDismiss`, leaving the state to React. The dialog
 * takes the focus itself with a `tabIndex` of -1 (Modal's).
 */
export function useNativeDialog(
  ref: RefObject<HTMLDialogElement | null>,
  open: boolean,
  onDismiss: () => void,
  { typing = false }: NativeDialogOptions = {},
): Pick<DialogHTMLAttributes<HTMLDialogElement>, 'onCancel' | 'onClose' | 'onPointerDown' | 'onClick'> {
  const opener = useRef<Element | null>(null)
  // A press that started on the backdrop: a click whose press started elsewhere is no dismissal.
  const backdropPress = useRef(false)

  useEffect(() => {
    const dialog = ref.current
    if (!dialog) return
    if (open && !dialog.open) {
      opener.current = openerOf(document.activeElement)
      dialog.showModal()
      const first = dialog.querySelector<HTMLElement>('[data-autofocus]') ?? [...dialog.querySelectorAll<HTMLElement>(FIELDS)].find((field) => field.closest('[hidden]') === null)
      const keyboard = first !== undefined && !typing && typedInto(first) && window.matchMedia(PHONE).matches
      ;(keyboard ? dialog : first)?.focus()
    } else if (!open && dialog.open) {
      dialog.close()
      const back = opener.current
      opener.current = null
      // What cannot take the focus back — gone meanwhile (a selection bar that emptied), disabled or hidden since (the
      // phone's menu button, the phone turned on its side) — or nothing at all, a dialog the page opened itself (a link
      // to a row), would drop it on the document: the main column takes it instead.
      if (back instanceof HTMLElement && back !== document.body) back.focus()
      if (back === null || back === document.body || document.activeElement !== back) document.getElementById('main')?.focus()
    }
  }, [ref, open, typing])

  useEffect(() => {
    if (!open) return
    const root = document.documentElement
    const previous = { overflow: root.style.overflow, gutter: root.style.scrollbarGutter }
    // The page's scrollbar keeps its room while it is gone, so nothing behind the dialog moves sideways.
    if (window.innerWidth > root.clientWidth) root.style.scrollbarGutter = 'stable'
    root.style.overflow = 'hidden'
    return () => {
      root.style.overflow = previous.overflow
      root.style.scrollbarGutter = previous.gutter
    }
  }, [open])

  return {
    onCancel: (event) => {
      // A dialog opened inside this one (a confirm over an editor) has its own Escape: React hands that dialog's cancel
      // on to this one's handler too, which would dismiss both.
      if (event.target !== event.currentTarget) return
      // Escape: the browser would close the dialog itself; React stays in charge of the state. A second Escape in a
      // row it does not let refuse: `onClose` asks then, once.
      event.preventDefault()
      if (event.cancelable) onDismiss()
    },
    onClose: () => {
      // The browser closed it all the same (a second Escape in a row cannot be refused): it opens again, and the
      // dismissal goes the usual way — so the dialog is open exactly while React says so.
      const dialog = ref.current
      if (open && dialog && !dialog.open) {
        dialog.showModal()
        onDismiss()
      }
    },
    onPointerDown: (event) => {
      backdropPress.current = event.target === event.currentTarget
    },
    onClick: (event) => {
      // The click's target is the dialog itself on its backdrop — but also when a press on a control ends on a
      // floating layer portalled into the dialog (their common ancestor): only a press that began there dismisses.
      if (backdropPress.current && event.target === event.currentTarget) onDismiss()
      backdropPress.current = false
    },
  }
}

/** Where the focus goes back to: the element that had it — or, for a menu's item (or the menu), the menu's trigger. */
function openerOf(element: Element | null): Element | null {
  const menu = element?.closest('[role="menu"][aria-labelledby]')
  return (menu && document.getElementById(menu.getAttribute('aria-labelledby') ?? '')) || element
}
