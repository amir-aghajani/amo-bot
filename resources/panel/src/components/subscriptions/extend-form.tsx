import { useId } from 'react'
import { useQueryClient, type QueryKey } from '@tanstack/react-query'
import { Gift } from 'lucide-react'
import { Field } from '@/components/field'
import { FormActions } from '@/components/form-footer'
import { GrantAmountFields, GrantOption, type GrantAmountHint } from '@/components/grants/grant-terms'
import { NoteInput } from '@/components/note-input'
import { api, unanswered } from '@/lib/api'
import type { SubscriptionExtensionRequest, SubscriptionRow } from '@/lib/api-types'
import { useMainShop } from '@/lib/auth'
import { decimalOf, formatTrafficBalance } from '@/lib/format'
import { useForm } from '@/lib/use-form'
import { requestParts, useRequestKey } from '@/lib/use-request-key'

/** The form as the admin fills it in: the request whole, the amounts as typed. */
const EXTENSION: Required<SubscriptionExtensionRequest> & { days: string; traffic_gb: string } = { days: '', traffic_gb: '', note: '', notify: true }

interface ExtendFormProps {
  subscription: SubscriptionRow
  /** The traffic the shop's bot may still sell, where the panel reads it: what the GB comes out of in an agent's shop. */
  traffic?: number
  /** What the extension changes beside the service — the dialog's word on it —, read again once it went through. */
  invalidates: readonly QueryKey[]
  onCancel: () => void
  /** It went through: the service as it is now, and what it got in a word («زمان و حجم», «حجم»). */
  onExtended: (subscription: SubscriptionRow, gift: string) => void
  /** The service may have moved on (refused on its state, or no answer to say whether it was extended): it and the list behind it are read again. */
  onStale: () => void
}

/**
 * «افزایش زمان و حجم» for one service: days and GB on top of what it has (each field off when the service cannot take it
 * — no end date, no quota), a note for the customer and whether to tell them. In an agent's shop the GB come out of the
 * bot's traffic; days cost nothing. With no answer to say whether it went through, the service is read again and the form
 * says to send it again: the same extension goes under the same `Idempotency-Key`, so the server adds it once.
 */
export function ExtendForm({ subscription, traffic, invalidates, onCancel, onExtended, onStale }: ExtendFormProps) {
  const agentShop = !useMainShop()
  const id = useId()
  const queryClient = useQueryClient()
  const { values, patch, error, formError, failure, busy, dirty, submit, handleSubmit } = useForm(EXTENSION)
  const requestKey = useRequestKey()

  const extend = handleSubmit(async () => {
    const idempotencyKey = requestKey.keyFor(requestParts(values))
    const result = await submit(
      async () => {
        try {
          return await api.post(`/subscriptions/${subscription.id}/extend`, values, { idempotencyKey })
        } catch (failed) {
          if (unanswered(failed)) {
            onStale()
            for (const queryKey of invalidates) void queryClient.invalidateQueries({ queryKey })
          }
          throw failed
        }
      },
      {
        onInvalid: (errors) => {
          if (errors.status) onStale()
        },
        invalidates,
      },
    )
    if (!result) return
    requestKey.done()
    onExtended(result.subscription, giftWords(values))
  })

  return (
    <form onSubmit={extend} noValidate className="grid gap-4">
      <GrantAmountFields values={values} change={patch} error={error} days={daysHint(subscription)} traffic={trafficHint(subscription, agentShop, traffic)} />
      <Field id={`${id}-note`} label="توضیح برای مشتری" optional error={error('note')} hint="در پیامی که مشتری در تلگرام یا با ایمیل می‌گیرد نشان داده می‌شود.">
        <NoteInput rows={2} value={values.note} onChange={(e) => patch({ note: e.target.value })} placeholder="مثلا: جبران قطعی دیروز" />
      </Field>
      <GrantOption label="پیام به مشتری" hint="مشتری در تلگرام یا با ایمیل می‌بیند چه چیزی به سرویسش اضافه شد." checked={values.notify} onCheckedChange={(notify) => patch({ notify })} />
      <FormActions error={formError} failure={failure} keyed onCancel={onCancel} submitLabel="افزایش زمان و حجم" busy={busy} icon={Gift} dirty={dirty} />
    </form>
  )
}

/** What the service got, in a word, by what was typed: «زمان و حجم», «زمان» or «حجم». */
function giftWords(values: { days: string; traffic_gb: string }): string {
  return [above(values.days) && 'زمان', above(values.traffic_gb) && 'حجم'].filter(Boolean).join(' و ')
}

/** An amount typed above zero — Persian digits, a decimal sign. */
function above(typed: string): boolean {
  return Number(decimalOf(typed) ?? 0) > 0
}

/** What days do to the service — onto its deadline, or onto its term while it waits for its first connection —, or that it never ends. */
function daysHint(subscription: SubscriptionRow): GrantAmountHint {
  if (subscription.expires_at !== null) return { hint: 'به تاریخ پایان سرویس اضافه می‌شود.' }
  if (subscription.duration_hours > 0) return { hint: 'به مدت سرویس اضافه می‌شود؛ زمانش از اولین اتصال مشتری شروع می‌شود.' }
  return { hint: 'این سرویس تاریخ پایان ندارد.', off: true }
}

/** What traffic does to the service — and, in an agent's shop, what it comes out of —, or that it has no quota. */
function trafficHint(subscription: SubscriptionRow, agentShop: boolean, left: number | undefined): GrantAmountHint {
  if (subscription.traffic.limit === 0) return { hint: 'حجم این سرویس نامحدود است.', off: true }
  if (!agentShop) return { hint: 'روی حجم سرویس اضافه می‌شود.' }
  return { hint: `روی حجم سرویس اضافه و از حجم ربات این فروشگاه کم می‌شود${left === undefined ? '' : ` (${formatTrafficBalance(left)} مانده)`}.` }
}
