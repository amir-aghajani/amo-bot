import type { ComponentType, ReactNode } from 'react'
import { CircleAlert, CircleCheck, Info, RefreshCw, TriangleAlert } from 'lucide-react'
import { problemOf, readProblemOf } from '@/apps/app/lib/store'
import { Button } from '@/apps/app/ui/button'
import { reveal } from '@/apps/app/ui/reveal'
import { IconTile } from '@/apps/app/ui/visuals'
import { useFocusReturn } from '@/lib/focus'
import { cn } from '@/lib/utils'

/* What a screen shows while it loads, when it has nothing, and when its read failed. */

/** A shimmering block where content will be. */
export function Skeleton({ className }: { className?: string }) {
  return <div aria-hidden className={cn('rounded-card animate-pulse bg-fill', className)} />
}

/** A screen's first load: a few blocks shaped like what comes. */
export function LoadingBlocks({ count = 3 }: { count?: number }) {
  return (
    <div className="flex flex-col gap-3" role="status" aria-label="در حال بارگذاری">
      {Array.from({ length: count }, (_, index) => (
        <Skeleton key={index} className="h-20" />
      ))}
    </div>
  )
}

interface EmptyProps {
  icon: ComponentType<{ className?: string }>
  title: ReactNode
  text?: ReactNode
  /** What to do about it (a button). */
  action?: ReactNode
}

/** Nothing here yet: an icon, a line, and the way on. */
export function Empty({ icon: Icon, title, text, action }: EmptyProps) {
  return (
    <div className="animate-rise flex flex-col items-center gap-2 px-6 py-12 text-center">
      <IconTile icon={Icon} size="2xl" look="soft" round className="mb-2" />
      <p className="text-heading font-bold">{title}</p>
      {text !== undefined && <p className="text-hint max-w-xs text-footnote">{text}</p>}
      {action !== undefined && <div className="mt-3">{action}</div>}
    </div>
  )
}

/** A failure with nothing else to show: why, in the customer's words (`words`, else problemOf()'s), and «تلاش دوباره». A read's is FirstRead's. */
export function ErrorView({ error, words = problemOf(error), retry }: { error: unknown; words?: string; retry?: () => void }) {
  return (
    <div ref={useFocusReturn()} className="animate-rise flex flex-col items-center gap-3 px-6 py-12 text-center" role="alert">
      <IconTile icon={CircleAlert} size="xl" color="var(--app-danger)" look="soft" round />
      <p className="max-w-xs text-body">{words}</p>
      {retry && (
        <Button variant="secondary" size="sm" icon={<RefreshCw />} onClick={retry} className="mt-1">
          تلاش دوباره
        </Button>
      )}
    </div>
  )
}

const NOTICE = {
  info: { color: 'var(--app-accent-text)', icon: Info },
  success: { color: 'var(--app-success)', icon: CircleCheck },
  warning: { color: 'var(--app-warning)', icon: TriangleAlert },
  danger: { color: 'var(--app-danger)', icon: CircleAlert },
} as const

/**
 * A line of warning or news inside a screen: a card tinted by its tone, its tone's icon — or its own — at its start. The
 * words are in the page's own text colour: the tone's own (Telegram's, an amber on a light page) is too faint to read.
 */
export function Notice({ tone = 'info', icon: Icon = NOTICE[tone].icon, children }: { tone?: keyof typeof NOTICE; icon?: ComponentType<{ className?: string }>; children: ReactNode }) {
  const { color } = NOTICE[tone]

  return (
    <div className="text-text flex items-start gap-3 rounded-2xl px-4 py-3 text-footnote" style={{ background: `color-mix(in srgb, ${color} 12%, transparent)` }}>
      <span className="mt-0.5 shrink-0" style={{ color: `color-mix(in srgb, ${color} 60%, var(--app-text))` }}>
        <Icon aria-hidden className="size-4" />
      </span>
      <div className="min-w-0 flex-1">{children}</div>
    </div>
  )
}

/** What these views take of a read (react-query's). */
interface Read {
  data: unknown
  error: unknown
  refetch: () => unknown
}

/**
 * What stands where a read has nothing to show yet: `children` (its skeletons) while it is under way, and — once it
 * failed — why, with «تلاش دوباره». react-query calls a read failed when reading it *again* fails too, with what it read
 * before still there, and that must stay on screen: so a single read is taken only where the screen has just found its
 * `data` undefined (the type holds it to that), and of several, those that read something say nothing.
 */
export function FirstRead({ of, children }: { of: (Read & { data: undefined }) | readonly Read[]; children: ReactNode }) {
  const unread = ('data' in of ? [of] : of).filter((read) => read.data === undefined)
  const failed = unread.find((read) => read.error !== null)
  if (failed === undefined) return children

  return (
    <ErrorView
      error={failed.error}
      words={readProblemOf(failed.error)}
      retry={() => {
        for (const read of unread) if (read.error !== null) void read.refetch()
      }}
    />
  )
}

/** A quiet line over what was read before, where it matters that reading it again failed (a price to pay): why, and «تلاش دوباره». */
export function NotRefreshed({ of }: { of: Pick<Read, 'error' | 'refetch'> }) {
  return (
    <div ref={useFocusReturn()} role="status">
      <Notice tone="warning">
        {`${readProblemOf(of.error)} `}
        <button type="button" className="font-semibold underline underline-offset-4" onClick={() => void of.refetch()}>
          تلاش دوباره
        </button>
      </Notice>
    </div>
  )
}

/**
 * A request's answer that is of no one field, said as it appears and scrolled to (a field's own is ui/fields
 * FieldError): a refusal in the danger's tone, or in another; `rise` moves it in.
 */
export function Refusal({ tone = 'danger', rise = false, action, children }: { tone?: keyof typeof NOTICE; rise?: boolean; action?: ReactNode; children: ReactNode }) {
  return (
    <div ref={reveal} role="alert" className={cn('flex flex-col gap-2', rise && 'animate-rise')}>
      <Notice tone={tone}>{children}</Notice>
      {/* What to do about it, under it (a button). */}
      {action}
    </div>
  )
}
