import { useState, type ComponentType, type CSSProperties, type ReactNode } from 'react'
import { Bot, ExternalLink, FileDown, ImageOff, RefreshCw, VideoOff } from 'lucide-react'
import { TelegramHtml } from '@/apps/app/screens/support/parts/telegram-html'
import { tap } from '@/apps/app/telegram/haptics'
import { downloadFile, openLink } from '@/apps/app/telegram/webapp'
import { Button } from '@/apps/app/ui/button'
import { Sheet } from '@/apps/app/ui/sheet'
import { IconTile } from '@/apps/app/ui/visuals'
import type { StoreTutorialMedia } from '@/lib/api-types'
import { formatBytes, formatNumber } from '@/lib/format'
import { cn } from '@/lib/utils'

/*
 * A guide's pictures, videos, GIFs, files and links (`GET /tutorial`'s media, in the shop's order), as the mini app can
 * show them: pictures side by side in a row that scrolls (App Store's screenshots), each tapped to see it whole in a
 * sheet; a video with the browser's own controls (its bytes read only as it plays — the server serves ranges); a GIF as
 * it is, an MP4 one playing silent on a loop; a file to save and a link to open, as rows of one list. A file only the bot
 * holds (too large for the host) is a quiet row that says to see it in the bot; an item with no address is left out. One
 * that does not load says so in its place.
 */

type Icon = ComponentType<{ className?: string }>

/** A block of the guide's media: a row of pictures, a video, or a list of rows — keyed by its first item. */
type Shown = { kind: 'pictures' | 'rows'; key: number; items: StoreTutorialMedia[] } | { kind: 'video'; key: number; item: StoreTutorialMedia }

/** Whether an item plays as a video: a video, or a GIF Telegram keeps as a silent MP4. */
const plays = (item: StoreTutorialMedia) => item.kind === 'video' || (item.kind === 'animation' && (item.mime ?? '').startsWith('video/'))

/** How an item is shown; null for one the app cannot show (no address, and not the bot's). */
function shownAs(item: StoreTutorialMedia): Shown['kind'] | null {
  if (item.url === null) return item.in_bot_only ? 'rows' : null
  if (plays(item)) return 'video'
  if (item.kind === 'photo' || item.kind === 'animation') return 'pictures'
  return 'rows'
}

/** The items in their order, pictures next to each other in one row and rows next to each other in one list. */
function blocks(media: StoreTutorialMedia[]): Shown[] {
  const shown: Shown[] = []
  for (const item of media) {
    const kind = shownAs(item)
    const last = shown.at(-1)
    if (kind === 'video') shown.push({ kind, key: item.id, item })
    else if (kind !== null && last !== undefined && last.kind === kind) last.items.push(item)
    else if (kind !== null) shown.push({ kind, key: item.id, items: [item] })
  }

  return shown
}

/** An item's caption under it, in Telegram's HTML. */
function Caption({ html, className }: { html: string | null; className?: string }) {
  if (html === null || html.trim() === '') return null

  return <TelegramHtml html={html} className={cn('text-hint text-caption', className)} />
}

/** A picture's name among its row: «تصویر ۲ از ۳», or «تصویر» alone (or no longer in the row). */
const pictureName = (index: number, count: number) => (count > 1 && index >= 0 ? `تصویر ${formatNumber(index + 1)} از ${formatNumber(count)}` : 'تصویر')

/** A picture — or, when it does not load, a line in its place (`lost` sizes it) that says so. */
function Picture({ item, alt, lazy = false, className, lost }: { item: StoreTutorialMedia; alt: string; lazy?: boolean; className: string; lost: string }) {
  const [failed, setFailed] = useState(false)
  if (failed) {
    return (
      <span className={cn('text-hint flex flex-col items-center justify-center gap-2 bg-fill px-3 text-center text-caption', lost)}>
        <ImageOff aria-hidden className="size-5" />
        این تصویر باز نشد
      </span>
    )
  }

  return <img src={item.url ?? undefined} alt={alt} loading={lazy ? 'lazy' : undefined} decoding="async" onError={() => setFailed(true)} className={className} />
}

/**
 * Pictures side by side, each tapped to see it whole in a sheet named for it — its place in the row, and the guide's
 * name on the picture itself.
 */
function Pictures({ items, title }: { items: StoreTutorialMedia[]; title: string }) {
  const [open, setOpen] = useState<StoreTutorialMedia | null>(null)
  // By its id: the guide read again while the sheet is open is a row of new objects.
  const at = open === null ? -1 : items.findIndex((item) => item.id === open.id)
  const name = pictureName(at, items.length)

  return (
    <>
      <div className="-mx-4 flex snap-x snap-mandatory scroll-px-4 [scrollbar-width:none] gap-2 overflow-x-auto px-4 [&::-webkit-scrollbar]:hidden">
        {items.map((item, index) => (
          <button
            key={item.id}
            type="button"
            aria-label={items.length > 1 ? `دیدن تصویر ${formatNumber(index + 1)}` : 'دیدن تصویر'}
            onClick={() => {
              tap()
              setOpen(item)
            }}
            className="press rounded-control shrink-0 snap-start overflow-hidden bg-fill"
          >
            <Picture item={item} alt="" lazy className="h-56 w-auto max-w-[17rem] min-w-24 object-cover" lost="h-56 w-36" />
          </button>
        ))}
      </div>
      <Sheet open={open !== null} onClose={() => setOpen(null)} title={open === null ? undefined : name}>
        {open !== null && (
          <div className="flex flex-col gap-3">
            {/* Asked again here: one that failed in the row may load now. */}
            <Picture item={open} alt={`${name}، ${title}`} className="rounded-card max-h-[70vh] w-full bg-fill object-contain" lost="rounded-card h-56 w-full" />
            <Caption html={open.caption} className="px-1 text-footnote leading-6" />
          </div>
        )}
      </Sheet>
    </>
  )
}

