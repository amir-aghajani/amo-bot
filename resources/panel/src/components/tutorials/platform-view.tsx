import { useId, useState } from 'react'
import { BookOpenText, Images, Pencil, Plus, Star, StarOff, TriangleAlert } from 'lucide-react'
import { BackLink } from '@/components/back-link'
import { plainText, TelegramText } from '@/components/bot-texts/telegram-html'
import { Callout } from '@/components/callout'
import { EmptyState } from '@/components/empty-state'
import { ErrorState } from '@/components/error-state'
import { RowTitleButton } from '@/components/list-view'
import { OrderControls } from '@/components/order-controls'
import { Page, PageSection, useReadFailure } from '@/components/page'
import { PageHeader } from '@/components/page-header'
import { EditorModal, useEditor } from '@/components/row-editor'
import { EditMenu, RemoveConfirm } from '@/components/sortable-list'
import { Switch } from '@/components/switch'
import { GuideEditor, type OpenGuide } from '@/components/tutorials/guide-editor'
import { MediaHints } from '@/components/tutorials/media-hints'
import { KIND_ICONS, kindLabel, PremiumName } from '@/components/tutorials/parts'
import { PlatformForm } from '@/components/tutorials/platform-form'
import { platformOf, swapped, useTutorials } from '@/components/tutorials/use-tutorials'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardAction, CardContent, CardDescription, CardFooter, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { Skeleton } from '@/components/ui/skeleton'
import type { TutorialGuide, TutorialPlatform } from '@/lib/api-types'
import { useTitleSubject } from '@/lib/document-title'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/utils'

/**
 * A device's guides («/tutorials/:platform»): the device's own words and switch above, then its guides as cards in the
 * order customers see them — each with its ⭐, its switch, what it holds and what of it the bot alone can show —, each
 * opening its editor.
 */
