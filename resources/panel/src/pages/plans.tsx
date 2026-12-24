import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { BadgePercent, Copy, Package, Plus } from 'lucide-react'
import { toast } from 'sonner'
import { EmptyState } from '@/components/empty-state'
import { InfoBadge } from '@/components/info-tip'
import { Dash, ListView, PhoneFacts, RowTitleButton } from '@/components/list-view'
import { Page } from '@/components/page'
import { PageHeader } from '@/components/page-header'
import { BulkPricesModal } from '@/components/plans/bulk-prices-modal'
import { PlanForm } from '@/components/plans/plan-form'
import { priceWords } from '@/components/plans/price-words'
import { EditorModal, useEditor } from '@/components/row-editor'
import { ActionsHead, EditMenu, OrderCell, OrderHead, RemoveConfirm } from '@/components/sortable-list'
import { Switch } from '@/components/switch'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { api } from '@/lib/api'
import type { ActivationRequest, PlanBilling, PlanRow } from '@/lib/api-types'
import { formatForeign, TOMAN } from '@/lib/currencies'
import { formatDevices, formatDuration, formatGb, formatMoney, formatNumber, formatPricePerGb } from '@/lib/format'
import { packageTerms } from '@/lib/packages'
import { PLAN_KINDS, USAGE_SHORT } from '@/lib/plans'
import { plansQuery } from '@/lib/queries'
import { PLAN_BADGE } from '@/lib/statuses'
import { useRows } from '@/lib/use-rows'
import { cn } from '@/lib/utils'

/**
 * «پلن‌ها»: the catalogue in the order customers see it, each with the badge its card wears, a plan sold only in renewals
 * or only in purchases marked so, a «پرداخت به ازای مصرف» plan marked «مصرفی» with its price per GB and creation fee, a
 * plan the bot does not show flagged with why, and the bulk price change; a plan priced in another currency shows its
 * price as written and the Toman it comes to. `addServers` is where servers are added and `ratesPage` where the rates
 * are made (the owner's); an agent's panel has neither.
 */
