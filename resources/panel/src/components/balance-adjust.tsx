import { useId, type ReactNode } from 'react'
import type { QueryKey } from '@tanstack/react-query'
import { ArrowDownLeft, ArrowUpRight, Check } from 'lucide-react'
import { Field } from '@/components/field'
import { FormActions } from '@/components/form-footer'
import { LEDGER_NOTE_MAX, NoteLine } from '@/components/note-input'
import { PageTabs, type PageTab } from '@/components/page-tabs'
import { Input } from '@/components/ui/input'
import { decimalOf, tomanOf } from '@/lib/format'
import { trimmed, useForm } from '@/lib/use-form'
import { useRequestKey } from '@/lib/use-request-key'

export type Direction = 'add' | 'remove'

/** The form's word on an amount that is no number the API takes — words, two decimal points, three decimals. */
const NOT_AN_AMOUNT = 'یک عدد بنویسید، با حداکثر دو رقم اعشار.'

/** …and on one that must be whole — Toman, the shop's money, has no fraction. */
const NOT_A_WHOLE_AMOUNT = 'یک عدد بدون اعشار بنویسید.'

const DIRECTIONS: PageTab<Direction>[] = [
  { value: 'add', label: 'افزایش', icon: ArrowUpRight },
  { value: 'remove', label: 'کاهش', icon: ArrowDownLeft },
]

/** The form's values, under the names the API gives their errors (a customer's wallet: amount, description; an agent's traffic: gb, note). */
type Values<A extends string, N extends string> = { direction: Direction } & Record<A | N, string>

interface BalanceAdjustProps<A extends string, N extends string, R> {
  /** What the balance is: «موجودی فعلی», «حجم باقی‌مانده ربات» — and how much it is, worded. */
  balanceLabel: string
  balance: ReactNode
  /** The API's names of the amount and the note, under which a refusal comes back. */
  fields: { amount: A; note: N }
  amountLabel: string
  amountPlaceholder: string
  /** Whole Toman, a wallet's, with the words money may carry («۵۰ هزار تومان») —; else a number with up to two decimals (an agent's gigabytes). */
  whole?: boolean
  /** Under the amount as it is typed, how it was read: «= ۵۰٬۰۰۰ تومان», «= ۱٫۵ گیگابایت». */
  amountHint: (amount: string) => string | undefined
  /**
   * A warning under the fields while an amount is typed — what the change would leave where it matters, so a zero too
   * many shows before it goes: a wallet's debit below zero, «موجودی پس از کاهش: ۲۰٬۰۰۰ تومان بدهی». None unless passed
   * (an agent's traffic never goes below zero: the server refuses it).
   */
  preview?: (direction: Direction, amount: string) => string | undefined
  noteHint: string
  notePlaceholders: Record<Direction, string>
  submitLabels: Record<Direction, string>
  /**
   * The change: the amount in the API's form ("150000", "1.5" however it was typed — tomanOf, decimalOf), in its
   * direction, with the note, under its `Idempotency-Key` — the same while the same change is sent again (useRequestKey).
   */
  send: (direction: Direction, amount: string, note: string, key: string) => Promise<R>
  /**
   * What else the change shows in — what its answer does not bring (the ledger beside it, another screen's copy) —, read
   * again once it went through.
   */
  invalidates?: readonly QueryKey[]
  /** It went through — the new balance came back. */
  onDone: (result: R, direction: Direction) => void
  /** Leave without a change — a dialog's «انصراف»; a card on a page has none. */
  onCancel?: () => void
}

/**
 * A balance changed by hand (a customer's wallet, an agent's traffic): the balance, the direction, the amount — whole
 * Toman with `whole` («۱۵۰٬۰۰۰» and «۱۵۰ هزار تومان» go as "150000"), else up to two decimals («۱٫۵» goes as "1.5"); anything else is
 * refused here, never sent as another number — and a ledger note. A change pressed again after no answer goes under
 * the same key, so the server makes it once. After a change the form is ready for the next one in the same direction.
 */
