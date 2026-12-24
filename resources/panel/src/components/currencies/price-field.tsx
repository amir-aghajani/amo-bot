import { CustomerPriceHint } from '@/components/customer-price-hint'
import { Field } from '@/components/field'
import { Input } from '@/components/ui/input'
import { amountIn, formatForeign, TOMAN, type CurrencyUnit } from '@/lib/currencies'
import { isolate } from '@/lib/direction'
import { formatMoney } from '@/lib/format'

interface PriceFieldProps {
  id: string
  label: string
  value: string
  onChange: (value: string) => void
  /** What the price is written in: Toman, or a currency at most its decimals. */
  currency: CurrencyUnit
  /** What a price read of the field comes to in whole Toman now (lib/currencies' tomanNow); null while it cannot be said. */
  toman: (amount: string) => string | null
  /** The currencies are not read yet (or could not be): a price without its Toman says nothing of the rate. */
  unread?: boolean
  error?: string
  optional?: boolean
  disabled?: boolean
  placeholder?: string
  autoFocus?: boolean
  /** The line while nothing — or nothing the server would take — is typed. */
  hint?: string
  /** What a 0 typed means, where it means something («رایگان»); left out, 0 is no price here. */
  zero?: string
  /**
   * The line for a price, from what it comes to: «= ۱۲۰٬۰۰۰ تومان» in Toman, «≈ ۵۲۵٬۰۰۰ تومان با نرخ فعلی» in another
   * currency; by default that alone.
   */
  says?: (comes: string) => string
  /** A price customers are shown: also say, a line under it, what they see of its Toman in the shop's «نمایش قیمت». */
  customerSees?: boolean
}

/**
 * A price in a form, in the currency it is written in: the input left to right — a phone's pad with a point for a
 * currency with decimals — and under it what the price read of it comes to in Toman (at the pricing rate now, for
 * another currency), or what 0 means, or the field's hint. Read as the server reads it (lib/currencies' amountIn).
 */
export function PriceField({
  id,
  label,
  value,
  onChange,
  currency,
  toman,
  unread = false,
  error,
  optional,
  disabled,
  placeholder,
  autoFocus,
  hint,
  zero,
  says = (comes) => comes,
  customerSees,
}: PriceFieldProps) {
  const foreign = currency.code !== TOMAN
  const amount = amountIn(value, currency, { zero: zero !== undefined })
  const positive = amount !== null && /[1-9]/.test(amount)
  const inToman = positive ? toman(amount) : null
  const comes = !positive
    ? null
    : !foreign
      ? `= ${formatMoney(amount)}`
      : inToman !== null
        ? `≈ ${formatMoney(inToman)} با نرخ فعلی`
        : unread
          ? isolate(formatForeign(amount, currency.code))
          : `${isolate(formatForeign(amount, currency.code))}، که نرخش الان آماده نیست`
  const line = amount === null ? hint : comes === null ? (zero ?? hint) : says(comes)

  return (
    <Field
      id={id}
      label={label}
      optional={optional}
      error={error}
      hint={
        customerSees && inToman !== null ? (
          <>
            {line}
            <CustomerPriceHint amounts={[inToman]} />
          </>
        ) : (
          line
        )
      }
    >
      <Input
        dir="ltr"
        inputMode={foreign ? 'decimal' : 'numeric'}
        autoComplete="off"
        placeholder={placeholder}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        disabled={disabled}
        autoFocus={autoFocus}
      />
    </Field>
  )
}
