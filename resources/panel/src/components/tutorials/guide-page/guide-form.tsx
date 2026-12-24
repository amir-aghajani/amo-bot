import { useEffect, useRef, useState, type FormEvent } from 'react'
import { Check, TriangleAlert } from 'lucide-react'
import { useLocation, useNavigate } from 'react-router'
import { toast } from 'sonner'
import { HtmlField } from '@/components/bot-texts/html-field'
import { NameEmoji } from '@/components/bot-texts/name-emoji'
import { Callout } from '@/components/callout'
import { Field } from '@/components/field'
import { ChangedElsewhere, Creating, FormActions, INVALID_FIELD } from '@/components/form-footer'
import { SwitchRow } from '@/components/switch-row'
import { GuideSection, type GuidePart } from '@/components/tutorials/guide-page/guide-section'
import { MediaPart } from '@/components/tutorials/guide-page/media-part'
import { SaveBar } from '@/components/tutorials/guide-page/save-bar'
import { GuidePreview } from '@/components/tutorials/guide-preview'
import { ImportField, importFieldProblem } from '@/components/tutorials/import-field'
import { ItemBoundary } from '@/components/tutorials/item-boundary'
import { linkProblems, LinksEditor } from '@/components/tutorials/links-editor'
import { platformOf, type Tutorials } from '@/components/tutorials/use-tutorials'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { api, type FieldErrors } from '@/lib/api'
import type { TutorialGuide, TutorialLink, TutorialsResponse } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { formatNumber } from '@/lib/format'
import { TUTORIALS } from '@/lib/limits'
import { queryKeys } from '@/lib/query-keys'
import { TITLE_MAX } from '@/lib/tutorials/copy-title'
import { useRowForm } from '@/lib/use-row-form'
import { useHolding } from '@/lib/use-unsaved-guard'
import { cn } from '@/lib/utils'

/**
 * What a guide's page carries to its next address when it moves itself there while open (saved to another device, moved
 * elsewhere): the page starts afresh, and its title takes the focus the remount dropped.
 */
const MOVED = { moved: true }

/** Whether a guide's page arrived by its own move (`location.state`). */
export function movedHere(state: unknown): boolean {
  return typeof state === 'object' && state !== null && 'moved' in state && state.moved === true
}

interface Values {
  title: string
  emoji_id: string | null
  /** The platform it is under, as the select holds it. */
  platform_id: string
  featured: boolean
  is_active: boolean
  body: string
  links: TutorialLink[]
  import_url: string
}

/** The form's parts, in the page's order; and the one each field lives in, by the field's head (`links.0.url` is the links'). */
const PARTS: GuidePart[] = ['details', 'steps', 'links', 'import']
const PART_OF: Partial<Record<string, GuidePart>> = {
  title: 'details',
  platform_id: 'details',
  emoji_id: 'details',
  is_active: 'details',
  featured: 'details',
  body: 'steps',
  links: 'links',
  import_url: 'import',
}

/**
 * Bring the first of the refused fields' parts into view (its field, when it can, then takes the focus). A refusal the
 * form has no field for (a full device) is said in the bar, where the page stays.
 */
function showRefused(refused: FieldErrors) {
  const parts = Object.keys(refused).map((field) => PART_OF[field.split('.')[0] ?? ''])
  const first = PARTS.find((part) => parts.includes(part))
  if (first !== undefined) document.getElementById(first)?.scrollIntoView({ block: 'start' })
}

/** The preview's place on a wide screen: beside the steps, the links and «اتصال سریع», at its own height. */
const PREVIEW_PLACE = 'lg:col-start-2 lg:row-span-3 lg:row-start-2 lg:self-start'

/** What is wrong with a title as typed; empty when nothing. */
function titleProblems(title: string): FieldErrors {
  const typed = title.trim()
  if (typed === '') return { title: ['نام آموزش را بنویسید؛ معمولا نام برنامه، مثل v2rayNG.'] }
  return [...typed].length > TITLE_MAX ? { title: [`نام آموزش حداکثر ${formatNumber(TITLE_MAX)} کاراکتر است.`] } : {}
}

