import type { QueryKey } from '@tanstack/react-query'
import { toast } from 'sonner'
import { NameEmoji } from '@/components/bot-texts/name-emoji'
import { Field } from '@/components/field'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { SwitchRow } from '@/components/switch-row'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import type { PlanCategoryRow } from '@/lib/api-types'
import { queryKeys } from '@/lib/query-keys'
import { useRowForm } from '@/lib/use-row-form'

interface CategoryFormProps {
  /** The category as the list has it now (useRowForm). */
  category: PlanCategoryRow | null
  /** Other reads to refresh once it is saved (useRows' `invalidates`). */
  invalidates: readonly QueryKey[]
  onSaved: (category: PlanCategoryRow) => void
  onCancel: () => void
}

/** Create/edit form for one plan category; the caller puts it in a modal. */
export function CategoryForm({ category, invalidates, onSaved, onCancel }: CategoryFormProps) {
  const { values, set, patch, revert, error, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm<{ name: string; emoji_id: string | null; is_active: boolean }>(
    category,
    {
      name: category?.name ?? '',
      emoji_id: category?.emoji_id ?? null,
      is_active: category?.is_active ?? true,
    },
    { list: queryKeys.planCategories },
  )

  const save = handleSubmit(async () => {
    const data = await submit(() => (category ? api.put(`/plans/categories/${category.id}`, { ...values, ...opened }) : api.post('/plans/categories', values)), { invalidates })
    if (data) {
      toast.success(category ? 'دسته ذخیره شد' : 'دسته اضافه شد')
      onSaved(data.category)
    }
  })

  return (
    <form onSubmit={save} noValidate className="grid gap-5">
      <Field id="category_name" label="نام دسته" error={error('name')} hint="همان‌طور که مشتری هنگام انتخاب دسته می‌بیند؛ مثلا «ماهانه» یا «اقتصادی».">
        <Input value={values.name} onChange={(e) => set('name', e.target.value)} placeholder="اقتصادی" autoFocus={!category} />
      </Field>
      <NameEmoji id="category_emoji_picker" name={values.name} emojiId={values.emoji_id} error={error('emoji_id')} onChange={patch} />

      <SwitchRow
        label="فعال"
        hint="دسته غیرفعال از لیست خرید کنار می‌رود؛ پلن‌هایش زیر «سایر پلن‌ها» می‌مانند."
        checked={values.is_active}
        onCheckedChange={(checked) => set('is_active', checked)}
        error={error('is_active')}
        bordered={false}
      />

      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      <FormActions error={formError} failure={failure} onCancel={onCancel} submitLabel={category ? 'ذخیره تغییرات' : 'افزودن دسته'} busy={busy} dirty={dirty} onRevert={revert} />
    </form>
  )
}
