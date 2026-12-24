import { FileText, Film, Image, Laptop, Layers, Link2, Monitor, Smartphone, SquareTerminal, TabletSmartphone, Tv, Video, type LucideIcon } from 'lucide-react'
import { PremiumEmoji } from '@/components/bot-texts/premium-emoji'
import { ProgressBar } from '@/components/progress-bar'
import { mediaUrl } from '@/lib/api'
import type { TutorialMedia, TutorialMediaKind, TutorialPlatformKind, TutorialsResponse } from '@/lib/api-types'
import { leadingEmoji } from '@/lib/bot-texts/button-icon'
import { formatBytes, formatPercent } from '@/lib/format'
import { cn } from '@/lib/utils'

/* The small pieces «آموزش‌ها»' screens share. */

/** The button text a link item takes when none is written (the server's GuideMedia::LINK_LABEL). */
export const LINK_LABEL = '🎬 دیدن ویدیو'

/** Each kind of media: its name, and the icon that stands for it. */
export const MEDIA_KINDS: Record<TutorialMediaKind, { label: string; icon: LucideIcon }> = {
  photo: { label: 'عکس', icon: Image },
  video: { label: 'ویدیو', icon: Video },
  animation: { label: 'GIF', icon: Film },
  document: { label: 'فایل', icon: FileText },
  link: { label: 'لینک', icon: Link2 },
}

/** What a media item is called: its file's name, a link's button text, else its kind. */
export function mediaName(media: TutorialMedia): string {
  return (media.kind === 'link' ? (media.label ?? LINK_LABEL) : media.file_name) ?? MEDIA_KINDS[media.kind].label
}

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

/** A file name's extension worth keeping whole after its stem: a dot, then up to 8 Latin letters and digits, a letter among them. */
const EXTENSION = /^(.+)(\.(?=[a-z\d]*[a-z])[a-z\d]{1,8})$/i

/**
 * A file's name on its own line, whole: its direction from its own words (a Persian name right to left, a Latin one left to
 * right), its extension one left-to-right piece at the name's end («.mp4», never «mp4.» beside a Persian word). Cut short
 * with «…» where it does not fit — the extension still shown —, the whole name on hover.
 */
export function FileName({ name, className }: { name: string; className?: string }) {
  const [, stem = name, extension] = EXTENSION.exec(name) ?? []

  // The direction is read from the stem alone: `dir="auto"` passes over the extension's own `dir`.
  return (
    <span dir="auto" title={name} className={cn('flex min-w-0', className)}>
      <span className="truncate">{stem}</span>
      {extension !== undefined && (
        <bdi dir="ltr" className="shrink-0">
          {extension}
        </bdi>
      )}
    </span>
  )
}

/**
 * The shop's tutorial files' space: an agent's shop's against its quota (a bar, warning near its end), the main shop's —
 * which has none — as what its files take; said not read when the host could not measure it (uploads still go: the
 * server checks each against the quota).
 */
export function UsageLine({ usage }: { usage: TutorialsResponse['usage'] }) {
  const { bytes, quota } = usage
  if (bytes === null) {
    return (
      <p className="text-footnote text-muted-foreground">
        فضای فایل‌ها خوانده نشد؛ {quota === null ? 'فروشگاه اصلی سقفی برای آن‌ها ندارد.' : `سقف آن ${formatBytes(quota)} است و هر آپلود با آن سنجیده می‌شود.`}
      </p>
    )
  }

  if (quota === null) {
    return (
      <p className="text-footnote text-muted-foreground">
        {bytes === 0 ? 'هنوز فایلی برای آموزش‌ها آپلود نشده است' : `فایل‌های آموزش ${formatBytes(bytes)} از فضای هاست گرفته‌اند`}؛ فروشگاه اصلی سقفی برای آن‌ها ندارد.
      </p>
    )
  }

  const share = quota > 0 ? bytes / quota : 1
  return (
    <div className="grid max-w-md gap-1.5">
      <p className="flex flex-wrap items-baseline justify-between gap-x-3 text-footnote">
        <span className="text-muted-foreground">فضای فایل‌های آموزش</span>
        <span className="tabular">{bytes === 0 ? `${formatBytes(quota)}، هنوز خالی` : `${formatBytes(bytes)} از ${formatBytes(quota)} (${formatPercent(Math.min(1, share) * 100)})`}</span>
      </p>
      <ProgressBar label="فضای فایل‌های آموزش" value={bytes} max={Math.max(1, quota)} tone={share >= 0.95 ? 'danger' : share >= 0.8 ? 'warning' : 'info'} />
    </div>
  )
}
