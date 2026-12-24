import { useId, useState, type ReactNode } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Settings2, ShieldCheck } from 'lucide-react'
import { optionsRead } from '@/components/check-list'
import { driverDraft, driverPayload, type DriverDraft } from '@/components/driver-form/draft'
import { DriverFields } from '@/components/driver-form/driver-fields'
import { Field } from '@/components/field'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { MoneyField } from '@/components/money-field'
import { PageTabs, tabPanel, type PageTab } from '@/components/page-tabs'
import { AccessLists } from '@/components/payments/access-lists'
import { cardsDraft, cardsPayload, cardsRead, newCard, type CardDraft } from '@/components/payments/cards'
import { CardsEditor } from '@/components/payments/cards-editor'
import { gatewayKind } from '@/components/payments/gateways'
import { GatewayWebhook, keepWebhook, toastSaved } from '@/components/payments/gateways/webhook'
import { SwitchRow } from '@/components/switch-row'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import type { DriverDescription, DriverValues, PaymentMethodCreateRequest, PaymentMethodRow, PaymentMethodsResponse, PaymentMethodUpdateRequest, PaymentMethodWebhookResponse } from '@/lib/api-types'
import { amountDraft, formatNumber, wholeNumberOf } from '@/lib/format'
import { customerGroupsQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'
import { asAmount, asWhole, trimmed } from '@/lib/use-form'
import { useRowForm } from '@/lib/use-row-form'

interface MethodFormProps {
  driver: DriverDescription
  /** Present when editing: a method of that driver, as the list has it now (useRowForm). */
  method?: PaymentMethodRow
  /**
   * Saved: the method as saved, and whether the save found its gateway's webhook going to another site's address this
   * view had not shown (a Rialit method's) — the method's view is then where to decide: it stays open, or opens.
   */
  onSaved: (method: PaymentMethodRow, webhookElsewhere: boolean) => void
  onCancel: () => void
  /** The view opens on the gateway's webhook (a method just added whose gateway sends it elsewhere): its block takes the focus. */
  webhookFirst?: boolean
}

/**
 * The form as typed, one field a key — the 422's refusals land under the same names —: the driver's own fields, the
 * label, the switch, the bounds, and a card method's cards.
 */
type MethodDraft = Record<string, string | boolean | CardDraft[]>

/** The driver's own fields of the draft (DriverFields', driverPayload()'s): everything but the cards. */
function driverPart(values: MethodDraft): DriverDraft {
  const draft: DriverDraft = {}
  for (const [name, value] of Object.entries(values)) {
    if (!Array.isArray(value)) draft[name] = value
  }
  return draft
}

const cardsOf = (values: MethodDraft): CardDraft[] => (Array.isArray(values.cards) ? values.cards : [])

const text = (values: MethodDraft, name: string): string => {
  const value = values[name]
  return typeof value === 'string' ? value : ''
}

/** The dialog's two parts for a method that takes rules: its settings, and who may pay with it («دسترسی»). */
type Part = 'settings' | 'access'

/** The one field of the form that lives under «دسترسی»: a refusal of it opens that part, any other the settings. */
const ACCESS_FIELD = 'min_account_days'

/** The part a refused field is in; null for the method's last save (`updated_at`: useRowForm), said by the actions under both. */
function partOf(field: string): Part | null {
  if (field === 'updated_at') return null
  return field === ACCESS_FIELD ? 'access' : 'settings'
}

/** What a method's change may change besides the list: whether the usage plans are sold, which the wallet's switch holds. */
export const METHOD_CHANGES = [queryKeys.plans, queryKeys.account, queryKeys.dashboards]

/** What the days typed mean, under the field: the rule they make, or how to have none. */
function ageHint(typed: string): string {
  const days = wholeNumberOf(typed)
  if (days === null || days === 0) return 'مشتری‌ای که حسابش جوان‌تر از این چند روز است این روش را نمی‌بیند، مگر در لیست سفید باشد؛ خالی یعنی بدون این شرط.'
  return `فقط مشتری‌هایی که دست‌کم ${formatNumber(days)} روز از عضویتشان گذشته این روش را می‌بینند؛ مشتری‌های لیست سفید هر وقت عضو شده باشند.`
}

/**
 * A payment method's form for any driver: the label customers see, the amounts it is offered for, the driver's own
 * fields (drawn from its description), a card method's cards, and the switch. A new method names its driver; an
 * existing one keeps it. The wallet has nothing of its own: its label, bounds and switch. A method that exists and is
 * not built in has a second part, «دسترسی»: its age rule, saved with the form, and its allow and block lists, saved at
 * once (AccessLists).
 */
export function MethodForm({ driver, method, onSaved, onCancel, webhookFirst = false }: MethodFormProps) {
  const queryClient = useQueryClient()
  // Counted up each time the webhook's block is what to read next (GatewayWebhook's `attention`).
  const [attention, setAttention] = useState(webhookFirst ? 1 : 0)
  const [part, setPart] = useState<Part>('settings')
  // The lists are read once «دسترسی» is first shown, then kept.
  const [listsShown, setListsShown] = useState(false)
  const show = (next: Part) => {
    setPart(next)
    if (next === 'access') setListsShown(true)
  }
  const tabs = useId()
  // The wallet takes no rules; a new method has no lists yet (its «دسترسی» is there once it is added).
  const access = method !== undefined && !method.builtin
  // What the row keeps (its `config`, closed per driver): its form's fields by name.
  const stored: DriverValues | undefined = method ? { ...method.config } : undefined
  const kind = gatewayKind(driver)
  const cards = kind === 'manual'
  // The groups a card may be shown to: a card method's alone.
  const groups = useQuery({ ...customerGroupsQuery, enabled: cards })
  // Whether card payments go to support's chat now (`to_support`, the shop's): the method's own word, or — a new one —
  // any card method's on the methods' list already read; none there, not known: as if not.
  const toSupport =
    cards &&
    (method && 'to_support' in method
      ? method.to_support
      : (queryClient.getQueryData<PaymentMethodsResponse>(queryKeys.paymentMethods)?.methods.some((row) => 'to_support' in row && row.to_support) ?? false))
  // The fields are the driver's own form's — the API's closed request of that driver (tests/Unit/Drivers/DriverFormsTest
  // holds the two together) —, with the label, the bounds, the switch, a card method's cards and its age rule: what a
  // save sends, and what is unsaved of it.
  const formOf = (draft: MethodDraft) => ({
    ...driverPayload(driver, driverPart(draft)),
    label: text(draft, 'label'),
    enabled: draft.enabled === true,
    min_amount: text(draft, 'min_amount'),
    max_amount: text(draft, 'max_amount'),
    ...(access ? { [ACCESS_FIELD]: text(draft, ACCESS_FIELD) } : {}),
    ...(cards ? { cards: cardsPayload(cardsOf(draft)) } : {}),
  })
  // The form's start: the method as kept (none: a new one) — and again as saved, should the view stay open on it (a
  // webhook to decide), a secret typed then the method's, its field blank again.
  const draftOf = (row: PaymentMethodRow | undefined): MethodDraft => ({
    ...driverDraft(driver, row ? { ...row.config } : undefined),
    label: row?.label ?? driver.label,
    enabled: row?.enabled ?? true,
    min_amount: row?.min_amount ? amountDraft(row.min_amount) : '',
    max_amount: row?.max_amount ? amountDraft(row.max_amount) : '',
    // No age rule is a blank field, whether the row keeps null or 0.
    ...(access ? { [ACCESS_FIELD]: row?.min_account_days ? String(row.min_account_days) : '' } : {}),
    // A new card method starts with one blank card to fill in.
    ...(cards ? { cards: row && 'cards' in row ? cardsDraft(row.cards) : [newCard([])] } : {}),
  })
  const { values, set, reset, revert, error, errors, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm<MethodDraft>(
    method ?? null,
    draftOf(method),
    // What the server would read otherwise: the bounds, the cards' caps and the days by their digits («۵۰٬۰۰۰» is 50000).
    {
      list: queryKeys.paymentMethods,
      reads: (draft) =>
        trimmed({
          ...formOf(draft),
          min_amount: asAmount(text(draft, 'min_amount')),
          max_amount: asAmount(text(draft, 'max_amount')),
          ...(access ? { [ACCESS_FIELD]: asWhole(text(draft, ACCESS_FIELD)) } : {}),
          ...(cards ? { cards: cardsRead(cardsOf(draft)) } : {}),
        }),
    },
  )

  const save = handleSubmit(async () => {
    const form = formOf(values)
    const data = await submit(
      () =>
        method
          ? api.put(`/payment-methods/${method.id}`, { ...form, ...opened } as PaymentMethodUpdateRequest)
          : api.post('/payment-methods', { ...form, driver: driver.key } as PaymentMethodCreateRequest),
      // A refused save opens the part that holds what to fix: the settings, unless the age rule alone was refused.
      {
        onInvalid: (refused) => {
          const parts = Object.keys(refused).map(partOf)
          if (parts.length === 0 || parts.includes('settings')) show('settings')
          else if (parts.includes('access')) show('access')
        },
        invalidates: METHOD_CHANGES,
      },
    )
    if (!data) return
    reset(draftOf(data.method))
    // A Rialit method's save registers the shop's address when Rialit has none, and never puts it over another site's:
    // that is news only when this view did not say so already (the same address), or the owner is nagged on every save.
    const { webhook } = data
    const shown = method && queryClient.getQueryData<PaymentMethodWebhookResponse>(queryKeys.paymentMethodWebhook(method.id))?.webhook
    const webhookElsewhere = webhook?.state === 'elsewhere' && !(shown?.state === 'elsewhere' && shown.url === webhook.url)
    if (webhook) keepWebhook(queryClient, data.method.id, webhook)
    toastSaved(method ? 'روش پرداخت ذخیره شد' : 'روش پرداخت اضافه شد', webhook, driver.label, webhookElsewhere)
    if (webhookElsewhere) setAttention((count) => count + 1)
    onSaved(data.method, webhookElsewhere)
  })

  const actions = (
    <>
      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      <FormActions error={formError} failure={failure} onCancel={onCancel} submitLabel={method ? 'ذخیره تغییرات' : 'افزودن روش'} busy={busy} dirty={dirty} onRevert={revert} />
    </>
  )

  const settings = (
    <>
      <Field id="method_label" label="نام روش" error={error('label')} hint="روی دکمه پرداخت نوشته می‌شود؛ با چند روش از یک نوع، فرقشان را در نام بیاورید.">
        {/* The example is the method's own kind: a bank's name beside a card method's, a gateway's own name else. */}
        <Input value={text(values, 'label')} onChange={(e) => set('label', e.target.value)} placeholder={cards ? 'کارت به کارت (ملت)' : driver.label} autoFocus={!method} />
      </Field>

      <div className="grid gap-5 sm:grid-cols-2">
        <MoneyField
          id="method_min"
          label="کمترین مبلغ (تومان)"
          optional
          value={text(values, 'min_amount')}
          onChange={(amount) => set('min_amount', amount)}
          error={error('min_amount')}
          says={(money) => `= ${money}؛ برای مبلغ کمتر، این روش به مشتری نشان داده نمی‌شود.`}
          hint="برای مبلغ کمتر، این روش به مشتری نشان داده نمی‌شود؛ خالی یعنی بدون محدودیت."
        />
        <MoneyField
          id="method_max"
          label="بیشترین مبلغ (تومان)"
          optional
          value={text(values, 'max_amount')}
          onChange={(amount) => set('max_amount', amount)}
          error={error('max_amount')}
          says={(money) => `= ${money}؛ برای مبلغ بیشتر، این روش به مشتری نشان داده نمی‌شود.`}
          hint="برای مبلغ بیشتر، این روش به مشتری نشان داده نمی‌شود؛ خالی یعنی بدون محدودیت."
        />
      </div>

      <DriverFields driver={driver} stored={stored} draft={driverPart(values)} set={set} error={error} idPrefix="method" />

      {/* Where the gateway sends its webhook (Rialit's, which the shop registers itself), once there is a method to ask about. */}
      {method?.registers_webhook && <GatewayWebhook method={method} attention={attention} held={busy} />}

      {/* An online gateway's terms of setting it up — the shop's address it calls, the webhook address to give Variza or Rialit —, for an edit too. */}
      {kind === 'online' && driver.notes.length > 0 && <GatewayNotes notes={driver.notes} />}

      {cards && (
        <CardsEditor
          cards={cardsOf(values)}
          onChange={(next) => set('cards', next)}
          errors={errors.cards}
          idPrefix="method"
          groups={groups.data?.groups}
          groupsRead={optionsRead(groups, 'گروه‌ها')}
          toSupport={toSupport}
        />
      )}

      <SwitchRow
        label="فعال"
        hint={access ? 'مشتری این روش را هنگام پرداخت می‌بیند؛ خاموش که باشد فقط مشتری‌های لیست سفید آن را می‌بینند.' : 'مشتری این روش را هنگام پرداخت می‌بیند.'}
        checked={values.enabled === true}
        onCheckedChange={(checked) => set('enabled', checked)}
        error={error('enabled')}
        bordered={false}
      />
    </>
  )

  if (!access) {
    return (
      <form onSubmit={save} noValidate className="grid gap-5">
        {settings}
        {actions}
      </form>
    )
  }

  const tab = (value: Part, label: string, icon: PageTab<Part>['icon']): PageTab<Part> => ({
    value,
    icon,
    label: (
      <span className="inline-flex items-center gap-1.5">
        {label}
        {Object.keys(errors).some((field) => partOf(field) === value) && (
          <>
            <span aria-hidden className="size-1.5 rounded-full bg-danger" />
            <span className="sr-only">(دارای خطا)</span>
          </>
        )}
      </span>
    ),
  })
  // Both parts stay mounted, their drafts kept, and only the one shown is laid out; the dialog (`tall`) keeps its height.
  const panel = (value: Part, children: ReactNode) => (
    <div {...tabPanel(tabs, value)} hidden={part !== value} className="grid content-start gap-5">
      {children}
    </div>
  )

  return (
    // In its tall dialog the form fills it: the actions at its foot whichever part is shown.
    <form onSubmit={save} noValidate className="flex grow flex-col gap-5">
      <PageTabs id={tabs} value={part} onChange={show} tabs={[tab('settings', 'تنظیمات', Settings2), tab('access', 'دسترسی', ShieldCheck)]} aria-label="بخش‌های روش پرداخت" />
      <div className="grow">
        {panel('settings', settings)}
        {panel(
          'access',
          <>
            <Field id="method_min_account_days" label="حداقل عمر حساب (روز)" optional error={error(ACCESS_FIELD)} hint={ageHint(text(values, ACCESS_FIELD))}>
              <Input dir="ltr" inputMode="numeric" autoComplete="off" placeholder="30" value={text(values, ACCESS_FIELD)} onChange={(e) => set(ACCESS_FIELD, e.target.value)} className="sm:max-w-40" />
            </Field>
            <p className="border-t border-border pt-4 text-footnote text-muted-foreground">
              حداقل عمر حساب با «ذخیره تغییرات» ذخیره می‌شود؛ تغییر لیست سفید و لیست سیاه همان لحظه ذخیره می‌شود. عمر حساب از اولین باری که مشتری ربات را استارت کرده یا در وب‌سایت ثبت‌نام کرده شمرده
              می‌شود؛ برای مشتری آورده از ربات دیگر، از روز عضویتش در آن ربات.
            </p>
            {listsShown && <AccessLists method={method} />}
          </>,
        )}
      </div>
      {actions}
    </form>
  )
}

/** An address in a driver's note («https://…/payments/webhooks/variza»). */
const ADDRESS = /(https?:\/\/\S+)/

/** A driver's notes about its gateway, a line each — an address in one set apart left to right, to be read and copied whole. */
function GatewayNotes({ notes }: { notes: readonly string[] }) {
  return (
    <ul aria-label="درباره این درگاه" className="grid gap-1 rounded-lg border border-border px-3 py-2.5 text-footnote text-muted-foreground">
      {notes.map((note) => (
        <li key={note} className="flex gap-2">
          <span aria-hidden className="mt-2 size-1 shrink-0 rounded-full bg-faint" />
          <span className="min-w-0 break-words">
            {note.split(ADDRESS).map((part, index) =>
              index % 2 === 1 ? (
                <bdi key={index} dir="ltr" className="break-all text-foreground select-all">
                  {part}
                </bdi>
              ) : (
                part
              ),
            )}
          </span>
        </li>
      ))}
    </ul>
  )
}
