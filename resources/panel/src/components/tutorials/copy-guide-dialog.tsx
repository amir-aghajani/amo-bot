import { Copy, Info, TriangleAlert } from 'lucide-react'
import { toast } from 'sonner'
import { Callout } from '@/components/callout'
import { Field } from '@/components/field'
import { FormActions } from '@/components/form-footer'
import { Modal } from '@/components/modal'
import { hostBytes } from '@/components/tutorials/upload-check'
import { platformOf, type Tutorials } from '@/components/tutorials/use-tutorials'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { TutorialGuide, TutorialPlatform, TutorialsResponse } from '@/lib/api-types'
import { formatBytes, formatNumber } from '@/lib/format'
import { freeTitle, TITLE_MAX } from '@/lib/tutorials/copy-title'
import { useForm } from '@/lib/use-form'

interface CopyGuideDialogProps {
  guide: TutorialGuide
  tree: TutorialsResponse
  tutorials: Tutorials
  open: boolean
  onClose: () => void
  /** The copy is made: its caller opens it. */
  onCopied: (guide: TutorialGuide) => void
}

/**
 * «کپی آموزش»: a guide copied — its steps, install links, quick connect and media — onto a device of the shop, its own
 * or another, under the name suggested (the one the server would pick: the guide's own where free, else «(کپی)»,
 * «(کپی ۲)» … — left as it is, the server picks it itself) or one the admin writes. The copy is made switched off. A
 * refusal is said on its field, or above the buttons, and the dialog stays.
 */
export function CopyGuideDialog({ guide, tree, tutorials, open, onClose, onCopied }: CopyGuideDialogProps) {
  return (
    <Modal
      open={open}
      onClose={onClose}
      title={
        <>
          کپی آموزش «<bdi>{guide.title}</bdi>»
        </>
      }
      description="آموزشی تازه با همین مراحل، لینک‌های نصب، اتصال سریع و رسانه‌ها، روی همین دستگاه یا دستگاهی دیگر."
    >
      {open && <CopyForm key={guide.id} guide={guide} tree={tree} tutorials={tutorials} onClose={onClose} onCopied={onCopied} />}
    </Modal>
  )
}

/** The name a copy of `guide` takes on `platform` when the admin writes none; null when every one is taken there. */
function suggestion(guide: TutorialGuide, platform: TutorialPlatform | undefined): string | null {
  return freeTitle(
    guide.title,
    (platform?.guides ?? []).map((row) => row.title),
  )
}

/** The devices to copy to: the guide's own first, then the others in the shop's order. */
function targets(tree: TutorialsResponse, guide: TutorialGuide): TutorialPlatform[] {
  const own = platformOf(tree, guide.platform_id)
  return own ? [own, ...tree.platforms.filter((row) => row.id !== own.id)] : tree.platforms
}

/** What the guide's files on the host take — counted as an upload's check counts them —: what a copy duplicates. */
function guideBytes(guide: TutorialGuide): number {
  return guide.media.reduce((sum, media) => sum + hostBytes(media), 0)
}

interface CopyFormProps {
  guide: TutorialGuide
  tree: TutorialsResponse
  tutorials: Tutorials
  onClose: () => void
  onCopied: (guide: TutorialGuide) => void
}

