import { useEffect, useRef, useState, type FormEvent } from 'react'
import { CloudOff, Download, FileText, Images, Link2, Pencil, Replace, Send, Trash2, TriangleAlert, Upload, X } from 'lucide-react'
import { toast } from 'sonner'
import { HtmlField } from '@/components/bot-texts/html-field'
import { plainText } from '@/components/bot-texts/telegram-html'
import { ConfirmActions } from '@/components/confirm-modal'
import { EmptyState } from '@/components/empty-state'
import { Field } from '@/components/field'
import { FileInput } from '@/components/file-pick'
import { ChangedElsewhere, FormError } from '@/components/form-footer'
import { IconButton } from '@/components/icon-button'
import { OrderControls } from '@/components/order-controls'
import { ProgressBar } from '@/components/progress-bar'
import { TextLink } from '@/components/text-link'
import { ItemBoundary } from '@/components/tutorials/item-boundary'
import { webAddressProblem } from '@/components/tutorials/links-editor'
import { AsFileBadge, BotOnlyBadge, checkFailed, CheckFailedBadge, fileMissing, inBotOnly, MissingBadge, ReadAgain, sentAsFile } from '@/components/tutorials/media-hints'
import { FileName, LINK_LABEL, MEDIA_KINDS, mediaFile, mediaName, UsageLine } from '@/components/tutorials/parts'
import { hostBytes, uploadProblem } from '@/components/tutorials/upload-check'
import { swapped, type Tutorials } from '@/components/tutorials/use-tutorials'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, ApiError, stateChanged, unanswered, type FieldErrors } from '@/lib/api'
import type { TutorialGuide, TutorialMedia, TutorialsResponse } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { messageOf, toastFailure } from '@/lib/failure'
import { focusLost } from '@/lib/focus'
import { formatBytes, formatNumber, formatPercent } from '@/lib/format'
import { GUIDE_MEDIA } from '@/lib/limits'
import { queryKeys } from '@/lib/query-keys'
import { useForm } from '@/lib/use-form'
import { useRowForm } from '@/lib/use-row-form'
import { useUnsavedGuard } from '@/lib/use-unsaved-guard'
import { cn } from '@/lib/utils'

/** The server's words for a link's button name past its bound (GuideMedia::label()). */
const LABEL_TOO_LONG = `نام دکمه حداکثر ${formatNumber(GUIDE_MEDIA.LABEL_MAX)} کاراکتر است.`
/** How long an upload may take: a 50 MB video over a slow connection takes minutes, not the panel's usual 90 seconds. */
const UPLOAD_TIMEOUT_MS = 15 * 60_000

/**
 * A file picked to upload — after the guide's others, or in a file item's place —: waiting its turn, going (its share
 * sent), or refused — before it went, or by the server.
 */
interface Upload {
  key: number
  file: File
  /** The file item it replaces, keeping that one's caption and place; none for a file added after the others. */
  replaces?: TutorialMedia
  state: 'waiting' | 'sending' | 'failed'
  progress: number
  error?: string
}

interface MediaSectionProps {
  /** The guide as the tree holds it now. */
  guide: TutorialGuide
  tree: TutorialsResponse
  tutorials: Tutorials
  /** Told whether an upload or a replace is under way or waiting its turn: the page around it holds meanwhile, whichever way out. */
  onUploading?: (pending: boolean) => void
}

/** Why a file did not go, in a sentence that names it: a web server's or a proxy's own refusal of its size said plainly. */
function failureOf(error: unknown, file: File): string {
  // PHP's own refusal of a body past its limit is the API's, in words; this one comes from in front of PHP.
  if (error instanceof ApiError && error.status === 413 && error.facts.foreign) {
    return `هاست فایلی به حجم «${isolate(file.name)}» (${formatBytes(file.size)}) را نپذیرفت. فایل کوچک‌تری آپلود کنید، ویدیو را در ربات بفرستید یا لینکش را بگذارید؛ یا از پشتیبانی هاست بخواهید آپلود فایل بزرگ‌تر را مجاز کند.`
  }
  return messageOf(error, 'file')
}

/**
 * A guide's media, each change saved at once: files uploaded one after another — each checked against its limits first,
 * its progress shown, cancellable —, links added with their button's text, each item previewed (a picture, a video to
 * play, a file to download, a link), its caption edited, its file replaced in its place (queued with the uploads, its
 * progress on its tile), moved, deleted (asked first, on its tile). Items only the bot can send, files gone, and files
 * whose place could not be checked say so. Each item is drawn apart: one that fails to draw leaves the others.
 */
