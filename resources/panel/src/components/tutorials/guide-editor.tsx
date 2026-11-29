import { useCallback, useEffect, useId, useRef, useState, type FormEvent } from 'react'
import { Check, Images, TriangleAlert } from 'lucide-react'
import { toast } from 'sonner'
import { HtmlField } from '@/components/bot-texts/html-field'
import { NameEmoji } from '@/components/bot-texts/name-emoji'
import { Callout } from '@/components/callout'
import { EmptyState } from '@/components/empty-state'
import { Field } from '@/components/field'
import { ChangedElsewhere, Creating, FormActions } from '@/components/form-footer'
import { Modal, useHeld } from '@/components/modal'
import { PageTabs, tabPanel, type PageTab } from '@/components/page-tabs'
import { CountBadge } from '@/components/status-badge'
import { SwitchRow } from '@/components/switch-row'
import { GuidePreview } from '@/components/tutorials/guide-preview'
import { ImportField, importFieldProblem } from '@/components/tutorials/import-field'
import { linkProblems, LinksEditor } from '@/components/tutorials/links-editor'
import { MediaSection } from '@/components/tutorials/media-section'
import { guideOf, platformOf, type Tutorials } from '@/components/tutorials/use-tutorials'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { api, type FieldErrors } from '@/lib/api'
import type { TutorialGuide, TutorialLink, TutorialPlatform, TutorialsResponse } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import { useForm } from '@/lib/use-form'
import { useConfirmDiscard } from '@/lib/use-unsaved-guard'

/** The editor's parts: the guide itself, where its app is installed from and its quick connect, and its media. */
type GuideTab = 'details' | 'install' | 'media'

/** What the editor has open: a guide (by its id, read live from the tree) or a new one (null), on a part. */
export interface OpenGuide {
  id: number | null
  tab: GuideTab
}

/** The most characters a guide's steps show (the server's limit, as Telegram counts them). */
const BODY_LIMIT = 4096
/** The longest a guide's title may be (the server's limit). */
const TITLE_MAX = 64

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

/** Which part each field lives in, so a refusal opens its part (by the field's head: `links.0.url` is the links'). */
const TAB_OF: Partial<Record<string, GuideTab>> = { links: 'install', import_url: 'install' }
const tabOf = (field: string): GuideTab => TAB_OF[field.split('.')[0] ?? ''] ?? 'details'

interface GuideEditorProps {
  open: OpenGuide | null
  /** The device page it is opened from: a new guide's platform. */
  platform: TutorialPlatform
  tree: TutorialsResponse
  tutorials: Tutorials
  onOpen: (open: OpenGuide | null) => void
}

/**
 * A guide's editor, in a dialog of three parts: the guide (its title, device, ⭐, switch and steps, beside a preview of
 * it in the bot), its install links and «اتصال سریع», and its media. The first two are one form, saved together, that
 * follows the server's copy (a switch flipped elsewhere meanwhile is said over a draft); the media are saved as they
 * change, so a new guide gets them once it is saved — the dialog then stays open on them. An upload under way keeps the
 * dialog open whichever way out is taken.
 */
export function GuideEditor({ open, platform, tree, tutorials, onOpen }: GuideEditorProps) {
  const [snapshot, setSnapshot] = useState<TutorialGuide | null>(null)
  // The guide as the tree holds it now — what was last seen of it, once deleted meanwhile.
  const live = open?.id == null ? null : guideOf(tree, open.id)
  const id = open?.id ?? null
  if (live && live !== snapshot) setSnapshot(live)
  const guide = id === null ? null : (live ?? (snapshot?.id === id ? snapshot : null))

  return (
    <Modal
      open={open !== null}
      onClose={() => onOpen(null)}
      size="xl"
      tall
      title={guide ? `ویرایش «${guide.title}»` : 'افزودن آموزش'}
      description={guide ? undefined : `آموزش تازه برای «${platform.name}»: نام برنامه، مراحل اتصال و لینک نصب. عکس و ویدیو را بعد از ذخیره اضافه می‌کنید.`}
    >
      {open && (id === null || guide) && (
        <Creating key={id ?? 'new'} value={id === null}>
          <GuideForm
            guide={guide}
            gone={id !== null && !live}
            startTab={open.tab}
            platform={platform}
            tree={tree}
            tutorials={tutorials}
            onCreated={(saved) => onOpen({ id: saved.id, tab: 'media' })}
            onClose={() => onOpen(null)}
          />
        </Creating>
      )}
    </Modal>
  )
}

interface GuideFormProps {
  /** The guide to edit; null for a new one. */
  guide: TutorialGuide | null
  /** Deleted meanwhile (the live updates): nothing more can be saved to it. */
  gone: boolean
  startTab: GuideTab
  platform: TutorialPlatform
  tree: TutorialsResponse
  tutorials: Tutorials
  onCreated: (guide: TutorialGuide) => void
  onClose: () => void
}

