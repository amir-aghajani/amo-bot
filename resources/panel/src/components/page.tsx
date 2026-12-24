import { useId, useState, type ReactNode } from 'react'
import { ErrorState } from '@/components/error-state'
import { Skeleton } from '@/components/ui/skeleton'
import { cn } from '@/lib/utils'

/** What useReadFailure() needs of a read (useQuery's result). */
interface Read {
  error: Error | null
  isFetching: boolean
  refetch: () => unknown
}

/** A read's failure as a screen draws it (ReadFailure): none while `error` is null. */
export interface FailedRead {
  error: Error | null
  retrying: boolean
  /** Asks for the read again. */
  retry: () => void
}

/**
 * The failure a page draws for a read of its own (a ListView, its list's): the read's error, kept while the read is asked
 * again. A read with nothing to show goes back to pending without an error as it is asked again — by
 * «تلاش دوباره» or the live updates —, which would swap the failure, its button and the focus on it for the loading
 * state until the answer. `retrying` spins the button meanwhile, so a second press asks nothing more. `of` names the read
 * when it changes under the page (the dashboard's range): one read's failure is never kept for another.
 */
export function useReadFailure(read: Read, of: unknown = null): FailedRead {
  const [last, setLast] = useState<{ error: Error; of: unknown } | null>(null)
  if (read.error !== null && (last?.error !== read.error || last.of !== of)) setLast({ error: read.error, of })
  else if (read.error === null && !read.isFetching && last !== null) setLast(null)
  const error = read.error ?? (last !== null && last.of === of && read.isFetching ? last.error : null)

  return { error, retrying: error !== null && read.isFetching, retry: () => void read.refetch() }
}

/**
 * The card of a read that failed (useReadFailure()), with «تلاش دوباره»; nothing while it has not. `what` begins its line:
 * «لیست پلن‌ها بارگذاری نشد». In place of a read that has nothing yet, over what is on screen of one read before.
 */
export function ReadFailure({ what, failure, className }: { what: string; failure: FailedRead; className?: string }) {
  if (failure.error === null) return null

  return <ErrorState what={what} error={failure.error} onRetry={failure.retry} retrying={failure.retrying} className={className} />
}

/**
 * The column a page lives in, centred. `wide` for lists and tables (they use the screen), `default` for pages of cards
 * and for a settings card with its list, `narrow` for a single form or a settings group, `dashboard` for the overview —
 * the Console's widths. What is inside fills the column: nothing narrows itself in it.
 */
const WIDTHS = {
  wide: 'max-w-[100rem]',
  default: 'max-w-[72rem]',
  narrow: 'max-w-[48rem]',
  dashboard: 'max-w-[62rem]',
}

export type PageWidth = keyof typeof WIDTHS

export function Page({ width = 'wide', children }: { width?: PageWidth; children: ReactNode }) {
  return <div className={cn('mx-auto flex w-full min-w-0 flex-1 flex-col gap-6 px-4 pt-6 pb-12 md:px-8 md:pt-8', WIDTHS[width])}>{children}</div>
}

type PageSectionProps = {
  /** A line under the title. */
  description?: ReactNode
  /** The section's own actions, at the end of its title's row. */
  actions?: ReactNode
  children: ReactNode
} & (
  | { title: string; label?: never }
  /** No title of its own: the section opens with its own titled card, whose title the heading would repeat — named for assistive tech. */
  | { title?: never; label: string }
)

/**
 * A part of a page after its first — the list under a settings card, the settings under a list —: a hairline across the
 * column and the page's gap under it, then its title (the dashboard's section heading), a line under it and its content.
 */
export function PageSection({ title, label, description, actions, children }: PageSectionProps) {
  const id = useId()

  return (
    <section aria-labelledby={title ? id : undefined} aria-label={label} className="grid min-w-0 grid-cols-1 gap-4 border-t border-border pt-6">
      {(title || description || actions) && (
        <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-2">
          <div className="grid min-w-0 gap-0.5">
            {title && (
              <h2 id={id} className="text-heading font-semibold">
                {title}
              </h2>
            )}
            {description && <p className="max-w-3xl text-footnote text-muted-foreground">{description}</p>}
          </div>
          {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
        </div>
      )}
      {children}
    </section>
  )
}

/** A page's place while its chunk arrives: the header's shape and a block, in the widest column a page takes. */
export function PageSkeleton() {
  return (
    <Page>
      <div className="grid gap-4" aria-busy="true" aria-label="در حال بارگذاری صفحه">
        <Skeleton className="h-8 w-48" />
        <Skeleton className="h-4 w-80 max-w-full" />
        <Skeleton className="mt-2 h-64 w-full rounded-xl" />
      </div>
    </Page>
  )
}
