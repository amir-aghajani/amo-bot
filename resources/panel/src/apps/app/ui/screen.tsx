import type { ReactNode } from 'react'
import { useNavigate } from 'react-router'
import { hasBehind } from '@/apps/app/lib/back'
import { useBackButton } from '@/apps/app/telegram/buttons'
import { cn } from '@/lib/utils'

/*
 * A screen of the app: its title and what it holds, clear of Telegram's header and controls over a full-screen app and
 * of the phone's edges. A screen below a tab (`back`) gets Telegram's back button, which goes back where the customer
 * came from (`back` true), or to the address it names.
 */

interface ScreenProps {
  title?: ReactNode
  /** A line under the title. */
  subtitle?: ReactNode
  /**
   * Where the back button leads: true — back where they came from, home for an app opened right on this screen
   * (lib/back's backTo() names another); an address — there; absent — a tab's own screen.
   */
  back?: true | string
  /** Beside the title: a button or two. */
  actions?: ReactNode
  /**
   * Room left under the content for the tab bar (a tab's screen). A screen with a bottom action (MainAction) needs none
   * for it: the action is Telegram's main button, drawn below the page.
   */
  bottom?: 'tabs' | 'none'
  className?: string
  children: ReactNode
}

export function Screen({ title, subtitle, back, actions, bottom = 'none', className, children }: ScreenProps) {
  const navigate = useNavigate()
  // An address takes this screen's place: from there, back must not lead here again.
  useBackButton(back === undefined ? null : () => (back === true && hasBehind() ? navigate(-1) : navigate(back === true ? '/' : back, { replace: true })))

  return (
    // Where the focus goes when what held it leaves the screen (lib/focus).
    <main
      tabIndex={-1}
      className={cn(
        'animate-fade mx-auto flex min-h-[var(--tg-viewport-height,100vh)] w-full max-w-xl flex-col gap-5 px-4 pt-[calc(var(--app-top)+1rem)] outline-none',
        bottom === 'tabs' ? 'pb-[calc(var(--app-bottom)+5.5rem)]' : 'pb-[calc(var(--app-bottom)+1.5rem)]',
        className,
      )}
    >
      {(title !== undefined || actions !== undefined) && (
        <header className="flex min-h-10 items-center gap-3 px-1">
          <div className="flex min-w-0 flex-1 flex-col gap-1">
            {title !== undefined && <h1 className="truncate text-title font-extrabold">{title}</h1>}
            {subtitle !== undefined && <p className="text-hint text-footnote">{subtitle}</p>}
          </div>
          {actions}
        </header>
      )}
      {children}
    </main>
  )
}
