import { Info, TriangleAlert, X } from 'lucide-react'
import { AddRow, useRowFocus } from '@/components/add-row'
import { Callout } from '@/components/callout'
import { Field, FieldGroup } from '@/components/field'
import { IconButton } from '@/components/icon-button'
import { MoneyField } from '@/components/money-field'
import { OrderControls } from '@/components/order-controls'
import { newCard, onlyForGroups, type CardDraft } from '@/components/payments/cards'
import { TO_SUPPORT } from '@/components/payments/method-summary'
import { Switch } from '@/components/switch'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { NewGroup } from '@/components/users/new-group'
import type { CustomerGroupRow, NamedRef } from '@/lib/api-types'
import { digitsOnly, formatCardNumber, formatMoney, formatNumber } from '@/lib/format'
import { PAYMENT_CARDS } from '@/lib/limits'
import { cn } from '@/lib/utils'

/** A bank card's digits: what its number holds at most. */
const CARD_DIGITS = 16

/** How a payment is shown a card, said above the cards. */
const PICKED = 'به هر پرداخت یکی از کارت‌های روشن به تصادف نشان داده می‌شود، از میان کارت‌هایی که سقف روزانه‌شان جای آن مبلغ را دارد؛ همان پرداخت همیشه همان کارت را نشان می‌دهد.'

/** Who is shown a card limited to groups (PaymentCards::pick()), said after PICKED while there are groups to limit one to. */
const FOR_GROUPS =
  'کارتی که مخصوص چند گروه است فقط به مشتری‌های همان گروه‌ها نشان داده می‌شود. این مشتری‌ها اول کارت‌های گروه خودشان را می‌بینند و کارت‌های بدون گروه را فقط وقتی که کارت‌های گروهشان پر یا خاموش باشد؛ بقیه مشتری‌ها هیچ‌وقت این کارت را نمی‌بینند.'

interface CardsEditorProps {
  cards: CardDraft[]
  onChange: (cards: CardDraft[]) => void
  /** The server's refusals of the list, each naming its card by its place. */
  errors?: readonly string[]
  /** What the fields' ids begin with: unique on the page. */
  idPrefix: string
  /** The shop's customer groups a card may be shown to, in their order; undefined until they are read. */
  groups?: readonly NamedRef[]
  /** What is said, once above the cards, while the groups are read or once their read failed (optionsRead()). */
  groupsRead?: { pending?: string; failure?: string }
  /** The shop takes card payments in support's private chat now (`to_support`): no card is shown nor picked. */
  toSupport?: boolean
}

/**
 * A card method's cards: each its number (as printed, in groups of four), holder, bank, daily cap, switch and the
 * customer groups it is shown to («نمایش به»; none for everyone), moved up or down — the list's order is theirs —, then
 * an add button that is held, not disabled, once the list is full (AddRow). A card payments were made to keeps its
 * number and is switched off, never removed. Each payment is shown one of the cards switched on at random, among those
 * whose cap leaves room for it today — a group's member their groups' first. Once the shop's groups are read, each card's
 * «نمایش به» makes a group there and then too («گروه تازه») — with none in the shop yet, all it offers —, ticked for that
 * card alone; the groups' read pending or failed is said once, above the cards. Every card switched on limited to groups
 * is warned of as it comes to be (a live region) — not while card payments go to support's chat (`toSupport`), where the
 * method is offered to everyone and no card is shown: that is said instead. The focus never falls to the document as
 * cards come and go (useRowFocus): a new card's number takes it.
 */
