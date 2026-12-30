import { useId } from 'react'
import { X } from 'lucide-react'
import { AddRow, useRowFocus } from '@/components/add-row'
import { FieldGroup } from '@/components/field'
import { IconButton } from '@/components/icon-button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { CurrencyCode, CurrencyOption } from '@/lib/api-types'
import { amountReadIn, currencyUnit, TOMAN } from '@/lib/currencies'
import { formatNumber } from '@/lib/format'
import { nextKey } from '@/lib/next-key'

/** One fixed price as typed: its currency (none picked yet: '') and its amount. `id` is the draft's own, never sent. */
export interface FixedPriceDraft {
  id: number
  currency: CurrencyCode | ''
  amount: string
}

/** The draft's rows of a plan's `fixed_prices` (code → amount as kept), in the order kept. */
export function fixedPricesDraft(kept: Record<string, string>): FixedPriceDraft[] {
  return Object.entries(kept).map(([currency, amount], id) => ({ id, currency: currency as CurrencyCode, amount }))
}

/** The rows as the request sends them: each with a currency, its amount as typed; none at all is null. */
export function fixedPricesRequest(rows: FixedPriceDraft[]): Record<string, string> | null {
  const sent = rows.filter((row) => row.currency !== '').map((row) => [row.currency, row.amount] as const)
  return sent.length === 0 ? null : Object.fromEntries(sent)
}

/**
 * The rows as the server reads them, for a form's `reads`: by currency, each amount at that currency's scale (`scaleOf`),
 * a blank one none — so the rows' order or how an amount is written is no change. An amount without its currency yet is
 * one: it is not lost unasked.
 */
export function fixedPricesRead(rows: FixedPriceDraft[], scaleOf: (code: CurrencyCode) => number): Record<string, string | null> | null {
  const read = rows.map(({ currency, amount }) => [currency, currency === '' ? amount.trim() || null : amountReadIn(amount, { code: currency, scale: scaleOf(currency) })] as const)
  return read.length === 0 ? null : Object.fromEntries(read)
}

/** What keeps the rows from being sent: an amount whose currency is not picked, which the request would leave out; undefined when nothing does. */
export function fixedPricesProblem(rows: FixedPriceDraft[]): string | undefined {
  return rows.some((row) => row.currency === '' && row.amount.trim() !== '') ? 'ارز هر مبلغ را انتخاب کنید، یا آن ردیف را حذف کنید.' : undefined
}

/** The currencies of the catalog besides Toman: the most fixed prices a plan has, one fewer where one of them is its own. */
const FOREIGN = 13

interface FixedPricesProps {
  rows: FixedPriceDraft[]
  onChange: (rows: FixedPriceDraft[]) => void
  /** The plan's own currency: it takes no fixed price of its own. */
  own: CurrencyCode
  /** The catalog (`GET /currencies`); while not read, only the rows' own currencies are offered. */
  currencies: CurrencyOption[] | undefined
  /** One currency by its code, the catalog read or not (useCurrencies' `of`). */
  of: (code: CurrencyCode) => CurrencyOption
  /** A refusal of the list itself (`fixed_prices`). */
  error?: string
  /** A row's refusal, by its currency (`fixed_prices.<CODE>`). */
  rowError: (code: string) => string | undefined
}

/**
 * «قیمت ثابت ارزی»: the plan's regular price in other currencies, each a currency (picked once, never Toman nor the
 * plan's own) and its amount at that currency's decimals. A method in that currency (NOWPayments' dollars) charges it as
 * written instead of converting the Toman; a first-purchase or agent price, and any discount, take the same share off
 * it. It counts whatever the shop's rate of its currency: while that is not usable a method converting at it is not
 * offered, but one with a rate of its own (NOWPayments with its saved dollar rate) still charges it.
 */
