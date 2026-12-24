import { useId, useState } from 'react'
import { useQuery, type QueryKey } from '@tanstack/react-query'
import { Disclosure } from '@/components/disclosure'
import { PlanReachField, planReachWords } from '@/components/discounts/targets'
import { WindowField } from '@/components/discounts/window-field'
import { Field, FieldGroup } from '@/components/field'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { GiftsEditor } from '@/components/purchase-gifts/gifts-editor'
import { ModePicker } from '@/components/purchase-gifts/mode-picker'
import { SwitchRow } from '@/components/switch-row'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { api } from '@/lib/api'
import type { NamedRef, PurchaseGift } from '@/lib/api-types'
import { formatDays, formatNumber, wholeNumberOf } from '@/lib/format'
import { firstOnly, giftErrors, offerDraft, offerPreview, offerRead, offerRequest, renewalOpens, whenWords, type GiftErrors, type OfferDraft } from '@/lib/purchase-gifts'
import { botSettingsQuery, planOptionsQuery, plansQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'
import { requestParts, useRequestKey } from '@/lib/use-request-key'
import { useRowForm } from '@/lib/use-row-form'

interface OfferFormProps {
  /** The offer as the list has it now (useRowForm). */
  offer: PurchaseGift | null
  /** What a new one starts from: a ready start, or the plan its form asked a gift for; an empty form without one. */
  start: OfferDraft | null
  /** Other reads to refresh once it is saved (useRows' `invalidates`). */
  invalidates: readonly QueryKey[]
  onSaved: (offer: PurchaseGift) => void
  onCancel: () => void
}

/**
 * An offer of gifts created or edited, in the order an owner thinks of it: its name, what it gives and how, on which
 * plans, when — a purchase, a renewal, an early one —, its window, then its caps, folded. What a customer will read of
 * it stands before the buttons and follows the typing. A refusal of a gift is said under that gift's own field, and goes
 * with it as the rows move. Never saved over someone else's change unsaid (useRowForm).
 */
export function OfferForm({ offer, start, invalidates, onSaved, onCancel }: OfferFormProps) {
  const { values, set, patch, revert, error, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm<OfferDraft>(offer, start ?? offerDraft(offer), {
    list: queryKeys.purchaseGifts,
    reads: offerRead,
  })
  const requestKey = useRequestKey()
  const [refused, setRefused] = useState<GiftErrors>({})
  const takeBack = () => {
    setRefused({})
    revert()
  }
  const failures = (...fields: string[]) => fields.map((field) => error(field)).filter((message) => message !== undefined)

  const save = handleSubmit(async () => {
    setRefused({})
    const body = offerRequest(values)
    // Sent again after no answer, a new offer goes under the same key: two of one would give every order its gifts twice.
    const idempotencyKey = offer ? undefined : requestKey.keyFor(requestParts(body))
    const data = await submit(() => (offer ? api.put(`/purchase-gifts/${offer.id}`, { ...body, ...opened }) : api.post('/purchase-gifts', body, { idempotencyKey })), {
      invalidates,
      onInvalid: (errors) => setRefused(giftErrors(errors, values.items)),
    })
    if (data) {
      requestKey.done()
      onSaved(data.offer)
    }
  })

  const planGone = offer?.items.filter((item) => item.kind === 'service' && item.plan === null).map((item) => item.id) ?? []

  return (
    <form onSubmit={save} noValidate className="grid gap-6">
      <Field id="offer_name" label="نام" error={error('name')} hint="مشتری هدیه‌اش را با این نام می‌بیند؛ مثلا «هدیه نوروز».">
        <Input value={values.name} onChange={(e) => set('name', e.target.value)} placeholder="هدیه نوروز" autoFocus={!offer} />
      </Field>

      <FieldGroup label="چه می‌دهد" error={failures('mode', 'items')} className="gap-3">
        <ModePicker value={values.mode} onChange={(mode) => set('mode', mode)} />
        <GiftsEditor mode={values.mode} gifts={values.items} onChange={(items) => set('items', items)} errors={refused} onErrors={setRefused} planGone={planGone} />
      </FieldGroup>

      <PlanReachField
        value={{ plan_ids: values.plan_ids, category_ids: values.category_ids }}
        onChange={patch}
        error={failures('plan_ids', 'category_ids')}
        about="«سرویس دلخواه» و حجم، زمان و کاربر اضافه هدیه نمی‌گیرند."
      />

      <WhenField values={values} patch={patch} errors={failures('on_purchase', 'on_renewal', 'first_purchase_only')} earlyError={error('early_days')} />

      <div className="grid gap-4 sm:grid-cols-2">
        <WindowField id="offer_starts" label="شروع" value={values.starts_at} onChange={(starts) => set('starts_at', starts)} error={error('starts_at')} open="از همین حالا" />
        <WindowField id="offer_ends" label="پایان" value={values.ends_at} onChange={(ends) => set('ends_at', ends)} error={error('ends_at')} open="بدون پایان" />
      </div>

      <Disclosure label="سقف استفاده" defaultOpen={values.max_uses !== '' || values.per_user !== ''}>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field
            id="offer_max_uses"
            label="حداکثر چند سفارش"
            optional
            error={error('max_uses')}
            hint={offer && offer.uses > 0 ? `تا حالا ${formatNumber(offer.uses)} سفارش؛ خالی یعنی بدون سقف.` : 'خالی یعنی بدون سقف.'}
          >
            <Input dir="ltr" inputMode="numeric" autoComplete="off" value={values.max_uses} onChange={(e) => set('max_uses', e.target.value)} />
          </Field>
          <Field id="offer_per_user" label="حداکثر چند بار برای هر مشتری" optional error={error('per_user')} hint="خالی یعنی هر بار که بخرد.">
            <Input dir="ltr" inputMode="numeric" autoComplete="off" value={values.per_user} onChange={(e) => set('per_user', e.target.value)} />
          </Field>
        </div>
      </Disclosure>

      <SwitchRow
        label="فعال"
        hint="هدیه غیرفعال با هیچ سفارش تازه‌ای نمی‌آید."
        checked={values.enabled}
        onCheckedChange={(checked) => set('enabled', checked)}
        error={error('enabled')}
        bordered={false}
      />

      <Preview draft={values} />
      <ChangedElsewhere shown={elsewhere} onTake={takeBack} />
      <FormActions error={formError} failure={failure} keyed={!offer} onCancel={onCancel} submitLabel={offer ? 'ذخیره تغییرات' : 'ساخت هدیه'} busy={busy} dirty={dirty} onRevert={takeBack} />
    </form>
  )
}

interface WhenFieldProps {
  values: OfferDraft
  patch: (changes: Partial<OfferDraft>) => void
  errors: readonly string[]
  earlyError: string | undefined
}

/**
 * «چه وقت»: with a purchase — a first one alone, unless renewals count too —, with a renewal — an early one alone, by the
 * days its period must still have.
 */
function WhenField({ values, patch, errors, earlyError }: WhenFieldProps) {
  const id = useId()
  const opens = renewalOpens(useQuery(botSettingsQuery).data?.settings)
  const early = wholeNumberOf(values.early_days)
  const never = opens > 0 && early !== null && early >= opens

  return (
    <FieldGroup label="چه وقت" error={errors} className="gap-3">
      <div className="grid gap-2.5">
        <Tick id={`${id}-purchase`} label="با خرید سرویس" checked={values.on_purchase} onChange={(on_purchase) => patch({ on_purchase })} />
        {values.on_purchase && (
          <Tick
            id={`${id}-first`}
            label="فقط خرید اول مشتری"
            hint={values.on_renewal ? 'تمدید، خرید اول نیست؛ برای این انتخاب، تمدید را بردارید.' : undefined}
            checked={firstOnly(values)}
            disabled={values.on_renewal}
            onChange={(first_purchase_only) => patch({ first_purchase_only })}
            nested
          />
        )}
        <Tick id={`${id}-renewal`} label="با تمدید سرویس" checked={values.on_renewal} onChange={(on_renewal) => patch({ on_renewal })} />
        {values.on_renewal && (
          <>
            <Tick id={`${id}-early`} label="فقط تمدید زودهنگام" checked={values.early} onChange={(on) => patch({ early: on })} nested />
            {values.early && (
              <div className="ps-12">
                <Field
                  id="offer_early_days"
                  label="دست‌کم چند روز به پایان مانده باشد"
                  error={earlyError}
                  hint={
                    never ? (
                      <span className="text-warning">{`تمدید در فروشگاه شما از ${formatDays(opens)} مانده به پایان باز می‌شود؛ با این عدد هدیه به کسی نمی‌رسد.`}</span>
                    ) : (
                      'اگر مشتری تمدیدی در صف دارد و تمدید تازه جای آن را بگیرد، این هدیه را نمی‌گیرد.'
                    )
                  }
                >
                  <Input dir="ltr" inputMode="numeric" autoComplete="off" placeholder="3" value={values.early_days} onChange={(e) => patch({ early_days: e.target.value })} className="sm:max-w-32" />
                </Field>
              </div>
            )}
          </>
        )}
      </div>
    </FieldGroup>
  )
}

interface TickProps {
  id: string
  label: string
  /** Why it cannot be ticked now. */
  hint?: string
  checked: boolean
  disabled?: boolean
  onChange: (checked: boolean) => void
  /** It narrows the one above it: set in under it. */
  nested?: boolean
}

function Tick({ id, label, hint, checked, disabled = false, onChange, nested = false }: TickProps) {
  return (
    <div className={nested ? 'grid gap-0.5 ps-6' : 'grid gap-0.5'}>
      <div className="flex items-center gap-2">
        <Checkbox id={id} checked={checked} disabled={disabled} aria-describedby={hint ? `${id}-hint` : undefined} onCheckedChange={(value) => onChange(value === true)} />
        <Label htmlFor={id} className="font-normal">
          {label}
        </Label>
      </div>
      {hint && (
        <p id={`${id}-hint`} className="ps-6 text-footnote text-muted-foreground">
          {hint}
        </p>
      )}
    </div>
  )
}

/** What is picked with its name, as an offer read back has it; «…» for one not read yet. */
function named(rows: readonly NamedRef[] | undefined, ids: number[] | null): NamedRef[] | null {
  return ids && ids.map((id) => ({ id, name: rows?.find((row) => row.id === id)?.name ?? '…' }))
}

/** What the customer will read of the offer as it is typed, and in a line for the owner whom it reaches and when. */
function Preview({ draft }: { draft: OfferDraft }) {
  const plans = useQuery(plansQuery).data?.plans
  const categories = useQuery(planOptionsQuery).data?.categories
  const text = offerPreview(draft, (id) => plans?.find((plan) => plan.id === id)?.name)
  const reach = planReachWords(named(plans, draft.plan_ids), named(categories, draft.category_ids)) ?? 'همه پلن‌ها'
  const when = whenWords({
    on_purchase: draft.on_purchase,
    on_renewal: draft.on_renewal,
    early_days: draft.early ? (wholeNumberOf(draft.early_days) ?? 0) : null,
    first_purchase_only: firstOnly(draft),
  })

  return (
    <section aria-label="آنچه مشتری می‌خواند" className="grid gap-1 rounded-lg border border-border bg-fill px-3 py-2.5">
      <span className="text-footnote text-muted-foreground">مشتری کنار پلن می‌خواند</span>
      {text === null ? <p className="text-body text-muted-foreground">با نوشتن هدیه‌ها، متنش اینجا می‌آید.</p> : <p className="text-body font-medium wrap-anywhere">{text}</p>}
      <p className="text-footnote text-muted-foreground">
        {when === '' ? 'خرید یا تمدید را انتخاب کنید' : when} · {reach}
      </p>
    </section>
  )
}
