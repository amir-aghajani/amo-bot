import { markOf, type Mark } from '@/components/tutorials/media-hints'
import { MEDIA_KINDS, mediaName } from '@/components/tutorials/parts'
import type { TutorialMedia } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/utils'

/** How many items the strip draws before «+N». */
const SHOWN = 4

/**
 * A guide's media at a glance, on its card: the first few in order as small squares, each its kind's icon — no picture or
 * video is downloaded on a device's page, which a phone pays for —, each marked where not every surface shows it, then
 * «+N» for the rest. Nothing to press: the guide's page shows them whole.
 */
export function MediaStrip({ media, label }: { media: TutorialMedia[]; label: string }) {
  if (media.length === 0) return null
  const more = media.length - SHOWN

  return (
    <ul className="flex flex-wrap gap-1.5" aria-label={`رسانه‌های ${label}`}>
      {media.slice(0, SHOWN).map((item) => (
        <MediaThumb key={item.id} media={item} />
      ))}
      {more > 0 && (
        <li className="grid size-12 place-items-center rounded-md border border-dashed border-border text-footnote text-muted-foreground tabular">
          <span dir="ltr" aria-hidden>
            +{formatNumber(more)}
          </span>
          <span className="sr-only">و {formatNumber(more)} رسانه دیگر</span>
        </li>
      )}
    </ul>
  )
}

/** One item's square: its kind's icon, and its mark in a corner — said in words to assistive tech and on hover. */
function MediaThumb({ media }: { media: TutorialMedia }) {
  const kind = MEDIA_KINDS[media.kind]
  const name = mediaName(media)
  const mark = markOf(media)
  const Icon = kind.icon

  return (
    <li className="relative grid size-12 shrink-0 place-items-center overflow-hidden rounded-md border border-border bg-fill" title={mark ? `${isolate(name)} — ${mark.label}` : name}>
      <Icon className="size-5 text-muted-foreground" aria-hidden />
      <span className="sr-only">{name === kind.label ? kind.label : `${kind.label}: ${name}`}</span>
      {mark && <MarkBadge mark={mark} />}
    </li>
  )
}

/** A tile's mark, in its bottom corner. */
function MarkBadge({ mark: { label, icon: Icon, ink } }: { mark: Mark }) {
  return (
    <span className="absolute end-0 bottom-0 grid size-5 place-items-center rounded-ss-md bg-card">
      <Icon className={cn('size-3', ink)} aria-hidden />
      <span className="sr-only">({label})</span>
    </span>
  )
}