export function FixedPrices({ rows, onChange, own, currencies, of, error, rowError }: FixedPricesProps) {
  const id = useId()
  const { block, added, removed } = useRowFocus((row: FixedPriceDraft) => row.id)
  const foreign = (currencies ?? []).filter((currency) => currency.code !== TOMAN)

  const add = () => {
    const row: FixedPriceDraft = { id: nextKey(rows.map((each) => each.id)), currency: '', amount: '' }
    added(row, 'currency')
    onChange([...rows, row])
  }
  const remove = (index: number) => {
    const next = rows.filter((_, i) => i !== index)
    removed(next, index)
    onChange(next)
  }
  const edit = (index: number, changes: Partial<FixedPriceDraft>) => onChange(rows.map((row, i) => (i === index ? { ...row, ...changes } : row)))

  return (
    <div ref={block}>
      <FieldGroup
        label="قیمت ثابت ارزی"
        optional
        error={error}
        description="قیمت عادی پلن به ارزهای دیگر: روش پرداختی که به همان ارز می‌گیرد (مثل NOWPayments به دلار) درست همین مبلغ را می‌خواهد و قیمت تومانی را تبدیل نمی‌کند. با قیمت خرید اول، قیمت نماینده و تخفیف‌ها، این مبلغ هم به همان نسبت کم می‌شود."
        className="gap-2"
      >
        {rows.length > 0 && (
          <ul className="grid gap-2">
            {rows.map((row, index) => {
              const place = formatNumber(index + 1)
              const chosen = foreign.find((currency) => currency.code === row.currency)
              const refused = row.currency === '' ? undefined : rowError(row.currency)
              return (
                <li key={row.id} data-row={row.id} className="grid gap-1">
                  <div className="grid grid-cols-[minmax(0,10rem)_minmax(0,1fr)_2rem] items-center gap-2">
                    <Select value={row.currency} onValueChange={(code) => edit(index, { currency: code as CurrencyCode })}>
                      <SelectTrigger data-part="currency" aria-label={`ارز قیمت ثابت ${place}`} className="w-full">
                        <SelectValue placeholder="ارز" />
                      </SelectTrigger>
                      <SelectContent>
                        {(currencies !== undefined ? foreign : row.currency === '' ? [] : [of(row.currency)]).map((currency) => (
                          <SelectItem
                            key={currency.code}
                            value={currency.code}
                            disabled={currency.code === own || (currency.code !== row.currency && rows.some((other) => other.currency === currency.code))}
                            hint={
                              currency.code === own
                                ? 'ارز قیمت همین پلن است'
                                : currencies === undefined || currency.usable
                                  ? undefined
                                  : 'نرخش الان آماده نیست؛ فقط روشی با نرخ خودش همین مبلغ را می‌گیرد'
                            }
                          >
                            {currency.name}{' '}
                            <bdi dir="ltr" className="text-footnote text-muted-foreground">
                              {currencyUnit(currency.code)}
                            </bdi>
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                    <Input
                      dir="ltr"
                      inputMode="decimal"
                      autoComplete="off"
                      aria-label={`مبلغ قیمت ثابت ${place}`}
                      aria-invalid={refused !== undefined || undefined}
                      aria-describedby={refused === undefined ? undefined : `${id}-${row.id}-error`}
                      placeholder={chosen && chosen.scale > 0 ? `5.${'0'.repeat(chosen.scale)}` : '5'}
                      value={row.amount}
                      onChange={(e) => edit(index, { amount: e.target.value })}
                    />
                    <IconButton data-part="remove" aria-label={`حذف قیمت ثابت ${place}`} onClick={() => remove(index)}>
                      <X className="size-4" aria-hidden />
                    </IconButton>
                  </div>
                  {refused !== undefined && (
                    <p id={`${id}-${row.id}-error`} className="text-footnote text-danger">
                      {refused}
                    </p>
                  )}
                  {chosen && !chosen.usable && refused === undefined && (
                    <p className="text-footnote text-warning">{`نرخ ${chosen.name} الان آماده نیست: روشی که با نرخ فروشگاه به ${chosen.name} می‌گیرد تا آماده شدن آن پیشنهاد نمی‌شود، ولی روشی با نرخ خودش (مثل NOWPayments با نرخ دلار ذخیره‌شده) همین قیمت ثابت را می‌گیرد.`}</p>
                  )}
                </li>
              )
            })}
          </ul>
        )}
        <AddRow noun="قیمت ثابت" count={rows.length} most={own === TOMAN ? FOREIGN : FOREIGN - 1} onAdd={add} />
      </FieldGroup>
    </div>
  )
}
