import type { ReactNode } from 'react'
import { Field } from '@/components/field'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { CurrencyCode, CurrencyOption } from '@/lib/api-types'
import { currencyUnit, formatRateOf, TOMAN } from '@/lib/currencies'

interface CurrencyPickerProps {
  id: string
  label: string
  value: CurrencyCode
  onChange: (code: CurrencyCode) => void
  /** The currency as saved: offered even while its rate is not usable (the server keeps it so), and said why. */
  saved: CurrencyCode
  /** The currencies offered (`GET /currencies`); undefined while not read — only the one chosen is offered then. */
  currencies: CurrencyOption[] | undefined
  /** The one chosen, as the list has it (useCurrencies' `of`). */
  chosen: CurrencyOption
  hint?: ReactNode
  error?: string
  disabled?: boolean
}

/**
 * «ارز قیمت»: the currency a price list or a plan is written in — Toman, or one of the catalog's — each with its unit; one
 * whose rate is not usable now can't be picked (the server refuses it), why under its name, but for the one saved. Under
 * the field, the chosen one's rate now, or why it is not usable.
 */
export function CurrencyPicker({ id, label, value, onChange, saved, currencies, chosen, hint, error, disabled }: CurrencyPickerProps) {
  const options = currencies ?? [chosen]
  const rate = chosen.code !== TOMAN && chosen.usable && chosen.pricing_rate !== null ? chosen.pricing_rate : null
  // Said only of a list read: while it is not, nothing is known of the rate.
  const unusable = currencies !== undefined && chosen.code !== TOMAN && !chosen.usable ? (chosen.reason ?? 'نرخ این ارز الان قابل استفاده نیست.') : null

  return (
    <Field
      id={id}
      label={label}
      error={error}
      hint={
        <>
          {hint}
          {rate !== null && <span className="block">{`${formatRateOf(chosen.name, rate)} با نرخ فعلی.`}</span>}
          {unusable !== null && <span className="block text-warning">{unusable}</span>}
        </>
      }
    >
      {(control) => (
        <Select
          value={value}
          onValueChange={(picked) => {
            const code = options.find((currency) => currency.code === picked)?.code
            if (code) onChange(code)
          }}
          disabled={disabled}
        >
          <SelectTrigger {...control} className="w-full sm:w-72">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {options.map((currency) => (
              <SelectItem key={currency.code} value={currency.code} disabled={!currency.usable && currency.code !== saved} hint={currency.usable ? undefined : (currency.reason ?? undefined)}>
                {currency.name}
                {/* A space of its own: an option with a hint lays its words out inline, not as a row with a gap. */}
                {currency.code !== TOMAN && ' '}
                {currency.code !== TOMAN && (
                  <bdi dir="ltr" className="text-footnote text-muted-foreground">
                    {currencyUnit(currency.code)}
                  </bdi>
                )}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      )}
    </Field>
  )
}
