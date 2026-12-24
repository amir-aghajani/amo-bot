import { useEffect, useState } from 'react'
import { useNavigate, useParams } from 'react-router'
import { BackLink } from '@/components/back-link'
import { ErrorState } from '@/components/error-state'
import { Page, ReadFailure, useReadFailure } from '@/components/page'
import { GuideForm } from '@/components/tutorials/guide-page/guide-form'
import { GuideHeader } from '@/components/tutorials/guide-page/guide-header'
import { guideOf, platformOf, useTutorials } from '@/components/tutorials/use-tutorials'
import { Skeleton } from '@/components/ui/skeleton'
import type { TutorialGuide } from '@/lib/api-types'
import { useTitleSubject } from '@/lib/document-title'
import { useUploadGuard } from '@/lib/use-unsaved-guard'

/** An address's id: its number, or null for anything else. */
const idOf = (part: string | undefined): number | null => (part !== undefined && /^\d+$/.test(part) ? Number(part) : null)

/**
 * A guide's page («/tutorials/:platform/guides/:guide», `new` for a new guide on the device): all of a guide on one page,
 * so nothing saved is ever out of sight — edited in place, from the same read as the device's page.
 */
export function TutorialGuidePage() {
  const { platform, guide } = useParams()

  // Each guide's page starts afresh.
  return <GuidePage key={guide} at={idOf(platform)} id={guide === 'new' ? 'new' : idOf(guide)} />
}

interface GuidePageProps {
  /** The device the address names; null when it names none. */
  at: number | null
  /** The guide the address names, `new`, or null when it names none. */
  id: number | 'new' | null
}

/**
 * The guide followed in the tree: once seen, its last copy stays on screen should it go — deleted elsewhere it is said,
 * nothing more is saved; deleted from here the device's page opens. One never seen is not found — once the read under
 * way has not brought it either. An upload under way holds every way out of the page.
 */
function GuidePage({ at, id }: GuidePageProps) {
  const tutorials = useTutorials()
  const { read, tree } = tutorials
  const failure = useReadFailure(read)
  const navigate = useNavigate()
  const [snapshot, setSnapshot] = useState<TutorialGuide | null>(null)
  const [removed, setRemoved] = useState(false)
  const [uploading, setUploading] = useState(false)
  const live = typeof id === 'number' ? guideOf(tree, id) : undefined
  if (live && live !== snapshot) setSnapshot(live)
  const guide = live ?? snapshot
  const gone = guide !== null && live === undefined
  const closed = gone || removed
  const here = at === null ? undefined : platformOf(tree, at)
  useUploadGuard(uploading && !closed)
  useTitleSubject(id === 'new' ? 'افزودن آموزش' : guide?.title)

  const backTo = guide?.platform_id ?? null
  useEffect(() => {
    if (removed) void navigate(backTo === null ? '/tutorials' : `/tutorials/${backTo}`, { replace: true })
  }, [removed, backTo, navigate])

  // A guide never seen (or a new one's device) the tree lacks may be one it has not read yet — added elsewhere just now:
  // the page waits for the read under way, or says why it failed, before it says «پیدا نشد».
  const missing = tree !== undefined && (id === 'new' ? here === undefined : guide === null)

  if (!tree || (missing && (read.isFetching || failure.error !== null))) {
    return (
      <Page width="default">
        <BackLink to={at === null ? '/tutorials' : `/tutorials/${at}`}>آموزش‌ها</BackLink>
        {failure.error ? (
          <ReadFailure what="آموزش‌ها" failure={failure} />
        ) : (
          <div className="grid gap-6" aria-busy="true" aria-label="در حال بارگذاری آموزش">
            <div className="grid gap-2">
              <Skeleton className="h-8 w-56 max-w-full" />
              <Skeleton className="h-4 w-40 max-w-full" />
            </div>
            <Skeleton className="h-56 w-full rounded-xl" />
            <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_300px]">
              <Skeleton className="h-64 w-full rounded-xl" />
              <Skeleton className="h-72 w-full rounded-xl max-lg:hidden" />
            </div>
          </div>
        )}
      </Page>
    )
  }

  if (missing) {
    return (
      <Page width="default">
        <BackLink to={here ? `/tutorials/${here.id}` : '/tutorials'}>{here ? <bdi className="min-w-0 wrap-anywhere">{here.name}</bdi> : 'آموزش‌ها'}</BackLink>
        {id === 'new' ? (
          <ErrorState variant="page" kind="not-found" title="این دستگاه پیدا نشد" description="شاید حذف شده باشد؛ از لیست دستگاه‌ها یکی را باز کنید." />
        ) : (
          <ErrorState variant="page" kind="not-found" title="این آموزش پیدا نشد" description="شاید حذف شده باشد؛ از آموزش‌های دستگاه یکی را باز کنید." />
        )}
      </Page>
    )
  }

  return (
    <Page width="default">
      <GuideHeader guide={guide} platform={guide ? platformOf(tree, guide.platform_id) : here} tree={tree} tutorials={tutorials} closed={closed} onRemoved={() => setRemoved(true)} />
      <GuideForm guide={guide} gone={gone && !removed} closed={closed} at={at} tree={tree} tutorials={tutorials} uploading={uploading} onUploading={setUploading} />
    </Page>
  )
}
