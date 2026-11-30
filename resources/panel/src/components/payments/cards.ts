import { nextKey } from '@/components/add-row'
import type { NamedRef, PaymentCardInput, PaymentCardRow } from '@/lib/api-types'
import { amountDraft } from '@/lib/format'
import { asAmount, asSet } from '@/lib/use-form'
import { sameData } from '@/lib/utils'

/*
 * A card method's cards as its form holds them (components/payments/cards-editor) and sends them: the list is the cards'
 * order, a kept card goes back with its `id`, a new one without. How many it keeps: lib/limits' PAYMENT_CARDS.
 */

/**
 * A card as typed. `key` is the draft's own, so rows keep their elements and focus as others come and go — never sent;
 * `id` the kept card's (null for a new one); `group_ids` the customer groups it is shown to (none: everyone), only ever
 * the card's own and what the admin ticks; `opened` the groups it was shown to as the form opened (none for a new card):
 * what a kept card's ticks are held against, and the names of one deleted since; `payments` and `today` what the server
 * said of it, shown beside it.
 */
export interface CardDraft {
  key: number
  id: number | null
  number: string
  holder: string
  bank: string
  enabled: boolean
  daily_cap: string
  group_ids: number[]
  opened: NamedRef[]
  payments: number
  today: string | null
}

/** The method's cards as its form starts from them. */
export function cardsDraft(cards: readonly PaymentCardRow[]): CardDraft[] {
  return cards.map((card, index) => ({
    key: index,
    id: card.id,
    number: card.number,
    holder: card.holder,
    bank: card.bank ?? '',
    enabled: card.enabled,
    daily_cap: card.daily_cap === null ? '' : amountDraft(card.daily_cap),
    group_ids: card.groups.map((group) => group.id),
    opened: card.groups,
    payments: card.payments,
    today: card.today,
  }))
}

/** A new card, after the others: switched on, no cap, for everyone. */
export function newCard(cards: readonly CardDraft[]): CardDraft {
  const key = nextKey(cards.map((card) => card.key))
  return { key, id: null, number: '', holder: '', bank: '', enabled: true, daily_cap: '', group_ids: [], opened: [], payments: 0, today: null }
}

/**
 * The cards as the server reads them, for the form's `reads`: each in its order, its text trimmed, its cap as whole Toman
 * («۳۰۰٬۰۰۰» is 300000), its groups as a set — ticked off and on again, a group is no change.
 */
export function cardsRead(cards: readonly CardDraft[]) {
  return cards.map((card) => ({
    id: card.id,
    number: card.number,
    holder: card.holder.trim(),
    bank: card.bank.trim(),
    enabled: card.enabled,
    daily_cap: asAmount(card.daily_cap),
    group_ids: asSet(card.group_ids),
  }))
}

/** Whether a kept card's ticks are the groups it opened with, in whatever order. */
const groupsAsOpened = (card: CardDraft): boolean => card.id !== null && sameData(asSet(card.group_ids), asSet(card.opened.map((group) => group.id)))

/**
 * What the form sends: every card in its order, a kept one by its id. A new card goes with its groups (none for
 * everyone); a kept one only once its ticks changed — left out, the server keeps the groups it has now, so a card limited
 * to a group elsewhere meanwhile (the bot, another tab) is not made everyone's again by a save of another field.
 */
export function cardsPayload(cards: readonly CardDraft[]): PaymentCardInput[] {
  return cards.map((card) => ({
    ...(card.id === null ? {} : { id: card.id }),
    number: card.number,
    holder: card.holder,
    bank: card.bank,
    enabled: card.enabled,
    daily_cap: card.daily_cap,
    ...(groupsAsOpened(card) ? {} : { group_ids: card.group_ids }),
  }))
}

/** Whether every card switched on is shown to some groups alone: a customer in none of them is offered no card. */
export function onlyForGroups(cards: readonly Pick<CardDraft, 'enabled' | 'group_ids'>[]): boolean {
  const on = cards.filter((card) => card.enabled)
  return on.length > 0 && on.every((card) => card.group_ids.length > 0)
}