export function PlatformView({ id }: { id: number }) {
  const tutorials = useTutorials()
  const { read, tree } = tutorials
  const failure = useReadFailure(read)
  const platform = platformOf(tree, id)
  const editor = useEditor<TutorialPlatform>()
  const [removing, setRemoving] = useState<TutorialGuide | null>(null)
  const [opened, setOpened] = useState<OpenGuide | null>(null)
  const limitId = useId()
  useTitleSubject(platform?.name)

  if (!tree) {
    return (
      <Page width="default">
        <BackLink to="/tutorials">آموزش‌ها</BackLink>
        {failure.error ? (
          <ErrorState what="آموزش‌ها" error={failure.error} onRetry={() => void read.refetch()} retrying={failure.retrying} />
        ) : (
          <div className="grid gap-4" aria-busy="true" aria-label="در حال بارگذاری آموزش‌ها">
            <Skeleton className="h-9 w-64" />
            <div className="grid gap-4 md:grid-cols-2">
              <Skeleton className="h-44 w-full rounded-xl" />
              <Skeleton className="h-44 w-full rounded-xl" />
            </div>
          </div>
        )}
      </Page>
    )
  }

  if (!platform) {
    return (
      <Page width="default">
        <BackLink to="/tutorials">آموزش‌ها</BackLink>
        <ErrorState variant="page" kind="not-found" title="این دستگاه پیدا نشد" description="شاید حذف شده باشد؛ از لیست دستگاه‌ها یکی را باز کنید." />
      </Page>
    )
  }

  const Icon = KIND_ICONS[platform.kind]
  const guides = platform.guides
  // The device's most guides reached: the form is not opened, and the limit is said beside the button (a held button
  // shows no tooltip).
  const full = guides.length >= tree.limits.guides
  const add = (variant: 'default' | 'secondary') => (
    <Button variant={variant} icon={Plus} aria-disabled={full} aria-describedby={full ? limitId : undefined} onClick={() => setOpened({ id: null, tab: 'details' })}>
      افزودن آموزش
    </Button>
  )

  return (
    <Page width="default">
      <BackLink to="/tutorials">آموزش‌ها</BackLink>
      <PageHeader
        title={
          <span className="inline-flex items-center gap-2">
            <Icon className="size-6 shrink-0 text-muted-foreground" aria-hidden />
            <span className="min-w-0">
              <PremiumName name={platform.name} emojiId={platform.emoji_id} />
            </span>
          </span>
        }
        count={guides.length}
        description={`${kindLabel(tree, platform.kind)}: برنامه‌هایی که مشتری روی این دستگاه نصب می‌کند، به همین ترتیب. آموزش «پیشنهادی» با ⭐ نشان داده می‌شود.`}
        actions={
          <>
            {full && (
              <span id={limitId} className="text-footnote text-warning">
                هر دستگاه حداکثر {formatNumber(tree.limits.guides)} آموزش دارد؛ برای آموزش تازه، یکی را حذف کنید.
              </span>
            )}
            <Button variant="secondary" icon={Pencil} onClick={() => editor.edit(platform)}>
              ویرایش دستگاه
            </Button>
            {add('default')}
          </>
        }
      />

      {/* About the whole page, so under its header — before its parts. */}
      {platform.is_active && guides.length > 0 && !guides.some((guide) => guide.is_active) && (
        <Callout tone="warning" icon={TriangleAlert}>
          هیچ آموزش این دستگاه روشن نیست؛ تا یکی روشن نشود، دستگاه به مشتری نشان داده نمی‌شود.
        </Callout>
      )}

      <Card>
        <CardContent className="flex flex-wrap items-center gap-x-6 gap-y-3 pt-4">
          <div className="grid min-w-0 flex-1 basis-64 gap-1">
            <p className="text-footnote font-medium text-muted-foreground">یادداشت بالای آموزش‌ها</p>
            {platform.note ? (
              <div className="text-body leading-relaxed wrap-anywhere whitespace-pre-wrap">
                <TelegramText html={platform.note} />
              </div>
            ) : (
              <p className="text-body text-faint">بدون یادداشت</p>
            )}
          </div>
          <label className="flex cursor-pointer items-center gap-3">
            <span className="text-body">{platform.is_active ? 'این دستگاه به مشتری نشان داده می‌شود' : 'این دستگاه خاموش است'}</span>
            <Switch checked={platform.is_active} onCheckedChange={(is_active) => tutorials.patchPlatform.mutate({ platform, is_active })} aria-label={`فعال بودن ${platform.name}`} />
          </label>
        </CardContent>
      </Card>

      <PageSection title="آموزش‌ها">
        {guides.length === 0 ? (
          <EmptyState
            framed
            icon={BookOpenText}
            title="این دستگاه هنوز آموزشی ندارد"
            description="برای هر برنامه‌ای که مشتری روی این دستگاه نصب می‌کند یک آموزش بسازید: مراحل، لینک دانلود، عکس یا ویدیو."
            action={add('secondary')}
          />
        ) : (
          <ul className="grid gap-4 md:grid-cols-2" aria-label={`آموزش‌های ${platform.name}`}>
            {guides.map((guide, index) => (
              <GuideCard
                key={guide.id}
                guide={guide}
                index={index}
                count={guides.length}
                onOpen={(tab) => setOpened({ id: guide.id, tab })}
                held={tutorials.reorderGuides.isPending}
                onMove={(delta) => {
                  const ids = swapped(
                    guides.map((row) => row.id),
                    index,
                    delta,
                  )
                  if (ids) tutorials.reorderGuides.mutate({ platform, ids })
                }}
                onSwitch={(changes) => tutorials.patchGuide.mutate({ guide, changes })}
                onRemove={() => setRemoving(guide)}
              />
            ))}
          </ul>
        )}
      </PageSection>

      <EditorModal editor={editor} size="lg" title={(row) => `ویرایش «${row?.name ?? ''}»`}>
        {(row) => (
          <PlatformForm
            // The device as the tree holds it now: the form follows a change made elsewhere meanwhile.
            platform={row && (platformOf(tree, row.id) ?? row)}
            kinds={tree.kinds}
            onCancel={editor.close}
            onSaved={(saved) => {
              tutorials.putPlatform(saved)
              editor.close()
            }}
          />
        )}
      </EditorModal>

      <GuideEditor open={opened} platform={platform} tree={tree} tutorials={tutorials} onOpen={setOpened} />

      <RemoveConfirm
        row={removing}
        remove={tutorials.removeGuide}
        title="حذف آموزش"
        description={(guide) => `آموزش «${guide.title}» حذف می‌شود.`}
        details={(guide) => (guide.media.length === 0 ? 'این آموزش رسانه‌ای ندارد.' : `${formatNumber(guide.media.length)} رسانه آن هم حذف می‌شود و برنمی‌گردد.`)}
        removed="آموزش حذف شد"
        onClose={() => setRemoving(null)}
      />
    </Page>
  )
}