interface GuideFormProps {
  /** The guide as last seen; null for a new one. */
  guide: TutorialGuide | null
  /** Deleted elsewhere (the live updates): said, and nothing more is saved. */
  gone: boolean
  /** Nothing more can be saved to it: deleted, here or elsewhere. */
  closed: boolean
  /** The device the address names (`:platform`; null when it names none): where a new guide is added, and where an edited one should be. */
  at: number | null
  tree: TutorialsResponse
  tutorials: Tutorials
  /** An upload or a replace under way in the media. */
  uploading: boolean
  onUploading: (pending: boolean) => void
}

/**
 * A guide's content, all of it on the page: its details, its steps beside a preview of it in the bot (under them on a
 * phone), its install links and «اتصال سریع» — one form, saved together from its bar, that follows the server's copy (a
 * switch flipped elsewhere meanwhile is said over a draft) —, then its media, saved as they change. A refused field —
 * by the form's own checks or the server — has its part scrolled to and takes the focus. The address follows the guide:
 * saved to another device, or opened under the wrong one, it moves to the right one — once nothing would be lost by the
 * move (the page starts afresh at another address): no unsaved change here or in the media's forms, no upload under way.
 * Opened under the wrong device, it keeps where the address led (`#media`); moved while open, it starts at its title. A
 * new guide's media come once it is saved: its page opens on them.
 */
