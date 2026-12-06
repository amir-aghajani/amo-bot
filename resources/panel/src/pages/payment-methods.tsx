import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Plus, TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { ErrorState } from '@/components/error-state'
import { Dash, ListView, RowTitleButton } from '@/components/list-view'
import { Page, PageSection, useReadFailure } from '@/components/page'
import { PageHeader } from '@/components/page-header'
import { accessLine, offButAllowed } from '@/components/payments/access-rules'
import { AddMethodModal } from '@/components/payments/add-method-modal'
import { DepositSettings } from '@/components/payments/deposits/deposit-settings-card'
import { gatewayIcon, hasNote, MethodNote } from '@/components/payments/gateways'
import { MethodForm } from '@/components/payments/gateways/method-form'
import { kindLabel } from '@/components/payments/kinds'
import { boundsLine, CardLines, MethodSummary } from '@/components/payments/method-summary'
import { EditorModal, useEditor } from '@/components/row-editor'
import { ActionsHead, EditMenu, OrderCell, OrderHead, RemoveConfirm } from '@/components/sortable-list'
import { Switch } from '@/components/switch'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { api } from '@/lib/api'
import type { PaymentMethodRow, PaymentMethodSwitchRequest } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import { paymentDriversQuery, paymentMethodsQuery } from '@/lib/queries'
import { useRows } from '@/lib/use-rows'
import { cn } from '@/lib/utils'

/** What the page's header says of it — the settings search's words for the page too (scripts/settings-index.mjs). */
const DESCRIPTION =
  'راه‌هایی که مشتری با آن‌ها پرداخت می‌کند؛ هر روش برای مبلغ‌های میان کمترین و بیشترین مبلغش پیشنهاد می‌شود، یک روش کارت به کارت چند کارت دارد، و ترتیب همین لیست ترتیب دکمه‌ها هنگام پرداخت است.'

/** Why the switch of a method whose driver is gone, switched off, takes no press (the server's refusal, PaymentMethods::NOT_INSTALLED). */
const STUCK_OFF = 'درایور این روش نصب نیست؛ دوباره روشن نمی‌شود.'

/**
 * «روش‌های پرداخت»: the ways to pay in checkout order — the built-in wallet plus the methods the admin adds —, then, in a
 * section of its own, the card payments a bank SMS approves («تایید خودکار واریز»).
 */