export function BalanceAdjust<A extends string, N extends string, R>(props: BalanceAdjustProps<A, N, R>) {
  const { balanceLabel, balance, fields, amountLabel, amountPlaceholder, whole = false, amountHint, preview, noteHint, notePlaceholders, submitLabels, send, invalidates, onDone, onCancel } = props
  const blank = (direction: Direction) => ({ direction, [fields.amount]: '', [fields.note]: '' }) as Values<A, N>
  // What would be lost is what was typed: a direction picked and nothing more changes no balance.
  const { values, set, reset, error, setErrors, formError, failure, busy, dirty, submit, handleSubmit } = useForm<Values<A, N>>(() => blank('add'), {
    reads: (draft) => trimmed([draft[fields.amount], draft[fields.note]]),
  })
  const requestKey = useRequestKey()
  const typed = values[fields.amount]
  const amount = whole ? (tomanOf(typed)?.toString() ?? null) : decimalOf(typed)
  const warning = amount !== null ? preview?.(values.direction, amount) : undefined
  const warned = useId()

  const save = handleSubmit(async () => {
    if (amount === null) {
      setErrors({ [fields.amount]: [whole ? NOT_A_WHOLE_AMOUNT : NOT_AN_AMOUNT] })
      return
    }
    const note = values[fields.note]
    const key = requestKey.keyFor([values.direction, amount, note.trim()])
    const result = await submit(() => send(values.direction, amount, note, key), { invalidates })
    if (result === undefined) return
    requestKey.done()
    reset(blank(values.direction))
    onDone(result, values.direction)
  })

  return (
    <div className="grid gap-5">
      <div className="flex items-baseline justify-between gap-3 rounded-xl bg-fill px-4 py-3">
        <span className="text-body text-muted-foreground">{balanceLabel}</span>
        <span className="text-title font-medium tabular">{balance}</span>
      </div>

      <form onSubmit={save} noValidate className="@container grid gap-4">
        <PageTabs as="choice" value={values.direction} onChange={(direction) => set('direction', direction)} tabs={DIRECTIONS} aria-label="نوع تغییر" size="sm" className="w-fit" />
        {/* Read-only while the change goes: what was typed meanwhile would go with the form, emptied once it went. */}
        <div className="grid gap-4 @md:grid-cols-[1fr_1.4fr]">
          <Field id="adjust_amount" label={amountLabel} error={error(fields.amount)} hint={amount !== null ? amountHint(amount) : undefined}>
            {(control) => (
              <Input
                {...control}
                // The warning, while it shows, describes the amount too.
                aria-describedby={[control['aria-describedby'], warning !== undefined ? warned : undefined].filter(Boolean).join(' ') || undefined}
                dir="ltr"
                inputMode={whole ? 'numeric' : 'decimal'}
                autoComplete="off"
                placeholder={amountPlaceholder}
                value={typed}
                readOnly={busy}
                onChange={(e) => set(fields.amount, e.target.value as Values<A, N>[A])}
              />
            )}
          </Field>
          <Field id="adjust_note" label="توضیح" optional error={error(fields.note)} hint={noteHint}>
            <NoteLine
              max={LEDGER_NOTE_MAX}
              value={values[fields.note]}
              readOnly={busy}
              onChange={(e) => set(fields.note, e.target.value as Values<A, N>[N])}
              placeholder={notePlaceholders[values.direction]}
            />
          </Field>
        </div>
        {/* Always there where a warning can come (a live region announces what changes in it), its words swapped. */}
        {preview && (
          <p id={warned} role="status" className="text-footnote font-medium text-danger empty:sr-only">
            {warning ?? ''}
          </p>
        )}
        {/* Held while no amount is typed — not disabled: after a change the amount is emptied under the submit just
            pressed, which keeps the focus. */}
        <FormActions error={formError} failure={failure} keyed onCancel={onCancel} submitLabel={submitLabels[values.direction]} busy={busy} held={typed.trim() === ''} icon={Check} dirty={dirty} />
      </form>
    </div>
  )
}
