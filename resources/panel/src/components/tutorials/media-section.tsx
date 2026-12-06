import { useEffect, useRef, useState, type FormEvent } from 'react'
import { CloudOff, Download, FileText, Images, Link2, Pencil, Send, Trash2, Upload, X } from 'lucide-react'
import { toast } from 'sonner'
import { HtmlField } from '@/components/bot-texts/html-field'
import { plainText } from '@/components/bot-texts/telegram-html'
import { EmptyState } from '@/components/empty-state'
import { Field } from '@/components/field'
import { FormError } from '@/components/form-footer'
import { IconButton } from '@/components/icon-button'
import { useHoldOpen } from '@/components/modal'
import { OrderControls } from '@/components/order-controls'
import { ProgressBar } from '@/components/progress-bar'
import { TextLink } from '@/components/text-link'
import { webAddressProblem } from '@/components/tutorials/links-editor'
import { AsFileBadge, BotOnlyBadge, fileMissing, inBotOnly, MissingBadge, sentAsFile } from '@/components/tutorials/media-hints'
import { LINK_LABEL, mediaFile, UsageLine } from '@/components/tutorials/parts'
import { uploadProblem } from '@/components/tutorials/upload-check'
import { swapped, type Tutorials } from '@/components/tutorials/use-tutorials'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, ApiError } from '@/lib/api'
import type { TutorialGuide, TutorialMedia, TutorialMediaKind, TutorialsResponse } from '@/lib/api-types'
import { messageOf } from '@/lib/failure'
import { formatBytes, formatNumber, formatPercent } from '@/lib/format'
import { useForm } from '@/lib/use-form'
import { useUnloadGuard, useUnsavedGuard } from '@/lib/use-unsaved-guard'
import { cn } from '@/lib/utils'

/** The most characters a caption shows (the server's limit, as Telegram counts them). */
const CAPTION_LIMIT = 1024
/** The longest a link's button name may be, and the server's words for one past it (GuideMedia::label()). */
const LABEL_MAX = 64
const LABEL_TOO_LONG = `نام دکمه حداکثر ${formatNumber(LABEL_MAX)} کاراکتر است.`
/** How long an upload may take: a 50 MB video over a slow connection takes minutes, not the panel's usual 90 seconds. */
const UPLOAD_TIMEOUT_MS = 15 * 60_000

/** Each kind's name, on its tile. */
const KIND_LABELS: Record<TutorialMediaKind, string> = { photo: 'عکس', video: 'ویدیو', animation: 'GIF', document: 'فایل', link: 'لینک' }

/** A file picked to upload: waiting its turn, going (its share sent), or refused — before it went, or by the server. */
interface Upload {
  key: number
  file: File
  state: 'waiting' | 'sending' | 'failed'
  progress: number
  error?: string
}

interface MediaSectionProps {
  /** The guide as the tree holds it now. */
  guide: TutorialGuide
  tree: TutorialsResponse
  tutorials: Tutorials
  /** Told whether an upload is under way or waiting its turn: the dialog around it stays open meanwhile, whichever way out. */
  onUploading?: (pending: boolean) => void
}

/** Whether the focus went with what held it (a button or a form taken off the page): on nothing, or on what is gone. */
function focusLost(): boolean {
  const active = document.activeElement
  return active === null || active === document.body || !active.isConnected
}

/** Why a file did not go, in a sentence that names it: a web server's or a proxy's own refusal of its size said plainly. */
function failureOf(error: unknown, file: File): string {
  // PHP's own refusal of a body past its limit is the API's, in words; this one comes from in front of PHP.
  if (error instanceof ApiError && error.status === 413 && error.facts.foreign) {
    return `هاست فایلی به حجم «${file.name}» (${formatBytes(file.size)}) را نپذیرفت. فایل کوچک‌تری آپلود کنید، ویدیو را در ربات بفرستید یا لینکش را بگذارید؛ یا از پشتیبانی هاست بخواهید آپلود فایل بزرگ‌تر را مجاز کند.`
  }
  return messageOf(error, 'file')
}

