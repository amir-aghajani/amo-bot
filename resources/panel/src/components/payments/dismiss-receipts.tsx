import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ConfirmModal, type NoteSpec } from '@/components/confirm-modal'
import { api } from '@/lib/api'
import type { DismissReceiptsResponse } from '@/lib/api-types'
import { messageOf } from '@/lib/failure'
import { formatNumber } from '@/lib/format'
import { RECEIPT_DISMISSALS } from '@/lib/limits'
import { queryKeys } from '@/lib/query-keys'

/**
 * What a dismissal takes: the receipts ticked, or every one waiting for review (`waiting`: how many the list counts; `asOf`:
 * when it was read, by the server's clock) — of those the list counted, none sent since.
 */
export type DismissScope = { ids: number[] } | { waiting: number; asOf: string }

/** The most rounds of a hundred «همه» goes through: a queue that keeps filling is not chased for ever. */
const ROUNDS_MOST = 50

/** What the dismissal changes elsewhere, read again once it is over. */
const CHANGES = [queryKeys.payments, queryKeys.everyPayment, queryKeys.orders, queryKeys.dashboards, queryKeys.queues]

/** Two rounds' answers as one: their counts summed, the later one's `left` and `until`. */
const summed = (total: DismissReceiptsResponse, answer: DismissReceiptsResponse): DismissReceiptsResponse => ({
  dismissed: total.dismissed + answer.dismissed,
  skipped: total.skipped + answer.skipped,
  left: answer.left,
  until: answer.until,
})

/** How far a dismissal got: what its answered requests came to, and how many of the ticked receipts they named. */
interface Progress {
  total: DismissReceiptsResponse
  named: number
}

const NOTHING: Progress = { total: { dismissed: 0, skipped: 0, left: 0, until: null }, named: 0 }

/**
 * The receipts ticked, sent a hundred a request (the most one names): ticks kept across a list's pages may be more. It
 * goes on from `from`, and `answered` is told after each request: the first one refused ends it.
 */
async function dismissTicked(ids: readonly number[], note: string, from: Progress, answered: (progress: Progress) => void): Promise<DismissReceiptsResponse> {
  let { total, named } = from
  while (named < ids.length) {
    const batch = ids.slice(named, named + RECEIPT_DISMISSALS.MOST)
    total = summed(total, await api.post('/payments/dismiss', { ids: batch, note }))
    named += batch.length
    answered({ total, named })
  }
  return total
}

/** Every receipt waiting, a hundred a round, until none is left of those that had come by `asOf` — from `from` on, as dismissTicked(). */
async function dismissAll(asOf: string, note: string, from: Progress, answered: (progress: Progress) => void): Promise<DismissReceiptsResponse> {
  let { total } = from
  for (let round = 0; round < ROUNDS_MOST; round++) {
    const answer: DismissReceiptsResponse = await api.post('/payments/dismiss', { all: true, note, until: total.until ?? asOf })
    total = summed(total, answer)
    answered({ total, named: 0 })
    if (answer.left === 0 || answer.dismissed === 0) break
  }
  return total
}

/** What the customers read with it. */
const REASON: NoteSpec = { label: 'دلیل رد برای مشتری (اختیاری)', placeholder: 'مثلا: رسید تکراری بود — مشتری این متن را می‌بیند' }

/** What a dismissal does to each receipt, said before it is confirmed. */
const DOES =
  'هر رسید رد می‌شود، همان‌طور که «رد کردن» یک رسید را رد می‌کند: پرداختش ناموفق می‌شود و سفارشش باز می‌ماند تا مشتری دوباره بپردازد یا خودش منقضی شود. مشتری در تلگرام یا با ایمیل خبردار می‌شود، عکس رسیدی که از سایت فرستاده شده پاک می‌شود و در گروه گزارش‌ها یک خط برای همه ثبت می‌شود.'

/**
 * «رد رسیدها»: the receipts waiting for review that the list's selection ticked — or every one waiting — rejected at
 * once (POST /payments/dismiss), with a note for their customers, after a confirmation; both a hundred a request. «همه»
 * goes until none is left of those the list had when it was asked (its `meta.as_of`, then each answer's `until`): a
 * receipt sent since is left to be seen. A refusal part way (too many requests, the connection) stops it there: the
 * dialog says how many were rejected before it, with why, and pressed again it goes on from there. What it changed
 * elsewhere is read again — after such a failure too; `onDone` once it all went through.
 */
export function DismissReceiptsModal({ scope, onClose, onDone }: { scope: DismissScope | null; onClose: () => void; onDone: () => void }) {
  const queryClient = useQueryClient()
  const [progress, setProgress] = useState(NOTHING)
  const dismiss = useMutation({
    mutationFn: ({ taken, note }: { taken: DismissScope; note: string }) =>
      'ids' in taken ? dismissTicked(taken.ids, note, progress, setProgress) : dismissAll(taken.asOf, note, progress, setProgress),
    onSuccess: ({ dismissed, skipped }) => {
      setProgress(NOTHING)
      const decided = skipped > 0 ? `${formatNumber(skipped)} رسید پیش‌تر تعیین تکلیف شده بود.` : undefined
      if (dismissed > 0) toast.success(`${formatNumber(dismissed)} رسید رد شد`, { description: decided })
      else toast.warning('رسیدی رد نشد', { description: decided })
      onDone()
    },
    onError: () => {
      for (const queryKey of CHANGES) void queryClient.invalidateQueries({ queryKey })
    },
    meta: { quiet: true, invalidates: CHANGES },
  })

  const all = scope !== null && 'waiting' in scope
  const refusal = dismiss.error && messageOf(dismiss.error, 'ids', 'note')
  const before = progress.total.dismissed

  return (
    <ConfirmModal
      open={scope !== null}
      onClose={() => {
        dismiss.reset()
        setProgress(NOTHING)
        onClose()
      }}
      title={scope === null ? '' : all ? 'رد همه رسیدهای در انتظار' : `رد ${formatNumber(scope.ids.length)} رسید`}
      description={scope !== null && 'waiting' in scope ? `همه ${formatNumber(scope.waiting)} رسیدی که در انتظار بررسی است رد می‌شود.` : 'رسیدهای انتخاب‌شده رد می‌شوند.'}
      confirmLabel="رد رسیدها"
      destructive
      pending={dismiss.isPending}
      note={REASON}
      failure={dismiss.error}
      error={refusal && before > 0 ? `${formatNumber(before)} رسید رد شد ولی کار تمام نشد: ${refusal}` : refusal}
      onConfirm={(note) => scope && dismiss.mutate({ taken: scope, note })}
    >
      {DOES}
    </ConfirmModal>
  )
}
