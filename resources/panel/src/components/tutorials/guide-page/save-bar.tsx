import type { ReactNode } from 'react'
import { cn } from '@/lib/utils'

/**
 * The guide form's foot — what holds its save, then its FormActions —: while there is something to save, or to say, it
 * sticks to the screen's foot — as a list's SelectionBar does, under the dialogs and menus — so the save and its reasons
 * stay in sight on a long page; otherwise it rests at the form's end. On a phone it spans the screen, clear of the home
 * bar. It sticks inside the form alone: past it, by the media, it scrolls away with the form, and at the form's end it
 * takes its own place — no field under it.
 */
export function SaveBar({ floating, children }: { floating: boolean; children: ReactNode }) {
  return (
    <div
      role="group"
      aria-label="ذخیره آموزش"
      className={cn(
        // The buttons' row brings its own top space; a line above it (a notice, the form's failure) takes the same.
        'z-10 grid gap-2 rounded-xl border border-border bg-popover px-4 pt-1 pb-3 shadow-card [&>:first-child:not(:last-child)]:mt-2',
        floating && 'sticky bottom-4 shadow-popover max-md:bottom-0 max-md:-mx-4 max-md:rounded-none max-md:border-x-0 max-md:border-b-0 max-md:pb-[max(0.75rem,env(safe-area-inset-bottom))]',
      )}
    >
      {children}
    </div>
  )
}
