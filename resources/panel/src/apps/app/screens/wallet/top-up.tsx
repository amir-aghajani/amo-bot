import { useState, type ChangeEvent } from 'react'
import { useQuery } from '@tanstack/react-query'
import { formatPrice, NOT_WHOLE_TOMAN, notWholeToman, priceBalance, priceExample, priceInFull, priceNumber, typedPriceHint } from '@/apps/app/lib/prices'
import { keys } from '@/apps/app/lib/query'
import { useShop, useTypedPrice } from '@/apps/app/lib/session'
import { fieldProblem, store } from '@/apps/app/lib/store'
import { OrderNotice, useOrdering } from '@/apps/app/parts/checkout/ordering'
import { PaymentMethods, usePaymentChoice } from '@/apps/app/parts/checkout/payment-methods'
import { useSettled } from '@/apps/app/parts/checkout/settled'
import { selection } from '@/apps/app/telegram/haptics'
import { MainAction } from '@/apps/app/ui/button'
import { AmountInput, Field } from '@/apps/app/ui/fields'
import { Screen } from '@/apps/app/ui/screen'
import { Section } from '@/apps/app/ui/section'
import { FirstRead, LoadingBlocks, Notice } from '@/apps/app/ui/states'
import type { StoreWalletResponse } from '@/lib/api-types'
import { latinPriceUnit, priceUnit, readPrice, showsFullToman } from '@/lib/prices'
import { cn } from '@/lib/utils'

/*
 * «شارژ کیف پول»: an amount — one of the shop's buttons (its presets, then the amounts it draws at random), or one typed
 * as a person types it in the unit the shop shows prices in («۵۰ هزار», Persian digits, separators), read here as whole
 * Toman and checked against the shop's bounds — and a way to pay it among those that take that amount (parts/checkout, as
 * every order's); then the payment screen, the top-up sent with its attempt's key. The wallet never pays itself, so it
 * is never offered. The shop draws its random amounts afresh on every read (the wallet is read again as the app comes
 * back into view): the one picked keeps its button, highlighted, so what is sent is always what is shown. The amounts
 * and the field wait for the shop's style (`GET /`): an amount typed is read in it alone — and dropped should the shop's
 * style read otherwise later. Where the style is not full Toman, the amount is said in full Toman too before it is paid.
 */

/** The fields of `POST /wallet/top-up` the screen shows a refusal under, beside their inputs. */
const SHOWN = ['amount', 'method_id'] as const

/** How long a typed amount rests before the ways to pay it are read. */
const SETTLE_MS = 450