export function CardsEditor({ cards, onChange, errors, idPrefix, groups, groupsRead, toSupport = false }: CardsEditorProps) {
  const { block, added, removed } = useRowFocus((card: CardDraft) => card.key)
  // A card limited to groups shows them whatever the shop's list holds: its groups are only ever unticked on purpose.
  const picking = (groups?.length ?? 0) > 0 || cards.some((card) => card.group_ids.length > 0)
  // Each card's «نمایش به»: groups to pick, or — the shop's read — one to make there.
  const choosing = picking || groups !== undefined
  // The groups not read: a failure is said whatever the cards hold (it is why there is nothing to pick), the read under
  // way only where there is.
  const unread = groups === undefined ? (groupsRead?.failure ?? (picking ? (groupsRead?.pending ?? 'در حال خواندن گروه‌ها…') : undefined)) : undefined

  const add = () => {
    const card = newCard(cards)
    added(card, 'number')
    onChange([...cards, card])
  }
  const remove = (index: number) => {
    const next = cards.filter((_, i) => i !== index)
    removed(next, index)
    onChange(next)
  }
  const move = (index: number, delta: -1 | 1) => {
    const next = [...cards]
    const [card] = next.splice(index, 1)
    if (card) next.splice(index + delta, 0, card)
    onChange(next)
  }
  const edit = <K extends keyof CardDraft>(index: number, field: K, value: CardDraft[K]) => onChange(cards.map((card, i) => (i === index ? { ...card, [field]: value } : card)))

  return (
    <div ref={block}>
      <FieldGroup label="کارت‌ها" description={picking ? `${PICKED} ${FOR_GROUPS}` : PICKED} error={errors && errors.length > 0 ? errors : undefined} className="gap-2">
        {unread !== undefined && <p className={cn('text-footnote', groupsRead?.failure ? 'text-danger' : 'text-muted-foreground')}>{unread}</p>}

        {cards.length > 0 && (
          <ul className="grid gap-3">
            {cards.map((card, index) => {
              const place = formatNumber(index + 1)
              const name = `کارت ${place}`
              const id = `${idPrefix}_card_${card.key}`
              const paid = card.payments > 0
              return (
                <li key={card.key} data-row={card.key} className={cn('grid gap-3 rounded-lg border border-border p-3', !card.enabled && 'bg-fill-hover')}>
                  <div className="flex items-center gap-2">
                    <OrderControls label={name} index={index} count={cards.length} onMove={(delta) => move(index, delta)} />
                    <span id={`${id}_name`} className="text-body font-medium">
                      {name}
                    </span>
                    <span className="ms-auto flex items-center gap-2">
                      <span className="text-footnote text-muted-foreground">{card.enabled ? 'روشن' : 'خاموش'}</span>
                      <Switch checked={card.enabled} onCheckedChange={(enabled) => edit(index, 'enabled', enabled)} aria-label={`روشن بودن ${name}`} />
                      {/* A card paid to stays, for the payments that name it: switched off instead. */}
                      {!paid && (
                        <IconButton data-part="remove" aria-label={`حذف ${name}`} onClick={() => remove(index)}>
                          <X className="size-4" aria-hidden />
                        </IconButton>
                      )}
                    </span>
                  </div>
                  <div className="grid gap-3 sm:grid-cols-2">
                    <Field id={`${id}_number`} label="شماره کارت" hint={paid ? 'با این کارت پرداخت شده؛ شماره‌اش عوض نمی‌شود.' : undefined}>
                      <Input
                        data-part="number"
                        dir="ltr"
                        inputMode="numeric"
                        autoComplete="off"
                        spellCheck={false}
                        readOnly={paid}
                        value={formatCardNumber(card.number)}
                        onChange={(e) => edit(index, 'number', digitsOnly(e.target.value).slice(0, CARD_DIGITS))}
                        placeholder="6037 9977 0000 1119"
                      />
                    </Field>
                    <Field id={`${id}_holder`} label="نام صاحب کارت">
                      <Input value={card.holder} onChange={(e) => edit(index, 'holder', e.target.value)} placeholder="نام و نام خانوادگی" />
                    </Field>
                    <Field id={`${id}_bank`} label="بانک" optional hint="مشتری آن را زیر شماره کارت می‌بیند، در ربات و سایت؛ مثلا «ملت».">
                      <Input value={card.bank} onChange={(e) => edit(index, 'bank', e.target.value)} />
                    </Field>
                    <MoneyField
                      id={`${id}_cap`}
                      label="سقف روزانه (تومان)"
                      optional
                      value={card.daily_cap}
                      onChange={(cap) => edit(index, 'daily_cap', cap)}
                      says={(money) => (card.today === null ? `= ${money}` : `= ${money}؛ امروز ${formatMoney(card.today)} از این سقف پر شده.`)}
                      hint={card.today === null ? 'خالی یعنی بدون سقف.' : `امروز ${formatMoney(card.today)}؛ خالی یعنی بدون سقف.`}
                    />
                    {choosing && <CardGroups id={id} value={card.group_ids} opened={card.opened} groups={groups} onChange={(ids) => edit(index, 'group_ids', ids)} />}
                  </div>
                </li>
              )
            })}
          </ul>
        )}

        {toSupport && (
          <Callout tone="info" icon={Info}>
            {TO_SUPPORT}
          </Callout>
        )}

        {/* Kept in place, empty or not, so the warning a tick brings is announced. */}
        <div role="status" className="empty:sr-only">
          {!toSupport && onlyForGroups(cards) && (
            <Callout tone="warning" icon={TriangleAlert}>
              همه کارت‌های روشن مخصوص گروه‌ها هستند؛ به مشتری‌ای که در هیچ‌کدام از این گروه‌ها نیست کارت به کارت پیشنهاد نمی‌شود.
            </Callout>
          )}
        </div>

        <AddRow noun="کارت" count={cards.length} most={PAYMENT_CARDS.MOST} onAdd={add} empty="دست‌کم یک کارت لازم است." />
      </FieldGroup>
    </div>
  )
}

