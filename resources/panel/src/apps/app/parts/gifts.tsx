import type { ComponentType, CSSProperties, ReactNode } from 'react'
import { CalendarPlus, ChevronLeft, Dices, Gauge, Package, Send, Smartphone, TicketPercent, Wallet } from 'lucide-react'
import { Link } from 'react-router'
import { asksPick, boxWords, friendWords, giftDetail, giftNote, GIFTS, giftsByOffer, LUCKY_BOX, offerNote, opensCode, opensGift, pickedGift, type GiftPicks } from '@/apps/app/lib/gifts'
import { useShop, useShownPriceStyle } from '@/apps/app/lib/session'
import { Choices } from '@/apps/app/parts/checkout/choice'
import { tap } from '@/apps/app/telegram/haptics'
import { shareToChat } from '@/apps/app/telegram/webapp'
import { Button } from '@/apps/app/ui/button'
import { CopyValue } from '@/apps/app/ui/fields'
import { Section } from '@/apps/app/ui/section'
import { IconTile } from '@/apps/app/ui/visuals'
import type { GiftKind, StoreGiftOffer, StoreOrder, StoreOrderGift } from '@/lib/api-types'

/*
 * «هدیه همراه خرید» drawn: what an order made now would bring, before it is paid — each offer by its name, its gifts,
 * one of them to pick when it lets the customer choose, a lucky box as what it may be —, and an order's gifts with what
 * became of each: a code to copy, or to send to the friend it is for, until it is used, and a free service one tap away.
 * Both in the rows of a list: an icon by the gift's kind, its words, a line under them.
 */

interface Look {
  icon: ComponentType<{ className?: string }>
  tint: string
}

/** Each kind's icon, on a colour of its own. */
const LOOKS: Record<GiftKind, Look> = {
  days: { icon: CalendarPlus, tint: '#34aadc' },
  traffic: { icon: Gauge, tint: '#5856d6' },
  devices: { icon: Smartphone, tint: '#ff9500' },
  wallet: { icon: Wallet, tint: '#34c759' },
  service: { icon: Package, tint: '#007aff' },
  code: { icon: TicketPercent, tint: '#ff2d55' },
}

const BOX: Look = { icon: Dices, tint: '#af52de' }

/** A row's hairline from where its words start, past its 32px icon and the 12px gap. */
const ROW_INSET = { '--row-inset': '3.75rem' } as CSSProperties

interface GiftRowProps extends Look {
  title: ReactNode
  detail?: ReactNode
  /** A screen it opens. */
  to?: string
  /** Under its words: a code, a button. */
  children?: ReactNode
}

/** A gift as a list's row: its words in full, however long. */
function GiftRow({ icon, tint, title, detail, to, children }: GiftRowProps) {
  const body = (
    <>
      <IconTile icon={icon} color={tint} />
      <span className="flex min-w-0 flex-1 flex-col gap-0.5 py-3">
        <span className="text-body font-medium wrap-anywhere">{title}</span>
        {detail && <span className="text-hint text-footnote">{detail}</span>}
      </span>
      {to !== undefined && <ChevronLeft aria-hidden className="text-hint size-4.5 shrink-0 opacity-50" />}
    </>
  )
  const row = 'flex min-h-14 w-full items-center gap-3 px-4 text-start'

  return (
    <div className="list-row" style={ROW_INSET}>
      {to === undefined ? (
        <div className={row}>{body}</div>
      ) : (
        <Link to={to} onClick={() => tap()} className={`${row} transition-colors active:bg-fill`}>
          {body}
        </Link>
      )}
      {children && <div className="flex flex-col gap-2 px-4 pb-4">{children}</div>}
    </div>
  )
}

/** One offer's gifts under its name, with a quiet line — whom it is for, until when — under that. */
function OfferGroup({ name, note = null, children }: { name: string; note?: string | null; children: ReactNode }) {
  return (
    <div className="list-row">
      <div className="flex flex-col gap-0.5 px-4 pt-3">
        <h3 className="text-footnote font-semibold wrap-anywhere">{name}</h3>
        {note !== null && <p className="text-hint text-caption">{note}</p>}
      </div>
      {children}
    </div>
  )
}