export default function TopUpScreen() {
  const shopRead = useShop()
  const shop = shopRead.data
  /** The shop's style — null until it answered —, and what was typed in it. */
  const { style, typed, setTyped } = useTypedPrice()
  const wallet = useQuery({ queryKey: keys.wallet, queryFn: () => store.get<StoreWalletResponse>('/wallet') })
  /** One of the shop's amounts, as the API wrote it — or null while the customer types their own. */
  const [picked, setPicked] = useState<string | null>(null)

  const bounds = wallet.data?.top_up
  /** The shop's amount buttons: its presets, then the amounts it drew at random — and the one picked, drawn before. */
  const offered = bounds === undefined ? [] : [...bounds.presets, ...bounds.random]
  const amounts = picked !== null && !offered.includes(picked) ? [...offered, picked] : offered
  const text = typed.trim()
  const amount = picked !== null ? Number(picked) : text === '' || style === null ? null : readPrice(text, style)
  const unread = picked === null && text !== '' && amount === null
  const outside = amount !== null && bounds !== undefined && (amount < Number(bounds.min) || amount > Number(bounds.max))
  /** The amount to top up by, once it reads and is within the bounds. */
  const usable = amount !== null && !outside ? amount : null
  const settled = useSettled(usable, picked !== null ? 0 : SETTLE_MS)

  // Nothing of a top-up is written in another currency: a way in one asks its Toman converted.
  const choice = usePaymentChoice('wallet_topup', settled === null ? null : String(settled), {})
  const chosen = choice.method?.id ?? null

  const ordering = useOrdering(
    (body: { amount: string; method_id: number }, key) => store.post('/wallet/top-up', body, { idempotencyKey: key }),
    (error) => {
      if (fieldProblem(error, 'method_id') !== undefined) void choice.methods.refetch()
    },
  )

  const amountProblem =
    style === null
      ? undefined
      : unread
        ? `${showsFullToman(style) ? 'مبلغ را به تومان و با عدد بنویسید؛ مثلا ۵۰۰۰۰.' : typedPriceHint(style)}${notWholeToman(text, style) ? ` ${NOT_WHOLE_TOMAN}` : ''}`
        : outside && bounds !== undefined
          ? `مبلغ شارژ باید بین ${formatPrice(bounds.min, style)} و ${formatPrice(bounds.max, style)} باشد.`
          : ordering.problem('amount')
  const closed = shop?.shop.taking_orders === false
  const current = usable !== null && settled === usable && choice.ready

  const choose = ordering.changing((preset: string) => {
    setPicked(preset)
    setTyped('')
  })

  return (
    <Screen back title="شارژ کیف پول" subtitle={wallet.data === undefined || style === null ? undefined : `موجودی فعلی: ${priceBalance(wallet.data.balance, style)}`}>
      {/* The shop unread, its style is unknown: no amount is shown or read — never in full Toman meanwhile. */}
      {bounds === undefined || style === null ? (
        <FirstRead of={[wallet, shopRead]}>
          <LoadingBlocks count={3} />
        </FirstRead>
      ) : (
        <>
          {closed && <Notice tone="warning">فروشگاه فعلا سفارش نمی‌گیرد؛ کمی بعد دوباره سر بزنید.</Notice>}

          <Section title="مبلغ شارژ" bare>
            <div className={cn('grid gap-2', amounts.length === 4 || amounts.length <= 2 ? 'grid-cols-2' : 'grid-cols-3')} role="group" aria-label="مبلغ‌های آماده">
              {amounts.map((preset) => {
                const active = picked === preset

                return (
                  <button
                    key={preset}
                    type="button"
                    aria-pressed={active}
                    onClick={() => {
                      if (!active) selection()
                      choose(preset)
                    }}
                    className={cn(
                      'press rounded-control flex h-16 min-w-0 flex-col items-center justify-center px-2 transition-colors',
                      active ? 'bg-accent text-on-accent shadow-[0_8px_20px_-10px_var(--app-accent)]' : 'bg-section text-text shadow-card',
                    )}
                  >
                    <span className="text-heading font-bold">{priceNumber(preset, style)}</span>
                    {priceUnit(style) !== '' && <span className={cn('max-w-full truncate text-caption', active ? 'opacity-85' : 'text-hint')}>{priceUnit(style)}</span>}
                  </button>
                )
              })}
            </div>
          </Section>

          <Field
            label="یا مبلغ دلخواه"
            error={amountProblem}
            hint={
              // Where the style is not full Toman, an amount picked is said in full Toman too, as a typed one is.
              (picked === null || !showsFullToman(style)) && amount !== null ? `${priceInFull(amount, style)} شارژ می‌شود` : `از ${formatPrice(bounds.min, style)} تا ${formatPrice(bounds.max, style)}`
            }
          >
            {(id) => (
              <AmountInput
                id={id}
                unit={priceUnit(style)}
                ltr={latinPriceUnit(style)}
                // A style that drops zeros takes a fraction («۱۲٫۵»): the keypad with a point.
                inputMode={style.zeros > 0 ? 'decimal' : 'numeric'}
                autoComplete="off"
                value={typed}
                placeholder={`مثلا ${priceExample(75_000, style)}`}
                invalid={amountProblem !== undefined}
                onChange={ordering.changing((event: ChangeEvent<HTMLInputElement>) => {
                  setTyped(event.target.value)
                  setPicked(null)
                })}
              />
            )}
          </Field>

          <PaymentMethods choice={{ ...choice, choose: ordering.changing(choice.choose) }} error={ordering.problem('method_id')} />
          {/* Under the ways to pay as a section's note sits under its card: 8px below it. */}
          {usable !== null && <p className="text-hint -mt-3 px-4 text-caption">مبلغ دقیق پرداخت در صفحه بعد نمایش داده می‌شود.</p>}

          <OrderNotice ordering={ordering} fields={SHOWN} />
        </>
      )}

      <MainAction
        text={bounds === undefined || style === null ? null : usable === null ? 'پرداخت' : `پرداخت ${priceInFull(usable, style)}`}
        enabled={current && chosen !== null && !closed && !ordering.held}
        busy={ordering.busy}
        shine
        onClick={() => {
          // A typed amount goes as the whole Toman it read as: the API reads full Toman, not the unit shown.
          if (chosen !== null && usable !== null) ordering.send({ amount: picked ?? String(usable), method_id: chosen })
        }}
      />
    </Screen>
  )
}
