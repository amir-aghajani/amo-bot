import { X } from 'lucide-react'
import { AddRow, useRowFocus } from '@/components/add-row'
import { Field, FieldGroup } from '@/components/field'
import { IconButton } from '@/components/icon-button'
import { MoneyField } from '@/components/money-field'
import { OrderControls } from '@/components/order-controls'
import { PageTabs } from '@/components/page-tabs'
import { PlanSelect } from '@/components/rewards/prize-fields'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { GiftKind, GiftMode } from '@/lib/api-types'
import { formatGb, formatMoney, formatNumber, formatPercent, wholeNumberOf } from '@/lib/format'
import { GIFT_OFFERS } from '@/lib/limits'
import { errorsAfter, errorsWithout, giftAmount, giftChances, isPercent, newGift, takesPercent, withAmount, type GiftDraft, type GiftErrors, type PercentKind } from '@/lib/purchase-gifts'
import { GIFT_KIND } from '@/lib/statuses'

const KINDS = Object.keys(GIFT_KIND) as GiftKind[]

/** How a kind's amount may be written: in its unit, or as a percent of what. */
const WAYS: Record<PercentKind, { unit: string; percent: string }> = {
  traffic: { unit: 'گیگابایت', percent: 'درصد حجم پلن' },
  wallet: { unit: 'مبلغ ثابت', percent: 'درصد پرداختی' },
  code: { unit: 'مبلغ ثابت', percent: 'درصدی' },
}

interface GiftsEditorProps {
  mode: GiftMode
  gifts: GiftDraft[]
  onChange: (gifts: GiftDraft[]) => void
  /** What the server refused of the rows, by their keys (giftErrors()); a row changed or removed lets its own go. */
  errors: GiftErrors
  onErrors: (errors: GiftErrors) => void
  /** The saved gifts (by id) whose free service's plan was deleted since: none is picked, and that is said. */
  planGone: readonly number[]
}

/**
 * An offer's gifts, each with the fields its kind has and no other — what was typed for another kind waits for a switch
 * back —, moved up or down: the customer is shown them in this order, and of a `choice` the first is what nobody's pick
 * gives. In a lucky box each has a weight, and the chance it comes to beside its name. The focus never falls to the
 * document as rows come and go (useRowFocus): a new gift's kind takes it.
 */
export function GiftsEditor({ mode, gifts, onChange, errors, onErrors, planGone }: GiftsEditorProps) {
  const { block, added, removed } = useRowFocus((gift: GiftDraft) => gift.key)
  const chances = mode === 'random' ? giftChances(gifts) : []

  const add = () => {
    const gift = newGift(gifts)
    added(gift, 'kind')
    onChange([...gifts, gift])
  }
  const remove = (index: number) => {
    const next = gifts.filter((_, i) => i !== index)
    const gone = gifts[index]
    if (gone) onErrors(errorsWithout(errors, gone.key))
    removed(next, index)
    onChange(next)
  }
  const move = (index: number, delta: -1 | 1) => {
    const next = [...gifts]
    const [gift] = next.splice(index, 1)
    if (gift) next.splice(index + delta, 0, gift)
    onChange(next)
  }
  const edit = (index: number, before: GiftDraft, after: GiftDraft) => {
    onErrors(errorsAfter(errors, before, after))
    onChange(gifts.map((gift, i) => (i === index ? after : gift)))
  }

  return (
    <div ref={block} className="grid gap-3">
      {gifts.length > 0 && (
        <ul className="grid gap-3">
          {gifts.map((gift, index) => {
            const name = `هدیه ${formatNumber(index + 1)}`
            const chance = chances[index] ?? null
            const refused = errors[gift.key]?.['']
            return (
              <li key={gift.key} data-row={gift.key} className="grid gap-3 rounded-lg border border-border p-3">
                <div className="flex flex-wrap items-center gap-2">
                  {gifts.length > 1 && <OrderControls label={name} index={index} count={gifts.length} onMove={(delta) => move(index, delta)} />}
                  <span className="text-body font-medium">{name}</span>
                  {mode === 'choice' && index === 0 && gifts.length > 1 && <Badge>پیش‌فرض</Badge>}
                  {chance !== null && <Badge variant="info">شانس {formatPercent(chance)}</Badge>}
                  <IconButton data-part="remove" aria-label={`حذف ${name}`} onClick={() => remove(index)} className="ms-auto">
                    <X className="size-4" aria-hidden />
                  </IconButton>
                </div>
                <GiftFields
                  gift={gift}
                  name={name}
                  mode={mode}
                  planGone={gift.id !== null && planGone.includes(gift.id)}
                  error={(field) => errors[gift.key]?.[field]}
                  onChange={(after) => edit(index, gift, after)}
                />
                {refused && (
                  <p role="alert" className="text-footnote text-danger">
                    {refused}
                  </p>
                )}
              </li>
            )
          })}
        </ul>
      )}

      <AddRow noun="هدیه" count={gifts.length} most={GIFT_OFFERS.ITEMS_MAX} onAdd={add} empty="دست‌کم یک هدیه لازم است." />
      {mode !== 'all' && gifts.length < GIFT_OFFERS.ITEMS_LEAST_TO_PICK && gifts.length > 0 && (
        <p className="text-footnote text-muted-foreground">{`برای ${mode === 'choice' ? 'انتخاب مشتری' : 'جعبه شانس'} دست‌کم ${formatNumber(GIFT_OFFERS.ITEMS_LEAST_TO_PICK)} هدیه لازم است.`}</p>
      )}
    </div>
  )
}

