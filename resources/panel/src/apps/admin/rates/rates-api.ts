import { useQueryClient } from '@tanstack/react-query'
import { ApiError } from '@/lib/api'
import type { RatesResponse } from '@/lib/api-types'
import { putSaved } from '@/lib/query-client'
import { queryKeys } from '@/lib/query-keys'

/*
 * «نرخ ارز»'s writes, shared by its cards: what each waits for, where a refusal's fields are, and what a write moves
 * besides the page — every price written in a currency comes to Toman at the rates (the plans' Toman, the currencies a
 * price form offers).
 */

/**
 * The longest a write that may ask the sources waits — «دریافت دوباره», «تست», a save that waits for a reading at it (the
 * server gives each 90 seconds): past the panels' usual wait, so its own answer — or its 409 — is what is said.
 */
export const RATES_TIMEOUT_MS = 120_000

/** What a write of the rates changes besides the page: the currencies a price form offers, and the plans' Toman. */
export const RATES_MOVE = [queryKeys.currencies, queryKeys.plans] as const

/** The rates as a write answered them: the page's copy, at once. */
export function useRatesAnswer() {
  const queryClient = useQueryClient()
  return (answer: RatesResponse) => putSaved<RatesResponse>(queryClient, queryKeys.rates, () => answer)
}

/** What a refusal outside a form's part is named under: no field of any form's, so the form says it as its own error. */
const ELSEWHERE = '@'

/**
 * A refusal of a part of the settings as its own form names its fields: `currencies.USD.markup` → `markup`,
 * `sources.tgju.base_url` → `base_url`. A refusal outside the part (tgju's address, which a currency's chain needs and
 * is not saved yet) is named under no field of the form's — never under one it has (`sources`) —: the form says it as
 * its own error. The part changed since its form was opened (`opened`) keeps its name: useOpenedSettings knows it by it.
 */
export function scopedRefusal(error: unknown, prefix: string): unknown {
  if (!(error instanceof ApiError) || error.status !== 422) return error
  const own = (field: string) => (field === 'opened' ? field : field.startsWith(prefix) ? field.slice(prefix.length) : `${ELSEWHERE}${field}`)
  const errors = Object.fromEntries(Object.entries(error.errors).map(([field, messages]) => [own(field), messages]))
  return new ApiError(error.status, error.message, errors, error.facts)
}

/** What switching a currency off stops, asked before it is (the switch on its row, the currency's settings). */
export const OFF_WORDS = (name: string) =>
  `با خاموش شدن ${name}، هر چه به آن قیمت دارد — پلن، خرید اضافه یا سرویس دلخواه، در هر فروشگاهی — تا روشن شدن دوباره فروخته نمی‌شود، و روش پرداختی که مبلغش را با نرخ همین ارز حساب می‌کند پیشنهاد نمی‌شود (جز روشی با نرخ خودش، مثل NOWPayments با نرخ دلار ذخیره‌شده).`

/** A 409: a reading of the rates was at it, or the rate offered moved meanwhile — said, and the page read again. */
export function isRatesConflict(error: unknown): boolean {
  return error instanceof ApiError && error.status === 409
}
