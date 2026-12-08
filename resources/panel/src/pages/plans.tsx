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
import { PLAN_BADGES } from '@/components/plans/plan-badge'
import { PlanForm } from '@/components/plans/plan-form'
import { EditorModal, useEditor } from '@/components/row-editor'
import { ActionsHead, EditMenu, OrderCell, OrderHead, RemoveConfirm } from '@/components/sortable-list'
import { Switch } from '@/components/switch'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { api } from '@/lib/api'
import type { ActivationRequest, PlanRow } from '@/lib/api-types'
import { formatDevices, formatDuration, formatGb, formatMoney, formatNumber } from '@/lib/format'
import { packageTerms } from '@/lib/packages'
import { plansQuery } from '@/lib/queries'
import { useRows } from '@/lib/use-rows'
import { cn } from '@/lib/utils'

/**
 * «پلن‌ها»: the catalogue in the order customers see it, each with the badge its card wears, a plan the bot does not show
 * flagged with why, and the bulk price change. `addServers` is where servers are added (the owner's); an agent's panel
 * adds none.
 */
export function PlansPage({ addServers }: { addServers?: string }) {
  const editor = useEditor<PlanRow>()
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
              <TableHead className="hidden md:table-cell">قابل خرید</TableHead>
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
                      {plan.badge && <Badge variant="info">{PLAN_BADGES[plan.badge]}</Badge>}
                    </span>
                    {plan.description && <span className="line-clamp-1 max-w-64 text-footnote text-muted-foreground">{plan.description}</span>}
                    <span className="text-footnote text-muted-foreground md:hidden">
                      {formatGb(plan.traffic_gb)} · {formatDuration(plan.duration_hours)}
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
                      قابل خرید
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
                <TableCell className="hidden tabular md:table-cell">{formatGb(plan.traffic_gb)}</TableCell>
                <TableCell className="hidden tabular md:table-cell">{formatDuration(plan.duration_hours)}</TableCell>
                <TableCell className="hidden tabular xl:table-cell">{formatDevices(plan.ip_limit)}</TableCell>
                <TableCell className="tabular max-md:whitespace-normal">
                  <div className="grid">
                    {/* On a phone a long price may put its «تومان» under it, beside the order's arrows. */}
                    <span className="font-medium md:whitespace-nowrap">{formatMoney(plan.price)}</span>
                    {plan.first_purchase_price !== null && <span className="text-footnote text-muted-foreground">خرید اول: {priceWords(plan.first_purchase_price)}</span>}
                    {plan.agent_price !== null && <span className="text-footnote text-muted-foreground">نماینده: {priceWords(plan.agent_price)}</span>}
                  </div>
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
        size="lg"
        tall
        title={(plan) => (plan ? `ویرایش «${plan.name}»` : 'افزودن پلن')}
        // A renewal is the plan as it is then: its price, term and traffic.
        description={(plan) =>
          plan ? 'تغییرات روی خریدهای بعدی و تمدیدها اثر می‌گذارد؛ اشتراک‌های فعلی تا تمدید بعدی با شرایط قبلی ادامه می‌دهند.' : 'بسته‌ای که مشتری می‌خرد: حجم، مدت، تعداد کاربر و قیمت.'
        }
      >
        {(plan) => (
          <PlanForm
            plan={plan}
            addServers={addServers}
            onCancel={editor.close}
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

/** A plan's «قابل خرید» switch: its column's, or under its name on a phone. */
function Sellable({ plan, onChange }: { plan: PlanRow; onChange: (sellable: boolean) => void }) {
  return <Switch checked={plan.is_active} onCheckedChange={onChange} aria-label={`قابل خرید بودن ${plan.name}`} />
}

/** What a plan costs some customers — a first purchase, an agent —, in words: its amount, or «رایگان» for a free one. */
function priceWords(price: string): string {
  return Number(price) === 0 ? 'رایگان' : formatMoney(price)
}

/** Why a plan is not deleted — the server's rule: an order or a service points at it, and the history stays. Null when it may go. */
function inUse(plan: PlanRow): string | null {
  const { orders, subscriptions } = plan.counts
  if (orders === 0 && subscriptions === 0) return null

  const history = [orders > 0 && `${formatNumber(orders)} سفارش`, subscriptions > 0 && `${formatNumber(subscriptions)} اشتراک`].filter((part) => typeof part === 'string').join(' و ')
  return `با «${plan.name}» ${history} ثبت شده و برای حفظ تاریخچه حذف نمی‌شود؛ اگر نمی‌خواهید مشتری آن را بخرد، «قابل خرید» را خاموش کنید.`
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
