import type { ReactNode } from 'react'
import { useQuery, type QueryKey, type UseQueryResult } from '@tanstack/react-query'
import { toast } from 'sonner'
import { CheckList, optionsRead } from '@/components/check-list'
import { Field } from '@/components/field'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { NewGroup } from '@/components/users/new-group'
import { api } from '@/lib/api'
import type { CashbackRuleRow, OwnOrderType } from '@/lib/api-types'
import { customerGroupsQuery, paymentMethodsQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'
import { OWN_ORDER_TYPE } from '@/lib/statuses'
import { asSet } from '@/lib/use-form'
import { requestParts, useRequestKey } from '@/lib/use-request-key'
import { useRowForm } from '@/lib/use-row-form'

/** The kinds of order a rule may be for, in their own order. */
const CASHBACK_TYPES = (Object.keys(OWN_ORDER_TYPE) as OwnOrderType[]).map((type) => ({ value: type, label: OWN_ORDER_TYPE[type] }))

/** What a new rule is for to start with: purchases and renewals. */
const STARTING_TYPES: OwnOrderType[] = ['purchase', 'renewal']

/** The selects' value for "any" (the rule names no group or way to pay). */
const ANY = 'any'

/** A select's line while its choices are read, or could not be — it then offers "any" and the rule's own alone —; undefined once they are. */
function unread(query: UseQueryResult, what: string): ReactNode {
  if (query.data !== undefined) return undefined
  const { pending, failure } = optionsRead(query, what)
  return failure ? <span className="text-danger">{failure}</span> : pending
}

interface RuleFormProps {
  /** The rule as the list has it now (useRowForm). */
  rule: CashbackRuleRow | null
  /** Other reads to refresh once it is saved (useRows' `invalidates`). */
  invalidates: readonly QueryKey[]
  onSaved: (rule: CashbackRuleRow) => void
  onCancel: () => void
}

/**
 * Create/edit form for one cashback rule: its percent, its order kinds (at least one), a customer group — one made there
 * and then too («گروه تازه», under the select: a select's list takes no button), picked at once — and a way to pay.
 */
export function RuleForm({ rule, invalidates, onSaved, onCancel }: RuleFormProps) {
  const groups = useQuery(customerGroupsQuery)
  const methods = useQuery(paymentMethodsQuery)
  const { values, set, revert, error, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm(
    rule,
    {
      percent: rule ? String(rule.percent) : '',
      order_types: rule ? [...rule.order_types] : STARTING_TYPES,
      customer_group_id: rule?.customer_group ? String(rule.customer_group.id) : ANY,
      payment_method_id: rule?.payment_method ? String(rule.payment_method.id) : ANY,
    },
    // The kinds are kept as a set: the order they were ticked in is no change.
    { list: queryKeys.cashbackRules, reads: (draft) => ({ ...draft, order_types: asSet(draft.order_types) }) },
  )
  const requestKey = useRequestKey()

  const save = handleSubmit(async () => {
    const body = {
      percent: values.percent,
      order_types: values.order_types,
      customer_group_id: values.customer_group_id === ANY ? null : Number(values.customer_group_id),
      payment_method_id: values.payment_method_id === ANY ? null : Number(values.payment_method_id),
    }
    // Sent again after no answer, a new rule goes under the same key: made once.
    const idempotencyKey = rule ? undefined : requestKey.keyFor(requestParts(body))
    const data = await submit(() => (rule ? api.put(`/cashback/rules/${rule.id}`, { ...body, ...opened }) : api.post('/cashback/rules', body, { idempotencyKey })), { invalidates })
    if (data) {
      requestKey.done()
      toast.success(rule ? 'قانون کش‌بک ذخیره شد' : 'قانون کش‌بک اضافه شد')
      onSaved(data.rule)
    }
  })

  return (
    <form onSubmit={save} noValidate className="grid gap-5">
      <Field id="rule_percent" label="درصد کش‌بک" error={error('percent')} hint="این درصد از مبلغ پرداختی سفارش، بعد از تحویل به کیف پول مشتری برمی‌گردد؛ رو به پایین و به تومان گرد می‌شود.">
        <Input dir="ltr" inputMode="numeric" value={values.percent} onChange={(e) => set('percent', e.target.value)} placeholder="5" className="sm:max-w-28" autoFocus={!rule} />
      </Field>

      <CheckList
        label="نوع سفارش"
        options={CASHBACK_TYPES}
        value={values.order_types}
        onChange={(types) => set('order_types', types)}
        hint="شارژ کیف پول و خرید حجم نمایندگی کش‌بک نمی‌گیرند."
        error={error('order_types')}
      />

      <div className="grid gap-5 sm:grid-cols-2">
        <Field id="rule_group" label="گروه مشتری" error={error('customer_group_id')} hint={unread(groups, 'گروه‌ها') ?? 'فقط مشتری‌های این گروه.'}>
          {(control) => (
            <>
              {/* Radix's hidden select reports "" while the value has no item drawn (a group just made): no choice. */}
              <Select value={values.customer_group_id} onValueChange={(value) => value !== '' && set('customer_group_id', value)}>
                <SelectTrigger {...control} className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value={ANY}>همه مشتری‌ها</SelectItem>
                  {(groups.data?.groups ?? (rule?.customer_group ? [rule.customer_group] : [])).map((group) => (
                    <SelectItem key={group.id} value={String(group.id)}>
                      {group.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {groups.data && <NewGroup onCreated={(group) => set('customer_group_id', String(group.id))} />}
            </>
          )}
        </Field>
        <Field id="rule_method" label="روش پرداخت" error={error('payment_method_id')} hint={unread(methods, 'روش‌های پرداخت') ?? 'روشی که سفارش با آن پرداخت شده است.'}>
          {(control) => (
            <Select value={values.payment_method_id} onValueChange={(value) => value !== '' && set('payment_method_id', value)}>
              {/* As tall as the method's label needs: two may differ in its last word alone, which one line would cut. */}
              <SelectTrigger {...control} className="h-auto min-h-8 w-full py-1 text-start whitespace-normal *:data-[slot=select-value]:line-clamp-none max-md:h-auto max-md:min-h-11">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ANY}>همه روش‌ها</SelectItem>
                {(methods.data?.methods ?? (rule?.payment_method ? [rule.payment_method] : [])).map((method) => (
                  <SelectItem key={method.id} value={String(method.id)}>
                    {method.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
        </Field>
      </div>

      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      <FormActions error={formError} failure={failure} keyed={!rule} onCancel={onCancel} submitLabel={rule ? 'ذخیره تغییرات' : 'افزودن قانون'} busy={busy} dirty={dirty} onRevert={revert} />
    </form>
  )
}
