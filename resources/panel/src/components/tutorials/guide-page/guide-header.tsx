import { useEffect, useRef, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { Copy, Star, Trash2 } from 'lucide-react'
import { useLocation, useNavigate } from 'react-router'
import { BackLink } from '@/components/back-link'
import { PageHeader } from '@/components/page-header'
import { RemoveConfirm } from '@/components/sortable-list'
import { CopyGuideDialog } from '@/components/tutorials/copy-guide-dialog'
import { movedHere } from '@/components/tutorials/guide-page/guide-form'
import { PremiumName } from '@/components/tutorials/parts'
import { guideOf, type Tutorials } from '@/components/tutorials/use-tutorials'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import type { TutorialGuide, TutorialPlatform, TutorialsResponse } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { formatNumber } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { cn } from '@/lib/utils'

interface GuideHeaderProps {
  /** The guide as last seen; null on a new guide's page. */
  guide: TutorialGuide | null
  /** The device it is under (a new guide's: the address's); none once gone with its guide. */
  platform: TutorialPlatform | undefined
  tree: TutorialsResponse
  tutorials: Tutorials
  /** Nothing more can be done to it: deleted (here or elsewhere). */
  closed: boolean
  /** Deleted from here: the page goes back to the device's. */
  onRemoved: () => void
}

/** What a guide holds, in a line: «۲ رسانه · ۱ لینک نصب · اتصال سریع». */
function holdings(guide: TutorialGuide): string {
  const holds = [
    guide.media.length > 0 && `${formatNumber(guide.media.length)} رسانه`,
    guide.links.length > 0 && `${formatNumber(guide.links.length)} لینک نصب`,
    guide.import_url !== null && 'اتصال سریع',
  ].filter(Boolean)
  return holds.length > 0 ? holds.join(' · ') : 'بدون رسانه و لینک'
}

/**
 * A guide's page's head: the way back to its device, its title as the bot shows it (as saved, not as typed) with
 * «خاموش» and ⭐ «پیشنهادی», what it holds, and its actions — «کپی آموزش» (the copy's page opens) and «حذف» (asked
 * first; the device's page opens). A new guide's says where it is added.
 */
export function GuideHeader({ guide, platform, tree, tutorials, closed, onRemoved }: GuideHeaderProps) {
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [copying, setCopying] = useState(false)
  const [removing, setRemoving] = useState<TutorialGuide | null>(null)
  const location = useLocation()
  const title = useRef<HTMLSpanElement>(null)
  const moved = useRef(movedHere(location.state))

  // Arrived by the page's own move (saved to another device): the focus the remount dropped goes to the title, and the
  // arrival is forgotten (a reload is no move).
  useEffect(() => {
    if (!moved.current) return
    moved.current = false
    title.current?.focus()
    void navigate({ pathname: location.pathname, search: location.search, hash: location.hash }, { replace: true, state: null })
  }, [location, navigate])

  const back = platform ? (
    <BackLink to={`/tutorials/${platform.id}`}>
      <bdi className="min-w-0 wrap-anywhere">
        <PremiumName name={platform.name} emojiId={platform.emoji_id} />
      </bdi>
    </BackLink>
  ) : (
    <BackLink to="/tutorials">آموزش‌ها</BackLink>
  )

  if (guide === null) {
    return (
      <>
        {back}
        <PageHeader title="افزودن آموزش" description={`آموزش تازه برای «${isolate(platform?.name ?? '')}»: نام برنامه، مراحل اتصال و لینک نصب. عکس و ویدیو را بعد از ذخیره اضافه می‌کنید.`} />
      </>
    )
  }

  return (
    <>
      {back}
      <PageHeader
        title={
          <span ref={title} tabIndex={-1} className="inline-flex flex-wrap items-center gap-2 rounded-sm outline-none focus-visible:focus-ring">
            <bdi className={cn('min-w-0', !guide.is_active && 'text-muted-foreground')}>
              <PremiumName name={guide.title} emojiId={guide.emoji_id} />
            </bdi>
            {guide.featured && (
              <Badge variant="warning">
                <Star className="fill-current" aria-hidden />
                پیشنهادی
              </Badge>
            )}
            {!guide.is_active && <Badge variant="outline">خاموش</Badge>}
          </span>
        }
        description={holdings(guide)}
        actions={
          !closed && (
            <>
              <Button variant="secondary" icon={Copy} className="max-md:h-11" onClick={() => setCopying(true)}>
                کپی آموزش
              </Button>
              <Button variant="danger-outline" icon={Trash2} className="max-md:h-11" onClick={() => setRemoving(guide)}>
                حذف
              </Button>
            </>
          )
        }
      />

      <CopyGuideDialog
        guide={guide}
        tree={tree}
        tutorials={tutorials}
        open={copying}
        onClose={() => setCopying(false)}
        onCopied={(copy) => {
          setCopying(false)
          void navigate(`/tutorials/${copy.platform_id}/guides/${copy.id}`)
        }}
      />

      <RemoveConfirm
        row={removing}
        remove={tutorials.removeGuide}
        title="حذف آموزش"
        description={(row) => `آموزش «${isolate(row.title)}» حذف می‌شود.`}
        details={(row) => (row.media.length === 0 ? 'این آموزش رسانه‌ای ندارد.' : `${formatNumber(row.media.length)} رسانه آن هم حذف می‌شود و برنمی‌گردد.`)}
        removed="آموزش حذف شد"
        onClose={() => {
          setRemoving(null)
          // Closed once deleted (the tree no longer holds it — the delete's own write comes first), or put away.
          if (guideOf(queryClient.getQueryData<TutorialsResponse>(queryKeys.tutorials), guide.id) === undefined) onRemoved()
        }}
      />
    </>
  )
}
