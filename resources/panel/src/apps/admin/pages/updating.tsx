import { useEffect } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { underWay, UpdateSection } from '@/apps/admin/settings/update-section'
import { PublicScreen } from '@/components/public-screen'
import { useDocumentTitle } from '@/lib/document-title'
import { updateQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'

/** How often the server is asked whether the shop is open, once its update is over. */
const OPEN_AGAIN_MS = 5_000

/**
 * The owner's whole panel while the shop's database waits for its upgrades (AppInfo `updating`): every other screen's
 * requests are held, so the update screen stands alone, and says what to press.
 */
export function UpdatingPage() {
  useDocumentTitle('به‌روزرسانی')
  const queryClient = useQueryClient()
  // Another tab, or another device, may finish it: read again as the owner comes back to this one.
  const update = useQuery({ ...updateQuery, refetchOnWindowFocus: 'always' }).data
  // The lock that says where the database is cannot be read: nothing to press until its file is put right.
  const stuck = Boolean(update?.mismatch)
  // Nothing left to finish: the panel comes back once the server says the shop is open, asked until it does.
  const over = update !== undefined && !stuck && !underWay(update.run)
  useEffect(() => {
    if (!over) return
    const ask = () => void queryClient.invalidateQueries({ queryKey: queryKeys.app })
    ask()
    const timer = window.setInterval(ask, OPEN_AGAIN_MS)
    return () => window.clearInterval(timer)
  }, [over, queryClient])

  return (
    <PublicScreen
      wide
      title={stuck ? 'نسخه دیتابیس معلوم نیست' : 'به‌روزرسانی هنوز تمام نشده'}
      description={
        stuck
          ? 'فایلی که نسخه دیتابیس را نشان می‌دهد درست نیست. کاری را که پایین نوشته شده انجام دهید و صفحه را تازه کنید؛ تا آن وقت ربات، سایت و مینی‌اپ به مشتری‌ها جواب «در حال به‌روزرسانی» می‌دهند.'
          : 'فایل‌های نسخه تازه روی هاست است و فقط دیتابیس مانده. «ادامه به‌روزرسانی» را بزنید و تا پایان کار صفحه را باز نگه دارید؛ تا آن وقت ربات، سایت و مینی‌اپ به مشتری‌ها جواب «در حال به‌روزرسانی» می‌دهند.'
      }
    >
      <div className="grid gap-4">
        <UpdateSection />
      </div>
    </PublicScreen>
  )
}