/** A video with its controls, read only as it plays; a GIF kept as an MP4 plays silent on a loop. One that fails may be tried again. */
function Video({ item }: { item: StoreTutorialMedia }) {
  const [failed, setFailed] = useState(false)
  const gif = item.kind === 'animation'
  const lost = () => setFailed(true)

  return (
    <figure className="flex flex-col gap-2">
      {failed ? (
        <div className="rounded-control flex flex-col items-center gap-3 bg-fill px-4 py-8 text-center" role="alert">
          <VideoOff aria-hidden className="text-hint size-6" />
          <p className="text-hint text-footnote">{gif ? 'این GIF باز نشد' : 'این ویدیو باز نشد'}</p>
          <Button variant="secondary" size="sm" icon={<RefreshCw />} onClick={() => setFailed(false)}>
            تلاش دوباره
          </Button>
        </div>
      ) : gif ? (
        // React sets `muted` as a property alone: the attribute too, which a phone's browser needs to play it by itself.
        <video
          ref={(video) => video?.setAttribute('muted', '')}
          src={item.url ?? undefined}
          autoPlay
          loop
          muted
          playsInline
          preload="metadata"
          onError={lost}
          className="rounded-control max-h-[70vh] w-full bg-black"
        />
      ) : (
        <video src={item.url ?? undefined} controls playsInline preload="metadata" onError={lost} className="rounded-control max-h-[70vh] w-full bg-black" />
      )}
      {item.caption !== null && item.caption.trim() !== '' && (
        <figcaption>
          <Caption html={item.caption} className="px-1" />
        </figcaption>
      )}
    </figure>
  )
}

/** What a quiet row says of a file only the bot holds. */
function inBotWords(item: StoreTutorialMedia): string {
  if (item.kind === 'photo') return 'این تصویر را در ربات ببینید'
  if (item.kind === 'document') return 'این فایل را در ربات بگیرید'
  if (item.kind === 'animation') return 'این GIF را در ربات ببینید'
  return 'این ویدیو را در ربات ببینید'
}

/** One row of the list: its icon, its words and a line under them — a button when it does something —, its caption under it. */
function MediaRow({ icon, tint, title, subtitle, caption, onClick }: { icon: Icon; tint?: string; title: ReactNode; subtitle?: ReactNode; caption: string | null; onClick?: () => void }) {
  const body = (
    <>
      <IconTile icon={icon} color={tint} look="soft" />
      <span className="flex min-w-0 flex-1 flex-col gap-0.5">
        <span className={cn('truncate text-footnote', onClick === undefined ? 'text-hint font-medium' : 'font-semibold')}>{title}</span>
        {subtitle !== undefined && <span className="text-hint text-caption">{subtitle}</span>}
      </span>
    </>
  )
  const line = 'flex min-h-14 w-full items-center gap-3 px-3 py-2.5 text-start'

  return (
    // The hairline starts where the words do: past the 32px icon and its 12px gap, from the row's 12px.
    <div className="list-row" style={{ '--row-inset': '3.5rem' } as CSSProperties}>
      {onClick === undefined ? (
        <div className={line}>{body}</div>
      ) : (
        <button
          type="button"
          onClick={() => {
            tap()
            onClick()
          }}
          className={cn(line, 'active:bg-fill-strong transition-colors')}
        >
          {body}
        </button>
      )}
      {/* Beside the button, not in it: a caption may hold a link. */}
      <Caption html={caption} className="-mt-1.5 ps-14 pe-3 pb-2.5" />
    </div>
  )
}

/** A file to save, a link to open, a file to see in the bot. */
function Rows({ items }: { items: StoreTutorialMedia[] }) {
  return (
    <div className="rounded-control overflow-hidden bg-fill">
      {items.map((item) => {
        const url = item.url
        if (url === null) return <MediaRow key={item.id} icon={Bot} tint="var(--app-hint)" title={inBotWords(item)} caption={item.caption} />
        if (item.kind === 'link') {
          return <MediaRow key={item.id} icon={ExternalLink} title={<span dir="auto">{item.label ?? url}</span>} caption={item.caption} onClick={() => openLink(url)} />
        }
        const name = item.file_name ?? 'فایل'

        return (
          <MediaRow
            key={item.id}
            icon={FileDown}
            title={<span dir="auto">{name}</span>}
            subtitle={item.size === null ? 'دریافت فایل' : formatBytes(item.size)}
            caption={item.caption}
            onClick={() => downloadFile(url, name)}
          />
        )
      })}
    </div>
  )
}

/** A guide's media, in its order; `title` is the guide's name, which its pictures are named by. */
export function GuideMedia({ media, title }: { media: StoreTutorialMedia[]; title: string }) {
  return (
    <div className="flex flex-col gap-3">
      {blocks(media).map((block) =>
        block.kind === 'video' ? (
          <Video key={block.key} item={block.item} />
        ) : block.kind === 'pictures' ? (
          <Pictures key={block.key} items={block.items} title={title} />
        ) : (
          <Rows key={block.key} items={block.items} />
        ),
      )}
    </div>
  )
}