export function MediaSection({ guide, tree, tutorials, onUploading }: MediaSectionProps) {
  const { limits, usage } = tree
  const box = useRef<HTMLDivElement>(null)
  const list = useRef<HTMLUListElement>(null)
  /** The item being deleted, and its place: the focus goes to its neighbour once it is gone. */
  const deleting = useRef<{ id: number; index: number } | null>(null)
  /** The item a replace just put in its place: the focus, lost with the tile it took over, goes to its «جایگزینی فایل». */
  const arrived = useRef<number | null>(null)
  const lastEditing = useRef<number | null>(null)
  const wasAddingLink = useRef(false)
  const input = useRef<HTMLInputElement>(null)
  const replaceInput = useRef<HTMLInputElement>(null)
  /** The item whose «جایگزینی فایل» opened the picker. */
  const replacing = useRef<TutorialMedia | null>(null)
  const next = useRef(0)
  const going = useRef<AbortController | null>(null)
  const waiting = useRef<Upload[]>([])
  const draining = useRef(false)
  const [uploads, setUploads] = useState<Upload[]>([])
  const [addingLink, setAddingLink] = useState(false)
  const [editing, setEditing] = useState<number | null>(null)
  const [removing, setRemoving] = useState<number | null>(null)
  const [dragging, setDragging] = useState(false)
  const queued = uploads.filter((upload) => upload.state !== 'failed')
  // A replace takes no place of its own: its item keeps the one it has.
  const room = limits.media - guide.media.length - queued.filter((upload) => upload.replaces === undefined).length
  // A replace queued holds the order: the new item takes the old one's place as the server last had it.
  const orderHeld = tutorials.reorderMedia.isPending || queued.some((upload) => upload.replaces !== undefined)
  // An upload or a replace under way (or waiting its turn) holds the page around it — another page, the tab, another
  // shop (its upload guard): leaving would cut it short.
  const pending = queued.length > 0
  useEffect(() => {
    onUploading?.(pending)
    return () => onUploading?.(false)
  }, [onUploading, pending])

  /**
   * The rows of «آپلودها»: files added — and a replace still queued whose item is no longer on the page (one refused for
   * an item gone says nothing worth keeping); the others are on their tiles.
   */
  const listed = uploads.filter(({ replaces, state }) => replaces === undefined || (state !== 'failed' && !guide.media.some((media) => media.id === replaces.id)))

  const change = (key: number, changes: Partial<Upload>) => setUploads((current) => current.map((upload) => (upload.key === key ? { ...upload, ...changes } : upload)))
  const drop = (key: number) => setUploads((current) => current.filter((upload) => upload.key !== key))

  /**
   * What the shop's files take with the uploads and replaces queued (a replace's old file counted as freed); null while
   * their space could not be read — the server judges the quota then.
   */
  const taken = () => (usage.bytes === null ? null : queued.reduce((sum, upload) => sum + upload.file.size - (upload.replaces ? hostBytes(upload.replaces) : 0), usage.bytes))

  /**
   * Send one file, after the guide's others or in its item's place; its row goes once it is in (or cancelled), or says
   * why the server refused it.
   */
  const send = async (upload: Upload) => {
    const { file, replaces } = upload
    const controller = new AbortController()
    going.current = controller
    change(upload.key, { state: 'sending' })
    const options = { onUploadProgress: (sent: number) => change(upload.key, { progress: sent }), signal: controller.signal, timeoutMs: UPLOAD_TIMEOUT_MS }
    try {
      if (replaces === undefined) {
        const answer = await api.post(`/tutorials/guides/${guide.id}/media`, { file }, options)
        drop(upload.key)
        tutorials.putMedia(guide, answer.media, { added: true })
        toast.success(`«${isolate(file.name)}» آپلود شد`)
      } else {
        const answer = await api.post(`/tutorials/media/${replaces.id}/replace`, { file }, options)
        arrived.current = answer.media.id
        drop(upload.key)
        tutorials.putReplaced(guide, replaces.id, answer.media)
        toast.success('فایل جایگزین شد')
      }
    } catch (error) {
      // Its item was deleted elsewhere meanwhile: gone when the request came (404), or while it was being taken in (422 status).
      const gone = replaces !== undefined && (stateChanged(error) || (error instanceof ApiError && error.status === 404))
      // One that ended without the API's answer may have landed all the same (cancelled once its bytes were in, timed
      // out, cut off): the guide is read again, so the new item shows and is not uploaded twice. A replace is read again
      // whatever ended it — refused after its new item was in, or its item gone (the old tile leaves).
      if (replaces !== undefined || controller.signal.aborted || unanswered(error)) tutorials.refetch()
      // Cancelled: it goes without a word.
      if (controller.signal.aborted) drop(upload.key)
      // Its tile leaves with the read: the refusal is said apart.
      else if (gone) {
        drop(upload.key)
        toastFailure(error, 'فایل جایگزین نشد')
      } else change(upload.key, { state: 'failed', error: failureOf(error, file) })
    } finally {
      going.current = null
    }
  }

  /** Send the queued files one after another, in the order picked; a second call while it runs adds nothing but the files. */
  const drain = async () => {
    if (draining.current) return
    draining.current = true
    try {
      for (let upload = waiting.current.shift(); upload !== undefined; upload = waiting.current.shift()) await send(upload)
    } finally {
      draining.current = false
    }
  }

  /** Files picked: each checked against what is left — places, the host's limit, the quota — and queued, or refused at once. */
  const pick = (files: File[]) => {
    let places = room
    let bytes = taken()
    const picked = files.map((file): Upload => {
      const problem = places <= 0 ? `«${isolate(file.name)}» آپلود نشد: هر آموزش حداکثر ${formatNumber(limits.media)} رسانه دارد.` : uploadProblem(file, tree, bytes)
      if (problem === null) {
        places--
        if (bytes !== null) bytes += file.size
      }
      return { key: next.current++, file, state: problem === null ? 'waiting' : 'failed', progress: 0, error: problem ?? undefined }
    })
    setUploads((current) => [...current, ...picked])
    waiting.current.push(...picked.filter((upload) => upload.state === 'waiting'))
    void drain()
  }

  /**
   * A file picked to take an item's file's place: checked as an upload is — the old file's room counted as freed — and
   * queued with the uploads, or refused on the item's tile.
   */
  const replace = (media: TutorialMedia, file: File) => {
    const problem = uploadProblem(file, tree, taken(), hostBytes(media))
    const upload: Upload = { key: next.current++, file, replaces: media, state: problem === null ? 'waiting' : 'failed', progress: 0, error: problem ?? undefined }
    // A refusal the tile still shows gives way to the new pick.
    setUploads((current) => [...current.filter((row) => row.state !== 'failed' || row.replaces?.id !== media.id), upload])
    if (problem !== null) return
    waiting.current.push(upload)
    void drain()
  }

  /** A row's ✕: the upload or replace under way given up, one waiting taken out of the queue, a refusal put away. */
  const cancel = (upload: Upload) => {
    if (upload.state === 'sending') {
      going.current?.abort()
      return
    }
    waiting.current = waiting.current.filter((row) => row.key !== upload.key)
    drop(upload.key)
  }

  // Leaving the guide gives up the upload under way and the ones waiting.
  useEffect(
    () => () => {
      waiting.current = []
      going.current?.abort()
    },
    [],
  )

  // An item deleted: the focus, lost with the delete that went, goes to the next item's delete (the one before it at the
  // end), or to the upload once none is left.
  useEffect(() => {
    const gone = deleting.current
    if (gone === null || guide.media.some((media) => media.id === gone.id)) return
    deleting.current = null
    if (!focusLost()) return
    const removes = [...(list.current?.querySelectorAll<HTMLElement>('[data-remove]') ?? [])]
    ;(removes[Math.min(gone.index, removes.length - 1)] ?? box.current?.querySelector<HTMLElement>('[data-upload]'))?.focus()
  }, [guide.media])

  // A file replaced: the focus, lost with the old item's tile, goes to the new one's «جایگزینی فایل».
  useEffect(() => {
    const id = arrived.current
    if (id === null || !guide.media.some((media) => media.id === id)) return
    arrived.current = null
    if (focusLost()) list.current?.querySelector<HTMLElement>(`[data-replace="${id}"]`)?.focus()
  }, [guide.media])

  // An item's words saved or put away: the focus, lost with the form that went, goes back to its edit.
  useEffect(() => {
    const was = lastEditing.current
    lastEditing.current = editing
    if (was !== null && editing === null && focusLost()) list.current?.querySelector<HTMLElement>(`[data-edit="${was}"]`)?.focus()
  }, [editing])

  // A link added or put away: the focus, lost with its form, goes back to «افزودن لینک».
  useEffect(() => {
    const was = wasAddingLink.current
    wasAddingLink.current = addingLink
    if (was && !addingLink && focusLost()) box.current?.querySelector<HTMLElement>('[data-add-link]')?.focus()
  }, [addingLink])

  const move = (index: number, delta: -1 | 1) => {
    const ids = swapped(
      guide.media.map((media) => media.id),
      index,
      delta,
    )
    if (ids) tutorials.reorderMedia.mutate({ guide, ids })
  }

  return (
    <div className="grid content-start gap-5">
      <p className="text-footnote leading-relaxed text-muted-foreground">
        ربات عکس‌ها و ویدیوها را پیش از متن آموزش می‌فرستد (دو تا یا بیشتر با هم در یک آلبوم)، GIF و فایل‌ها را یکی‌یکی، و هر لینک دکمه‌ای زیر متن می‌شود. مینی‌اپ و وب‌سایت همه را کنار آموزش نشان
        می‌دهند. هر تغییر همان لحظه ذخیره می‌شود. فایل یک رسانه را با «جایگزینی فایل» روی کارتش عوض کنید؛ توضیح و جایش در آموزش همان می‌ماند.
      </p>

      {/* Files dropped on the box are picked as the button picks them — on a full guide too, which pick() refuses in words:
          a file dropped where none is taken would open in the browser's tab instead. */}
      <div
        ref={box}
        role="group"
        aria-label="افزودن رسانه"
        className={cn('grid gap-3 rounded-xl border border-dashed p-4 transition-colors duration-150', dragging ? 'border-selected bg-info-soft/30' : 'border-border-strong')}
        onDragOver={(event) => {
          if (!event.dataTransfer.types.includes('Files')) return
          event.preventDefault()
          setDragging(true)
        }}
        onDragLeave={() => setDragging(false)}
        onDrop={(event) => {
          setDragging(false)
          if (event.dataTransfer.files.length === 0) return
          event.preventDefault()
          pick([...event.dataTransfer.files])
        }}
      >
        <div className="flex flex-wrap items-center gap-2">
          <FileInput ref={input} multiple aria-label="انتخاب فایل برای آپلود" onPick={pick} />
          {/* A tile's «جایگزینی فایل» opens this one: a single file, for the item it names. */}
          <FileInput
            ref={replaceInput}
            aria-label="انتخاب فایل تازه برای جایگزینی"
            onPick={([file]) => {
              const media = replacing.current
              replacing.current = null
              if (file !== undefined && media !== null) replace(media, file)
            }}
          />
          {/* On a phone they are 44px tall: wrapped one above the other, a finger's press each. */}
          <Button variant="secondary" icon={Upload} aria-disabled={room <= 0} data-upload="" onClick={() => input.current?.click()} className="max-md:h-11">
            آپلود عکس، ویدیو یا فایل
          </Button>
          <Button variant="ghost" icon={Link2} aria-disabled={room <= 0 || addingLink} data-add-link="" onClick={() => setAddingLink(true)} className="max-md:h-11">
            افزودن لینک
          </Button>
          <span className={cn('ms-auto text-footnote tabular', room <= 0 ? 'text-warning' : 'text-muted-foreground')}>
            {formatNumber(guide.media.length)} از {formatNumber(limits.media)} رسانه
          </span>
        </div>
        <p className="text-caption leading-relaxed text-muted-foreground">
          عکس (<bdi dir="ltr">JPG</bdi>، <bdi dir="ltr">PNG</bdi>، <bdi dir="ltr">WebP</bdi>) تا {formatBytes(limits.photo_bytes)}؛ ویدیو (<bdi dir="ltr">MP4</bdi>) و <bdi dir="ltr">GIF</bdi> تا{' '}
          {formatBytes(limits.video_bytes)}؛ فایل‌های دیگر مثل <bdi dir="ltr">APK</bdi> یا <bdi dir="ltr">PDF</bdi> تا {formatBytes(limits.document_bytes)}.
          {limits.upload_bytes > 0 && limits.upload_bytes < Math.max(limits.video_bytes, limits.document_bytes) && (
            <> هاست این فروشگاه فایل بزرگ‌تر از {formatBytes(limits.upload_bytes)} را نمی‌پذیرد.</>
          )}{' '}
          {/* A finger has nothing to drop: said where a mouse is. */}
          <span className="pointer-coarse:hidden">فایل‌ها را می‌توانید روی همین کادر هم رها کنید. </span>
          ویدیوی بزرگ‌تر را در ربات بفرستید یا لینکش را بگذارید.
        </p>
        {usage.quota !== null && <UsageLine usage={usage} />}

        {listed.length > 0 && (
          <ul className="grid gap-2" aria-label="آپلودها">
            {listed.map((upload) => (
              <li key={upload.key}>
                <UploadRow upload={upload} onCancel={() => cancel(upload)} />
              </li>
            ))}
          </ul>
        )}

        {addingLink && (
          <LinkForm
            guide={guide}
            onCancel={() => setAddingLink(false)}
            onSaved={(media) => {
              tutorials.putMedia(guide, media)
              setAddingLink(false)
            }}
          />
        )}
      </div>

      {guide.media.length === 0 ? (
        <EmptyState compact icon={Images} title="هنوز رسانه‌ای نیست" description="یک عکس از مراحل، یک ویدیوی کوتاه، فایل نصبی برنامه یا لینک یک ویدیو در یوتیوب یا آپارات." />
      ) : (
        <ul ref={list} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" aria-label="رسانه‌های آموزش">
          {guide.media.map((media, index) => {
            const label = `رسانه ${formatNumber(index + 1)}`
            const replacement = uploads.find((upload) => upload.replaces?.id === media.id)
            return editing === media.id ? (
              <li key={media.id} className="min-w-0 sm:col-span-2 lg:col-span-3">
                <ItemBoundary label={label} resetKey={media}>
                  <MediaForm
                    media={media}
                    onCancel={() => setEditing(null)}
                    onSaved={(saved) => {
                      tutorials.putMedia(guide, saved)
                      setEditing(null)
                    }}
                  />
                </ItemBoundary>
              </li>
            ) : (
              <li key={media.id} className="min-w-0">
                <ItemBoundary label={label} className="h-full" resetKey={media}>
                  <MediaTile
                    media={media}
                    index={index}
                    count={guide.media.length}
                    held={orderHeld}
                    removing={removing === media.id}
                    replacement={replacement}
                    tutorials={tutorials}
                    guide={guide}
                    onMove={(delta) => move(index, delta)}
                    onEdit={() => setEditing(media.id)}
                    onRemove={() => setRemoving(media.id)}
                    onKeep={() => setRemoving(null)}
                    onDelete={() => {
                      deleting.current = { id: media.id, index }
                    }}
                    onReplace={() => {
                      replacing.current = media
                      replaceInput.current?.click()
                    }}
                    onCancelReplace={() => {
                      if (replacement) cancel(replacement)
                    }}
                  />
                </ItemBoundary>
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}

/**
 * A picked file's row — in «آپلودها», or on the tile whose file it replaces —: its name and size, its progress while it
 * goes, the way to cancel it — or why it was refused.
 */
function UploadRow({ upload, onCancel }: { upload: Upload; onCancel: () => void }) {
  const failed = upload.state === 'failed'
  const name = isolate(upload.file.name)

  return (
    <div className={cn('grid gap-1.5 rounded-lg border px-3 py-2', failed ? 'border-danger-line/70 bg-danger-soft/30' : 'border-border')}>
      <div className="flex items-center gap-2">
        <FileName name={upload.file.name} className="flex-1 text-footnote" />
        <span className="shrink-0 text-caption text-muted-foreground tabular">
          {upload.state === 'sending'
            ? `${formatPercent(upload.progress * 100)} از ${formatBytes(upload.file.size)}`
            : upload.state === 'waiting'
              ? `در صف · ${formatBytes(upload.file.size)}`
              : formatBytes(upload.file.size)}
        </span>
        <IconButton
          aria-label={failed ? `بستن خطای ${name}` : upload.replaces ? `لغو جایگزینی با ${name}` : `لغو آپلود ${name}`}
          className="size-7 rounded-md max-md:size-9"
          data-cancel=""
          onClick={onCancel}
        >
          <X className="size-3.5" aria-hidden />
        </IconButton>
      </div>
      {upload.state === 'sending' && <ProgressBar label={`آپلود ${name}`} value={Math.round(upload.progress * 100)} max={100} />}
      {failed && (
        <p role="alert" className="text-footnote text-danger">
          {upload.error}
        </p>
      )}
    </div>
  )
}

interface MediaTileProps {
  media: TutorialMedia
  index: number
  count: number
  held: boolean
  removing: boolean
  /** A file picked to take its file's place: waiting its turn, going, or refused. */
  replacement: Upload | undefined
  tutorials: Tutorials
  guide: TutorialGuide
  onMove: (delta: -1 | 1) => void
  onEdit: () => void
  onRemove: () => void
  onKeep: () => void
  /** The delete is confirmed: it goes now. */
  onDelete: () => void
  /** Pick the file that takes its file's place. */
  onReplace: () => void
  /** The replace's ✕: given up, or its refusal put away. */
  onCancelReplace: () => void
}

/** An item's name on a line of its own: a file's as FileName draws it, a link's button text set apart; cut short, whole on hover. */
function ItemName({ media, name, className }: { media: TutorialMedia; name: string; className?: string }) {
  if (media.kind !== 'link') return <FileName name={name} className={className} />

  return (
    <bdi dir="auto" title={name} className={cn('min-w-0 truncate text-start', className)}>
      {name}
    </bdi>
  )
}

/**
 * One media item: its preview, what it is, its caption, its place, its edit, its file's replace (a file item's) and its
 * delete (asked on the tile — the focus goes to the question's «انصراف», and back to the delete when it is put away). A
 * replace waiting or going holds the tile: its progress and its ✕ stand in for the buttons until it is done.
 */
function MediaTile({ media, index, count, held, removing, replacement, tutorials, guide, onMove, onEdit, onRemove, onKeep, onDelete, onReplace, onCancelReplace }: MediaTileProps) {
  const name = mediaName(media)
  const said = isolate(name)
  const caption = media.caption === null ? '' : plainText(media.caption)
  const remove = tutorials.removeMedia
  const tile = useRef<HTMLDivElement>(null)
  const asked = useRef(removing)
  const busy = replacement !== undefined && replacement.state !== 'failed'
  const phase = replacement === undefined ? 'none' : busy ? 'busy' : 'refused'
  const lastPhase = useRef(phase)

  useEffect(() => {
    if (asked.current === removing) return
    asked.current = removing
    if (!removing && focusLost()) tile.current?.querySelector<HTMLElement>('[data-remove]')?.focus()
  }, [removing])

  // A replace begun, given up, refused or its refusal put away: the focus, lost with the buttons or the row that went,
  // goes to the replace's ✕ while it waits or goes — else back to «جایگزینی فایل».
  useEffect(() => {
    if (lastPhase.current === phase) return
    lastPhase.current = phase
    if (focusLost()) tile.current?.querySelector<HTMLElement>(phase === 'busy' ? '[data-cancel]' : '[data-replace]')?.focus()
  }, [phase])

  return (
    <div ref={tile} className="flex h-full min-w-0 flex-col overflow-hidden rounded-xl border border-border bg-card">
      <MediaPreview media={media} name={name} />
      <div className="grid gap-1.5 p-3">
        <div className="flex flex-wrap items-center gap-1.5">
          <Badge variant="outline">{MEDIA_KINDS[media.kind].label}</Badge>
          {inBotOnly(media) && <BotOnlyBadge />}
          {fileMissing(media) && <MissingBadge />}
          {checkFailed(media) && <CheckFailedBadge />}
          {sentAsFile(media) && <AsFileBadge />}
          {media.size !== null && <span className="text-caption text-muted-foreground tabular">{formatBytes(media.size)}</span>}
        </div>
        <ItemName media={media} name={name} className="text-footnote font-medium" />
        <p className={cn('line-clamp-2 text-caption leading-relaxed', caption === '' ? 'text-faint' : 'text-muted-foreground')}>{caption === '' ? 'بدون توضیح' : caption}</p>
      </div>
      <div className="mt-auto">
        {replacement && (
          <div className="grid gap-1.5 border-t border-border p-2">
            {busy && <p className="px-1 text-caption text-muted-foreground">جایگزینی فایل؛ توضیح و جای این رسانه همان می‌ماند.</p>}
            <UploadRow upload={replacement} onCancel={onCancelReplace} />
          </div>
        )}
        {busy ? null : removing ? (
          <div className="grid gap-2 border-t border-border bg-danger-soft/30 px-3 py-2.5" role="group" aria-label={`حذف ${said}`}>
            <p className="text-footnote">این رسانه حذف شود؟ {media.kind !== 'link' && 'فایل آن هم پاک می‌شود و برنمی‌گردد.'}</p>
            <FormError message={remove.error && remove.variables?.media.id === media.id ? messageOf(remove.error) : null} failure={remove.error} />
            <ConfirmActions
              size="sm"
              confirmLabel="حذف"
              destructive
              focusCancel
              busy={remove.isPending && remove.variables.media.id === media.id}
              onCancel={() => {
                remove.reset()
                onKeep()
              }}
              onConfirm={() => {
                onDelete()
                remove.mutate(
                  { guide, media },
                  {
                    onSuccess: () => {
                      toast.success('رسانه حذف شد')
                      onKeep()
                    },
                  },
                )
              }}
            />
          </div>
        ) : (
          <div className="flex items-center gap-1 border-t border-border px-2 py-1.5">
            <OrderControls label={said} index={index} count={count} held={held} onMove={onMove} />
            {/* On a phone they are 36px apart and 8px between: a finger's 44px press each, not over the next. */}
            <div className="ms-auto flex items-center gap-0.5 max-md:gap-2">
              {media.kind !== 'link' && (
                <IconButton
                  aria-label={`جایگزینی فایل ${said}`}
                  title="جایگزینی فایل: توضیح و جای رسانه همان می‌ماند"
                  className="size-7 rounded-md max-md:size-9"
                  data-replace={media.id}
                  onClick={onReplace}
                >
                  <Replace className="size-3.5" aria-hidden />
                </IconButton>
              )}
              <IconButton aria-label={`ویرایش ${said}`} className="size-7 rounded-md max-md:size-9" data-edit={media.id} onClick={onEdit}>
                <Pencil className="size-3.5" aria-hidden />
              </IconButton>
              <IconButton
                aria-label={`حذف ${said}`}
                className="size-7 rounded-md text-danger max-md:size-9"
                data-remove=""
                onClick={() => {
                  remove.reset()
                  onRemove()
                }}
              >
                <Trash2 className="size-3.5" aria-hidden />
              </IconButton>
            </div>
          </div>
        )}
      </div>
    </div>
  )
}

/**
 * What an item looks like: the picture, the video to play, the file to download, the link — or why there is nothing to
 * show (a file whose place could not be checked this time, with the way to read it again).
 */
function MediaPreview({ media, name }: { media: TutorialMedia; name: string }) {
  const box = 'relative grid aspect-video w-full place-items-center overflow-hidden bg-fill'

  if (media.kind === 'link') {
    return (
      <div className={cn(box, 'content-center gap-2 px-4 text-center')}>
        <Link2 className="size-6 text-muted-foreground" aria-hidden />
        {media.url && (
          <TextLink href={media.url} className="max-w-full truncate text-caption">
            <bdi dir="ltr">{media.url}</bdi>
          </TextLink>
        )}
      </div>
    )
  }

  if (media.check_failed) {
    return (
      <div className={cn(box, 'content-center gap-2 px-4 text-center')}>
        <TriangleAlert className="size-6 text-warning" aria-hidden />
        <p className="text-caption text-muted-foreground">وضعیت فایل خوانده نشد</p>
        <ReadAgain />
      </div>
    )
  }

  if (!media.has_file) {
    const botOnly = media.in_telegram
    const Icon = botOnly ? Send : CloudOff
    return (
      <div className={cn(box, 'content-center gap-2 px-4 text-center')}>
        <Icon className={cn('size-6', botOnly ? 'text-info' : 'text-danger')} aria-hidden />
        <p className="text-caption text-muted-foreground">
          {botOnly ? 'این فایل در تلگرام است؛ ربات آن را می‌فرستد و اینجا پیش‌نمایش ندارد.' : 'فایل این رسانه دیگر نیست؛ با «جایگزینی فایل» دوباره آپلودش کنید.'}
        </p>
      </div>
    )
  }

  const src = mediaFile(media)
  if (media.kind === 'photo' || (media.kind === 'animation' && media.mime === 'image/gif')) {
    return (
      <div className={box}>
        <img src={src} alt={name} loading="lazy" className="absolute inset-0 size-full object-contain" />
      </div>
    )
  }
  if (media.kind === 'video' || media.kind === 'animation') {
    return (
      <div className={cn(box, 'bg-black')}>
        <video
          src={src}
          controls
          preload="metadata"
          playsInline
          muted={media.kind === 'animation'}
          loop={media.kind === 'animation'}
          className="absolute inset-0 size-full object-contain"
          aria-label={name}
        />
      </div>
    )
  }

  return (
    <div className={cn(box, 'content-center gap-2 px-4 text-center')}>
      <FileText className="size-7 text-muted-foreground" aria-hidden />
      <a
        href={src}
        download={media.file_name ?? true}
        className="inline-flex items-center gap-1 rounded-sm text-caption text-link underline-offset-4 outline-none hover:underline focus-visible:focus-ring"
      >
        <Download className="size-3.5" aria-hidden />
        دانلود فایل
      </a>
    </div>
  )
}

/** A media item's words as its two forms hold them: a link's address and button text, and any item's caption. */
interface MediaDraft {
  url: string
  label: string
  caption: string
}

/** Why a link's address or button text cannot go, each under its field; null when both may. */
function linkProblems({ url, label }: MediaDraft): FieldErrors | null {
  const errors: FieldErrors = {}
  const problem = url.trim() === '' ? 'آدرس را بنویسید.' : webAddressProblem(url.trim())
  if (problem !== null) errors.url = [problem]
  if ([...label.trim()].length > GUIDE_MEDIA.LABEL_MAX) errors.label = [LABEL_TOO_LONG]
  return Object.keys(errors).length > 0 ? errors : null
}

/** A link's address and button text as the API takes them: a blank text is none (LINK_LABEL shows). */
function linkFields({ url, label }: MediaDraft): { url: string; label: string | null } {
  return { url: url.trim(), label: label.trim() || null }
}

/** A caption as the API takes it: a blank one is none. */
function captionOf({ caption }: MediaDraft): string | null {
  return caption.trim() === '' ? null : caption
}

interface LinkFormProps {
  guide: TutorialGuide
  onCancel: () => void
  onSaved: (media: TutorialMedia) => void
}

/** A link to add to a guide: its address (http or https), its button's text and a caption. */
function LinkForm({ guide, onCancel, onSaved }: LinkFormProps) {
  const { values, set, error, setErrors, formError, failure, busy, dirty, submit } = useForm({ url: '', label: '', caption: '' })
  useUnsavedGuard(dirty && !busy)

  const save = async (event: FormEvent) => {
    event.preventDefault()
    const problems = linkProblems(values)
    if (problems !== null) {
      setErrors(problems)
      return
    }
    const data = await submit(() => api.post(`/tutorials/guides/${guide.id}/media`, { kind: 'link', ...linkFields(values), caption: captionOf(values) }))
    if (data) {
      toast.success('لینک اضافه شد')
      onSaved(data.media)
    }
  }

  return (
    <form onSubmit={(event) => void save(event)} noValidate className="grid gap-4 rounded-lg border border-border bg-card p-3" aria-label="افزودن لینک">
      <div className="grid gap-4 sm:grid-cols-2">
        <Field id="media_link_url" label="آدرس" error={error('url')} hint="ویدیویی در یوتیوب یا آپارات، پستی در کانال، یا فایلی جای دیگر.">
          <Input dir="ltr" type="url" inputMode="url" value={values.url} onChange={(e) => set('url', e.target.value)} placeholder="https://" className="text-left" autoFocus />
        </Field>
        <Field id="media_link_label" label="نام دکمه" optional error={error('label')} hint={`خالی بماند: «${LINK_LABEL}».`}>
          <Input value={values.label} onChange={(e) => set('label', e.target.value)} placeholder={LINK_LABEL} />
        </Field>
      </div>
      <HtmlField
        id="media_link_caption"
        label="توضیح"
        optional
        rows={2}
        limit={GUIDE_MEDIA.CAPTION_MAX}
        value={values.caption}
        onChange={(caption) => set('caption', caption)}
        error={error('caption')}
      />
      <FormError message={formError} failure={failure} />
      <div className="flex flex-wrap justify-end gap-2">
        <Button variant="secondary" onClick={onCancel} disabled={busy} className="max-md:h-11">
          انصراف
        </Button>
        <Button type="submit" icon={Link2} busy={busy} className="max-md:h-11">
          افزودن لینک
        </Button>
      </div>
    </form>
  )
}

interface MediaFormProps {
  /** The item as the tree holds it now (useRowForm). */
  media: TutorialMedia
  onCancel: () => void
  onSaved: (media: TutorialMedia) => void
}

/** A media item's words: its caption — and a link's address and button text. */
function MediaForm({ media, onCancel, onSaved }: MediaFormProps) {
  const link = media.kind === 'link'
  const { values, set, revert, error, setErrors, formError, failure, busy, dirty, elsewhere, opened, submit } = useRowForm(
    media,
    { url: media.url ?? '', label: media.label ?? '', caption: media.caption ?? '' },
    { list: queryKeys.tutorials },
  )
  useUnsavedGuard(dirty && !busy)
  const name = mediaName(media)
  const form = useRef<HTMLFormElement>(null)

  // It takes the place of the tile whose edit was pressed: the focus goes to its first field (a link's address, else the caption).
  useEffect(() => form.current?.querySelector<HTMLElement>('input, textarea')?.focus(), [])

  const save = async (event: FormEvent) => {
    event.preventDefault()
    const problems = link ? linkProblems(values) : null
    if (problems !== null) {
      setErrors(problems)
      return
    }
    const caption = captionOf(values)
    const data = await submit(() => api.put(`/tutorials/media/${media.id}`, { ...(link ? linkFields(values) : {}), caption, ...opened }))
    if (data) {
      toast.success('رسانه ذخیره شد')
      onSaved(data.media)
    }
  }

  return (
    <form ref={form} onSubmit={(event) => void save(event)} noValidate className="grid gap-4 rounded-xl border border-selected/60 bg-card p-3" aria-label={`ویرایش ${isolate(name)}`}>
      <div className="flex items-center gap-2 text-body font-medium">
        <Badge variant="outline">{MEDIA_KINDS[media.kind].label}</Badge>
        <ItemName media={media} name={name} />
      </div>
      {link && (
        <div className="grid gap-4 sm:grid-cols-2">
          <Field id={`media_${media.id}_url`} label="آدرس" error={error('url')}>
            <Input dir="ltr" type="url" inputMode="url" value={values.url} onChange={(e) => set('url', e.target.value)} className="text-left" />
          </Field>
          <Field id={`media_${media.id}_label`} label="نام دکمه" optional error={error('label')} hint={`خالی بماند: «${LINK_LABEL}».`}>
            <Input value={values.label} onChange={(e) => set('label', e.target.value)} placeholder={LINK_LABEL} />
          </Field>
        </div>
      )}
      <HtmlField
        id={`media_${media.id}_caption`}
        label="توضیح"
        optional
        rows={2}
        limit={GUIDE_MEDIA.CAPTION_MAX}
        value={values.caption}
        onChange={(caption) => set('caption', caption)}
        error={error('caption')}
        hint={link ? 'مینی‌اپ و وب‌سایت آن را کنار لینک نشان می‌دهند.' : 'زیر همین عکس، ویدیو یا فایل نشان داده می‌شود؛ با «جایگزینی فایل» روی کارت رسانه هم همان می‌ماند.'}
      />
      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      <FormError message={formError} failure={failure} />
      <div className="flex flex-wrap justify-end gap-2">
        <Button variant="secondary" onClick={onCancel} disabled={busy} className="max-md:h-11">
          انصراف
        </Button>
        <Button type="submit" busy={busy} aria-disabled={!dirty} className="max-md:h-11">
          ذخیره
        </Button>
      </div>
    </form>
  )
}
