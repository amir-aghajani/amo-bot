import type { QueryKey } from '@tanstack/react-query'
import { toast } from 'sonner'
import { OrderKindsField, PlanReachField, targetsRead } from '@/components/discounts/targets'
import { WindowField } from '@/components/discounts/window-field'
import { Field } from '@/components/field'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { SwitchRow } from '@/components/switch-row'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import type { OwnOrderType, SaleRequest, SaleRow } from '@/lib/api-types'
import { windowEnd, windowRequest, type WindowEnd } from '@/lib/discount-window'
import { queryKeys } from '@/lib/query-keys'
import { asWhole, trimmed } from '@/lib/use-form'
import { requestParts, useRequestKey } from '@/lib/use-request-key'
import { useRowForm } from '@/lib/use-row-form'

interface SaleFormProps {
  /** The sale as the list has it now (useRowForm). */
  sale: SaleRow | null
  /** Other reads to refresh once it is saved (useRows' `invalidates`). */
  invalidates: readonly QueryKey[]
  onSaved: (sale: SaleRow) => void
  onCancel: () => void
}

interface Draft {
  name: string
  percent: string
  order_types: OwnOrderType[] | null
  /** With `category_ids`: both null for every plan, else both lists (either may be empty). */
  plan_ids: number[] | null
  category_ids: number[] | null
  /** The window's ends, under the names the server refuses them by. */
  starts_at: WindowEnd
  ends_at: WindowEnd
  enabled: boolean
}

function requestOf(draft: Draft): SaleRequest {
  return {
    name: draft.name,
    percent: draft.percent,
    order_types: draft.order_types,
    plan_ids: draft.plan_ids,
    category_ids: draft.category_ids,
    starts_at: windowRequest(draft.starts_at),
    ends_at: windowRequest(draft.ends_at),
    enabled: draft.enabled,
  }
}

/** The draft as the server reads it, for `dirty`: its name trimmed, its percent by its digits, what it applies to as sets. */
function readOf(draft: Draft): unknown {
  return trimmed({
    ...requestOf(draft),
    percent: asWhole(draft.percent),
    order_types: targetsRead(draft.order_types),
    plan_ids: targetsRead(draft.plan_ids),
    category_ids: targetsRead(draft.category_ids),
  })
}

/** A timed sale created or edited: the name customers see, its percent off, the order kinds, plans and plan categories, and its window. */
export function SaleForm({ sale, invalidates, onSaved, onCancel }: SaleFormProps) {
  const everyPlan = sale === null || (sale.plans === null && sale.categories === null)
  const { values, set, patch, revert, error, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm<Draft>(
    sale,
    {
      name: sale?.name ?? '',
      percent: sale ? String(sale.percent) : '',
      order_types: sale ? sale.order_types : null,
      plan_ids: everyPlan ? null : (sale.plans ?? []).map((plan) => plan.id),
      category_ids: everyPlan ? null : (sale.categories ?? []).map((category) => category.id),
      starts_at: windowEnd(sale?.starts_at ?? null),
      ends_at: windowEnd(sale?.ends_at ?? null, '23:00'),
      enabled: sale?.enabled ?? true,
    },
    { list: queryKeys.sales, reads: readOf },
  )
  const requestKey = useRequestKey()

  const save = handleSubmit(async () => {
    const body = requestOf(values)
    // Sent again after no answer, a new sale goes under the same key: made once.
    const idempotencyKey = sale ? undefined : requestKey.keyFor(requestParts(body))
    const data = await submit(() => (sale ? api.put(`/sales/${sale.id}`, { ...body, ...opened }) : api.post('/sales', body, { idempotencyKey })), { invalidates })
    if (data) {
      requestKey.done()
      toast.success(sale ? 'فروش ویژه ذخیره شد' : 'فروش ویژه ساخته شد')
      onSaved(data.sale)
    }
  })

  return (
    <form onSubmit={save} noValidate className="grid gap-5">
      <div className="grid gap-4 sm:grid-cols-[1fr_8rem]">
        <Field id="sale_name" label="نام" error={error('name')} hint="همان چیزی که مشتری کنار قیمت می‌بیند؛ مثلا «فروش ویژه نوروز».">
          <Input value={values.name} onChange={(e) => set('name', e.target.value)} placeholder="فروش ویژه نوروز" autoFocus={!sale} />
        </Field>
        <Field id="sale_percent" label="درصد تخفیف" error={error('percent')} hint="1 تا 100">
          <Input dir="ltr" inputMode="numeric" autoComplete="off" placeholder="20" value={values.percent} onChange={(e) => set('percent', e.target.value)} />
        </Field>
      </div>

      <OrderKindsField value={values.order_types} onChange={(kinds) => set('order_types', kinds)} error={error('order_types')} />
      <PlanReachField
        value={{ plan_ids: values.plan_ids, category_ids: values.category_ids }}
        onChange={patch}
        error={[error('plan_ids'), error('category_ids')].filter((message) => message !== undefined)}
      />

      <div className="grid gap-4 sm:grid-cols-2">
        <WindowField id="sale_starts" label="شروع" value={values.starts_at} onChange={(starts) => set('starts_at', starts)} error={error('starts_at')} open="از همین حالا" />
        <WindowField id="sale_ends" label="پایان" value={values.ends_at} onChange={(ends) => set('ends_at', ends)} error={error('ends_at')} open="بدون پایان" />
      </div>

      <SwitchRow label="فعال" hint="فروش ویژه غیرفعال روی قیمتی اثر ندارد." checked={values.enabled} onCheckedChange={(checked) => set('enabled', checked)} error={error('enabled')} bordered={false} />
      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      <FormActions error={formError} failure={failure} keyed={!sale} onCancel={onCancel} submitLabel={sale ? 'ذخیره تغییرات' : 'ساخت فروش ویژه'} busy={busy} dirty={dirty} onRevert={revert} />
    </form>
  )
}
