import { useEffect, useRef } from 'react'
import { Images, TriangleAlert } from 'lucide-react'
import { useLocation } from 'react-router'
import { EmptyState } from '@/components/empty-state'
import { GuideSection } from '@/components/tutorials/guide-page/guide-section'
import { MediaSection } from '@/components/tutorials/media-section'
import type { Tutorials } from '@/components/tutorials/use-tutorials'
import { Button } from '@/components/ui/button'
import type { TutorialGuide, TutorialsResponse } from '@/lib/api-types'

interface MediaPartProps {
  /** The guide as the tree holds it now; null for a new one, which takes files once saved. */
  guide: TutorialGuide | null
  tree: TutorialsResponse
  tutorials: Tutorials
  onUploading: (pending: boolean) => void
  /** The form above has unsaved changes: said here, past the form's save, with the way to it. */
  unsaved: boolean
  /** Take the focus to the form's save. */
  onToSave: () => void
}

/**
 * «رسانه‌ها», after the form: each change saved at once (MediaSection). Arrived at by the address's `#media` — a guide
 * just added, a card's «رسانه‌ها» — it scrolls into view and its title takes the focus (the panel's <base> keeps the
 * browser from following the fragment itself).
 */
export function MediaPart({ guide, tree, tutorials, onUploading, unsaved, onToSave }: MediaPartProps) {
  const title = useRef<HTMLHeadingElement>(null)
  const { hash } = useLocation()
  const arriving = useRef(hash === '#media')

  useEffect(() => {
    if (!arriving.current) return
    arriving.current = false
    title.current?.closest('section')?.scrollIntoView({ block: 'start' })
    title.current?.focus({ preventScroll: true })
  }, [])

  return (
    <GuideSection part="media" label="رسانه‌ها" title="رسانه‌ها" titleRef={title} resetKey={guide}>
      {guide === null ? (
        <EmptyState compact icon={Images} title="اول آموزش را ذخیره کنید" description="عکس، ویدیو، فایل و لینک به آموزش ذخیره‌شده اضافه می‌شوند؛ بعد از «افزودن آموزش» همین‌جا باز می‌شوند." />
      ) : (
        <MediaSection guide={guide} tree={tree} tutorials={tutorials} onUploading={onUploading} />
      )}
      {unsaved && (
        <p className="flex flex-wrap items-center gap-x-1.5 gap-y-1 text-footnote text-warning">
          <TriangleAlert className="size-3.5 shrink-0" aria-hidden />
          تغییرهای بالای صفحه هنوز ذخیره نشده‌اند.
          <Button variant="link" size="sm" className="touch-target" onClick={onToSave}>
            رفتن به ذخیره
          </Button>
        </p>
      )}
    </GuideSection>
  )
}
