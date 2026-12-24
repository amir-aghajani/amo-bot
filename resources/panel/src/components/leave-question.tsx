import { ConfirmModal } from '@/components/confirm-modal'
import { useLeaveQuestion, type LeaveReason } from '@/lib/use-unsaved-guard'

/** The question's words, by what leaving would lose. */
const WORDS: Record<LeaveReason, { title: string; body: string; confirm: string }> = {
  unsaved: { title: 'تغییرات ذخیره نشده‌اند', body: 'تغییراتی که ذخیره نکرده‌اید از بین می‌روند.', confirm: 'رها کردن تغییرات' },
  upload: { title: 'فایلی هنوز آپلود می‌شود', body: 'با رفتن از این صفحه آپلود نیمه‌کاره می‌ماند و فایل ذخیره نمی‌شود.', confirm: 'لغو آپلود و رفتن' },
}

/**
 * The unsaved-changes question (lib/use-unsaved-guard) — or, while an upload is under way, the question about the upload
 * —, drawn once by the root route: the panel's own dialog rather than `window.confirm`, so it is Persian, right to left,
 * and shows over a dialog it is asked from. Staying is the default.
 */
export function LeaveQuestion() {
  const { asking, reason, answer } = useLeaveQuestion()
  const words = WORDS[reason]

  return (
    <ConfirmModal open={asking} onClose={() => answer(false)} title={words.title} confirmLabel={words.confirm} cancelLabel="ماندن" destructive onConfirm={() => answer(true)}>
      {words.body}
    </ConfirmModal>
  )
}