interface CardGroupsProps {
  /** The card's ids begin with it; its name is `${id}_name`. */
  id: string
  value: number[]
  /** The groups it was shown to as the form opened (CardDraft's `opened`): the names of one deleted since, or of any while the shop's are not read. */
  opened: readonly NamedRef[]
  groups: readonly NamedRef[] | undefined
  onChange: (ids: number[]) => void
}

/**
 * A card's «نمایش به»: a tick box a customer group — the boxes named with the card, «کارت ۱ نمایش به» —, none ticked
 * for everyone, said under them. A group of the card's the shop's list no longer holds (deleted meanwhile) stays ticked
 * under its name and that it is gone («VIP (حذف‌شده)»), to be unticked on purpose — the server refuses it. While the
 * shop's groups are not read there are no boxes, only the line, naming the card's groups as it opened; once read, «گروه
 * تازه» comes first, the group it makes ticked for this card at once. The ticked come back in the boxes' order.
 */
function CardGroups({ id, value, opened, groups, onChange }: CardGroupsProps) {
  const known = groups ?? []
  const openedName = (ticked: number) => opened.find((group) => group.id === ticked)?.name
  const options =
    groups === undefined
      ? []
      : [
          ...known.map((group) => ({ value: group.id, label: group.name })),
          ...value
            .filter((ticked) => !known.some((group) => group.id === ticked))
            .map((ticked) => {
              const name = openedName(ticked)
              return { value: ticked, label: name === undefined ? 'گروه حذف‌شده' : `${name} (حذف‌شده)` }
            }),
        ]
  const toggle = (option: number, on: boolean) => onChange(options.map((candidate) => candidate.value).filter((candidate) => (candidate === option ? on : value.includes(candidate))))
  // Made: ticked, in the boxes' order — last of the shop's (the list's order puts a new group there), before any gone.
  const made = (group: CustomerGroupRow) => {
    const shop = [...known.map((candidate) => candidate.id).filter((candidate) => candidate !== group.id), group.id]
    onChange([...shop.filter((candidate) => candidate === group.id || value.includes(candidate)), ...value.filter((ticked) => !shop.includes(ticked))])
  }
  const labels = value.map((ticked) => (groups === undefined ? openedName(ticked) : options.find((option) => option.value === ticked)?.label))
  // The groups by name where there is one (or no box names them), else counted — «این» while the boxes show them.
  const named = labels.every((label) => label !== undefined) && (value.length === 1 || groups === undefined)
  const line =
    value.length === 0
      ? options.length === 0 && groups !== undefined
        ? 'همه؛ برای نشان دادن این کارت فقط به گروهی از مشتری‌ها، با «گروه تازه» یک گروه بسازید.'
        : 'همه؛ با انتخاب گروه، فقط مشتری‌های آن گروه‌ها این کارت را می‌بینند.'
      : named
        ? `فقط مشتری‌های ${value.length === 1 ? 'گروه' : 'گروه‌های'} ${labels.map((label) => `«${label}»`).join('، ')} این کارت را می‌بینند.`
        : value.length === 1
          ? 'فقط مشتری‌های یک گروه این کارت را می‌بینند.'
          : `فقط مشتری‌های ${groups === undefined ? '' : 'این '}${formatNumber(value.length)} گروه این کارت را می‌بینند.`

  return (
    <div role="group" aria-labelledby={`${id}_name ${id}_groups`} aria-describedby={`${id}_groups_line`} className="grid gap-1.5 sm:col-span-2">
      <span id={`${id}_groups`} className="text-body font-medium">
        نمایش به
      </span>
      {groups !== undefined && <NewGroup onCreated={made} />}
      {options.length > 0 && (
        <div className="flex flex-wrap gap-x-5 gap-y-2">
          {options.map((option) => (
            <div key={option.value} className="flex items-center gap-2">
              <Checkbox id={`${id}_group_${option.value}`} checked={value.includes(option.value)} onCheckedChange={(checked) => toggle(option.value, checked === true)} />
              <Label htmlFor={`${id}_group_${option.value}`} className="font-normal">
                {option.label}
              </Label>
            </div>
          ))}
        </div>
      )}
      <p id={`${id}_groups_line`} className="text-footnote text-muted-foreground">
        {line}
      </p>
    </div>
  )
}