export function PaymentMethodsPage() {
  const [adding, setAdding] = useState(false)
  // A method is added through the driver picker; the editor only ever opens on one that exists.
  const editor = useEditor<PaymentMethodRow>()
  // A method just added whose gateway sends its webhook to another site's address: its view opens on that.
  const [webhookFirst, setWebhookFirst] = useState<number | null>(null)
  const edit = (method: PaymentMethodRow) => {
    setWebhookFirst(null)
    editor.edit(method)
  }
  const [removing, setRemoving] = useState<PaymentMethodRow | null>(null)
  const list = useRows({
    query: paymentMethodsQuery,
    list: 'methods',
    reorder: (ids) => api.post('/payment-methods/reorder', { ids }),
    remove: (method) => api.delete(`/payment-methods/${method.id}`),
    patch: (method, changes: PaymentMethodSwitchRequest) => api.patch(`/payment-methods/${method.id}`, changes).then((answer) => answer.method),
  })
  const methods = list.rows
  const drivers = useQuery({ ...paymentDriversQuery, enabled: editor.open })
  const driversFailure = useReadFailure(drivers)

  return (
    <Page width="default">
      <PageHeader
        title="روش‌های پرداخت"
        // Counted once the list was read — never a zero it does not know.
        count={list.isPending || list.error ? undefined : methods.length}
        description={DESCRIPTION}
        actions={
          <Button icon={Plus} onClick={() => setAdding(true)}>
            افزودن روش پرداخت
          </Button>
        }
      />

      {/* The wallet is always there, so the list is never empty; its note goes with the list. */}
      <div className="grid min-w-0 gap-3">
        <ListView list={list} noun="روش‌های پرداخت" skeletonRows={2}>
          <Table>
            <TableHeader>
              <TableRow>
                <OrderHead />
                <TableHead>روش</TableHead>
                <TableHead className="hidden md:table-cell">جزئیات</TableHead>
                <TableHead className="hidden lg:table-cell">نوع</TableHead>
                <TableHead className="hidden lg:table-cell">پرداخت‌ها</TableHead>
                <TableHead>فعال</TableHead>
                <ActionsHead />
              </TableRow>
            </TableHeader>
            <TableBody>
              {methods.map((method, index) => {
                const Icon = gatewayIcon(method.driver)
                // Two short lines rather than one long one, so the table never scrolls sideways. A method whose driver is no
                // longer installed cannot take payments, switched on or not, and says so here.
                const bounds = boundsLine(method)
                const manual = method.driver === 'manual' && 'cards' in method ? method : null
                // Who may pay with it: switched off, those its allow list still lets in; its age rule and lists' counts.
                const allowed = offButAllowed(method)
                const rules = accessLine(method)
                const summary =
                  method.kind === null ? (
                    <span className="grid gap-0.5 text-warning">
                      <span>به مشتری پیشنهاد نمی‌شود؛ درایورش نصب نیست.</span>
                      <span>{method.enabled ? 'فقط خاموش یا حذف می‌شود.' : 'دوباره روشن نمی‌شود.'}</span>
                    </span>
                  ) : (
                    (method.summary || manual || bounds || hasNote(method) || allowed || rules) && (
                      <span className="grid gap-0.5">
                        {allowed && <span className="text-info">{allowed}</span>}
                        {method.summary && <MethodSummary summary={method.summary} />}
                        {manual && <CardLines cards={manual.cards} toSupport={manual.to_support} />}
                        <MethodNote method={method} />
                        {bounds && <span className="text-muted-foreground">{bounds}</span>}
                        {rules && <span className="text-muted-foreground">{rules}</span>}
                      </span>
                    )
                  )
                // A method of a driver the API describes has a form — the wallet its label, bounds and switch —; a driver
                // gone nothing to read, and its switch only switches it off (the server refuses switching it on).
                const editable = method.kind !== null
                const stuckOff = method.kind === null && !method.enabled

                return (
                  <TableRow key={method.id} className={cn(!method.enabled && 'text-muted-foreground')}>
                    <OrderCell list={list} index={index} label={method.label} />
                    {/* On a phone the details under the name wrap: on one line they would push the switch and the menu out of sight. */}
                    <TableCell className="max-md:whitespace-normal">
                      <div className="flex items-center gap-3">
                        <span aria-hidden className={cn('flex size-8 shrink-0 items-center justify-center rounded-lg bg-fill-hover text-foreground', !method.enabled && 'text-faint')}>
                          {Icon ? <Icon className="size-4" /> : <span className="text-footnote font-semibold">{method.driver_label.slice(0, 2)}</span>}
                        </span>
                        <div className="grid">
                          {editable ? <RowTitleButton onClick={() => edit(method)}>{method.label}</RowTitleButton> : <span className="font-medium text-foreground">{method.label}</span>}
                          <span className="text-footnote text-muted-foreground">{method.driver_label}</span>
                          {summary && <span className="text-footnote md:hidden">{summary}</span>}
                        </div>
                      </div>
                    </TableCell>
                    <TableCell className="hidden text-footnote md:table-cell">{summary ?? <Dash />}</TableCell>
                    <TableCell className="hidden lg:table-cell">
                      <Badge variant="outline">{kindLabel(method.kind)}</Badge>
                    </TableCell>
                    <TableCell className="hidden tabular lg:table-cell">{formatNumber(method.counts.payments)}</TableCell>
                    <TableCell>
                      {/* Held, not disabled: it keeps the focus it has as it is switched off, and says why (the row's words too). */}
                      <Switch
                        checked={method.enabled}
                        held={stuckOff}
                        onCheckedChange={(enabled) => list.patch.mutate({ row: method, changes: { enabled } })}
                        aria-label={`فعال بودن ${method.label}`}
                        aria-describedby={stuckOff ? `method-${method.id}-stuck` : undefined}
                      />
                      {stuckOff && (
                        <span id={`method-${method.id}-stuck`} className="sr-only">
                          {STUCK_OFF}
                        </span>
                      )}
                    </TableCell>
                    <TableCell>
                      {/* The wallet is built in: never deleted — its name opens its form. A row whose driver is gone can still go. */}
                      {!method.builtin && <EditMenu label={method.label} onEdit={editable ? () => edit(method) : undefined} onRemove={() => setRemoving(method)} />}
                    </TableCell>
                  </TableRow>
                )
              })}
            </TableBody>
          </Table>
        </ListView>

        <p className="text-footnote text-muted-foreground">کیف پول همیشه هست و حذف نمی‌شود؛ فقط نامش، کمترین و بیشترین مبلغش و روشن و خاموش بودنش عوض می‌شود.</p>
      </div>

      {/* A part of its own under the list, headed as every page's second part is: the card payments a bank SMS approves. */}
      <PageSection title="واریز با پیامک بانک" description="پرداخت‌های کارت به کارتی که پیامک بانک، بی‌آنکه رسیدشان بررسی شود، تاییدشان می‌کند.">
        <DepositSettings />
      </PageSection>

      <AddMethodModal
        open={adding}
        onClose={() => setAdding(false)}
        onCreated={(method, webhookElsewhere) => {
          list.upsert(method)
          setAdding(false)
          // Rialit sends its webhook to another site's address, which the shop never replaces by itself: the new
          // method's view, where it is replaced, opens on it.
          if (webhookElsewhere) {
            setWebhookFirst(method.id)
            editor.edit(method)
          }
        }}
      />

      <EditorModal
        editor={editor}
        size="md"
        // A method that takes rules opens in two parts (its settings, «دسترسی»): as tall as the screen, whichever is shown.
        tall={editor.row !== null && !editor.row.builtin}
        title={(method) => (method ? `ویرایش «${method.label}»` : '')}
        // A payment keeps the card it was shown: a card paid to keeps its number, and is switched off rather than removed.
        description={(method) =>
          method?.driver === 'manual'
            ? 'هر پرداخت کارتی را که به آن نشان داده شده نگه می‌دارد. شماره کارتی که با آن پرداخت شده عوض نمی‌شود؛ اگر کارت عوض شده، کارت تازه‌ای اضافه و قبلی را خاموش کنید.'
            : 'کمترین و بیشترین مبلغ، مبلغ‌هایی است که این روش برای آن‌ها به مشتری پیشنهاد می‌شود.'
        }
      >
        {(method) => {
          const driver = method && drivers.data?.find((d) => d.key === method.driver)
          if (!method) return null
          if (driver) {
            return (
              <MethodForm
                driver={driver}
                method={method}
                webhookFirst={webhookFirst === method.id}
                onSaved={(saved, webhookElsewhere) => {
                  list.upsert(saved)
                  // Saved, but Rialit sends its webhook to another site's address this view had not shown: it stays open
                  // on that, where it is replaced.
                  if (webhookElsewhere) editor.edit(saved)
                  else editor.close()
                }}
                onCancel={editor.close}
              />
            )
          }
          // The drivers read and none of them this method's: nothing to draw a form from, never a skeleton for ever.
          if (drivers.data) {
            return (
              <Callout tone="warning" icon={TriangleAlert}>
                درایور این روش نصب نیست؛ فقط می‌شود آن را خاموش یا حذف کرد.
              </Callout>
            )
          }
          return driversFailure.error ? (
            <ErrorState what="درایورهای پرداخت" error={driversFailure.error} onRetry={() => void drivers.refetch()} retrying={driversFailure.retrying} />
          ) : (
            <Skeleton className="h-64 w-full" />
          )
        }}
      </EditorModal>

      <RemoveConfirm
        row={removing}
        remove={list.remove}
        title="حذف روش پرداخت"
        description={(method) => `«${method.label}» حذف می‌شود و دیگر به مشتری نشان داده نمی‌شود.`}
        details={() => 'هنوز پرداختی با این روش ثبت نشده است. اگر فقط می‌خواهید موقتا کنار برود، به جای حذف خاموشش کنید.'}
        kept={(method) =>
          method.counts.payments > 0
            ? `با «${method.label}» ${formatNumber(method.counts.payments)} پرداخت ثبت شده و برای حفظ تاریخچه حذف نمی‌شود؛ اگر نمی‌خواهید مشتری آن را ببیند، خاموشش کنید.`
            : null
        }
        removed="روش پرداخت حذف شد"
        onClose={() => setRemoving(null)}
      />
    </Page>
  )
}
