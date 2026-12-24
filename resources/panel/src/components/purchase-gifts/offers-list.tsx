import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { PackagePlus, Plus, TriangleAlert } from 'lucide-react'
import { useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { customerId } from '@/components/customer-filter'
import { planReachWords } from '@/components/discounts/targets'
import { EmptyState } from '@/components/empty-state'
import { ListView, PhoneFacts, RowTitleButton } from '@/components/list-view'
import { OfferForm } from '@/components/purchase-gifts/offer-form'
import { EditorModal, useEditor } from '@/components/row-editor'
import { SectionActions, useSectionShown } from '@/components/sectioned-page'
import { ActionsHead, EditMenu, RemoveConfirm } from '@/components/sortable-list'
import { StatusBadge } from '@/components/status-badge'
import { Switch } from '@/components/switch'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { api } from '@/lib/api'
import type { PurchaseGift, PurchaseGiftSwitchRequest } from '@/lib/api-types'
import { windowWords } from '@/lib/discount-window'
import { formatNumber } from '@/lib/format'
import { giftStarts, giftsWords, renewalOpens, startForPlan, whenWords, type GiftStart, type OfferDraft } from '@/lib/purchase-gifts'
import { botSettingsQuery, purchaseGiftsQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'
import { DISCOUNT_STATE } from '@/lib/statuses'
import { useRows } from '@/lib/use-rows'

/** What an offer gives, as its row says it: its gifts in the API's words, put as its mode gives them. */
const givesWords = (offer: PurchaseGift) =>
  giftsWords(
    offer.mode,
    offer.items.map((item) => item.words),
  )

/** The plans an offer holds for, in words. */
const reachWords = (offer: PurchaseGift) => planReachWords(offer.plans, offer.categories) ?? 'همه پلن‌ها'

/** How many orders took an offer, of its cap where it has one: «۱۲ از ۱۰۰ سفارش». */
function usesWords(offer: PurchaseGift): string {
  return offer.max_uses === null ? `${formatNumber(offer.uses)} سفارش` : `${formatNumber(offer.uses)} از ${formatNumber(offer.max_uses)} سفارش`
}

/** Said once an offer is saved: what makes it reach nobody, if anything does, under it. */
function saySaved(offer: PurchaseGift, made: boolean) {
  const words = made ? 'هدیه ساخته شد' : 'هدیه ذخیره شد'
  if (offer.warnings.length === 0) toast.success(words)
  else toast.warning(words, { description: offer.warnings.join('\n'), duration: 12_000 })
}

/**
 * The shop's offers of gifts, newest first, edited in a dialog — an empty list says what they are for and offers ready
 * starts, each the form filled in and nothing saved. A plan's form asks for a gift of its own by the address
 * (`?plan=12`): the form opens with that plan picked, and the address drops it.
 */
export function OffersList() {
  const editor = useEditor<PurchaseGift>()
  const [start, setStart] = useState<OfferDraft | null>(null)
  const [removing, setRemoving] = useState<PurchaseGift | null>(null)
  const list = useRows({
    query: purchaseGiftsQuery,
    list: 'offers',
    remove: (offer) => api.delete(`/purchase-gifts/${offer.id}`).then(() => undefined),
    patch: (offer, changes: PurchaseGiftSwitchRequest) => api.patch(`/purchase-gifts/${offer.id}`, changes).then((answer) => answer.offer),
    invalidates: [queryKeys.purchaseGiftReport],
  })

  const create = (from: OfferDraft | null) => {
    setStart(from)
    editor.create()
  }

  // The plan a link asks a gift for: the form opens for it once (adjusted during render), then its address lets it go.
  const shown = useSectionShown()
  const [params, setParams] = useSearchParams()
  const named = shown && params.has('plan')
  const asked = shown ? customerId(params.get('plan') ?? '') : null
  const [opened, setOpened] = useState<number | null>(null)
  if (asked !== opened) {
    setOpened(asked)
    if (asked !== null) create(startForPlan(asked))
  }
  useEffect(() => {
    if (!named) return
    setParams(
      (current) => {
        const next = new URLSearchParams(current)
        next.delete('plan')
        return next
      },
      { replace: true },
    )
  }, [named, setParams])

  return (
    <>
      <SectionActions>
        <Button icon={Plus} onClick={() => create(null)}>
          ساخت هدیه
        </Button>
      </SectionActions>

      <ListView list={list} noun="هدیه‌های همراه خرید" empty={<NoOffers onStart={(from) => create(from.draft())} />}>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>هدیه</TableHead>
              <TableHead className="hidden md:table-cell">برای</TableHead>
              <TableHead className="hidden xl:table-cell">زمان</TableHead>
              <TableHead className="hidden xl:table-cell">استفاده</TableHead>
              <TableHead className="hidden md:table-cell">وضعیت</TableHead>
              <TableHead>فعال</TableHead>
              <ActionsHead />
            </TableRow>
          </TableHeader>
          <TableBody>
            {list.rows.map((offer) => (
              <TableRow key={offer.id}>
                <TableCell className="whitespace-normal">
                  <div className="grid gap-0.5">
                    <RowTitleButton onClick={() => editor.edit(offer)}>{offer.name}</RowTitleButton>
                    <span className="text-footnote wrap-anywhere text-muted-foreground">{givesWords(offer)}</span>
                    <Warnings warnings={offer.warnings} />
                  </div>
                  <PhoneFacts>
                    <StatusBadge status={DISCOUNT_STATE[offer.state]} />
                    <span>
                      {whenWords(offer)} · {reachWords(offer)}
                    </span>
                    <span>{usesWords(offer)}</span>
                  </PhoneFacts>
                </TableCell>
                <TableCell className="hidden whitespace-normal md:table-cell">
                  <div className="grid gap-0.5">
                    <span>{reachWords(offer)}</span>
                    <span className="text-footnote text-muted-foreground">{whenWords(offer)}</span>
                  </div>
                </TableCell>
                <TableCell className="hidden text-footnote text-muted-foreground xl:table-cell">{windowWords(offer.starts_at, offer.ends_at)}</TableCell>
                <TableCell className="hidden xl:table-cell">
                  <div className="grid gap-0.5">
                    <span className="tabular">{usesWords(offer)}</span>
                    {offer.per_user !== null && <span className="text-footnote text-muted-foreground">هر مشتری تا {formatNumber(offer.per_user)}</span>}
                  </div>
                </TableCell>
                <TableCell className="hidden md:table-cell">
                  <StatusBadge status={DISCOUNT_STATE[offer.state]} />
                </TableCell>
                <TableCell>
                  <Switch checked={offer.enabled} onCheckedChange={(enabled) => list.patch.mutate({ row: offer, changes: { enabled } })} aria-label={`فعال بودن ${offer.name}`} />
                </TableCell>
                <TableCell>
                  <EditMenu label={offer.name} onEdit={() => editor.edit(offer)} onRemove={() => setRemoving(offer)} />
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </ListView>

      <EditorModal editor={editor} rows={list.rows} size="lg" title={(offer) => (offer ? `ویرایش «${offer.name}»` : 'ساخت هدیه')}>
        {(offer) => (
          <OfferForm
            offer={offer}
            start={offer === null ? start : null}
            // Read the list again: it is newest first, so a new offer's place is the top.
            invalidates={[...list.invalidates, queryKeys.purchaseGifts]}
            onCancel={editor.close}
            onSaved={(saved) => {
              list.upsert(saved)
              editor.close()
              saySaved(saved, offer === null)
            }}
          />
        )}
      </EditorModal>

      <RemoveConfirm
        row={removing}
        remove={list.remove}
        title="حذف هدیه"
        description={(offer) => `«${offer.name}» حذف می‌شود و با سفارش‌های تازه نمی‌آید.`}
        details={(offer) =>
          `${offer.uses > 0 ? `${formatNumber(offer.uses)} سفارشی که این هدیه را گرفته‌اند یا قرار است بگیرند، آن را همان‌طور نگه می‌دارند. ` : ''}برای کنار گذاشتن موقت، کافی است آن را غیرفعال کنید.`
        }
        removed="هدیه حذف شد"
        onClose={() => setRemoving(null)}
      />
    </>
  )
}

/** What makes an offer reach nobody, or cost more than it looks, under its gifts: each in a calm line of its own. */
function Warnings({ warnings }: { warnings: readonly string[] }) {
  if (warnings.length === 0) return null

  return (
    <ul className="grid gap-0.5 pt-0.5 text-footnote text-warning">
      {warnings.map((warning) => (
        <li key={warning} className="flex items-start gap-1.5">
          <TriangleAlert className="mt-[3px] size-3.5 shrink-0" aria-hidden />
          <span className="min-w-0 wrap-anywhere">{warning}</span>
        </li>
      ))}
    </ul>
  )
}

/** No offer yet: what they are for, and the ready starts — each opens the form filled in, saved once the owner says so. */
function NoOffers({ onStart }: { onStart: (start: GiftStart) => void }) {
  const starts = giftStarts(renewalOpens(useQuery(botSettingsQuery).data?.settings))

  return (
    <EmptyState
      framed
      icon={PackagePlus}
      title="هنوز هدیه‌ای نساخته‌اید"
      description="با خرید یا تمدید پلن‌هایی که انتخاب می‌کنید، زمان، حجم یا کاربر اضافه، شارژ کیف پول، سرویس رایگان یا کد تخفیف هدیه بدهید. از یکی از این‌ها شروع کنید؛ تا ذخیره نکنید چیزی فعال نمی‌شود."
      action={
        <ul className="grid gap-2 text-start sm:grid-cols-2">
          {starts.map((start) => (
            <li key={start.id} className="grid">
              <button
                type="button"
                onClick={() => onStart(start)}
                className="grid max-w-80 content-start gap-0.5 rounded-lg border border-border bg-card px-3 py-2.5 text-start transition-colors duration-150 outline-none hover:bg-fill focus-visible:focus-ring max-sm:max-w-none"
              >
                <span className="text-body font-medium">{start.title}</span>
                <span className="text-footnote text-muted-foreground">{start.about}</span>
              </button>
            </li>
          ))}
        </ul>
      }
    />
  )
}