export function PlansPage({ addServers, ratesPage }: { addServers?: string; ratesPage?: string }) {
  const editor = useEditor<PlanRow>()
  // The kind picked on a new plan's form, for the dialog's description.
  const [kind, setKind] = useState<PlanBilling>('term')
  const [removing, setRemoving] = useState<PlanRow | null>(null)
  const [repricing, setRepricing] = useState(false)
  const list = useRows({
    query: plansQuery,
    list: 'plans',
    reorder: (ids) => api.post('/plans/reorder', { ids }),
    remove: (plan) => api.delete(`/plans/${plan.id}`),
    patch: (plan, changes: ActivationRequest) => api.patch(`/plans/${plan.id}`, changes).then((answer) => answer.plan),
  })
  const plans = list.rows

  // The copy is made switched off, and opens in its form at once. The server puts it right after its plan, so the list
  // is read again for its place.
  const duplicate = useMutation({
    mutationFn: (plan: PlanRow) => api.post(`/plans/${plan.id}/duplicate`),
    meta: { invalidates: [plansQuery.queryKey] },
    onSuccess: ({ plan }) => {
      toast.success('کپی پلن ساخته شد (غیرفعال)')
      list.upsert(plan)
      editor.edit(plan)
    },
  })

  const add = (variant: 'default' | 'secondary') => (
    <Button variant={variant} icon={Plus} onClick={editor.create}>
      افزودن پلن
    </Button>
  )

  return (
    <Page>
      {/* A count only of a list read: a failed read knows no number. */}
      <PageHeader
        title="پلن‌ها"
        count={list.isPending || list.error ? undefined : plans.length}
        description="بسته‌هایی که مشتری در ربات می‌خرد؛ ترتیب همین لیست، ترتیب نمایش است."
        actions={
          <>
            {plans.length > 0 && (
              <Button variant="secondary" icon={BadgePercent} onClick={() => setRepricing(true)}>
                تغییر گروهی قیمت
              </Button>
            )}
            {add('default')}
          </>
        }
      />

      <ListView
        list={list}
        noun="پلن‌ها"
        empty={<EmptyState framed icon={Package} title="هنوز پلنی تعریف نشده است" description="اولین بسته را بسازید: حجم، مدت، تعداد کاربر و قیمت." action={add('secondary')} />}
      >
        <Table>
          <TableHeader>
            <TableRow>
              <OrderHead />
              <TableHead>پلن</TableHead>
              <TableHead className="hidden xl:table-cell">دسته</TableHead>
              <TableHead className="hidden md:table-cell">حجم</TableHead>
              <TableHead className="hidden md:table-cell">مدت</TableHead>
              <TableHead className="hidden xl:table-cell">کاربر</TableHead>
              <TableHead>قیمت</TableHead>
              {/* With the widest screens: a tablet has a phone's room and a half. */}
              <TableHead className="hidden xl:table-cell">سرورها</TableHead>
              <TableHead className="hidden xl:table-cell">اشتراک</TableHead>
              <TableHead className="hidden md:table-cell">فعال</TableHead>
              <ActionsHead />
            </TableRow>
          </TableHeader>
          <TableBody>
            {plans.map((plan, index) => (
              <TableRow key={plan.id} className={cn(!plan.is_active && 'text-muted-foreground')}>
                <OrderCell list={list} index={index} label={plan.name} />
                <TableCell>
                  {/* The title column takes what the others leave: its lines (a long category's name) wrap. */}
                  <div className="grid whitespace-normal">
                    <span className="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                      <RowTitleButton onClick={() => editor.edit(plan)}>{plan.name}</RowTitleButton>
                      {/* The label its card wears in the mini app and on the website. */}
                      {plan.badge && <Badge variant="info">{PLAN_BADGE[plan.badge]}</Badge>}
                      {plan.billing === 'usage' && (
                        <Badge variant="outline" title={PLAN_KINDS.usage}>
                          {USAGE_SHORT}
                        </Badge>
                      )}
                      <SoldIn plan={plan} />
                    </span>
                    {plan.description && <span className="line-clamp-1 max-w-64 text-footnote text-muted-foreground">{plan.description}</span>}
                    <span className="text-footnote text-muted-foreground md:hidden">
                      {plan.billing === 'usage' ? PLAN_KINDS.usage : `${formatGb(plan.traffic_gb)} · ${formatDuration(plan.duration_hours)}`}
                    </span>
                    {/* Where their columns are not drawn, the category and what keeps the plan from a customer come here. */}
                    {plan.category && (
                      <span className="text-footnote text-muted-foreground xl:hidden">{plan.category.is_active ? plan.category.name : <InactiveCategory name={plan.category.name} />}</span>
                    )}
                    {/* Kept from sale by the main shop's owner (an agent's plan): no switch here shows it again. */}
                    {plan.hidden_by_owner ? (
                      <span className="mt-1 flex">
                        <InfoBadge variant="danger" info={plan.unsellable_reason ?? 'پشتیبانی فروشگاه اصلی این پلن را پنهان کرده است.'}>
                          پنهان‌شده توسط پشتیبانی
                        </InfoBadge>
                      </span>
                    ) : (
                      plan.unsellable_reason && (
                        <span className="mt-1 flex">
                          <InfoBadge variant="warning" info={plan.unsellable_reason}>
                            در ربات دیده نمی‌شود
                          </InfoBadge>
                        </span>
                      )
                    )}
                    <Placement plan={plan} problems className="mt-1 xl:hidden" />
                  </div>
                  <PhoneFacts>
                    <span className="inline-flex items-center gap-1.5">
                      <Sellable plan={plan} onChange={(is_active) => list.patch.mutate({ row: plan, changes: { is_active } })} />
                      فعال
                    </span>
                  </PhoneFacts>
                </TableCell>
                <TableCell className="hidden whitespace-normal xl:table-cell">
                  {/* A long category's name wraps inside its badge rather than widen the list. */}
                  {plan.category ? (
                    plan.category.is_active ? (
                      <Badge variant="outline" className="h-auto min-h-5 max-w-48 py-0.5 whitespace-normal">
                        {plan.category.name}
                      </Badge>
                    ) : (
                      <InactiveCategory name={plan.category.name} />
                    )
                  ) : (
                    <Dash />
                  )}
                </TableCell>
                <TableCell className="hidden tabular md:table-cell">{plan.billing === 'usage' ? BY_USAGE : formatGb(plan.traffic_gb)}</TableCell>
                <TableCell className="hidden tabular md:table-cell">{formatDuration(plan.duration_hours)}</TableCell>
                <TableCell className="hidden tabular xl:table-cell">{formatDevices(plan.ip_limit)}</TableCell>
                <TableCell className="tabular max-md:whitespace-normal">
                  <PlanPrice plan={plan} />
                </TableCell>
                <TableCell className="hidden xl:table-cell">
                  <Placement plan={plan} />
                </TableCell>
                <TableCell className="hidden tabular xl:table-cell">
                  <div className="grid">
                    <span className="text-foreground">{formatNumber(plan.counts.active_subscriptions)} فعال</span>
                    <span className="text-footnote text-muted-foreground">{formatNumber(plan.counts.sales)} فروش</span>
                  </div>
                </TableCell>
                <TableCell className="hidden md:table-cell">
                  <Sellable plan={plan} onChange={(is_active) => list.patch.mutate({ row: plan, changes: { is_active } })} />
                </TableCell>
                <TableCell>
                  <EditMenu label={plan.name} onEdit={() => editor.edit(plan)} onRemove={() => setRemoving(plan)}>
                    {/* One copy at a time: a second press while one is made would make two. */}
                    <DropdownMenuItem disabled={duplicate.isPending} onSelect={() => duplicate.mutate(plan)}>
                      <Copy aria-hidden />
                      ساخت کپی
                    </DropdownMenuItem>
                  </EditMenu>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </ListView>

      <EditorModal
        editor={editor}
        rows={plans}
        size="lg"
        tall
        title={(plan) => (plan ? `ویرایش «${plan.name}»` : 'افزودن پلن')}
        // A renewal is the plan as it is then: its price, term and traffic. A usage plan's price per GB is its services'
        // tariff as they are used: a change counts from then on.
        description={(plan) =>
          plan === null
            ? kind === 'usage'
              ? 'سرویسی که مشتری می‌خرد و هر گیگابایت مصرفش را از کیف پول می‌پردازد: قیمت هر گیگابایت، هزینه ساخت و تعداد کاربر.'
              : 'بسته‌ای که مشتری می‌خرد: حجم، مدت، تعداد کاربر و قیمت.'
            : plan.billing === 'usage'
              ? 'قیمت هر گیگابایت تازه از همان لحظه برای مصرف بعدی سرویس‌های فعلی این پلن هم حساب می‌شود؛ هزینه ساخت فقط روی خریدهای بعدی اثر دارد.'
              : 'تغییرات روی خریدهای بعدی و تمدیدها اثر می‌گذارد؛ اشتراک‌های فعلی تا تمدید بعدی با شرایط قبلی ادامه می‌دهند.'
        }
      >
        {(plan) => (
          <PlanForm
            plan={plan}
            addServers={addServers}
            ratesPage={ratesPage}
            onCancel={editor.close}
            onKind={setKind}
            onSaved={(saved) => {
              list.upsert(saved)
              editor.close()
            }}
          />
        )}
      </EditorModal>

      <BulkPricesModal
        open={repricing}
        plans={plans}
        invalidates={list.invalidates}
        onClose={() => setRepricing(false)}
        onSaved={(changed) => {
          for (const plan of changed) list.upsert(plan)
        }}
      />

      <RemoveConfirm
        row={removing}
        remove={list.remove}
        title="حذف پلن"
        description={(plan) => `«${plan.name}» حذف می‌شود. این کار برگشت‌پذیر نیست.`}
        details={() => 'هنوز سفارش یا اشتراکی با این پلن ثبت نشده است؛ سرورهایش فقط از پلن جدا می‌شوند.'}
        kept={inUse}
        removed="پلن حذف شد"
        onClose={() => setRemoving(null)}
      />
    </Page>
  )
}

/** A plan's «فعال» switch: its column's, or under its name on a phone. */
function Sellable({ plan, onChange }: { plan: PlanRow; onChange: (sellable: boolean) => void }) {
  return <Switch checked={plan.is_active} onCheckedChange={onChange} aria-label={`فعال بودن ${plan.name}`} />
}

/** A plan sold in one of purchases and renewals only: which (its form's «فروش در» says what each means). Nothing for one sold in both. */
function SoldIn({ plan }: { plan: PlanRow }) {
  if (!plan.for_purchase) return <Badge variant="outline">فقط تمدید</Badge>
  if (!plan.for_renewal) return <Badge variant="outline">فقط خرید</Badge>
  return null
}

/** A usage plan's traffic: none set — each GB its service uses is paid from the wallet. */
const BY_USAGE = 'به ازای مصرف'

/**
 * A plan's prices in its row. In Toman: the price, and the first-purchase and agent prices under it. In another
 * currency: each as written («5.25 USDT», Latin, set apart), and the Toman it comes to now — what customers pay. A usage
 * plan's price per GB leads («—» while it has none: not sold), its price (the creation fee) under it.
 */
function PlanPrice({ plan }: { plan: PlanRow }) {
  const written = plan.price_currency === TOMAN ? null : plan.base_prices
  const usage = plan.billing === 'usage'
  if (written === null) {
    return (
      <div className="grid">
        {/* On a phone a long price may put its «تومان» under it, beside the order's arrows. */}
        {usage && (
          <span className="font-medium md:whitespace-nowrap">
            {plan.gb_price === null ? (
              <>
                هر گیگابایت <Dash />
              </>
            ) : (
              formatPricePerGb(plan.gb_price)
            )}
          </span>
        )}
        {usage ? (
          <span className="text-footnote text-muted-foreground">هزینه ساخت: {priceWords(plan.price)}</span>
        ) : (
          <span className="font-medium md:whitespace-nowrap">{formatMoney(plan.price)}</span>
        )}
        {plan.first_purchase_price !== null && <span className="text-footnote text-muted-foreground">خرید اول: {priceWords(plan.first_purchase_price)}</span>}
        {plan.agent_price !== null && <span className="text-footnote text-muted-foreground">نماینده: {priceWords(plan.agent_price)}</span>}
      </div>
    )
  }

  const foreign = (amount: string, toman: string | null) =>
    /[1-9]/.test(amount) ? (
      <>
        <bdi dir="ltr">{formatForeign(amount, plan.price_currency)}</bdi>
        {toman !== null && ` (${formatMoney(toman)})`}
      </>
    ) : (
      'رایگان'
    )

  return (
    <div className="grid">
      {usage ? (
        <>
          <span className="font-medium md:whitespace-nowrap">هر گیگابایت {written.gb_price === null ? <Dash /> : <bdi dir="ltr">{formatForeign(written.gb_price, plan.price_currency)}</bdi>}</span>
          {plan.gb_price !== null && <span className="text-footnote text-muted-foreground md:whitespace-nowrap">{formatMoney(plan.gb_price)}</span>}
          <span className="text-footnote text-muted-foreground">هزینه ساخت: {foreign(written.price, plan.price)}</span>
        </>
      ) : (
        <>
          <span className="font-medium md:whitespace-nowrap">
            <bdi dir="ltr">{formatForeign(written.price, plan.price_currency)}</bdi>
          </span>
          <span className="text-footnote text-muted-foreground md:whitespace-nowrap">{formatMoney(plan.price)}</span>
        </>
      )}
      {written.first_purchase_price !== null && <span className="text-footnote text-muted-foreground">خرید اول: {foreign(written.first_purchase_price, plan.first_purchase_price)}</span>}
      {written.agent_price !== null && <span className="text-footnote text-muted-foreground">نماینده: {foreign(written.agent_price, plan.agent_price)}</span>}
    </div>
  )
}

/** Why a plan is not deleted — the server's rule: an order or a service points at it, and the history stays. Null when it may go. */
function inUse(plan: PlanRow): string | null {
  const { orders, subscriptions } = plan.counts
  if (orders === 0 && subscriptions === 0) return null

  const history = [orders > 0 && `${formatNumber(orders)} سفارش`, subscriptions > 0 && `${formatNumber(subscriptions)} اشتراک`].filter((part) => typeof part === 'string').join(' و ')
  return `با «${plan.name}» ${history} ثبت شده و برای حفظ تاریخچه حذف نمی‌شود؛ اگر نمی‌خواهید مشتری آن را بخرد، «فعال» را خاموش کنید.`
}

/** A category the plan is in but the bot does not show: the plan is sold under «سایر پلن‌ها» instead. */
function InactiveCategory({ name }: { name: string }) {
  return (
    <InfoBadge variant="warning" info="این دسته غیرفعال است؛ پلن در ربات زیر «سایر پلن‌ها» فروخته می‌شود.">
      {name}
    </InfoBadge>
  )
}

/**
 * The servers a plan is sold on; an entry that cannot sell now is amber with its reason. `problems` shows only those
 * (for narrow screens without the column).
 */
function Placement({ plan, problems = false, className }: { plan: PlanRow; problems?: boolean; className?: string }) {
  const entries = problems ? plan.servers.filter((entry) => entry.unsellable_reason !== null) : plan.servers

  if (entries.length === 0) return problems ? null : <Dash />

  return (
    <span className={cn('flex max-w-56 flex-wrap items-center gap-1', className)}>
      {entries.map((entry) =>
        entry.unsellable_reason ? (
          <InfoBadge key={entry.server.id} variant="warning" info={`${entry.unsellable_reason} تا درست نشود، مشتری این پلن را روی «${entry.server.name}» نمی‌بیند.`}>
            {entry.server.name}
          </InfoBadge>
        ) : (
          <InfoBadge
            key={entry.server.id}
            variant="outline"
            info={
              entry.sold_whole
                ? 'کل سرور: این پنل اینباند ندارد و هر سرویس همه پروتکل‌های روشن پنل را می‌گیرد.'
                : entry.sells_packages
                  ? `پکیج ${entry.inbounds.map((inbound) => (inbound.package ? `«${inbound.package.title}» (${packageTerms(inbound.package)})` : `«${inbound.remark ?? ''}»`)).join('، ')} از این سرور.`
                  : entry.all_inbounds
                    ? 'کل سرور: هر اینباندی که روی این سرور قابل فروش باشد.'
                    : `${formatNumber(entry.inbounds.length)} اینباند انتخاب‌شده از این سرور.`
            }
          >
            {entry.server.name}
          </InfoBadge>
        ),
      )}
    </span>
  )
}