interface GiftFieldsProps {
  gift: GiftDraft
  /** «هدیه ۲»: what names the row's choices for assistive tech. */
  name: string
  mode: GiftMode
  /** The plan of its free service was deleted since it was saved. */
  planGone: boolean
  error: (field: string) => string | undefined
  onChange: (gift: GiftDraft) => void
}

/** One gift's fields: its kind, then what that kind is written with — and, in a lucky box, its weight. */
function GiftFields({ gift, name, mode, planGone, error, onChange }: GiftFieldsProps) {
  const id = `gift_${gift.key}`
  const set = (changes: Partial<GiftDraft>) => onChange({ ...gift, ...changes })

  return (
    <div className="grid gap-3 sm:grid-cols-2">
      <Field id={`${id}_kind`} label="چه چیزی" error={error('kind')}>
        {(control) => (
          <Select value={gift.kind} onValueChange={(kind) => set({ kind: kind as GiftKind })}>
            <SelectTrigger {...control} data-part="kind" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {KINDS.map((kind) => (
                <SelectItem key={kind} value={kind}>
                  {GIFT_KIND[kind]}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        )}
      </Field>

      {takesPercent(gift.kind) && <WayPick kind={gift.kind} name={name} percent={isPercent(gift)} onChange={(percent) => set({ percent: { ...gift.percent, [gift.kind]: percent } })} />}

      {gift.kind === 'service' ? (
        <Field
          id={`${id}_plan`}
          label="پلن سرویس هدیه"
          error={error('plan_id')}
          hint={
            planGone && gift.plan_id === ''
              ? 'پلنی که این هدیه می‌داد حذف شده است؛ تا پلن دیگری انتخاب نکنید، این هدیه به کسی داده نمی‌شود.'
              : 'سرویسی جدا و رایگان، بعد از تحویل سفارش. پلن غیرفعال را هم می‌توانید انتخاب کنید؛ مثلا یک پلن کوچک که فقط برای هدیه ساخته‌اید.'
          }
        >
          {(control) => <PlanSelect control={control} value={gift.plan_id} onChange={(plan_id) => set({ plan_id })} />}
        </Field>
      ) : (
        <AmountField id={`${id}_amount`} gift={gift} error={error('amount')} onChange={(amount) => onChange(withAmount(gift, amount))} />
      )}

      {isPercent(gift) && (gift.kind === 'wallet' || gift.kind === 'code') && <CeilingField id={`${id}_ceiling`} gift={gift} kind={gift.kind} error={error('max_amount')} onChange={set} />}

      {gift.kind === 'code' && (
        <>
          <Field id={`${id}_code_days`} label="اعتبار کد (روز)" error={error('code_days')} hint="از روزی که داده می‌شود؛ مشتری تاریخ پایانش را می‌بیند.">
            <Input dir="ltr" inputMode="numeric" autoComplete="off" value={gift.code_days} onChange={(e) => set({ code_days: e.target.value })} />
          </Field>
          <FieldGroup
            label="کد برای چه کسی"
            hint={gift.code_for_friend ? 'خریدار آن را به دوستی می‌دهد که هنوز خرید نکرده است؛ خودش نمی‌تواند از آن استفاده کند.' : 'فقط خود خریدار، برای سفارش بعدی‌اش.'}
          >
            <PageTabs
              as="choice"
              size="sm"
              aria-label={`کد ${name} برای چه کسی`}
              value={gift.code_for_friend ? 'friend' : 'buyer'}
              onChange={(who) => set({ code_for_friend: who === 'friend' })}
              tabs={[
                { value: 'buyer', label: 'خود خریدار' },
                { value: 'friend', label: 'یک دوست' },
              ]}
            />
          </FieldGroup>
        </>
      )}

      {mode === 'random' && (
        <Field id={`${id}_weight`} label="وزن در قرعه" error={error('weight')} hint={`عددی از 1 تا ${GIFT_OFFERS.WEIGHT_MAX}؛ هر چه بزرگ‌تر، شانس بیشتر: عدد 2 دو برابر عدد 1 شانس دارد.`}>
          <Input dir="ltr" inputMode="numeric" autoComplete="off" value={gift.weight} onChange={(e) => set({ weight: e.target.value })} />
        </Field>
      )}
    </div>
  )
}

/** Whether a gift is so much in its unit or a percent: each keeps the amount typed for it. */
function WayPick({ kind, name, percent, onChange }: { kind: PercentKind; name: string; percent: boolean; onChange: (percent: boolean) => void }) {
  return (
    <FieldGroup label="چطور حساب شود">
      <PageTabs
        as="choice"
        size="sm"
        aria-label={`${name} چطور حساب شود`}
        value={percent ? 'percent' : 'unit'}
        onChange={(way) => onChange(way === 'percent')}
        tabs={[
          { value: 'unit', label: WAYS[kind].unit },
          { value: 'percent', label: WAYS[kind].percent },
        ]}
      />
    </FieldGroup>
  )
}

interface AmountFieldProps {
  id: string
  gift: GiftDraft
  error?: string
  onChange: (amount: string) => void
}

/** How much a gift gives, in its kind's unit or as a percent, with what a percent comes to for an example. */
function AmountField({ id, gift, error, onChange }: AmountFieldProps) {
  const value = giftAmount(gift)

  if (!isPercent(gift) && (gift.kind === 'wallet' || gift.kind === 'code')) {
    return (
      <MoneyField
        id={id}
        label="مبلغ (تومان)"
        value={value}
        onChange={onChange}
        error={error}
        placeholder="20000"
        hint={gift.kind === 'wallet' ? 'بعد از تحویل به کیف پول مشتری می‌رود؛ از مبلغی که پرداخته بیشتر نمی‌شود.' : 'از سفارشی که کد روی آن می‌آید کم می‌شود.'}
      />
    )
  }

  const { label, placeholder, hint, decimal } = amountWords(gift, value)
  return (
    <Field id={id} label={label} error={error} hint={hint}>
      <Input dir="ltr" inputMode={decimal ? 'decimal' : 'numeric'} autoComplete="off" placeholder={placeholder} value={value} onChange={(e) => onChange(e.target.value)} />
    </Field>
  )
}

/** What a percent's hint works its example out on: a plan of so many GB, a payment of so much Toman. */
const EXAMPLE = { GB: 50, TOMAN: 100_000 } as const

/** A gift's amount field in words: its label, an example, and what it means — a percent with what it comes to. */
function amountWords(gift: GiftDraft, value: string): { label: string; placeholder: string; hint: string; decimal?: boolean } {
  if (isPercent(gift)) {
    const percent = wholeNumberOf(value)
    switch (gift.kind) {
      case 'traffic':
        return {
          label: 'درصد',
          placeholder: '10',
          hint: percent ? `برای پلن ${formatGb(EXAMPLE.GB)}ی یعنی ${formatGb((EXAMPLE.GB * percent) / 100)} بیشتر.` : `1 تا ${GIFT_OFFERS.TRAFFIC_PERCENT_MAX}؛ به پلن نامحدود داده نمی‌شود.`,
        }
      case 'wallet':
        return {
          label: 'درصد',
          placeholder: '5',
          hint: percent ? `از هر ${formatMoney(EXAMPLE.TOMAN)} پرداختی، ${formatMoney((EXAMPLE.TOMAN * percent) / 100)}.` : '1 تا 100؛ از مبلغی که بعد از تخفیف‌ها پرداخت می‌شود.',
        }
      default:
        return { label: 'درصد تخفیف', placeholder: '20', hint: '1 تا 100' }
    }
  }
  switch (gift.kind) {
    case 'traffic':
      return { label: 'حجم (گیگابایت)', placeholder: '5', hint: 'روی حجم همان دوره می‌آید؛ به پلن نامحدود داده نمی‌شود.', decimal: true }
    case 'devices':
      return { label: 'تعداد کاربر', placeholder: '1', hint: 'به پلنی که محدودیت کاربر ندارد داده نمی‌شود.' }
    default:
      return { label: 'تعداد روز', placeholder: '3', hint: 'روی زمان همان دوره می‌آید؛ به پلن بدون پایان داده نمی‌شود.' }
  }
}

/** The most Toman a percent comes to; blank for no limit. */
function CeilingField({ id, gift, kind, error, onChange }: { id: string; gift: GiftDraft; kind: 'wallet' | 'code'; error?: string; onChange: (changes: Partial<GiftDraft>) => void }) {
  return (
    <MoneyField
      id={id}
      label="سقف مبلغ (تومان)"
      optional
      value={gift.ceilings[kind]}
      onChange={(ceiling) => onChange({ ceilings: { ...gift.ceilings, [kind]: ceiling } })}
      error={error}
      says={(money) => `هر چه درصدش بشود، حداکثر ${money}.`}
      hint="خالی یعنی بدون سقف."
    />
  )
}
