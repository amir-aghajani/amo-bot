import { useId, type ReactNode, type Ref } from 'react'
import { ItemBoundary } from '@/components/tutorials/item-boundary'
import { Card, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { cn } from '@/lib/utils'

/** Where each part of a guide's page is: its anchor, so a refusal (and an address's `#media`) can scroll to it. */
export type GuidePart = 'details' | 'steps' | 'links' | 'import' | 'media'

interface GuideSectionProps {
  part: GuidePart
  /** Its name — the box that takes its place, should it fail to draw, says it; and the section's own without a title. */
  label: string
  /**
   * A title of its own, with a line under it. Without one the section's first field names it: a field's own label
   * («مراحل», «لینک‌های نصب», «اتصال سریع») would repeat it.
   */
  title?: string
  description?: ReactNode
  /** The title, for the focus to go to (arriving at the media). */
  titleRef?: Ref<HTMLHeadingElement>
  /** Its place in the page's grid. */
  className?: string
  /** The guide it shows: a failure to draw is tried again once the guide changes. */
  resetKey?: unknown
  children: ReactNode
}

/** One part of a guide's page: a card of its own, drawn apart (ItemBoundary) so a failure in it leaves the rest. */
export function GuideSection({ part, label, title, description, titleRef, className, resetKey, children }: GuideSectionProps) {
  const titleId = useId()

  return (
    <ItemBoundary label={label} className={className} resetKey={resetKey}>
      <section id={part} aria-labelledby={title ? titleId : undefined} aria-label={title ? undefined : label} className={cn('min-w-0', className)}>
        <Card className="h-full">
          {title && (
            <CardHeader>
              <CardHeading>
                <CardTitle id={titleId} ref={titleRef} tabIndex={titleRef ? -1 : undefined} className="w-fit rounded-sm outline-none focus-visible:focus-ring">
                  {title}
                </CardTitle>
                {description && <CardDescription className="leading-relaxed">{description}</CardDescription>}
              </CardHeading>
            </CardHeader>
          )}
          <CardContent className={cn('grid content-start gap-5', !title && 'pt-4')}>{children}</CardContent>
        </Card>
      </section>
    </ItemBoundary>
  )
}
