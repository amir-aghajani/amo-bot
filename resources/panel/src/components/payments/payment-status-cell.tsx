import { Reviewer } from '@/components/reviewer'
import { StatusBadge } from '@/components/status-badge'
import type { PaymentRow } from '@/lib/api-types'
import { BANK_SMS_APPROVED, BANK_SMS_REVIEWER, HELD, PAYMENT_STATUS, toWallet } from '@/lib/statuses'

type PaymentState = Pick<PaymentRow, 'status' | 'amount' | 'to_wallet' | 'held' | 'auto_approved' | 'reviewer' | 'reviewer_name' | 'same_receipt'>

/**
 * A payment's status in a list's cell: its badge and, under it, whether it went to the wallet or is held for support, or
 * the receipt waiting for its review was sent for another payment too (its dialog says which) — and, with `decided` (the payments screen), who decided it: the shop by itself, a bank SMS, or the one who reviewed it.
 */
export function PaymentStatusCell({ payment, decided = false }: { payment: PaymentState; decided?: boolean }) {
  return (
    // The spaces between the lines keep them words apart for assistive tech («ناموفق توسط …»), not one.
    <div className="grid justify-items-start gap-0.5">
      {/* In its own column (from `md`) never narrower than its words: a column whose other lines may wrap would else cut the badge, which hides what overflows it. */}
      <StatusBadge status={PAYMENT_STATUS[payment.status]} className="md:min-w-max" /> {decided && payment.auto_approved && <span className="text-caption text-faint">تایید خودکار</span>}{' '}
      {payment.to_wallet && <span className="text-caption text-warning">{toWallet(payment)}</span>} {payment.held && <span className="text-caption text-warning">{HELD}</span>}{' '}
      {payment.status === 'awaiting_review' && payment.same_receipt !== null && <span className="text-caption text-warning">رسید تکراری</span>}{' '}
      {decided && payment.reviewer && !payment.auto_approved && (
        <span className="text-caption text-faint">
          <DecidedBy reviewer={payment.reviewer} person={payment.reviewer_name} />
        </span>
      )}
    </div>
  )
}

/**
 * Who decided a payment, under its status: «توسط» the one who reviewed it — or, a card payment a bank SMS named
 * («تایید خودکار واریز»), that it was approved so.
 */
export function DecidedBy({ reviewer, person }: { reviewer: string; person: string | null }) {
  if (reviewer === BANK_SMS_REVIEWER) return BANK_SMS_APPROVED

  return (
    <>
      توسط <Reviewer name={reviewer} person={person} />
    </>
  )
}
