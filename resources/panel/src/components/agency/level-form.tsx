import type { QueryKey } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Field } from '@/components/field'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import type { AgencyLevelRow } from '@/lib/api-types'
import { amountDraft, decimalInput, formatMoney, tomanOf } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { asAmount, trimmed } from '@/lib/use-form'
import { useRowForm } from '@/lib/use-row-form'

interface LevelFormProps {
  /** The level as the list has it now (useRowForm). */
  level: AgencyLevelRow | null
  /** Other reads to refresh once it is saved (useRows' `invalidates`). */
  invalidates: readonly QueryKey[]
  onSaved: (level: AgencyLevelRow) => void
  onCancel: () => void
}

/** Create/edit form for one level of the agents: its name and what a GB of the traffic their bots sell costs them. */
export function LevelForm({ level, invalidates, onSaved, onCancel }: LevelFormProps) {
  // The price as the server reads it — whole Toman, «۳٬۰۰۰» being 3000 —: what `dirty` compares and the hint works from.
  const { values, set, revert, error, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm(
    level,
    {
      name: level?.name ?? '',
      price_per_gb: level ? amountDraft(level.price_per_gb) : '',
    },
    { list: queryKeys.agencyLevels, reads: (draft) => trimmed({ ...draft, price_per_gb: asAmount(draft.price_per_gb) }) },
  )
  const price = tomanOf(values.price_per_gb) ?? 0

  const save = handleSubmit(async () => {
    const body = { name: values.name, price_per_gb: decimalInput(values.price_per_gb) }
    const data = await submit(() => (level ? api.put(`/agency/levels/${level.id}`, { ...body, ...opened }) : api.post('/agency/levels', body)), { invalidates })
    if (data) {
      toast.success(level ? 'سطح ذخیره شد' : 'سطح اضافه شد')
      onSaved(data.level)
    }
  })

  return (
    <form onSubmit={save} noValidate className="grid gap-5">
      <Field id="level_name" label="نام سطح" error={error('name')} hint="همان‌طور که مشتری در معرفی نمایندگی و نماینده در حسابش می‌بیند؛ مثلا «برنزی» یا «طلایی».">
        <Input value={values.name} onChange={(e) => set('name', e.target.value)} placeholder="طلایی" autoFocus={!level} />
      </Field>

      <Field
        id="level_price"
        label="قیمت هر گیگابایت (تومان)"
        error={error('price_per_gb')}
        hint={price > 0 ? `۱۰۰ گیگابایت برای نماینده‌های این سطح ${formatMoney(price * 100)} است.` : 'نماینده‌ها حجمی را که رباتشان می‌فروشد با این قیمت از شما می‌خرند.'}
      >
        <Input dir="ltr" inputMode="numeric" value={values.price_per_gb} onChange={(e) => set('price_per_gb', e.target.value)} placeholder="3000" className="sm:max-w-40" />
      </Field>

      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      <FormActions error={formError} failure={failure} onCancel={onCancel} submitLabel={level ? 'ذخیره تغییرات' : 'افزودن سطح'} busy={busy} dirty={dirty} onRevert={revert} />
    </form>
  )
}
