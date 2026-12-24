import { useCallback, type RefCallback } from 'react'
import { PHONE } from '@/lib/use-media-query'

/* Where the keyboard's focus goes when what held it leaves the page: never to the document, whose Tab starts over from the top. */

/** The fields a first focus may go to: ones the keyboard reaches (not a hidden input behind a custom control). */
const FIELDS = ['input:not([type="hidden"]):not([readonly])', 'textarea:not([readonly])', 'select', 'button[role="combobox"]'].map((field) => `${field}:not(:disabled):not([tabindex="-1"])`).join(', ')

/** The inputs that take no typing: focused, they bring up no keyboard. */
const UNTYPED = new Set(['checkbox', 'radio', 'button', 'submit', 'reset', 'range', 'color', 'file', 'image'])

/** Whether the focus went with what held it (a button or a form taken off the page): on nothing, or on what is gone. */
export function focusLost(): boolean {
  const active = document.activeElement
  return active === null || active === document.body || !active.isConnected
}

/** The first field in `within` that is in sight; undefined for none. */
export function firstField(within: ParentNode): HTMLElement | undefined {
  return [...within.querySelectorAll<HTMLElement>(FIELDS)].find((field) => field.closest('[hidden], [inert]') === null)
}

/** Whether the focus on `element` would bring up a phone's keyboard over half the screen: a field typed into. */
export function bringsKeyboard(element: HTMLElement): boolean {
  const typed = element instanceof HTMLTextAreaElement || element.isContentEditable || (element instanceof HTMLInputElement && !UNTYPED.has(element.type))
  return typed && window.matchMedia(PHONE).matches
}

/** Whether `element` can take the focus now: on the page, in sight, not disabled — nor its fieldset. */
function takesFocus(element: Element | null): element is HTMLElement {
  return element instanceof HTMLElement && element !== document.body && element.isConnected && !element.matches(':disabled') && element.closest('[hidden], [inert]') === null
}

/**
 * The `ref` of a notice with buttons that goes by itself — a change made elsewhere once it is chosen, a failed read once it
 * is read: gone with the focus in it, the focus returns to what had it as the notice came, else to its form's first field
 * (neither where a phone's keyboard would come up with it), else to the dialog or the page's main column it was in. A
 * screen that gave the focus a better place by then keeps it.
 */
export function useFocusReturn(): RefCallback<HTMLElement> {
  return useCallback((notice: HTMLElement | null) => {
    if (notice === null) return
    const before = document.activeElement
    const form = notice.closest('form')
    const dialog = notice.closest<HTMLElement>('dialog, [role="dialog"]')

    // React lets a ref go before it takes the element off the page: whether the focus was in it is still known here.
    return () => {
      if (!notice.contains(document.activeElement)) return
      queueMicrotask(() => {
        // An open dialog may have caught the focus itself.
        if (!focusLost() && document.activeElement !== dialog) return
        const field = [before, form?.isConnected ? firstField(form) : undefined].find((each) => each && takesFocus(each) && !bringsKeyboard(each))
        if (field instanceof HTMLElement) field.focus()
        else (dialog?.isConnected ? dialog : document.querySelector<HTMLElement>('main'))?.focus({ preventScroll: true })
      })
    }
  }, [])
}