interface GuideCardProps {
  guide: TutorialGuide
  index: number
  count: number
  /** Open the guide's editor, on one of its parts. */
  onOpen: (tab: OpenGuide['tab']) => void
  held: boolean
  onMove: (delta: -1 | 1) => void
  onSwitch: (changes: { is_active?: boolean; featured?: boolean }) => void
  onRemove: () => void
}

/** A guide's card: its title (to its editor) with ⭐, its steps' start, what it holds, its switch, its place and its menu. */
function GuideCard({ guide, index, count, onOpen, held, onMove, onSwitch, onRemove }: GuideCardProps) {
  const steps = guide.body === null ? '' : plainText(guide.body)
  const holds = [
    guide.media.length > 0 && `${formatNumber(guide.media.length)} رسانه`,
    guide.links.length > 0 && `${formatNumber(guide.links.length)} لینک نصب`,
    guide.import_url !== null && 'اتصال سریع',
  ].filter(Boolean)

  return (
    <li className="min-w-0">
      <Card className="h-full">
        <CardHeader>
          <CardHeading>
            <CardTitle className="flex-wrap text-heading">
              <span className={cn('min-w-0', !guide.is_active && 'text-muted-foreground')}>
                <RowTitleButton onClick={() => onOpen('details')}>
                  <PremiumName name={guide.title} emojiId={guide.emoji_id} />
                </RowTitleButton>
              </span>
              {guide.featured && (
                <Badge variant="warning">
                  <Star className="fill-current" aria-hidden />
                  پیشنهادی
                </Badge>
              )}
              {!guide.is_active && <Badge variant="outline">خاموش</Badge>}
            </CardTitle>
            <CardDescription>{holds.length > 0 ? holds.join(' · ') : 'بدون رسانه و لینک'}</CardDescription>
          </CardHeading>
          <CardAction>
            <Switch checked={guide.is_active} onCheckedChange={(is_active) => onSwitch({ is_active })} aria-label={`فعال بودن ${guide.title}`} />
          </CardAction>
        </CardHeader>
        <CardContent className="grid flex-1 content-start gap-2">
          {steps === '' ? (
            <p className="text-footnote text-faint">هنوز مراحلی ننوشته‌اید.</p>
          ) : (
            <p className="line-clamp-3 text-footnote leading-relaxed whitespace-pre-line text-muted-foreground">{steps}</p>
          )}
          <MediaHints media={guide.media} />
        </CardContent>
        <CardFooter>
          <OrderControls label={guide.title} index={index} count={count} held={held} onMove={onMove} />
          <div className="ms-auto flex items-center gap-1">
            <Button variant="secondary" size="sm" onClick={() => onOpen('details')}>
              ویرایش<span className="sr-only"> {guide.title}</span>
            </Button>
            <EditMenu label={guide.title} onRemove={onRemove}>
              <DropdownMenuItem onSelect={() => onOpen('media')}>
                <Images aria-hidden />
                رسانه‌ها
              </DropdownMenuItem>
              <DropdownMenuItem onSelect={() => onSwitch({ featured: !guide.featured })}>
                {guide.featured ? <StarOff aria-hidden /> : <Star aria-hidden />}
                {guide.featured ? 'برداشتن از پیشنهادی' : 'پیشنهادی کردن'}
              </DropdownMenuItem>
            </EditMenu>
          </div>
        </CardFooter>
      </Card>
    </li>
  )
}
