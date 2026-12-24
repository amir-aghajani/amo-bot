import { useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ChartNoAxesColumn, TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { EmptyState } from '@/components/empty-state'
import { FilterSelect } from '@/components/filter-select'
import { ReadFailure, useReadFailure } from '@/components/page'
import { ProgressBar } from '@/components/progress-bar'
import { GivenList, useGivenGifts } from '@/components/purchase-gifts/given-list'
import { useSectionShown } from '@/components/sectioned-page'
import { StatCard, StatGrid } from '@/components/stat-card'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { api } from '@/lib/api'
import type { GiftMode, PurchaseGiftRange, PurchaseGiftReport, PurchaseGiftReportOffer, PurchaseGiftReportResponse } from '@/lib/api-types'
import { formatAmount, formatDays, formatMoney, formatNumber, formatPercent, MONEY_UNIT } from '@/lib/format'
import { purchaseGiftsQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'
import { GIFT_MODE } from '@/lib/statuses'
import { cn } from '@/lib/utils'

const RANGES: { value: PurchaseGiftRange; label: string }[] = [
  { value: '7', label: '۷ روز گذشته' },
  { value: '30', label: '۳۰ روز گذشته' },
  { value: '90', label: '۹۰ روز گذشته' },
  { value: 'all', label: 'همه زمان‌ها' },
]

/** What a gift's count is, by how its offer gives: with every order, as often as picked, as often as drawn. */
const COUNTED: Record<GiftMode, string> = { all: 'داده‌شده', choice: 'انتخاب‌شده', random: 'در قرعه درآمده' }

/** What a cost is made of, in a line: only the parts there are. */
function costParts(report: PurchaseGiftReport): string {
  const parts = [
    ['کیف پول', report.wallet_cost],
    ['سرویس', report.service_cost],
    ['کد تخفیف', report.code_cost],
  ].filter(([, amount]) => Number(amount) > 0)
  return parts.length === 0 ? 'کیف پول، سرویس و کد تخفیف' : parts.map(([name, amount]) => `${name} ${formatAmount(amount ?? 0)}`).join(' · ')
}

/** The time and devices given, beside the traffic: «و ۴۵ روز زمان، ۳ کاربر»; undefined where neither was. */
function otherTerms(report: PurchaseGiftReport): string | undefined {
  const parts = [report.days > 0 && `${formatDays(report.days)} زمان`, report.devices > 0 && `${formatNumber(report.devices)} کاربر`].filter((part) => part !== false)
  return parts.length === 0 ? undefined : `و ${parts.join('، ')}`
}

/**
 * «گزارش»: what the gifts given in a span came to — the orders that had them and what those kept, their cost where it is
 * known, the traffic and time given —, then each offer with how often each of its gifts went, and the gifts one by one.
 * Gifts that could not be given and wait for support are said first, whatever the span; the gifts one by one are of all
 * time.
 */
export function GiftsReport() {
  const shown = useSectionShown()
  const [range, setRange] = useState<PurchaseGiftRange>('30')
  const read = useQuery({
    queryKey: [...queryKeys.purchaseGiftReport, range],
    queryFn: () => api.get<PurchaseGiftReportResponse>('/purchase-gifts/report', new URLSearchParams({ range })).then((answer) => answer.report),
    placeholderData: (previous) => previous,
    subscribed: shown,
  })
  const offers = useQuery({ ...purchaseGiftsQuery, subscribed: shown }).data?.offers ?? []
  const failure = useReadFailure(read, range)
  const given = useGivenGifts()
  const list = useRef<HTMLElement>(null)
  const { data: report, isPending, isPlaceholderData } = read

  return (
    <div className="grid min-w-0 gap-6">
      {report && report.failed > 0 && given.filter !== 'failed' && (
        <Callout tone="warning" icon={TriangleAlert}>
          <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
            <span>{`${formatNumber(report.failed)} هدیه داده نشد؛ برایشان «دوباره بده» را بزنید.`}</span>
            <Button
              variant="secondary"
              size="sm"
              onClick={() => {
                given.setFilter('failed')
                list.current?.scrollIntoView({ block: 'start' })
              }}
            >
              دیدن آن‌ها
            </Button>
          </div>
        </Callout>
      )}

      <div className="grid gap-3">
        <div className="flex flex-wrap items-center gap-2">
          <FilterSelect label="بازه" value={range} options={RANGES} onChange={setRange} />
        </div>
        <ReadFailure what="گزارش هدیه‌ها" failure={failure} />
        <div aria-busy={isPlaceholderData || undefined} className={cn('grid gap-6 transition-opacity duration-150', isPlaceholderData && 'opacity-60')}>
          <StatGrid label="هدیه‌ها در این بازه">
            <StatCard
              label="سفارش‌های هدیه‌دار"
              info="سفارش‌هایی که در این بازه دست‌کم یک هدیه گرفتند؛ هر سفارش یک بار شمرده می‌شود. هدیه پس‌گرفته‌شده یا داده‌نشده حساب نمی‌شود."
              value={report && formatNumber(report.orders)}
              loading={isPending}
            />
            <StatCard label="فروش این سفارش‌ها" info="مبلغ همین سفارش‌ها، منهای آنچه به مشتری برگشته است." value={report && formatAmount(report.sales)} unit={MONEY_UNIT} loading={isPending} />
            <StatCard
              label="هزینه هدیه‌ها"
              info="آنچه قیمتی دارد: شارژ کیف پول، سرویس رایگان به قیمت پلنش، و تخفیفی که با کدها واقعا گرفته شد. زمان، حجم و کاربر اضافه مبلغی ندارند."
              value={report && formatAmount(report.cost)}
              unit={MONEY_UNIT}
              hint={report && costParts(report)}
              loading={isPending}
            />
            <StatCard label="حجم، زمان و کاربر هدیه" value={report && formatNumber(report.traffic_gb)} unit="گیگابایت" hint={report && otherTerms(report)} loading={isPending} />
          </StatGrid>

          {report &&
            (report.offers.length === 0 ? (
              <EmptyState
                framed
                icon={ChartNoAxesColumn}
                title={range === 'all' ? 'هنوز هدیه‌ای داده نشده است' : 'در این بازه هدیه‌ای داده نشد'}
                description="با اولین سفارشی که هدیه‌اش داده شود، سهم هر هدیه اینجا می‌آید."
              />
            ) : (
              <div className="grid gap-3">
                {report.offers.map((offer) => (
                  // Deleted ones are told apart as the report counts them: by how they gave and the name they had.
                  <OfferReport key={offer.offer_id ?? `${offer.mode}-${offer.name}`} offer={offer} />
                ))}
              </div>
            ))}
        </div>
      </div>

      <GivenList ref={list} list={given} offers={offers} />
    </div>
  )
}

/**
 * One offer in the span: its orders, what they kept and what its gifts cost, then each gift with how often it went and
 * its share of the offer's orders as a thin bar — one hue, every bar from the same start, the figure beside it. An offer
 * of a single gift has no share to compare: its count alone.
 */
function OfferReport({ offer }: { offer: PurchaseGiftReportOffer }) {
  const compared = offer.items.length > 1

  return (
    <Card>
      <CardHeader className="flex-wrap">
        <CardHeading>
          <CardTitle>
            <span className="min-w-0 wrap-anywhere">{offer.name}</span>
            {offer.offer_id === null && <Badge>حذف‌شده</Badge>}
          </CardTitle>
          <CardDescription>
            {GIFT_MODE[offer.mode]} · {formatNumber(offer.orders)} سفارش · فروش {formatMoney(offer.sales)}
            {Number(offer.cost) > 0 && ` · هزینه ${formatMoney(offer.cost)}`}
          </CardDescription>
        </CardHeading>
      </CardHeader>
      <CardContent>
        <Table aria-label={`هدیه‌های «${offer.name}»`}>
          <TableHeader>
            <TableRow>
              <TableHead>هدیه</TableHead>
              <TableHead className="w-24 sm:w-32">{COUNTED[offer.mode]}</TableHead>
              {compared && <TableHead className="w-28 sm:w-56">سهم از سفارش‌ها</TableHead>}
            </TableRow>
          </TableHeader>
          <TableBody>
            {offer.items.map((item) => (
              <TableRow key={item.item_id ?? `gone-${item.kind}`}>
                <TableCell className="whitespace-normal">
                  <span className="wrap-anywhere">{item.words}</span>
                  {item.item_id === null && <span className="ms-1.5 text-footnote text-faint">(برداشته‌شده)</span>}
                </TableCell>
                <TableCell className="tabular">{formatNumber(item.given)} بار</TableCell>
                {compared && (
                  <TableCell>
                    <div className="flex items-center gap-2">
                      <span className="w-12 shrink-0 tabular">{formatPercent(item.share)}</span>
                      <ProgressBar label={`سهم ${item.words}`} value={item.share} max={100} />
                    </div>
                  </TableCell>
                )}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </CardContent>
    </Card>
  )
}
