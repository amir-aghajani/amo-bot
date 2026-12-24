import type { Ref } from 'react'
import { PackagePlus, RotateCcw, Search } from 'lucide-react'
import { CustomerFilter } from '@/components/customer-filter'
import { EmptyState } from '@/components/empty-state'
import { FilterSelect } from '@/components/filter-select'
import { ListView, PhoneFacts } from '@/components/list-view'
import { GiftOutcome } from '@/components/orders/order-gifts'
import { useGiveGift } from '@/components/purchase-gifts/use-give-gift'
import { SearchBox } from '@/components/search-box'
import { ActionsHead } from '@/components/sortable-list'
import { searchLink, TextLink } from '@/components/text-link'
import { TimeAgo } from '@/components/time-ago'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { UserIdentity, userPage } from '@/components/user-identity'
import { api } from '@/lib/api'
import type { GiftKind, GivenGiftsResponse, OrderGiftStatus, PurchaseGift } from '@/lib/api-types'
import { idLabel } from '@/lib/direction'
import { queryKeys } from '@/lib/query-keys'
import { GIFT_KIND, ORDER_GIFT_STATUS, ORDER_TYPE } from '@/lib/statuses'
import { usePagedList } from '@/lib/use-paged-list'

const KINDS = Object.keys(GIFT_KIND) as GiftKind[]

/** The list's statuses: a gift's, and `failed` — could not be given in days of trying, waiting for support. */
const STATUSES = ['', 'given', 'due', 'failed', 'void', 'taken_back', 'promised'] as const satisfies readonly (OrderGiftStatus | 'failed' | '')[]
type GivenStatus = (typeof STATUSES)[number]

const STATUS_OPTIONS = STATUSES.map((status) => ({
  value: status,
  label: status === '' ? 'همه' : status === 'failed' ? 'نیازمند رسیدگی' : ORDER_GIFT_STATUS[status].label,
}))

const KIND_OPTIONS = [{ value: '', label: 'همه' }, ...KINDS.map((kind) => ({ value: kind as string, label: GIFT_KIND[kind] }))]

/** The paged list of the gifts orders were given, as the report's notice of the failed ones narrows it too. */
export function useGivenGifts() {
  return usePagedList({
    queryKey: queryKeys.purchaseGiftsGiven,
    // Each row by its gift: an order may have several.
    read: (query) => api.get<GivenGiftsResponse>('/purchase-gifts/given', query).then((answer) => ({ ...answer, gifts: answer.gifts.map((row) => ({ ...row, id: row.gift.id })) })),
    list: 'gifts',
    statuses: STATUSES,
    params: ['offer', 'kind', 'user'],
    ids: ['offer', 'user'],
    choices: { kind: KINDS },
    address: '/purchase-gifts/report',
  })
}

/**
 * «هدیه‌های سفارش‌ها»: the gifts orders came with, newest first and of all time whatever span the report is of, searched
 * by order or customer and narrowed by offer, kind and what became of them — each with its order, its customer and its
 * outcome; «دوباره بده» on one still waiting or that could not be given.
 */
export function GivenList({ list, offers, ref }: { list: ReturnType<typeof useGivenGifts>; offers: readonly PurchaseGift[]; ref?: Ref<HTMLElement> }) {
  const { running, give } = useGiveGift()

  return (
    <section ref={ref} aria-labelledby="gifts-given" className="grid min-w-0 scroll-mt-20 gap-3">
      <div className="grid gap-0.5">
        <h2 id="gifts-given" className="text-subtitle font-semibold">
          هدیه‌های سفارش‌ها
        </h2>
        <p className="text-footnote text-muted-foreground">همه زمان‌ها؛ بازه گزارش روی این لیست اثری ندارد.</p>
      </div>
      <div className="flex flex-wrap items-center gap-2">
        <SearchBox value={list.typed} onChange={list.setTyped} placeholder="شماره سفارش یا مشتری" aria-label="جستجوی هدیه‌های سفارش‌ها" />
        <FilterSelect
          label="هدیه"
          value={list.params.offer ?? ''}
          options={[{ value: '', label: 'همه' }, ...offers.map((offer) => ({ value: String(offer.id), label: offer.name }))]}
          onChange={(offer) => list.setParam('offer', offer)}
        />
        <FilterSelect label="نوع" value={list.params.kind ?? ''} options={KIND_OPTIONS} onChange={(kind) => list.setParam('kind', kind)} />
        <FilterSelect<GivenStatus> label="وضعیت" value={list.filter} options={STATUS_OPTIONS} onChange={list.setFilter} />
        <CustomerFilter value={list.params.user ?? ''} onClear={() => list.setParam('user', '')} />
      </div>
      <ListView
        list={list}
        noun="هدیه‌های سفارش‌ها"
        unit="هدیه"
        skeletonRows={6}
        empty={<EmptyState framed icon={PackagePlus} title="هنوز سفارشی هدیه نداشته است" description="هر هدیه‌ای که همراه یک سفارش بیاید، با مشتری و نتیجه‌اش اینجا دیده می‌شود." />}
        noMatch={<EmptyState framed icon={Search} title="هدیه‌ای پیدا نشد" description="با این جستجو یا فیلترها هدیه‌ای نیست." />}
      >
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>مشتری</TableHead>
              <TableHead>هدیه</TableHead>
              <TableHead className="hidden md:table-cell">سفارش</TableHead>
              <TableHead className="hidden md:table-cell">نتیجه</TableHead>
              <TableHead className="hidden xl:table-cell">زمان</TableHead>
              <ActionsHead />
            </TableRow>
          </TableHeader>
          <TableBody>
            {list.rows.map(({ gift, order, customer, created_at }) => (
              <TableRow key={gift.id}>
                <TableCell>
                  <UserIdentity user={customer} to={userPage(customer.id)} />
                  <PhoneFacts>
                    <TextLink to={searchLink('/orders', order.id)}>سفارش {idLabel(order.id)}</TextLink>
                  </PhoneFacts>
                </TableCell>
                <TableCell className="whitespace-normal">
                  <div className="grid gap-0.5">
                    <span className="wrap-anywhere">{gift.words}</span>
                    <span className="text-footnote text-muted-foreground">{gift.offer_name}</span>
                  </div>
                  <PhoneFacts>
                    <GiftOutcome gift={gift} />
                  </PhoneFacts>
                </TableCell>
                <TableCell className="hidden md:table-cell">
                  <div className="grid gap-0.5">
                    <TextLink to={searchLink('/orders', order.id)}>سفارش {idLabel(order.id)}</TextLink>
                    <span className="text-footnote text-muted-foreground">{ORDER_TYPE[order.type]}</span>
                  </div>
                </TableCell>
                <TableCell className="hidden whitespace-normal md:table-cell">
                  <GiftOutcome gift={gift} />
                </TableCell>
                <TableCell className="hidden text-muted-foreground xl:table-cell">
                  <TimeAgo at={gift.given_at ?? created_at} />
                </TableCell>
                <TableCell>
                  {gift.retry && (
                    <Button
                      variant="secondary"
                      size="sm"
                      icon={RotateCcw}
                      busy={running === gift.id}
                      aria-disabled={running !== null}
                      onClick={() => give({ order: order.id, gift: gift.id })}
                      aria-label={`دوباره بده: ${gift.words}، سفارش ${order.id}`}
                    >
                      دوباره بده
                    </Button>
                  )}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </ListView>
    </section>
  )
}