export function GuideForm({ guide, gone, closed, at, tree, tutorials, uploading, onUploading }: GuideFormProps) {
  const navigate = useNavigate()
  const { hash } = useLocation()
  const form = useRef<HTMLFormElement>(null)
  // How many times the form's own checks refused (no request, so FormActions moves no focus): the first refused field takes it.
  const [refusals, setRefusals] = useState(0)
  const { values, set, patch, revert, error, setErrors, formError, failure, busy, dirty, elsewhere, opened, submit } = useRowForm<Values>(
    guide,
    {
      title: guide?.title ?? '',
      emoji_id: guide?.emoji_id ?? null,
      platform_id: String(guide?.platform_id ?? at ?? ''),
      featured: guide?.featured ?? false,
      is_active: guide?.is_active ?? true,
      body: guide?.body ?? '',
      links: guide?.links ?? [],
      import_url: guide?.import_url ?? '',
    },
    { list: queryKeys.tutorials },
  )
  const media = guide?.media ?? []
  // The device picked for a new guide: its most guides reached, the guide would be refused, so it is said, and the save held.
  const target = guide === null ? platformOf(tree, Number(values.platform_id)) : undefined
  const full = target !== undefined && target.guides.length >= tree.limits.guides
  // Anything else that would be lost by the move: a caption's or a link's form open in the media, an upload.
  const holding = useHolding()
  // Opened at another device's address than the guide's (an old link): put right at once, keeping where it led.
  const [misplaced] = useState(() => guide !== null && guide.platform_id !== at)

  useEffect(() => {
    if (guide === null || closed || dirty || busy || uploading || holding || guide.platform_id === at) return
    const path = `/tutorials/${guide.platform_id}/guides/${guide.id}`
    void navigate(misplaced ? `${path}${hash}` : path, { replace: true, state: misplaced ? null : MOVED })
  }, [guide, closed, dirty, busy, uploading, holding, at, hash, misplaced, navigate])

  useEffect(() => {
    if (refusals > 0) form.current?.querySelector<HTMLElement>(INVALID_FIELD)?.focus()
  }, [refusals])

  const save = async (event: FormEvent) => {
    event.preventDefault()
    // What the server would refuse as sent, said at once — and nothing sent.
    const importWrong = importFieldProblem(values.import_url)
    const problems: FieldErrors = { ...titleProblems(values.title), ...linkProblems(values.links), ...(importWrong === null ? {} : { import_url: [importWrong] }) }
    if (Object.keys(problems).length > 0) {
      setErrors(problems)
      showRefused(problems)
      setRefusals((count) => count + 1)
      return
    }
    // Cleared fields are sent as none: left out, the server would keep what it has.
    const body = {
      platform_id: Number(values.platform_id),
      title: values.title.trim(),
      emoji_id: values.emoji_id,
      body: values.body.trim() === '' ? null : values.body,
      links: values.links.map((link) => ({ label: link.label.trim(), url: link.url.trim() })),
      import_url: values.import_url.trim() === '' ? null : values.import_url.trim(),
      featured: values.featured,
      is_active: values.is_active,
    }
    const data = await submit(() => (guide ? api.put(`/tutorials/guides/${guide.id}`, { ...body, ...opened }) : api.post('/tutorials/guides', body)), { onInvalid: showRefused })
    if (!data) return
    tutorials.putGuide(data.guide)
    if (guide === null) {
      toast.success('آموزش اضافه شد؛ حالا عکس، ویدیو، فایل یا لینک آن را اضافه کنید')
      void navigate(`/tutorials/${data.guide.platform_id}/guides/${data.guide.id}#media`, { replace: true })
      return
    }
    const moved = data.guide.platform_id !== guide.platform_id ? platformOf(tree, data.guide.platform_id) : undefined
    if (!moved) {
      toast.success('آموزش ذخیره شد')
      return
    }
    // The address moves with it (the effect above) — after an upload under way, which the move would cut short.
    toast.success(`آموزش به «${isolate(moved.name)}» منتقل شد`, uploading ? { description: 'آدرس صفحه بعد از پایان آپلود عوض می‌شود.' } : undefined)
  }

  const details = (
    <>
      <div className="grid gap-5 sm:grid-cols-2">
        <Field id="guide_title" label="نام آموزش" error={error('title')} hint="معمولا نام برنامه؛ همان‌طور که روی دکمه دیده می‌شود.">
          <Input value={values.title} onChange={(e) => set('title', e.target.value)} placeholder="v2rayNG" autoFocus={guide === null} />
        </Field>
        <Field id="guide_platform" label="دستگاه" error={error('platform_id')} hint={guide ? 'دستگاه دیگری را انتخاب کنید تا آموزش به آن منتقل شود.' : undefined}>
          {(control) => (
            <Select value={values.platform_id} onValueChange={(value) => set('platform_id', value)}>
              <SelectTrigger {...control} className="w-full max-md:h-11">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {tree.platforms.map((row) => (
                  <SelectItem key={row.id} value={String(row.id)}>
                    <bdi className="wrap-anywhere">{row.name}</bdi>
                    {!row.is_active && <span className="text-muted-foreground"> (خاموش)</span>}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
        </Field>
      </div>
      <NameEmoji
        id="guide_emoji_picker"
        name={values.title}
        emojiId={values.emoji_id}
        error={error('emoji_id')}
        onChange={(changes) => patch({ emoji_id: changes.emoji_id, ...(changes.name === undefined ? {} : { title: changes.name }) })}
      />
      <div className="grid gap-3 sm:grid-cols-2">
        <SwitchRow label="فعال" hint="آموزش خاموش به مشتری نشان داده نمی‌شود." checked={values.is_active} onCheckedChange={(checked) => set('is_active', checked)} error={error('is_active')} />
        <SwitchRow
          label="⭐ پیشنهادی"
          hint="کنار نامش ستاره می‌خورد: برنامه‌ای که برای شروع پیشنهاد می‌کنید."
          checked={values.featured}
          onCheckedChange={(checked) => set('featured', checked)}
          error={error('featured')}
        />
      </div>
    </>
  )

  return (
    <>
      {/* The guide's own parts are one form; the media, saved as they change, stand outside it. A field the focus goes
          to clears the bar stuck under it. */}
      <form ref={form} onSubmit={(event) => void save(event)} noValidate className="flex flex-col gap-6 **:scroll-mb-40">
        <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_300px]">
          <GuideSection part="details" label="مشخصات" title="مشخصات" resetKey={guide} description="نام آموزش، دستگاهش و اینکه به مشتری نشان داده شود." className="lg:col-span-2">
            {details}
          </GuideSection>

          <GuideSection part="steps" label="مراحل" className="lg:col-start-1" resetKey={guide}>
            <HtmlField
              id="guide_body"
              label="مراحل"
              optional
              rows={10}
              limit={TUTORIALS.BODY_MAX}
              value={values.body}
              onChange={(text) => set('body', text)}
              error={error('body')}
              hint="هر مرحله در یک خط؛ مثلا «۱. برنامه را نصب کنید» تا «۴. وصل شوید». در ربات زیر نام آموزش، و در مینی‌اپ و وب‌سایت در کارت آن نشان داده می‌شود."
            />
          </GuideSection>

          {/* Beside the steps, the links and «اتصال سریع» on a wide screen — staying in sight as they scroll —, under the steps on a phone. */}
          <ItemBoundary label="پیش‌نمایش در ربات" className={PREVIEW_PLACE} resetKey={guide}>
            <div className={cn('min-w-0 lg:sticky lg:top-[calc(var(--topbar-height)+1.5rem)]', PREVIEW_PLACE)}>
              <p className="mb-2 text-footnote font-medium text-muted-foreground">پیش‌نمایش در ربات</p>
              <GuidePreview title={values.title} emojiId={values.emoji_id} body={values.body} links={values.links} media={media} />
            </div>
          </ItemBoundary>

          <GuideSection part="links" label="لینک‌های نصب" className="lg:col-start-1" resetKey={guide}>
            <LinksEditor links={values.links} onChange={(links) => set('links', links)} max={tree.limits.links} error={error} />
          </GuideSection>

          <GuideSection part="import" label="اتصال سریع" className="lg:col-start-1" resetKey={guide}>
            <ImportField value={values.import_url} onChange={(value) => set('import_url', value)} error={error('import_url')} />
          </GuideSection>
        </div>

        <Creating value={guide === null}>
          {/* What holds the save, or what it would do, is said beside it — in sight wherever the page is scrolled to. */}
          <SaveBar floating={guide === null || dirty || busy || gone}>
            {gone && (
              <Callout tone="warning" icon={TriangleAlert} role="status">
                این آموزش جای دیگری حذف شد؛ چیزی در آن ذخیره نمی‌شود.
              </Callout>
            )}
            {!closed && <ChangedElsewhere shown={elsewhere} onTake={revert} />}
            {full && (
              <Callout tone="warning" icon={TriangleAlert}>
                هر دستگاه حداکثر {formatNumber(tree.limits.guides)} آموزش دارد؛ برای آموزش تازه، یکی از آموزش‌های «<bdi>{target?.name}</bdi>» را حذف کنید یا دستگاه دیگری را انتخاب کنید.
              </Callout>
            )}
            <FormActions
              error={formError}
              failure={failure}
              onCancel={guide === null ? () => void navigate(`/tutorials/${at ?? ''}`) : undefined}
              start={dirty && !busy && !closed ? <span className="text-footnote text-faint">تغییرات ذخیره نشده</span> : undefined}
              submitLabel={guide ? 'ذخیره تغییرات' : 'افزودن آموزش'}
              icon={guide ? Check : undefined}
              busy={busy}
              held={closed || full}
              dirty={dirty && !closed}
              onRevert={revert}
            />
          </SaveBar>
        </Creating>
      </form>

      {!closed && (
        <MediaPart
          guide={guide}
          tree={tree}
          tutorials={tutorials}
          onUploading={onUploading}
          unsaved={guide !== null && dirty}
          onToSave={() => form.current?.querySelector<HTMLElement>('button[type="submit"]')?.focus()}
        />
      )}
    </>
  )
}
