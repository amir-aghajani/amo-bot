import { useId, useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { CopyPlus, GraduationCap, Plus, RotateCcw, Star, TriangleAlert } from 'lucide-react'
import { Link, useParams } from 'react-router'
import { toast } from 'sonner'
import { ConfirmModal } from '@/components/confirm-modal'
import { EmptyState } from '@/components/empty-state'
import { OrderControls } from '@/components/order-controls'
import { Page, ReadFailure, useReadFailure } from '@/components/page'
import { PageHeader } from '@/components/page-header'
import { EditorModal, useEditor } from '@/components/row-editor'
import { EditMenu, RemoveConfirm } from '@/components/sortable-list'
import { Switch } from '@/components/switch'
import { ItemBoundary } from '@/components/tutorials/item-boundary'
import { KIND_ICONS, kindLabel, PremiumName, UsageLine } from '@/components/tutorials/parts'
import { PlatformForm } from '@/components/tutorials/platform-form'
import { PlatformView } from '@/components/tutorials/platform-view'
import { platformOf, swapped, useTutorials, type Tutorials } from '@/components/tutorials/use-tutorials'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardAction, CardContent, CardDescription, CardFooter, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { api } from '@/lib/api'
import type { TutorialCopyMainResponse, TutorialDefaultsResponse, TutorialPlatform, TutorialsResponse } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { formatBytes, formatNumber } from '@/lib/format'
import { cn } from '@/lib/utils'

/** What the page is for, under its title (and the settings search's words for it: scripts/settings-index.mjs). */
const DESCRIPTION =
  'آموزش اتصال برای هر دستگاه: برنامه‌هایی که مشتری نصب می‌کند، مراحل هر کدام، لینک‌های دانلود، آدرس اتصال سریع مینی‌اپ و عکس و ویدیوی آموزشی. ربات زیر «📚 آموزش» و مینی‌اپ و وب‌سایت همین‌ها را نشان می‌دهند.'

/**
 * «آموزش‌ها»: the shop's devices (`/tutorials`) and a device's guides (`/tutorials/:platform`) — each guide edited on a
 * page of its own (pages/tutorial-guide) —, all from one read.
 */
export function TutorialsPage() {
  const { platform } = useParams()
  if (platform === undefined) return <PlatformsView />
  const id = Number(platform)

  // Each device's page starts afresh: a dialog open on one is never carried onto the next.
  return <PlatformView key={id} id={id} />
}

/** What «بازگرداندن پیش‌فرض‌ها» added, in a sentence. */
function addedWords({ added }: TutorialDefaultsResponse): string {
  if (added.platforms === 0 && added.guides === 0) return 'همه آموزش‌های پیش‌فرض از قبل بودند؛ چیزی اضافه نشد'
  const parts = [added.platforms > 0 && `${formatNumber(added.platforms)} دستگاه`, added.guides > 0 && `${formatNumber(added.guides)} آموزش`].filter((part) => part !== false)
  return `${listed(parts)} پیش‌فرض اضافه شد`
}

/** «۲ دستگاه، ۵ آموزش و ۱۲ رسانه»: Persian's list, its last joined by «و». */
function listed(parts: string[]): string {
  return parts.length < 2 ? (parts[0] ?? '') : `${parts.slice(0, -1).join('، ')} و ${parts.at(-1) ?? ''}`
}

/** What «کپی از فروشگاه اصلی» added, as a toast's title, and what it left out, as its description. */
function copiedWords({ added, left_out }: TutorialCopyMainResponse): { title: string; description?: string } {
  const parts = [
    added.platforms > 0 && `${formatNumber(added.platforms)} دستگاه`,
    added.guides > 0 && `${formatNumber(added.guides)} آموزش`,
    added.media > 0 && `${formatNumber(added.media)} رسانه`,
  ].filter((part) => part !== false)
  if (parts.length === 0) {
    return { title: 'چیزی اضافه نشد', description: 'دستگاه‌ها و آموزش‌های روشن فروشگاه اصلی با همان نام اینجا هستند، یا جای دستگاه و آموزش تازه نمانده است.' }
  }
  const out = [
    left_out.bot_only > 0 && `${formatNumber(left_out.bot_only)} فایل فقط در ربات فروشگاه اصلی است`,
    left_out.no_room > 0 && `${formatNumber(left_out.no_room)} فایل در فضای این فروشگاه جا نشد`,
  ].filter((part) => part !== false)
  return { title: `${listed(parts)} از فروشگاه اصلی اضافه شد`, description: out.length === 0 ? undefined : `کپی نشد: ${out.join('؛ ')}.` }
}

/**
 * The devices as cards, in the order customers see them, with the shop's files' space and the defaults to bring back —
 * and, in an agent's shop (the agent's own panel, or the owner's opened on it), the main shop's guides to copy over.
 */
function PlatformsView() {
  const tutorials = useTutorials()
  const { read, tree } = tutorials
  const failure = useReadFailure(read)
  const editor = useEditor<TutorialPlatform>()
  const [removing, setRemoving] = useState<TutorialPlatform | null>(null)
  const [restoring, setRestoring] = useState(false)
  const [pulling, setPulling] = useState(false)

  // Quiet: the question that asked says why it was refused.
  const defaults = useMutation({
    mutationFn: () => api.post('/tutorials/defaults'),
    meta: { quiet: true },
    onSuccess: (answer) => {
      setRestoring(false)
      toast.success(addedWords(answer))
      tutorials.refetch()
    },
  })

  // The shop's most devices reached: the form is not opened, as a device's guides and a guide's media are not, and the
  // limit is said beside the button (a held button shows no tooltip).
  const full = tree !== undefined && tree.platforms.length >= tree.limits.platforms
  const limitId = useId()
  const add = (variant: 'default' | 'secondary') => (
    <Button variant={variant} icon={Plus} aria-disabled={full} aria-describedby={full ? limitId : undefined} onClick={editor.create}>
      افزودن دستگاه
    </Button>
  )
  const restore = (
    <Button
      variant="secondary"
      icon={RotateCcw}
      onClick={() => {
        defaults.reset()
        setRestoring(true)
      }}
    >
      بازگرداندن پیش‌فرض‌ها
    </Button>
  )
  // An agent's shop, in either panel: the main shop's guides brought over.
  const pull = tree?.from_main === true && (
    <Button
      variant="secondary"
      icon={CopyPlus}
      onClick={() => {
        tutorials.copyMain.reset()
        setPulling(true)
      }}
    >
      کپی از فروشگاه اصلی
    </Button>
  )
  const quota = tree?.usage.quota ?? null

  return (
    <Page width="default">
      <PageHeader
        title="آموزش‌ها"
        count={tree ? tree.platforms.length : undefined}
        description={DESCRIPTION}
        actions={
          <>
            {full && (
              <span id={limitId} className="text-footnote text-warning">
                هر فروشگاه حداکثر {formatNumber(tree.limits.platforms)} دستگاه دارد؛ برای دستگاه تازه، یکی را حذف کنید.
              </span>
            )}
            {restore}
            {pull}
            {add('default')}
          </>
        }
      />

      {tree && <UsageLine usage={tree.usage} />}

      {!tree ? (
        failure.error ? (
          <ReadFailure what="آموزش‌ها" failure={failure} />
        ) : (
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" aria-busy="true" aria-label="در حال بارگذاری آموزش‌ها">
            {[0, 1, 2].map((i) => (
              <Skeleton key={i} className="h-48 w-full rounded-xl" />
            ))}
          </div>
        )
      ) : tree.platforms.length === 0 ? (
        <EmptyState
          framed
          icon={GraduationCap}
          title="هنوز دستگاهی نیست"
          description="در ربات، «📚 آموزش» فقط متن معرفی‌اش را نشان می‌دهد. دستگاه‌ها و برنامه‌های پیش‌فرض را برگردانید، یا خودتان دستگاه بسازید."
          action={
            <div className="flex flex-wrap justify-center gap-2">
              {restore}
              {pull}
              {add('secondary')}
            </div>
          }
        />
      ) : (
        <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" aria-label="دستگاه‌ها">
          {tree.platforms.map((platform, index) => (
            // Each card drawn apart: one that fails to draw leaves the others and the page.
            <li key={platform.id} className="min-w-0">
              <ItemBoundary label={platform.name} className="h-full" resetKey={platform}>
                <PlatformCard tutorials={tutorials} tree={tree} platform={platform} index={index} onEdit={() => editor.edit(platform)} onRemove={() => setRemoving(platform)} />
              </ItemBoundary>
            </li>
          ))}
        </ul>
      )}

      <EditorModal editor={editor} size="lg" title={(platform) => (platform ? `ویرایش «${isolate(platform.name)}»` : 'افزودن دستگاه')}>
        {(platform) => (
          <PlatformForm
            // The device as the tree holds it now: the form follows a change made elsewhere meanwhile.
            platform={platform && (platformOf(tree, platform.id) ?? platform)}
            kinds={tree?.kinds ?? []}
            onCancel={editor.close}
            onSaved={(saved) => {
              tutorials.putPlatform(saved)
              editor.close()
            }}
          />
        )}
      </EditorModal>

      <RemoveConfirm
        row={removing}
        remove={tutorials.removePlatform}
        title="حذف دستگاه"
        description={(platform) => `«${isolate(platform.name)}» حذف می‌شود.`}
        details={(platform) =>
          platform.guides.length === 0 ? 'این دستگاه آموزشی ندارد.' : `${formatNumber(platform.guides.length)} آموزش این دستگاه هم با همه عکس‌ها، ویدیوها و فایل‌هایش حذف می‌شود و برنمی‌گردد.`
        }
        removed="دستگاه حذف شد"
        onClose={() => setRemoving(null)}
      />

      <ConfirmModal
        open={restoring}
        onClose={() => setRestoring(false)}
        title="بازگرداندن پیش‌فرض‌ها"
        description="دستگاه‌ها و برنامه‌های پیش‌فرض (اندروید، آیفون و آیپد، ویندوز و مک با برنامه‌هایشان) که فروشگاه ندارد، با همان نام اضافه می‌شوند."
        confirmLabel="بازگرداندن"
        pending={defaults.isPending}
        failure={defaults.error}
        onConfirm={() => defaults.mutate()}
      >
        چیزی حذف یا عوض نمی‌شود: دستگاه یا آموزشی که با همان نام هست، همان‌طور که هست می‌ماند.
      </ConfirmModal>

      <ConfirmModal
        open={pulling}
        onClose={() => setPulling(false)}
        title="کپی از فروشگاه اصلی"
        description="دستگاه‌ها و آموزش‌هایی از فروشگاه اصلی که این فروشگاه ندارد، با همان نام و با رسانه‌هایشان به آن اضافه می‌شوند."
        confirmLabel="کپی کردن"
        pending={tutorials.copyMain.isPending}
        failure={tutorials.copyMain.error}
        onConfirm={() =>
          tutorials.copyMain.mutate(undefined, {
            // A failure is said in the question, which stays; the tree is read again either way (the hook's onSettled).
            onSuccess: (answer) => {
              setPulling(false)
              const { title, description } = copiedWords(answer)
              toast.success(title, { description })
            },
          })
        }
      >
        <ul className="grid list-disc gap-1.5 ps-4 text-body text-muted-foreground">
          <li>فقط دستگاه‌ها و آموزش‌های روشن فروشگاه اصلی کپی می‌شوند؛ دستگاه یا آموزشی که با همان نام اینجا هست، همان‌طور که هست می‌ماند.</li>
          <li>
            فایل‌ها تا جایی کپی می‌شوند که در {quota === null ? 'فضای فایل‌های آموزش' : `سقف ${formatBytes(quota)} فایل‌های آموزش`} این فروشگاه جا شوند؛ فایلی که فقط ربات فروشگاه اصلی دارد کپی
            نمی‌شود.
          </li>
          <li>چیزی در این فروشگاه عوض یا حذف نمی‌شود.</li>
        </ul>
      </ConfirmModal>
    </Page>
  )
}

interface PlatformCardProps {
  tutorials: Tutorials
  tree: TutorialsResponse
  platform: TutorialPlatform
  index: number
  onEdit: () => void
  onRemove: () => void
}

/** How many guide titles a device's card names before «و N آموزش دیگر». */
const NAMED_GUIDES = 4

/** A device: its kind's icon, its name as the bot shows it, its first guides (each to its page), its switch, its place in the order and its menu. */
function PlatformCard({ tutorials, tree, platform, index, onEdit, onRemove }: PlatformCardProps) {
  const Icon = KIND_ICONS[platform.kind]
  const to = `/tutorials/${platform.id}`
  const active = platform.guides.filter((guide) => guide.is_active).length
  const unseen = platform.is_active && active === 0
  const more = platform.guides.length - NAMED_GUIDES

  return (
    <Card className="h-full">
      <CardHeader>
        <span className={cn('grid size-10 shrink-0 place-items-center rounded-lg bg-fill', platform.is_active ? 'text-foreground' : 'text-faint')} aria-hidden>
          <Icon className="size-5" />
        </span>
        <CardHeading>
          <CardTitle className="text-heading">
            <Link to={to} className={cn('min-w-0 rounded-sm wrap-anywhere underline-offset-4 outline-none hover:underline focus-visible:focus-ring', !platform.is_active && 'text-muted-foreground')}>
              <PremiumName name={platform.name} emojiId={platform.emoji_id} />
            </Link>
          </CardTitle>
          <CardDescription>
            {kindLabel(tree, platform.kind)} · {formatNumber(platform.guides.length)} آموزش
            {active < platform.guides.length && ` · ${formatNumber(active)} فعال`}
          </CardDescription>
        </CardHeading>
        <CardAction>
          <Switch checked={platform.is_active} onCheckedChange={(is_active) => tutorials.patchPlatform.mutate({ platform, is_active })} aria-label={`فعال بودن ${platform.name}`} />
        </CardAction>
      </CardHeader>

      <CardContent className="grid flex-1 content-start gap-3">
        {platform.guides.length === 0 ? (
          <p className="text-footnote text-muted-foreground">هنوز آموزشی ندارد.</p>
        ) : (
          // On a phone each name is 36px tall and 8px from the next: a finger's 44px press each, not over another's.
          <ul className="flex flex-wrap gap-1.5 max-md:gap-2" aria-label={`آموزش‌های ${platform.name}`}>
            {platform.guides.slice(0, NAMED_GUIDES).map((guide) => (
              <li key={guide.id}>
                <Badge
                  asChild
                  variant={guide.is_active ? 'neutral' : 'outline'}
                  className={cn(
                    'touch-target h-6 max-w-48 overflow-visible px-2 text-footnote font-normal outline-none hover:bg-fill-hover hover:text-foreground focus-visible:focus-ring max-md:h-9',
                    !guide.is_active && 'line-through decoration-faint',
                  )}
                >
                  <Link to={`${to}/guides/${guide.id}`}>
                    {guide.featured && (
                      <>
                        <Star className="fill-current text-warning" aria-hidden />
                        <span className="sr-only">پیشنهادی: </span>
                      </>
                    )}
                    <bdi className="truncate">{guide.title}</bdi>
                    {!guide.is_active && <span className="sr-only"> (خاموش)</span>}
                  </Link>
                </Badge>
              </li>
            ))}
            {more > 0 && (
              <li>
                <Badge variant="outline" className="h-6 px-2 text-footnote font-normal max-md:h-9">
                  و {formatNumber(more)} آموزش دیگر
                </Badge>
              </li>
            )}
          </ul>
        )}
        {!platform.is_active ? (
          <p className="text-footnote text-muted-foreground">خاموش است؛ مشتری‌ها آن را نمی‌بینند.</p>
        ) : (
          unseen && (
            <p className="flex items-start gap-1.5 text-footnote text-warning">
              <TriangleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden />
              تا آموزش فعالی نداشته باشد، به مشتری نشان داده نمی‌شود.
            </p>
          )
        )}
      </CardContent>

      <CardFooter>
        <OrderControls label={platform.name} index={index} count={tree.platforms.length} held={tutorials.reorderPlatforms.isPending} onMove={(delta) => move(tutorials, tree, index, delta)} />
        <div className="ms-auto flex items-center gap-1">
          <Button variant="secondary" size="sm" asChild>
            <Link to={to}>
              آموزش‌ها<span className="sr-only"> {platform.name}</span>
            </Link>
          </Button>
          <EditMenu label={platform.name} editLabel="ویرایش دستگاه" onEdit={onEdit} onRemove={onRemove} />
        </div>
      </CardFooter>
    </Card>
  )
}

/** A device a step up or down in the order. */
function move(tutorials: Tutorials, tree: TutorialsResponse, index: number, delta: -1 | 1) {
  const ids = swapped(
    tree.platforms.map((platform) => platform.id),
    index,
    delta,
  )
  if (ids) tutorials.reorderPlatforms.mutate(ids)
}
