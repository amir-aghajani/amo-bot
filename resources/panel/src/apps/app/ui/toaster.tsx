import { Toaster as Sonner, toast } from 'sonner'
import { result } from '@/apps/app/telegram/haptics'
import { copied, NOT_COPIED } from '@/lib/clipboard'

/* The app's toasts: short news at the top, clear of Telegram's header, in the app's colours, with the phone's touch. */

export function Toaster() {
  return (
    <Sonner
      position="top-center"
      dir="rtl"
      offset={{ top: 'calc(var(--app-top) + 0.5rem)' }}
      mobileOffset={{ top: 'calc(var(--app-top) + 0.5rem)' }}
      toastOptions={{
        style: {
          background: 'var(--app-section)',
          color: 'var(--app-text)',
          border: 'none',
          fontFamily: 'inherit',
          fontSize: '13px',
          lineHeight: '20px',
          fontWeight: 500,
          padding: '12px 16px',
          borderRadius: '16px',
          boxShadow: '0 1px 2px rgb(0 0 0 / 0.06), 0 12px 32px -12px rgb(0 0 0 / 0.28)',
        },
      }}
    />
  )
}

/** Good news, with the phone's success touch. */
export function told(message: string): void {
  result('success')
  toast.success(message)
}

/**
 * Copy text and say how it went, with the phone's touch: the panels' way (lib/clipboard) — the clipboard's API first;
 * where it is refused (web.telegram.org's frame has no clipboard permission, an older client has no API) the page's own
 * selection —; the customer is asked to copy by hand only when both fail.
 */
export async function copyText(text: string, done: string): Promise<void> {
  if (await copied(text)) {
    told(done)
    return
  }
  result('error')
  toast.error(NOT_COPIED)
}