/** The copy's device and name; the name suggested follows the device until the admin writes their own. */
function CopyForm({ guide, tree, tutorials, onClose, onCopied }: CopyFormProps) {
  const devices = targets(tree, guide)
  const full = (platform: TutorialPlatform) => platform.guides.length >= tree.limits.guides
  const fullWords = `این دستگاه حداکثر ${formatNumber(tree.limits.guides)} آموزش دارد؛ دستگاه دیگری را انتخاب کنید.`
  // The guide's own device, full or not: a full one says so on its field, rather than the copy going elsewhere unasked.
  const start = devices[0]
  const { values, set, patch, error, setErrors, formError, failure, busy, dirty, submit, handleSubmit } = useForm<{ platform_id: string; title: string }>(() => ({
    platform_id: start ? String(start.id) : '',
    title: suggestion(guide, start) ?? '',
  }))
  const target = platformOf(tree, Number(values.platform_id))
  const suggested = suggestion(guide, target)
  const crowded = target !== undefined && full(target)

  /** Another device: the name follows it while it is the one suggested for the device before — not one the admin wrote. */
  const pick = (platformId: string) => {
    const before = suggestion(guide, platformOf(tree, Number(values.platform_id))) ?? ''
    patch(values.title === before ? { platform_id: platformId, title: suggestion(guide, platformOf(tree, Number(platformId))) ?? '' } : { platform_id: platformId })
  }

  // An agent's shop: whether the guide's files fit what is left of its quota. The server decides; this only says so first.
  const { bytes, quota } = tree.usage
  const files = guideBytes(guide)
  const left = quota === null || bytes === null ? null : Math.max(0, quota - bytes)

  const save = handleSubmit(async () => {
    const title = values.title.trim()
    if (crowded) {
      setErrors({ platform_id: [fullWords] })
      return
    }
    if (title === '') {
      setErrors({ title: [suggested === null ? 'نامی برای کپی پیدا نشد؛ یک نام بنویسید.' : 'نام کپی را بنویسید.'] })
      return
    }
    if ([...title].length > TITLE_MAX) {
      setErrors({ title: [`نام آموزش حداکثر ${formatNumber(TITLE_MAX)} کاراکتر است.`] })
      return
    }
    // The name suggested left as it is goes unsent: the server picks the free one itself, as its database compares names
    // and with copies made meanwhile seen. Only a name the admin wrote is sent.
    const data = await submit(() => tutorials.copyGuide.mutateAsync({ guide, platform_id: Number(values.platform_id), title: title === suggested ? undefined : title }))
    if (!data) return
    // What was left out: a file found neither on the host nor in the bot, or one whose state could not be read.
    const description =
      data.left_out === 1
        ? `${formatNumber(1)} رسانه کپی نشد؛ فایلش نه روی هاست پیدا شد نه در ربات، یا وضعیتش خوانده نشد.`
        : `${formatNumber(data.left_out)} رسانه کپی نشد؛ فایلشان نه روی هاست پیدا شد نه در ربات، یا وضعیتشان خوانده نشد.`
    toast.success('کپی ساخته شد؛ خاموش است تا آماده شود', data.left_out > 0 ? { description } : undefined)
    onCopied(data.guide)
  })

  return (
    <form onSubmit={save} noValidate className="grid gap-5">
      <Field id="copy_platform" label="دستگاه" error={error('platform_id')} hint={crowded ? fullWords : undefined}>
        {(control) => (
          <Select value={values.platform_id} onValueChange={pick}>
            <SelectTrigger {...control} className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {devices.map((platform) => {
                const notes = [platform.id === guide.platform_id && 'همین دستگاه', full(platform) && `پر است: ${formatNumber(tree.limits.guides)} آموزش`].filter((note) => note !== false)
                return (
                  <SelectItem key={platform.id} value={String(platform.id)} disabled={full(platform)} hint={notes.length === 0 ? undefined : notes.join(' · ')}>
                    <bdi className="wrap-anywhere">{platform.name}</bdi>
                    {!platform.is_active && <span className="text-muted-foreground"> (خاموش)</span>}
                  </SelectItem>
                )
              })}
            </SelectContent>
          </Select>
        )}
      </Field>

      <Field
        id="copy_title"
        label="نام کپی"
        error={error('title')}
        hint={suggested === null ? 'همه نام‌های پیشنهادی روی این دستگاه گرفته شده‌اند؛ یک نام بنویسید.' : 'هر دستگاه هر نام را یک بار دارد؛ نام پیشنهادی روی این دستگاه آزاد است.'}
      >
        <Input value={values.title} onChange={(e) => set('title', e.target.value)} dir="auto" autoFocus={suggested === null} />
      </Field>

      <Callout tone="info" icon={Info}>
        کپی با رسانه‌هایش ساخته می‌شود و خاموش می‌ماند؛ آماده‌اش که کردید، روشنش کنید.
      </Callout>

      {left !== null && files > left && (
        <Callout tone="warning" icon={TriangleAlert} role="status">
          فایل‌های این آموزش ({formatBytes(files)}) در فضای باقی‌مانده فروشگاه ({formatBytes(left)}) جا نمی‌شوند؛ تا چند فایل دیگر پاک نشود، کپی ساخته نمی‌شود.
        </Callout>
      )}

      <FormActions error={formError} failure={failure} onCancel={onClose} submitLabel="ساختن کپی" icon={Copy} busy={busy} dirty={dirty} />
    </form>
  )
}
