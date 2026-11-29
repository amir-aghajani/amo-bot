import { Laptop, Layers, Monitor, Smartphone, SquareTerminal, TabletSmartphone, Tv, type LucideIcon } from 'lucide-react'
import { leadingEmoji } from '@/components/bot-texts/button-icon'
import { PremiumEmoji } from '@/components/bot-texts/premium-emoji'
import { ProgressBar } from '@/components/progress-bar'
import { mediaUrl } from '@/lib/api'
import type { TutorialMedia, TutorialPlatformKind, TutorialsResponse } from '@/lib/api-types'
import { formatBytes, formatPercent } from '@/lib/format'

/* The small pieces «آموزش‌ها»' screens share. */

/** The button text a link item takes when none is written (the server's GuideMedia::LINK_LABEL). */
export const LINK_LABEL = '🎬 دیدن ویدیو'

/** Each device kind's icon, as the mini app draws it (screens/support/tutorial's KIND_ICONS). */
export const KIND_ICONS: Record<TutorialPlatformKind, LucideIcon> = {
  android: Smartphone,
  ios: TabletSmartphone,
  windows: Monitor,
  macos: Laptop,
  linux: SquareTerminal,
  tv: Tv,
  other: Layers,
}

/** A kind's name as the server words it (`kinds`); the kind itself while the list has none for it. */
export function kindLabel(tree: TutorialsResponse | undefined, kind: TutorialPlatformKind): string {
  return tree?.kinds.find((row) => row.kind === kind)?.label ?? kind
}

/**
 * A device's or a guide's name as the bot shows it: its premium emoji drawn in place of the leading emoji it stands for,
 * the rest as written; the plain name without one (or when the name starts with no emoji).
 */
export function PremiumName({ name, emojiId }: { name: string; emojiId: string | null }) {
  const leading = leadingEmoji(name)
  if (emojiId === null || leading === null) return <>{name}</>

  return (
    <>
      <PremiumEmoji id={emojiId} fallback={leading} />
      {name.slice(leading.length)}
    </>
  )
}

/** A media file's preview address (the panel's own, the shop in its query). */
export function mediaFile(media: Pick<TutorialMedia, 'id'>): string {
  return mediaUrl(`/tutorials/media/${media.id}/file`)
}

/**
 * The shop's tutorial files' space: an agent's shop's against its quota (a bar, warning near its end), the main shop's —
 * which has none — as what its files take.
 */
export function UsageLine({ usage }: { usage: TutorialsResponse['usage'] }) {
  if (usage.quota === null) {
    return (
      <p className="text-footnote text-muted-foreground">
        {usage.bytes === 0 ? 'هنوز فایلی برای آموزش‌ها آپلود نشده است' : `فایل‌های آموزش ${formatBytes(usage.bytes)} از فضای هاست گرفته‌اند`}؛ فروشگاه اصلی سقفی برای آن‌ها ندارد.
      </p>
    )
  }

  const share = usage.quota > 0 ? usage.bytes / usage.quota : 1
  return (
    <div className="grid max-w-md gap-1.5">
      <p className="flex flex-wrap items-baseline justify-between gap-x-3 text-footnote">
        <span className="text-muted-foreground">فضای فایل‌های آموزش</span>
        <span className="tabular">
          {usage.bytes === 0 ? `${formatBytes(usage.quota)}، هنوز خالی` : `${formatBytes(usage.bytes)} از ${formatBytes(usage.quota)} (${formatPercent(Math.min(1, share) * 100)})`}
        </span>
      </p>
      <ProgressBar label="فضای فایل‌های آموزش" value={usage.bytes} max={Math.max(1, usage.quota)} tone={share >= 0.95 ? 'danger' : share >= 0.8 ? 'warning' : 'info'} />
    </div>
  )
}
