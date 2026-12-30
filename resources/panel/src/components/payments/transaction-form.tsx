import type { QueryKey } from '@tanstack/react-query'
import { SearchCheck } from 'lucide-react'
import { Field } from '@/components/field'
import { FormActions } from '@/components/form-footer'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import type { PaymentCheckResponse, PaymentRow } from '@/lib/api-types'
import { useForm } from '@/lib/use-form'

interface TransactionFormProps {
  payment: PaymentRow
  /** What a settlement changes beside the payment — orders, services, the customer's wallet —, read again once it went through. */
  invalidates: readonly QueryKey[]
  onCancel: () => void
  /** The gateway was asked: the payment as it is now, and what the gateway said of it. */
  onAsked: (answer: PaymentCheckResponse) => void
  /** Refused on its state (it moved on meanwhile): it and the list behind it are read again. */
  onStale: () => void
}

/**
 * «ثبت شماره تراکنش» for an online payment whose gateway answers only with what the customer's return names (BitPay.ir),
 * for a customer who paid and never came back: the transaction id the gateway's panel shows for this payment — found
 * there by its invoice number, the payment's number in the shop — typed in and asked of the gateway (`POST …/transaction`).
 * Only the gateway's word moves the payment; its answer is said as «استعلام از درگاه»'s. For a payment made straight on a
 * blockchain (`coin`) it is the transfer's hash, asked of its network: «ثبت هش تراکنش».
 */
export function TransactionForm({ payment, invalidates, onCancel, onAsked, onStale }: TransactionFormProps) {
  const { values, set, error, formError, failure, busy, submit, handleSubmit } = useForm({ transaction: '' })

  const byHash = payment.coin !== null

  const ask = handleSubmit(async () => {
    const answer = await submit(() => api.post(`/payments/${payment.id}/transaction`, { transaction: values.transaction }), {
      invalidates,
      onInvalid: (errors) => {
        if (errors.status) onStale()
      },
    })
    if (answer) onAsked(answer)
  })

  return (
    <form onSubmit={ask} noValidate aria-label={byHash ? 'ثبت هش تراکنش' : 'ثبت شماره تراکنش'} className="grid gap-4">
      <Field
        id={`payment-transaction-${payment.id}`}
        label={byHash ? 'هش تراکنش یا لینک آن' : 'شماره تراکنش'}
        error={error('transaction')}
        hint={
          byHash ? (
            'فروشگاه تراکنش را در شبکه پیدا می‌کند و اگر دقیقا واریز همین پرداخت باشد، آن را تایید می‌کند. اگر مقدار آن فرق داشته باشد، پرداخت همان لحظه برای بررسی پشتیبانی نگه داشته می‌شود و دیگر استعلام یا هش دیگری نمی‌پذیرد؛ پس فقط هشی را ثبت کنید که از آن مطمئن هستید. هش فقط نشان می‌دهد واریزی انجام شده است، نه اینکه چه کسی آن را فرستاده است.'
          ) : (
            <>
              پرداختی را در پنل درگاه پیدا کنید که شماره فاکتورش <bdi className="tabular">{payment.id}</bdi> است و شماره تراکنش آن را اینجا بگذارید؛ فروشگاه با آن از درگاه می‌پرسد و اگر پرداخت شده
              باشد، آن را تایید می‌کند.
            </>
          )
        }
      >
        {/* The strip took the place of the button pressed: the focus comes to the field. */}
        <Input dir="ltr" inputMode={byHash ? 'text' : 'numeric'} autoComplete="off" autoFocus value={values.transaction} onChange={(event) => set('transaction', event.target.value)} />
      </Field>
      <FormActions error={formError} failure={failure} onCancel={onCancel} submitLabel="ثبت و استعلام" busy={busy} held={values.transaction.trim() === ''} icon={SearchCheck} />
    </form>
  )
}