/**
 * A guide's media, each change saved at once: files uploaded one after another — each checked against its limits first,
 * its progress shown, cancellable —, links added with their button's text, each item previewed (a picture, a video to
 * play, a file to download, a link), its caption edited, moved, deleted (asked first, on its tile). Items only the bot
 * can send, and files gone, say so.
 */
export function MediaSection({ guide, tree, tutorials, onUploading }: MediaSectionProps) {
  const { limits, usage } = tree
  const box = useRef<HTMLDivElement>(null)
  const list = useRef<HTMLUListElement>(null)
  /** The item being deleted, and its place: the focus goes to its neighbour once it is gone. */
  const deleting = useRef<{ id: number; index: number } | null>(null)
  const lastEditing = useRef<number | null>(null)
  const input = useRef<HTMLInputElement>(null)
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
  const room = limits.media - guide.media.length - queued.length
  // An upload under way (or waiting its turn) holds the dialog and the tab: closing either would cut it short.
  const pending = queued.length > 0
  useHoldOpen(pending)
  useUnloadGuard(pending)
  useEffect(() => {
    onUploading?.(pending)
    return () => onUploading?.(false)
  }, [onUploading, pending])

  const change = (key: number, changes: Partial<Upload>) => setUploads((current) => current.map((upload) => (upload.key === key ? { ...upload, ...changes } : upload)))
  const drop = (key: number) => setUploads((current) => current.filter((upload) => upload.key !== key))

  /** Send one file; its row goes once it is in (or cancelled), or says why the server refused it. */
  const send = async (upload: Upload) => {
    const controller = new AbortController()
    going.current = controller
    change(upload.key, { state: 'sending' })
    try {
      const answer = await api.post(
        `/tutorials/guides/${guide.id}/media`,
        { file: upload.file },
        { onUploadProgress: (sent) => change(upload.key, { progress: sent }), signal: controller.signal, timeoutMs: UPLOAD_TIMEOUT_MS },
      )
      drop(upload.key)
      tutorials.putMedia(guide, answer.media, { added: true })
      toast.success(`«${upload.file.name}» آپلود شد`)
    } catch (error) {
      // Cancelled: it goes without a word.
      if (controller.signal.aborted) drop(upload.key)
      else change(upload.key, { state: 'failed', error: failureOf(error, upload.file) })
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
    let taken = usage.bytes + queued.reduce((sum, upload) => sum + upload.file.size, 0)
    const picked = files.map((file): Upload => {
      const problem = places <= 0 ? `«${file.name}» آپلود نشد: هر آموزش حداکثر ${formatNumber(limits.media)} رسانه دارد.` : uploadProblem(file, tree, taken)
      if (problem === null) {
        places--
        taken += file.size
      }
      return { key: next.current++, file, state: problem === null ? 'waiting' : 'failed', progress: 0, error: problem ?? undefined }
    })
    setUploads((current) => [...current, ...picked])
    waiting.current.push(...picked.filter((upload) => upload.state === 'waiting'))
    void drain()
  }

  /** A row's ✕: the upload under way given up, one waiting taken out of the queue, a refusal put away. */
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

  // An item's words saved or put away: the focus, lost with the form that went, goes back to its edit.
  useEffect(() => {
    const was = lastEditing.current
    lastEditing.current = editing
    if (was !== null && editing === null && focusLost()) list.current?.querySelector<HTMLElement>(`[data-edit="${was}"]`)?.focus()
  }, [editing])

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
      <div className="grid gap-1">
        <p className="text-footnote leading-relaxed text-muted-foreground">
          ربات عکس‌ها و ویدیوها را پیش از متن آموزش می‌فرستد (دو تا یا بیشتر با هم در یک آلبوم)، GIF و فایل‌ها را یکی‌یکی، و هر لینک دکمه‌ای زیر متن می‌شود. مینی‌اپ و وب‌سایت همه را کنار آموزش نشان
          می‌دهند. هر تغییر همان لحظه ذخیره می‌شود.
        </p>
      </div>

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
          <input
            ref={input}
            type="file"
            multiple
            className="sr-only"
            // The button beside it opens it: no second stop for the keyboard.
            tabIndex={-1}
            aria-label="انتخاب فایل برای آپلود"
            onChange={(event) => {
              const files = [...(event.target.files ?? [])]
              event.target.value = ''
              if (files.length > 0) pick(files)
            }}
          />
          <Button variant="secondary" icon={Upload} aria-disabled={room <= 0} data-upload="" onClick={() => input.current?.click()}>
            آپلود عکس، ویدیو یا فایل
          </Button>
          <Button variant="ghost" icon={Link2} aria-disabled={room <= 0 || addingLink} onClick={() => setAddingLink(true)}>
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
          فایل‌ها را می‌توانید روی همین کادر هم رها کنید. ویدیوی بزرگ‌تر را در ربات بفرستید یا لینکش را بگذارید.
        </p>
        {usage.quota !== null && <UsageLine usage={usage} />}

        {uploads.length > 0 && (
          <ul className="grid gap-2" aria-label="آپلودها">
            {uploads.map((upload) => (
              <UploadRow key={upload.key} upload={upload} onCancel={() => cancel(upload)} />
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
          {guide.media.map((media, index) =>
            editing === media.id ? (
              <li key={media.id} className="sm:col-span-2 lg:col-span-3">
                <MediaForm
                  media={media}
                  onCancel={() => setEditing(null)}
                  onSaved={(saved) => {
                    tutorials.putMedia(guide, saved)
                    setEditing(null)
                  }}
                />
              </li>
            ) : (
              <MediaTile
                key={media.id}
                media={media}
                index={index}
                count={guide.media.length}
                held={tutorials.reorderMedia.isPending}
                removing={removing === media.id}
                tutorials={tutorials}
                guide={guide}
                onMove={(delta) => move(index, delta)}
                onEdit={() => setEditing(media.id)}
                onRemove={() => setRemoving(media.id)}
                onKeep={() => setRemoving(null)}
                onDelete={() => {
                  deleting.current = { id: media.id, index }
                }}
              />
            ),
          )}
        </ul>
      )}
    </div>
  )
}

/** A picked file's row: its name and size, its progress while it goes, the way to cancel it — or why it was refused. */
function UploadRow({ upload, onCancel }: { upload: Upload; onCancel: () => void }) {
  const failed = upload.state === 'failed'

  return (
    <li className={cn('grid gap-1.5 rounded-lg border px-3 py-2', failed ? 'border-danger-line/70 bg-danger-soft/30' : 'border-border')}>
      <div className="flex items-center gap-2">
        <bdi dir="ltr" className="min-w-0 flex-1 truncate text-start text-footnote" title={upload.file.name}>
          {upload.file.name}
        </bdi>
        <span className="shrink-0 text-caption text-muted-foreground tabular">
          {upload.state === 'sending'
            ? `${formatPercent(upload.progress * 100)} از ${formatBytes(upload.file.size)}`
            : upload.state === 'waiting'
              ? `در صف · ${formatBytes(upload.file.size)}`
              : formatBytes(upload.file.size)}
        </span>
        <IconButton aria-label={failed ? `بستن خطای ${upload.file.name}` : `لغو آپلود ${upload.file.name}`} className="size-7 rounded-md max-md:size-9" onClick={onCancel}>
          <X className="size-3.5" aria-hidden />
        </IconButton>
      </div>
      {upload.state === 'sending' && <ProgressBar label={`آپلود ${upload.file.name}`} value={Math.round(upload.progress * 100)} max={100} />}
      {failed && (
        <p role="alert" className="text-footnote text-danger">
          {upload.error}
        </p>
      )}
    </li>
  )
}

interface MediaTileProps {
  media: TutorialMedia
  index: number
  count: number
  held: boolean
  removing: boolean
  tutorials: Tutorials
  guide: TutorialGuide
  onMove: (delta: -1 | 1) => void
  onEdit: () => void
  onRemove: () => void
  onKeep: () => void
  /** The delete is confirmed: it goes now. */
  onDelete: () => void
}

/** What an item is called on its tile and its buttons: its file's name, a link's button text, else its kind. */
function nameOf(media: TutorialMedia): string {
  return (media.kind === 'link' ? (media.label ?? LINK_LABEL) : media.file_name) ?? KIND_LABELS[media.kind]
}

/**
 * One media item: its preview, what it is, its caption, its place, its edit and its delete (asked on the tile — the focus
 * goes to the question's «انصراف», and back to the delete when it is put away).
 */
function MediaTile({ media, index, count, held, removing, tutorials, guide, onMove, onEdit, onRemove, onKeep, onDelete }: MediaTileProps) {
  const name = nameOf(media)
  const caption = media.caption === null ? '' : plainText(media.caption)
  const remove = tutorials.removeMedia
  const tile = useRef<HTMLLIElement>(null)
  const asked = useRef(removing)

  useEffect(() => {
    if (asked.current === removing) return
    asked.current = removing
    if (removing) tile.current?.querySelector<HTMLElement>('[data-keep]')?.focus()
    else if (focusLost()) tile.current?.querySelector<HTMLElement>('[data-remove]')?.focus()
  }, [removing])

  return (
    <li ref={tile} className="grid min-w-0 content-start overflow-hidden rounded-xl border border-border bg-card">
      <MediaPreview media={media} name={name} />
      <div className="grid gap-1.5 p-3">
        <div className="flex flex-wrap items-center gap-1.5">
          <Badge variant="outline">{KIND_LABELS[media.kind]}</Badge>
          {inBotOnly(media) && <BotOnlyBadge />}
          {fileMissing(media) && <MissingBadge />}
          {sentAsFile(media) && <AsFileBadge />}
          {media.size !== null && <span className="text-caption text-muted-foreground tabular">{formatBytes(media.size)}</span>}
        </div>
        <bdi dir="auto" className="truncate text-start text-footnote font-medium" title={name}>
          {name}
        </bdi>
        <p className={cn('line-clamp-2 text-caption leading-relaxed', caption === '' ? 'text-faint' : 'text-muted-foreground')}>{caption === '' ? 'بدون توضیح' : caption}</p>
      </div>
      {removing ? (
        <div className="grid gap-2 border-t border-border bg-danger-soft/30 px-3 py-2.5" role="group" aria-label={`حذف ${name}`}>
          <p className="text-footnote">این رسانه حذف شود؟ {media.kind !== 'link' && 'فایل آن هم پاک می‌شود و برنمی‌گردد.'}</p>
          <FormError message={remove.error && remove.variables?.media.id === media.id ? messageOf(remove.error) : null} />
          <div className="flex justify-end gap-2">
            <Button
              variant="secondary"
              size="sm"
              data-keep=""
              onClick={() => {
                remove.reset()
                onKeep()
              }}
            >
              انصراف
            </Button>
            <Button
              variant="destructive"
              size="sm"
              busy={remove.isPending && remove.variables.media.id === media.id}
              onClick={() => {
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
            >
              حذف
            </Button>
          </div>
        </div>
      ) : (
        <div className="mt-auto flex items-center gap-1 border-t border-border px-2 py-1.5">
          <OrderControls label={name} index={index} count={count} held={held} onMove={onMove} />
          {/* On a phone the two are 36px apart and 8px between: a finger's 44px press each, not over the other. */}
          <div className="ms-auto flex items-center gap-0.5 max-md:gap-2">
            <IconButton aria-label={`ویرایش ${name}`} className="size-7 rounded-md max-md:size-9" data-edit={media.id} onClick={onEdit}>
              <Pencil className="size-3.5" aria-hidden />
            </IconButton>
            <IconButton
              aria-label={`حذف ${name}`}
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
    </li>
  )
}

/** What an item looks like: the picture, the video to play, the file to download, the link — or why there is nothing to show. */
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

  if (!media.has_file) {
    const botOnly = media.in_telegram
    const Icon = botOnly ? Send : CloudOff
    return (
      <div className={cn(box, 'content-center gap-2 px-4 text-center')}>
        <Icon className={cn('size-6', botOnly ? 'text-info' : 'text-danger')} aria-hidden />
        <p className="text-caption text-muted-foreground">
          {botOnly ? 'این فایل در تلگرام است؛ ربات آن را می‌فرستد و اینجا پیش‌نمایش ندارد.' : 'فایل این رسانه دیگر نیست؛ حذفش کنید و دوباره آپلود کنید.'}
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

interface LinkFormProps {
  guide: TutorialGuide
  onCancel: () => void
  onSaved: (media: TutorialMedia) => void
}

/** A link to add to a guide: its address (http or https), its button's text and a caption. */
function LinkForm({ guide, onCancel, onSaved }: LinkFormProps) {
  const { values, set, error, setErrors, formError, busy, dirty, submit } = useForm({ url: '', label: '', caption: '' })
  useUnsavedGuard(dirty && !busy)

  const save = async (event: FormEvent) => {
    event.preventDefault()
    const url = values.url.trim()
    const problem = url === '' ? 'آدرس را بنویسید.' : webAddressProblem(url)
    const long = [...values.label.trim()].length > LABEL_MAX ? LABEL_TOO_LONG : null
    if (problem !== null || long !== null) {
      setErrors({ ...(problem === null ? {} : { url: [problem] }), ...(long === null ? {} : { label: [long] }) })
      return
    }
    const data = await submit(() =>
      api.post(`/tutorials/guides/${guide.id}/media`, {
        kind: 'link',
        url,
        label: values.label.trim() === '' ? null : values.label.trim(),
        caption: values.caption.trim() === '' ? null : values.caption,
      }),
    )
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
      <HtmlField id="media_link_caption" label="توضیح" optional rows={2} limit={CAPTION_LIMIT} value={values.caption} onChange={(caption) => set('caption', caption)} error={error('caption')} />
      <FormError message={formError} />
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
  media: TutorialMedia
  onCancel: () => void
  onSaved: (media: TutorialMedia) => void
}

/** A media item's words: its caption — and a link's address and button text. */
function MediaForm({ media, onCancel, onSaved }: MediaFormProps) {
  const link = media.kind === 'link'
  const { values, set, error, setErrors, formError, busy, dirty, submit } = useForm({ url: media.url ?? '', label: media.label ?? '', caption: media.caption ?? '' })
  useUnsavedGuard(dirty && !busy)
  const name = nameOf(media)
  const form = useRef<HTMLFormElement>(null)

  // It takes the place of the tile whose edit was pressed: the focus goes to its first field (a link's address, else the caption).
  useEffect(() => form.current?.querySelector<HTMLElement>('input, textarea')?.focus(), [])

  const save = async (event: FormEvent) => {
    event.preventDefault()
    const url = values.url.trim()
    const problem = link ? (url === '' ? 'آدرس را بنویسید.' : webAddressProblem(url)) : null
    const long = link && [...values.label.trim()].length > LABEL_MAX ? LABEL_TOO_LONG : null
    if (problem !== null || long !== null) {
      setErrors({ ...(problem === null ? {} : { url: [problem] }), ...(long === null ? {} : { label: [long] }) })
      return
    }
    const caption = values.caption.trim() === '' ? null : values.caption
    const data = await submit(() => api.put(`/tutorials/media/${media.id}`, link ? { caption, url, label: values.label.trim() === '' ? null : values.label.trim() } : { caption }))
    if (data) {
      toast.success('رسانه ذخیره شد')
      onSaved(data.media)
    }
  }

  return (
    <form ref={form} onSubmit={(event) => void save(event)} noValidate className="grid gap-4 rounded-xl border border-selected/60 bg-card p-3" aria-label={`ویرایش ${name}`}>
      <p className="flex items-center gap-2 text-body font-medium">
        <Badge variant="outline">{KIND_LABELS[media.kind]}</Badge>
        <bdi dir="auto" className="min-w-0 truncate">
          {name}
        </bdi>
      </p>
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
        limit={CAPTION_LIMIT}
        value={values.caption}
        onChange={(caption) => set('caption', caption)}
        error={error('caption')}
        hint={link ? 'مینی‌اپ و وب‌سایت آن را کنار لینک نشان می‌دهند.' : 'زیر همین عکس، ویدیو یا فایل نشان داده می‌شود.'}
      />
      <FormError message={formError} />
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