/** What is wrong with a title as typed; empty when nothing. */
function titleProblems(title: string): FieldErrors {
  const typed = title.trim()
  if (typed === '') return { title: ['نام آموزش را بنویسید؛ معمولا نام برنامه، مثل v2rayNG.'] }
  return [...typed].length > TITLE_MAX ? { title: [`نام آموزش حداکثر ${formatNumber(TITLE_MAX)} کاراکتر است.`] } : {}
}

function GuideForm({ guide, gone, startTab, platform, tree, tutorials, onCreated, onClose }: GuideFormProps) {
  const tabsId = useId()
  const root = useRef<HTMLDivElement>(null)
  const [tab, setTab] = useState<GuideTab>(guide === null ? 'details' : startTab)
  const confirmDiscard = useConfirmDiscard()
  // The server's copy followed: one changed elsewhere (a switch flipped in another tab) restarts a clean form, and is
  // said over a draft — a save would put the draft in its place.
  const { values, set, patch, revert, errors, error, setErrors, formError, busy, dirty, elsewhere, submit } = useForm<Values>(
    {
      title: guide?.title ?? '',
      emoji_id: guide?.emoji_id ?? null,
      platform_id: String(guide?.platform_id ?? platform.id),
      featured: guide?.featured ?? false,
      is_active: guide?.is_active ?? true,
      body: guide?.body ?? '',
      links: guide?.links ?? [],
      import_url: guide?.import_url ?? '',
    },
    { follow: true },
  )
  const media = guide?.media ?? []
  // An upload under way (the media part, which goes on while another part is shown): the dialog waits for it — its ✕
  // and «بستن» are held, and the other ways out (a save, «انصراف») keep it open on the upload.
  const held = useHeld()
  const uploading = useRef(false)
  const onUploading = useCallback((pending: boolean) => {
    uploading.current = pending
  }, [])
  /** Close the dialog — unless an upload is under way: it stays open on the media, and says why. */
  const leave = (saved = false) => {
    if (!uploading.current) {
      onClose()
      return
    }
    setTab('media')
    toast.warning(saved ? 'آموزش ذخیره شد؛ پنجره تا پایان آپلود باز می‌ماند' : 'یک فایل هنوز آپلود می‌شود', {
      description: 'صبر کنید تا تمام شود، یا آن را در بخش رسانه‌ها لغو کنید.',
    })
  }

  // Opened on the media just after the guide was added: the button that added it is gone, and the focus goes to the part.
  useEffect(() => {
    const active = document.activeElement
    if (startTab === 'media' && (active === null || active === document.body || !active.isConnected)) root.current?.querySelector<HTMLElement>('[role="tab"][aria-selected="true"]')?.focus()
  }, [startTab])

  /** The links changed: the refusals of their rows go with what they were about. */
  const changeLinks = (links: TutorialLink[]) => {
    set('links', links)
    if (Object.keys(errors).some((field) => field.startsWith('links.'))) setErrors(Object.fromEntries(Object.entries(errors).filter(([field]) => !field.startsWith('links'))))
  }

  // A plain handler, not handleSubmit's: what it does once saved hangs on an upload under way then (a ref read late).
  const save = async (event: FormEvent) => {
    event.preventDefault()
    // What the server would refuse as sent, said at once — and nothing sent.
    const importWrong = importFieldProblem(values.import_url)
    const problems: FieldErrors = { ...titleProblems(values.title), ...linkProblems(values.links), ...(importWrong === null ? {} : { import_url: [importWrong] }) }
    const first = Object.keys(problems)[0]
    if (first !== undefined) {
      setErrors(problems)
      setTab(tabOf(first))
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
    const data = await submit(() => (guide ? api.put(`/tutorials/guides/${guide.id}`, body) : api.post('/tutorials/guides', body)), {
      onInvalid: (refused) => {
        const field = Object.keys(refused)[0]
        if (field !== undefined) setTab(tabOf(field))
      },
    })
    if (!data) return
    tutorials.putGuide(data.guide)
    if (guide === null) {
      toast.success('آموزش اضافه شد؛ حالا عکس، ویدیو، فایل یا لینک آن را اضافه کنید')
      onCreated(data.guide)
      return
    }
    const moved = data.guide.platform_id !== guide.platform_id ? platformOf(tree, data.guide.platform_id) : undefined
    if (uploading.current) {
      leave(true)
      return
    }
    toast.success(moved ? `آموزش به «${moved.name}» منتقل شد` : 'آموزش ذخیره شد')
    onClose()
  }

  const tabs: PageTab<GuideTab>[] = [
    { value: 'details', label: 'آموزش' },
    { value: 'install', label: 'نصب و اتصال سریع' },
    {
      value: 'media',
      label: (
        <>
          رسانه‌ها
          <CountBadge count={media.length} />
        </>
      ),
    },
  ]

  return (
    <div ref={root} className="flex min-h-0 grow flex-col gap-5">
      <PageTabs id={tabsId} value={tab} tabs={tabs} onChange={setTab} aria-label="بخش‌های آموزش" />

      {gone && (
        <Callout tone="warning" icon={TriangleAlert} role="status">
          این آموزش جای دیگری حذف شد؛ چیزی در آن ذخیره نمی‌شود.
        </Callout>
      )}
      {!gone && tab !== 'media' && <ChangedElsewhere shown={elsewhere} onTake={revert} />}

      {/* The guide's own parts are one form; the media, saved as they change, stand outside it. */}
      <form onSubmit={(event) => void save(event)} noValidate hidden={tab === 'media'} className="flex grow flex-col gap-5">
        <div {...tabPanel(tabsId, 'details')} hidden={tab !== 'details'} className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_300px]">
          <div className="grid content-start gap-5">
            <div className="grid gap-5 sm:grid-cols-2">
              <Field id="guide_title" label="نام آموزش" error={error('title')} hint="معمولا نام برنامه؛ همان‌طور که روی دکمه دیده می‌شود.">
                <Input value={values.title} onChange={(e) => set('title', e.target.value)} placeholder="v2rayNG" autoFocus={guide === null} />
              </Field>
              <Field id="guide_platform" label="دستگاه" error={error('platform_id')} hint={guide ? 'دستگاه دیگری را انتخاب کنید تا آموزش به آن منتقل شود.' : undefined}>
                {(control) => (
                  <Select value={values.platform_id} onValueChange={(value) => set('platform_id', value)}>
                    <SelectTrigger {...control} className="w-full">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      {tree.platforms.map((row) => (
                        <SelectItem key={row.id} value={String(row.id)}>
                          {row.name}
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
            <HtmlField
              id="guide_body"
              label="مراحل"
              optional
              rows={8}
              limit={BODY_LIMIT}
              value={values.body}
              onChange={(body) => set('body', body)}
              error={error('body')}
              hint="هر مرحله در یک خط؛ مثلا «۱. برنامه را نصب کنید» تا «۴. وصل شوید». در ربات زیر نام آموزش، و در مینی‌اپ و وب‌سایت در کارت آن نشان داده می‌شود."
            />
          </div>
          <div className="lg:sticky lg:top-0 lg:self-start">
            <p className="mb-2 text-footnote font-medium text-muted-foreground">پیش‌نمایش در ربات</p>
            <GuidePreview title={values.title} emojiId={values.emoji_id} body={values.body} links={values.links} media={media} />
          </div>
        </div>

        <div {...tabPanel(tabsId, 'install')} hidden={tab !== 'install'} className="grid content-start gap-6">
          <LinksEditor links={values.links} onChange={changeLinks} max={tree.limits.links} error={error} />
          <ImportField value={values.import_url} onChange={(value) => set('import_url', value)} error={error('import_url')} />
        </div>

        <div className="mt-auto">
          <FormActions
            error={formError}
            onCancel={() => leave()}
            submitLabel={guide ? 'ذخیره تغییرات' : 'افزودن آموزش'}
            icon={guide ? Check : undefined}
            busy={busy}
            held={gone}
            dirty={dirty}
            onRevert={revert}
          />
        </div>
      </form>

      <div {...tabPanel(tabsId, 'media')} hidden={tab !== 'media'} className="flex grow flex-col gap-5">
        {guide === null ? (
          <EmptyState compact icon={Images} title="اول آموزش را ذخیره کنید" description="عکس، ویدیو، فایل و لینک به آموزش ذخیره‌شده اضافه می‌شوند؛ بعد از «افزودن آموزش» همین‌جا باز می‌شوند." />
        ) : gone ? null : (
          <MediaSection guide={guide} tree={tree} tutorials={tutorials} onUploading={onUploading} />
        )}
        <div className="mt-auto flex flex-wrap items-center gap-2 pt-2">
          {dirty && (
            <p className="flex items-center gap-1.5 text-footnote text-warning">
              <TriangleAlert className="size-3.5 shrink-0" aria-hidden />
              تغییرهای بخش‌های دیگر هنوز ذخیره نشده‌اند.
              <Button variant="link" size="sm" onClick={() => setTab('details')}>
                رفتن به ذخیره
              </Button>
            </p>
          )}
          <Button variant="secondary" className="ms-auto max-md:h-11" disabled={held} onClick={() => confirmDiscard(() => leave())}>
            بستن
          </Button>
        </div>
      </div>
    </div>
  )
}