interface GiftOffersProps {
  /** The offers as the order made now would get them (at its location, its price). */
  offers: readonly StoreGiftOffer[]
  picks: GiftPicks
  onPick: (picks: GiftPicks) => void
  title?: string
}

/** What comes with the order, before it is paid; nothing for none. */
export function GiftOffers({ offers, picks, onPick, title = GIFTS }: GiftOffersProps) {
  if (offers.length === 0) return null

  return (
    <Section title={title}>
      {offers.map((offer) => (
        <OfferGroup key={offer.offer_id} name={offer.name} note={offerNote(offer)}>
          {asksPick(offer) ? (
            <>
              <p className="text-accent-text px-4 pt-2 text-footnote font-medium">یکی را انتخاب کنید</p>
              <Choices
                look="rows"
                label={offer.name}
                value={pickedGift(offer, picks)?.id ?? null}
                onChange={(id) => onPick({ ...picks, [offer.offer_id]: id })}
                options={offer.gifts.map((gift) => ({ value: gift.id, title: gift.words, detail: giftDetail(gift), ...LOOKS[gift.kind] }))}
              />
            </>
          ) : offer.mode === 'random' ? (
            <GiftRow {...BOX} title={LUCKY_BOX} detail={boxWords(offer.gifts.map((gift) => gift.words))} />
          ) : (
            offer.gifts.map((gift) => <GiftRow key={gift.id} {...LOOKS[gift.kind]} title={gift.words} detail={giftDetail(gift)} />)
          )}
        </OfferGroup>
      ))}
    </Section>
  )
}

/**
 * The gifts an order was promised, each with what became of it; nothing for none. With `opening`, only those there is
 * something to do with (the invoice, whose own facts name them all).
 */
export function OrderGifts({ order, opening = false }: { order: StoreOrder; opening?: boolean }) {
  const offers = giftsByOffer(opening ? order.gifts.filter(opensGift) : order.gifts)
  if (offers.length === 0) return null

  return (
    <Section title={order.type === 'renewal' ? 'هدیه‌های این تمدید' : 'هدیه‌های این خرید'}>
      {offers.map(({ offer, gifts }) => (
        <OfferGroup key={offer} name={offer}>
          {gifts.map((gift) => (
            <OrderGift key={gift.id} gift={gift} />
          ))}
        </OfferGroup>
      ))}
    </Section>
  )
}

/** A gift of an order: its words — a lucky box not drawn, as what it may be — and what became of it. */
function OrderGift({ gift }: { gift: StoreOrderGift }) {
  const { kind, status, subscription } = gift
  const note = giftNote(gift)

  return (
    <GiftRow
      {...(kind === null ? BOX : LOOKS[kind])}
      title={kind === null ? LUCKY_BOX : gift.words}
      detail={kind === null ? [boxWords(gift.options), note].filter((part) => part !== null).join('؛ ') : note}
      to={status === 'given' && subscription !== null ? `/services/${subscription.id}` : undefined}
    >
      {opensCode(gift) && <GiftCode gift={gift} code={gift.code} />}
    </GiftRow>
  )
}

/** A code a gift gave: to copy — and, one for a friend, to send to them through Telegram with the bot's address. */
function GiftCode({ gift, code }: { gift: StoreOrderGift; code: string }) {
  const { data: shop } = useShop()
  const style = useShownPriceStyle()
  const bot = shop?.shop.bot ?? null

  return (
    <>
      <CopyValue value={code} done="کد تخفیف کپی شد" />
      {gift.for_friend && bot !== null && (
        <Button variant="secondary" block icon={<Send />} onClick={() => shareToChat(bot.url, friendWords(gift, shop?.app?.title ?? shop?.shop.name ?? '', style))}>
          فرستادن برای دوست
        </Button>
      )}
    </>
  )
}
