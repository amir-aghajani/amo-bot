import { useQuery } from '@tanstack/react-query'
import { Field } from '@/components/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { LotteryPrizeKind } from '@/lib/api-types'
import { USAGE_PRIZE } from '@/lib/plans'
import { plansQuery } from '@/lib/queries'

/*
 * The pieces every reward is picked with — a lucky wheel's slice, the nightly draw's prize, a gift code, the referral
 * reward, a gift that comes with a purchase: the plan whose service is given free, and the amount of a wallet, traffic or days prize.
 */

interface PlanSelectProps {
  /** The field's wiring (Field's render function), for the trigger. */
  control: { id: string; 'aria-invalid': boolean; 'aria-describedby': string | undefined }
  /** The plan's id as text; '' for none yet. */
  value: string
  onChange: (value: string) => void
  disabled?: boolean
}

/**
 * The plan whose service a reward gives free. Any plan by the term may be given, one off sale too (kept for gifts); a
 * plan that cannot be delivered now says why beside its name. A «پرداخت به ازای مصرف» plan is no reward's (the server
 * refuses it): not offered — but the one the reward names already, held with why, for it to be changed.
 */
export function PlanSelect({ control, value, onChange, disabled }: PlanSelectProps) {
  const plans = useQuery(plansQuery)
  // Nothing of a list still on screen is taken back by a later read that failed.
  const unread = plans.data !== undefined ? undefined : plans.isError ? 'لیست پلن‌ها خوانده نشد' : 'در حال خواندن پلن‌ها…'
  const offered = (plans.data?.plans ?? []).filter((plan) => plan.billing === 'term' || String(plan.id) === value)

  return (
    // The select says '' of itself when its value is set to a plan not in the list yet: no pick of the admin's.
    <Select value={value} onValueChange={(id) => id !== '' && onChange(id)} disabled={disabled}>
      <SelectTrigger {...control} className="w-full">
        <SelectValue placeholder={unread ?? 'انتخاب پلن'}>{unread}</SelectValue>
      </SelectTrigger>
      <SelectContent>
        {offered.map((plan) => (
          <SelectItem
            key={plan.id}
            value={String(plan.id)}
            disabled={plan.billing === 'usage'}
            hint={plan.billing === 'usage' ? USAGE_PRIZE : plan.is_active ? (plan.unsellable_reason ?? undefined) : 'غیرفعال؛ فقط برای هدیه'}
          >
            <bdi>{plan.name}</bdi>
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  )
}

const AMOUNT_FIELDS: Record<Exclude<LotteryPrizeKind, 'plan'>, { label: string; placeholder: string }> = {
  wallet: { label: 'مبلغ جایزه (تومان)', placeholder: '10000' },
  traffic: { label: 'حجم جایزه (گیگابایت)', placeholder: '5' },
  days: { label: 'زمان جایزه (روز)', placeholder: '7' },
}

interface PrizeAmountFieldProps {
  id: string
  /** A prize that gives something: Toman, GB, days or a plan's service (the wheel's «پوچ» gives nothing). */
  kind: LotteryPrizeKind
  /** The amount as typed — or, for a plan, its id as text ('' none). */
  value: string
  onChange: (value: string) => void
  error?: string
  hint?: string
  disabled?: boolean
  /** The amount may have a fraction (the wheel's GB): the keyboard with a decimal point. */
  fraction?: boolean
}

/** A prize's amount by its kind — Toman, GB or days — or, for a free service, its plan. */
export function PrizeAmountField({ id, kind, value, onChange, error, hint, disabled, fraction = false }: PrizeAmountFieldProps) {
  if (kind === 'plan') {
    return (
      <Field id={id} label="پلن جایزه" error={error} hint={hint}>
        {(control) => <PlanSelect control={control} value={value} onChange={onChange} disabled={disabled} />}
      </Field>
    )
  }

  const field = AMOUNT_FIELDS[kind]
  return (
    <Field id={id} label={field.label} error={error} hint={hint}>
      <Input
        dir="ltr"
        inputMode={fraction ? 'decimal' : 'numeric'}
        autoComplete="off"
        placeholder={field.placeholder}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        disabled={disabled}
        className="sm:max-w-48"
      />
    </Field>
  )
}
