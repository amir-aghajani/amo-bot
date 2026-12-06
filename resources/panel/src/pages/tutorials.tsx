import { useId, useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { GraduationCap, Plus, RotateCcw, Star, TriangleAlert } from 'lucide-react'
import { Link, useParams } from 'react-router'
import { toast } from 'sonner'
import { ConfirmModal } from '@/components/confirm-modal'
import { EmptyState } from '@/components/empty-state'
import { ErrorState } from '@/components/error-state'
import { OrderControls } from '@/components/order-controls'
import { Page, useReadFailure } from '@/components/page'
import { PageHeader } from '@/components/page-header'
import { EditorModal, useEditor } from '@/components/row-editor'
import { EditMenu, RemoveConfirm } from '@/components/sortable-list'
import { Switch } from '@/components/switch'
import { KIND_ICONS, kindLabel, PremiumName, UsageLine } from '@/components/tutorials/parts'
import { PlatformForm } from '@/components/tutorials/platform-form'
import { PlatformView } from '@/components/tutorials/platform-view'
import { platformOf, swapped, useTutorials, type Tutorials } from '@/components/tutorials/use-tutorials'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardAction, CardContent, CardDescription, CardFooter, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { api } from '@/lib/api'
import type { TutorialDefaultsResponse, TutorialPlatform, TutorialsResponse } from '@/lib/api-types'
import { messageOf } from '@/lib/failure'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/utils'

/** What the page is for, under its title (and the settings search's words for it: scripts/settings-index.mjs). */
const DESCRIPTION =
  'آموزش اتصال برای هر دستگاه: برنامه‌هایی که مشتری نصب می‌کند، مراحل هر کدام، لینک‌های دانلود، آدرس اتصال سریع مینی‌اپ و عکس و ویدیوی آموزشی. ربات زیر «📚 آموزش» و مینی‌اپ و وب‌سایت همین‌ها را نشان می‌دهند.'

/**
 * «آموزش‌ها»: the shop's devices (`/tutorials`) and a device's guides (`/tutorials/:platform`), each guide edited in its
 * dialog there — all from one read.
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
  const parts = [added.platforms > 0 && `${formatNumber(added.platforms)} دستگاه`, added.guides > 0 && `${formatNumber(added.guides)} آموزش`].filter(Boolean)
  return `${parts.join(' و ')} پیش‌فرض اضافه شد`
}

/** The devices as cards, in the order customers see them, with the shop's files' space and the defaults to bring back. */
function PlatformsView() {
  const tutorials = useTutorials()
  const { read, tree } = tutorials
  const failure = useReadFailure(read)
  const editor = useEditor<TutorialPlatform>()
  const [removing, setRemoving] = useState<TutorialPlatform | null>(null)
  const [restoring, setRestoring] = useState(false)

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
            {add('default')}
          </>
        }
      />

      {tree && <UsageLine usage={tree.usage} />}

      {!tree ? (
        failure.error ? (
          <ErrorState what="آموزش‌ها" error={failure.error} onRetry={() => void read.refetch()} retrying={failure.retrying} />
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
              {add('secondary')}
            </div>
          }
        />
      ) : (
        <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" aria-label="دستگاه‌ها">
          {tree.platforms.map((platform, index) => (
            <PlatformCard key={platform.id} tutorials={tutorials} tree={tree} platform={platform} index={index} onEdit={() => editor.edit(platform)} onRemove={() => setRemoving(platform)} />
          ))}
        </ul>
      )}

      <EditorModal editor={editor} size="lg" title={(platform) => (platform ? `ویرایش «${platform.name}»` : 'افزودن دستگاه')}>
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
        description={(platform) => `«${platform.name}» حذف می‌شود.`}
        details={(platform) =>
          platform.guides.length === 0 ? 'این دستگاه آموزشی ندارد.' : `${formatNumber(platform.guides.length)} آموزش این دستگاه هم با همه عکس‌ها، ویدیوها و فایل‌هایشان حذف می‌شوند و برنمی‌گردند.`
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
        error={defaults.error && messageOf(defaults.error)}
        onConfirm={() => defaults.mutate()}
      >
        چیزی حذف یا عوض نمی‌شود: دستگاه یا آموزشی که با همان نام هست، همان‌طور که هست می‌ماند.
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

/** A device: its kind's icon, its name as the bot shows it, its guides, its switch, its place in the order and its menu. */
function PlatformCard({ tutorials, tree, platform, index, onEdit, onRemove }: PlatformCardProps) {
  const Icon = KIND_ICONS[platform.kind]
  const to = `/tutorials/${platform.id}`
  const active = platform.guides.filter((guide) => guide.is_active).length
  const unseen = platform.is_active && active === 0
  const more = platform.guides.length - NAMED_GUIDES

  return (
    <li className="min-w-0">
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
            <ul className="flex flex-wrap gap-1.5" aria-label={`آموزش‌های ${platform.name}`}>
              {platform.guides.slice(0, NAMED_GUIDES).map((guide) => (
                <li key={guide.id}>
                  <Badge variant={guide.is_active ? 'neutral' : 'outline'} className={cn('h-6 max-w-48 px-2 text-footnote font-normal', !guide.is_active && 'line-through decoration-faint')}>
                    {guide.featured && (
                      <>
                        <Star className="fill-current text-warning" aria-hidden />
                        <span className="sr-only">پیشنهادی: </span>
                      </>
                    )}
                    <span className="truncate">{guide.title}</span>
                  </Badge>
                </li>
              ))}
              {more > 0 && (
                <li>
                  <Badge variant="outline" className="h-6 px-2 text-footnote font-normal">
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
    </li>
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
