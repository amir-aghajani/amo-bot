import { useId, type ComponentProps } from 'react'
import { useQuery } from '@tanstack/react-query'
import { CheckList, optionsRead, TickBoxes } from '@/components/check-list'
import { FieldGroup } from '@/components/field'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import type { NamedRef, OwnOrderType } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { formatNumber } from '@/lib/format'
import { planOptionsQuery, plansQuery } from '@/lib/queries'
import { OWN_ORDER_TYPE } from '@/lib/statuses'
import { asSet } from '@/lib/use-form'

/*
 * What a discount code or a sale holds for, shared by both forms and both lists: the kinds of order — every one (null) or
 * a list — and the plans and plan categories (PlanReachField).
 */

const KINDS = (Object.keys(OWN_ORDER_TYPE) as OwnOrderType[]).map((kind) => ({ value: kind, label: OWN_ORDER_TYPE[kind] }))

interface TargetFieldProps<V> {
  value: V[] | null
  onChange: (value: V[] | null) => void
  error?: string
}

/** «برای چه سفارش‌هایی»: every kind of order a discount may take, or the ones ticked. */
export function OrderKindsField({ value, onChange, error }: TargetFieldProps<OwnOrderType>) {
  return (
    <CheckList
      label="برای چه سفارش‌هایی"
      all="همه: خرید، تمدید، حجم، زمان و کاربر اضافه"
      options={KINDS}
      value={value}
      onChange={onChange}
      hint="شارژ کیف پول و خرید حجم نمایندگی هیچ‌وقت تخفیف نمی‌گیرند."
      error={error}
    />
  )
}

/** A code's, a sale's or a gift offer's plans: those named one by one and the categories whose plans it holds for. Both null: every plan. */
interface PlanReach {
  plan_ids: number[] | null
  category_ids: number[] | null
}

/** One list of tick boxes under a small heading that names it, inside PlanReachField. */
function Ticks({ heading, ...boxes }: { heading: string } & ComponentProps<typeof TickBoxes<number>>) {
  const id = useId()

  return (
    <div role="group" aria-labelledby={`${id}-heading`} className="grid gap-1.5">
      <span id={`${id}-heading`} className="text-footnote font-medium text-muted-foreground">
        {heading}
      </span>
      <TickBoxes {...boxes} className="max-h-48 overflow-y-auto" />
    </div>
  )
}

/** What a category stands for, under the lists; a discount goes on with whose plan an order with none of its own takes. */
const CATEGORY_MEANS = 'دسته یعنی همه پلن‌های آن، حتی پلنی که بعدا به آن اضافه شود.'

interface PlanReachFieldProps {
  value: PlanReach
  onChange: (value: PlanReach) => void
  error?: string | readonly string[]
  /** What is said after what a category stands for: whose plan counts where an order has none of its own — a discount's by default. */
  about?: string
}

/** What the server answers a code or a sale with nothing ticked (DiscountForm::NO_PLAN_CHOSEN), asked for before it. */
const NOTHING_TICKED = 'دست‌کم یک دسته یا پلن انتخاب کنید؛ برای همه پلن‌ها، «همه پلن‌ها» را انتخاب کنید.'

/**
 * A code's, a sale's or a gift offer's «پلن‌ها»: every plan, or the categories and plans ticked — a category stands for
 * every plan filed under it at checkout, one moved there later too. While the lists are read, or could not be, they say
 * so; while nothing is ticked it asks for something, unless the server's refusal says it already.
 */
export function PlanReachField({ value, onChange, error, about = 'برای تمدید و حجم، زمان و کاربر اضافه، پلن سرویس حساب می‌شود.' }: PlanReachFieldProps) {
  const id = useId()
  const plans = useQuery(plansQuery)
  const options = useQuery(planOptionsQuery)
  const every = value.plan_ids === null && value.category_ids === null
  const ticked = (value.plan_ids?.length ?? 0) + (value.category_ids?.length ?? 0)
  const refused = error !== undefined && error.length > 0

  return (
    <FieldGroup label="پلن‌ها" hint={`${CATEGORY_MEANS} ${about}`} error={error} className="gap-2">
      <div className="flex items-center gap-2">
        <Checkbox id={`${id}-all`} checked={every} onCheckedChange={(checked) => onChange(checked === true ? { plan_ids: null, category_ids: null } : { plan_ids: [], category_ids: [] })} />
        <Label htmlFor={`${id}-all`} className="font-normal">
          همه پلن‌ها
        </Label>
      </div>
      {!every && (
        <div className="grid gap-3 ps-6">
          <Ticks
            heading="دسته‌ها"
            options={(options.data?.categories ?? []).map((category) => ({ value: category.id, label: category.name, hint: category.is_active ? undefined : 'غیرفعال' }))}
            value={value.category_ids ?? []}
            onChange={(ids) => onChange({ plan_ids: value.plan_ids ?? [], category_ids: ids })}
            {...optionsRead(options, 'دسته‌ها')}
            none="هنوز دسته‌ای ندارید؛ از بخش «دسته‌بندی‌ها» بسازید."
          />
          <Ticks
            heading="پلن‌ها، جدا از دسته‌ها"
            options={(plans.data?.plans ?? []).map((plan) => ({
              value: plan.id,
              label: plan.name,
              hint: [plan.category?.name, plan.is_active ? null : 'غیرفعال'].filter(Boolean).join('، ') || undefined,
            }))}
            value={value.plan_ids ?? []}
            onChange={(ids) => onChange({ plan_ids: ids, category_ids: value.category_ids ?? [] })}
            {...optionsRead(plans, 'پلن‌ها')}
          />
          {ticked === 0 && !refused && <p className="text-footnote text-muted-foreground">{NOTHING_TICKED}</p>}
        </div>
      )}
    </FieldGroup>
  )
}

/**
 * The plans a code or a sale holds for in words, for its row: «دسته «ماهانه»», «۲ دسته و پلن «ویژه»»; «هیچ پلنی» once everything it
 * named is gone; null for every plan.
 */
export function planReachWords(plans: NamedRef[] | null, categories: NamedRef[] | null): string | null {
  if (plans === null && categories === null) return null
  const parts = [categories?.length ? namedWords('دسته', categories) : null, plans?.length ? namedWords('پلن', plans) : null].filter((part) => part !== null)
  return parts.length === 0 ? 'هیچ پلنی' : parts.join(' و ')
}

/** A target list as the server keeps it, for a form's `reads`: every one (null), or the ticked as a set — in no order. */
export function targetsRead(value: readonly (string | number)[] | null): Record<string, true> | null {
  return value === null ? null : asSet(value)
}

/** The kinds of order in words: «خرید، تمدید», or «همه سفارش‌ها». */
export function kindsWords(kinds: OwnOrderType[] | null): string {
  return kinds === null ? 'همه سفارش‌ها' : kinds.map((kind) => OWN_ORDER_TYPE[kind]).join('، ')
}

/** A few named rows in words: «پلن «یک‌ماهه»» for one, «۳ پلن» for more. */
export function namedWords(noun: string, rows: { name: string }[]): string {
  const [first] = rows
  return first && rows.length === 1 ? `${noun} «${isolate(first.name)}»` : `${formatNumber(rows.length)} ${noun}`
}
