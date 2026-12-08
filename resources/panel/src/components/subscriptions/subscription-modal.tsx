import { useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ArrowLeftRight, Copy, Forward, Gift, Power, PowerOff, RefreshCw, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { DetailFooter, DetailModal, useSubjectGone } from '@/components/detail-modal'
import { Fact, FactList } from '@/components/fact-list'
import { OperationsSection, useOperations, type OperationAlternative, type OperationSpec } from '@/components/operations'
import { StatusBadge } from '@/components/status-badge'
import { ExtendForm } from '@/components/subscriptions/extend-form'
import { LeaveRefund, refundAmount, refundDefaults, RefundPart, type RefundDraft } from '@/components/subscriptions/refund-part'
import { BUILT, PLAN_AT_RENEWAL } from '@/components/subscriptions/service-plan'
import { ServiceExpiry, ServiceRemoval, UsageMeter } from '@/components/subscriptions/service-usage'
import { SkipServerPrompt } from '@/components/subscriptions/skip-server-prompt'
import { TransferForm } from '@/components/subscriptions/transfer-form'
import { TextLink } from '@/components/text-link'
import { Button } from '@/components/ui/button'
import { CustomerFacts, userLabel } from '@/components/user-identity'
import { api, ApiError } from '@/lib/api'
import type { ServiceCredentials, SubscriptionRefundQuoteResponse, SubscriptionRow } from '@/lib/api-types'
import { useMainShop } from '@/lib/auth'
import { copyText } from '@/lib/clipboard'
import { configProtocol, configsText, configTitle, DELIVERY_LABELS, handsConfigs, handsCredentials, handsLink, type Delivery } from '@/lib/config-links'
import { idLabel, isolate } from '@/lib/direction'
import { messageOf } from '@/lib/failure'
import { formatBytes, formatDate, formatDevices, formatDuration, formatMoney, formatNumber, timeAgo } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { SUBSCRIPTION_STATUS } from '@/lib/statuses'
import { cn } from '@/lib/utils'

type Action = keyof SubscriptionRow['actions']

/** What each operation is called, what it does, and whether it asks first. */
const OPERATIONS: Record<Action, OperationSpec> = {
  sync: { label: 'به‌روزرسانی از پنل', icon: RefreshCw, tone: 'neutral', done: 'از پنل به‌روز شد' },
  // Its strip is a form (ExtendForm): the days, the traffic, the note, whether the customer hears it.
  extend: { label: 'افزایش زمان و حجم', icon: Gift, tone: 'neutral', done: 'اضافه شد', form: true },
  enable: { label: 'فعال کردن دوباره', icon: Power, tone: 'primary', done: 'دوباره فعال شد' },
  disable: {
    label: 'غیرفعال کردن',
    icon: PowerOff,
    tone: 'danger',
    done: 'غیرفعال شد',
    confirm: 'کلاینت روی پنل خاموش می‌شود و تا فعال شدن دوباره وصل نمی‌شود. مشتری در تلگرام یا با ایمیل خبردار می‌شود.',
    note: { label: 'توضیح برای مشتری', placeholder: 'اختیاری؛ مثلا: استفاده خارج از قوانین' },
  },
  // Not run from here: it opens the move dialog, which picks the server and shows how the move went.
  move: { label: 'انتقال به سرور دیگر', icon: ArrowLeftRight, tone: 'neutral', done: 'منتقل شد' },
  // Its strip is a form (TransferForm): the new customer's Telegram id, and who it names, shown before anything is sent.
  transfer: {
    label: 'انتقال به مشتری دیگر',
    icon: Forward,
    tone: 'neutral',
    done: 'به مشتری دیگر منتقل شد',
    confirm:
      'سرویس با همین لینک، زمان و حجم به حساب مشتری دیگری می‌رود و «تمدید خودکار» آن خاموش می‌شود. هر دو مشتری در تلگرام یا با ایمیل خبردار می‌شوند. دستگاه‌های مشتری قبلی تا وقتی مشتری جدید «تغییر لینک» را نزند وصل می‌مانند.',
    form: true,
  },
  delete: {
    label: 'حذف سرویس',
    icon: Trash2,
    tone: 'danger',
    done: 'حذف شد',
    confirm:
      'کلاینت از پنل و سرویس از فروشگاه کامل حذف می‌شود و لینکش دیگر کار نمی‌کند؛ این کار برگشت ندارد. اگر سرویس فعال باشد یا مبلغی به کیف پول مشتری برگردد، مشتری در تلگرام یا با ایمیل خبردار می‌شود.',
    note: { label: 'توضیح برای مشتری', placeholder: 'اختیاری؛ با خبر حذف فرستاده می‌شود: برای سرویس هنوز فعال، یا وقتی مبلغی برمی‌گردد' },
  },
}

/**
 * The delete of a service gone from its panel («حذف‌شده», where it is all the server offers): no client left to remove
 * and no customer told — the service leaves the shop, said as it is —, unless money goes back to their wallet: then the
 * customer hears it, with the note (`withNote`, once its quote says money may go back).
 */
const DELETE_GONE: OperationSpec = {
  label: 'حذف سرویس',
  icon: Trash2,
  tone: 'danger',
  done: 'حذف شد',
  confirm: 'کلاینت این سرویس دیگر روی پنل نیست؛ سرویس از فروشگاه کامل حذف می‌شود و این کار برگشت ندارد. به مشتری چیزی گفته نمی‌شود، مگر مبلغی به کیف پولش برگردد.',
}

/** A gone service's delete that may give money back: the customer is told when it does, so the note is theirs to read. */
const GONE_NOTE = { label: 'توضیح برای مشتری', placeholder: 'اختیاری؛ فقط وقتی مبلغی به کیف پول مشتری برگردد، با خبرش فرستاده می‌شود' }

/** The operations of a service, worded for its state — a gone one's delete with a note when it may give money back. */
function operationsOf(subscription: SubscriptionRow, withNote: boolean): Record<Action, OperationSpec> {
  if (subscription.status !== 'deleted') return OPERATIONS
  return { ...OPERATIONS, delete: withNote ? { ...DELETE_GONE, note: GONE_NOTE } : DELETE_GONE }
}

/**
 * A service the customer added by its link, beside its delete: out of the shop alone, its client kept on the panel — a
 * wrong claim undone, for the customer it belongs to to send the link again (the owner's, in the main shop: the only
 * shop that takes links). A running one's customer is told, with the note, as by the delete.
 */
const KEEP_CLIENT: OperationAlternative = {
  label: 'حذف فقط از فروشگاه (کلاینت روی پنل می‌ماند)',
  hint: 'اگر این سرویس به دست مشتری اشتباهی رسیده، فقط از فروشگاه حذفش کنید: کلاینت روی پنل می‌ماند و صاحبش می‌تواند با فرستادن لینک دوباره اضافه‌اش کند. اگر سرویس فعال باشد، مشتری با توضیح شما از حذفش خبردار می‌شود.',
}

interface SubscriptionModalProps {
  subscription: SubscriptionRow | null
  /** The subscription was deleted meanwhile, elsewhere: nothing more can be done to it. */
  gone?: boolean
  onClose: () => void
  /** The subscription came back in a new state: into its list (what else it moved is read again — the operations' `invalidates`). */
  onChanged: (subscription: SubscriptionRow) => void
  /** The subscription was deleted: it is gone for good — out of its list. */
  onDeleted: (subscription: SubscriptionRow) => void
  /** The server says the row is out of date (someone got there first): reload it and the list. */
  onStale: () => void
  /** «انتقال به سرور دیگر»: hand the service to the move dialog. */
  onMove: (subscription: SubscriptionRow) => void
  /** A server's own page, in a panel that has one (the owner's): the service's server links there. */
  serverPage?: (id: number) => string
  /** The traffic the shop's bot may still sell, where the panel reads it (an agent's own): what extending a service takes its GB from. */
  traffic?: number
}

/** A service as the admin manages it: its link, configs and username and password, the facts, and every operation its state allows. */
export function SubscriptionModal({ subscription, gone, onClose, onChanged, onDeleted, onStale, onMove, serverPage, traffic }: SubscriptionModalProps) {
  return (
    <DetailModal subject={subscription} gone={gone} title={(subject) => <bdi dir="ltr">{subject.name}</bdi>} description={(subject) => `اشتراک ${idLabel(subject.id)}`} onClose={onClose}>
      {(subject) => (
        <SubscriptionBody subscription={subject} onClose={onClose} onChanged={onChanged} onDeleted={onDeleted} onStale={onStale} onMove={onMove} serverPage={serverPage} traffic={traffic} />
      )}
    </DetailModal>
  )
}

interface SubscriptionBodyProps {
  subscription: SubscriptionRow
  onClose: () => void
  onChanged: (subscription: SubscriptionRow) => void
  onDeleted: (subscription: SubscriptionRow) => void
  onStale: () => void
  onMove: (subscription: SubscriptionRow) => void
  serverPage?: (id: number) => string
  traffic?: number
}

/** Reads a service's operation changes besides the service: the servers' counts and room, the dashboard and the customer's page. */
const CHANGES = [queryKeys.serverChoices, queryKeys.dashboards, queryKeys.everyUser]

/** An extension, besides: in an agent's shop its GB come out of the bot's traffic, which the agent's panel shows (the account). */
const EXTENDED = [...CHANGES, queryKeys.account]

/** What a delete's toast adds of an amount given back: «؛ ۱۲۰٬۰۰۰ تومان به کیف پول مشتری برگشت». */
const credited = (amount: number | null) => (amount === null ? '' : `؛ ${formatMoney(amount)} به کیف پول مشتری برگشت`)

function SubscriptionBody({ subscription, onClose, onChanged, onDeleted, onStale, onMove, serverPage, traffic }: SubscriptionBodyProps) {
  const gone = useSubjectGone()
  // A client left on its panel is the owner's to remove: in an agent's shop, support's — the agent reaches no panel.
  const agentShop = !useMainShop()
  // A delete the panel did not take: what it said, while the admin decides whether to delete without it.
  const [panelDown, setPanelDown] = useState<string | null>(null)
  // A claimed service may leave the shop alone, its client kept for the customer it belongs to (KEEP_CLIENT).
  const keeps = subscription.claimed_at !== null && !agentShop
  // A gone service's delete takes a note once its quote says money may go back (set from the quote below, during render),
  // kept till the strip closes: its field, focused as it comes, comes once — never as the amount is typed or read again.
  const [goneNote, setGoneNote] = useState(false)
  const specs = operationsOf(subscription, goneNote)
  // «بازگشت وجه» on the delete: the admin's draft — null until they change something, the quote's suggestion standing
  // till then (a quote read again never takes an amount typed) —, the delete's refusal of it, and what the last delete
  // sent (its toast says it). A delete that leaves the client on the panel — the client kept (KEEP_CLIENT), the delete
  // without the panel — gives it back only once the admin turns that on (`leaveRefund`, off each time it is asked): the
  // client keeps working there, so the customer would have the money and the service both.
  const [refund, setRefund] = useState<RefundDraft | null>(null)
  const [refundRefused, setRefundRefused] = useState<string | null>(null)
  const [leaveRefund, setLeaveRefund] = useState(false)
  const sentRefund = useRef<number | null>(null)

  const ops = useOperations({
    specs,
    allowed: subscription.actions,
    // The fresh row — or null after a delete, which leaves no row behind (204); `force` deletes without the panel.
    perform: async ({ action, note, force }) => {
      if (action !== 'delete') return (await api.post(`/subscriptions/${subscription.id}/${action}`, note === undefined ? undefined : { note })).subscription
      const given = force && !leaveRefund ? null : refundToSend()
      sentRefund.current = given?.amount ?? null
      // The fingerprint of the quote the amount came from: a quote that counts other orders meanwhile is refused (422).
      await api.post(`/subscriptions/${subscription.id}/delete`, {
        note,
        leave_panel: force,
        ...(given === null ? {} : { refund_amount: String(given.amount), refund_fingerprint: given.fingerprint }),
      })
      return null
    },
    invalidates: CHANGES,
    onDone: (fresh, { action, force }) => {
      setPanelDown(null)
      ops.close()
      if (fresh === null) {
        onDeleted(subscription)
        const back = credited(sentRefund.current)
        // Forced with no failed delete before it: the admin chose to keep a claimed service's client (KEEP_CLIENT).
        if (force && panelDown === null)
          toast.success(`سرویس ${isolate(subscription.name)} فقط از فروشگاه حذف شد؛ کلاینتش روی سرور «${isolate(subscription.server.name)}» ماند تا صاحبش با لینکش اضافه‌اش کند${back}`)
        else if (force)
          toast.warning(
            `سرویس ${isolate(subscription.name)} حذف شد؛ کلاینتش روی سرور «${isolate(subscription.server.name)}» ماند و ${agentShop ? 'حذفش از سرور با پشتیبانی است' : 'باید خودتان حذفش کنید'}${back}`,
          )
        else toast.success(`سرویس ${isolate(subscription.name)} ${OPERATIONS.delete.done}${back}`)
        onClose()
        return
      }
      onChanged(fresh)
      if (action === 'sync' && fresh.status === 'deleted') toast.warning(`کلاینت ${isolate(fresh.name)} روی پنل پیدا نشد؛ اشتراک حذف‌شده علامت خورد`)
      else toast.success(`سرویس ${isolate(fresh.name)} ${OPERATIONS[action].done}`)
    },
    onStale,
    // A delete whose panel did not answer turns into the question whether to delete without it; deleting without it
    // refused (an agent's shop while that panel answers) or failed goes back to the delete's strip, which says why.
    onFailure: (error, { action, force }) => {
      if (action !== 'delete') return false
      // The amount refused (what was paid moved since the quote): said at once, the quote read again, back on the strip —
      // and said above the amount while what it holds may still not go (cleared once the quote read again makes it sendable).
      if (error instanceof ApiError && error.field('refund_amount') !== undefined) {
        const why = messageOf(error, 'refund_amount')
        setPanelDown(null)
        setRefundRefused(why)
        toast.warning(why)
        void quote.refetch()
        return true
      }
      if (force) {
        setPanelDown(null)
        return false
      }
      const panel = error instanceof ApiError ? error.field('panel') : undefined
      if (panel === undefined) return false
      setPanelDown(panel)
      setLeaveRefund(false)
      return true
    },
    // A move picks its server in its own dialog.
    intercept: (action) => {
      if (action !== 'move') return false
      onMove(subscription)
      return true
    },
    // The question waits on the admin however the row changes meanwhile.
    holding: panelDown !== null,
  })

  // The quote is read as the delete opens — each opening anew, its draft forgotten —, and kept while its question waits.
  const deleting = ops.pending === 'delete'
  const quote = useQuery({
    queryKey: queryKeys.refundQuote(subscription.id),
    queryFn: () => api.get<SubscriptionRefundQuoteResponse>(`/subscriptions/${subscription.id}/refund-quote`),
    enabled: deleting,
    staleTime: 0,
  })
  const [wasDeleting, setWasDeleting] = useState(deleting)
  if (wasDeleting !== deleting) {
    setWasDeleting(deleting)
    if (deleting) {
      setRefund(null)
      setRefundRefused(null)
      setLeaveRefund(false)
    }
  }
  // Only a quote read just now counts — never one kept from before while it is read again, nor one whose next read failed —:
  // what the strip shows is what the delete sends.
  const reading = quote.isFetching || (quote.isPending && !quote.isError)
  const quoted = quote.isSuccess && !reading ? quote.data.quote : undefined
  const draft = refund ?? (quoted === undefined ? null : refundDefaults(quoted))
  const amount = refundAmount(quoted, draft)
  const refundable = quoted !== undefined && Number(quoted.paid) > 0 && quoted.reason !== 'ended'
  if (subscription.status === 'deleted' && deleting && refundable && !goneNote) setGoneNote(true)
  if (!deleting && goneNote) setGoneNote(false)
  /**
   * What the delete gives back now, with the same quote's fingerprint (`refund_fingerprint`): nothing while the quote is
   * unread, could not be read, or the amount is none.
   */
  function refundToSend(): { amount: number; fingerprint: string } | null {
    return amount === false || amount === null || quoted === undefined ? null : { amount, fingerprint: quoted.fingerprint }
  }
  const giving = refundToSend()?.amount ?? null
  const dead = gone || subscription.status === 'deleted'
  // What a link or configs not read yet may point at: «به‌روزرسانی از پنل», where this service offers it.
  const syncable = subscription.actions.sync && !gone

  return (
    <div className="grid gap-5">
      {(subscription.link !== null || handsLink(subscription.delivery)) && <LinkBox link={subscription.link} dead={dead} delivery={subscription.delivery} syncable={syncable} />}
      {handsConfigs(subscription.delivery) && <ConfigsBox configs={subscription.configs} dead={dead} syncable={syncable} />}
      {(subscription.credentials !== null || handsCredentials(subscription.delivery)) && (
        <CredentialsBox credentials={subscription.credentials} dead={dead} delivery={subscription.delivery} syncable={syncable} />
      )}
      <Facts subscription={subscription} serverPage={serverPage} />
      <OperationsSection
        ops={ops}
        specs={specs}
        subject="این سرویس"
        // Keeping the client sends the amount only once its own switch is on: an amount it may not send holds it then alone.
        alternative={(action) => (action === 'delete' && keeps ? { ...KEEP_CLIENT, held: reading || (leaveRefund && amount === false) } : null)}
        extra={(action) =>
          action === 'delete' && (
            <RefundPart
              service={subscription}
              quote={quote}
              quoted={quoted}
              draft={draft}
              refused={amount === false ? refundRefused : null}
              onChange={(next) => {
                setRefund(next)
                setRefundRefused(null)
              }}
              kept={keeps ? { on: leaveRefund, onChange: setLeaveRefund } : undefined}
            />
          )
        }
        // The delete waits for its quote — never a refund sent unseen, nor one left out unseen —, and for an amount it may send.
        held={(action) => action === 'delete' && (reading || amount === false)}
        form={(action) =>
          action === 'transfer' ? (
            <TransferForm
              subscription={subscription}
              invalidates={CHANGES}
              onCancel={ops.close}
              onTransferred={(fresh) => {
                ops.close()
                onChanged(fresh)
                toast.success(`سرویس ${isolate(fresh.name)} به ${userLabel(fresh.user)} منتقل شد`)
              }}
              onStale={onStale}
            />
          ) : (
            <ExtendForm
              subscription={subscription}
              traffic={traffic}
              invalidates={EXTENDED}
              onCancel={ops.close}
              onExtended={(fresh, gift) => {
                ops.close()
                onChanged(fresh)
                toast.success(`${gift} به سرویس ${isolate(fresh.name)} ${OPERATIONS.extend.done}`)
              }}
              onStale={onStale}
            />
          )
        }
        override={
          panelDown && (
            <SkipServerPrompt
              reason={panelDown}
              question={`سرویس بدون حذف از سرور، فقط در فروشگاه حذف شود؟ کلاینتش روی «${isolate(subscription.server.name)}» می‌ماند و اگر سرور دوباره در دسترس باشد، تا ${agentShop ? 'پشتیبانی حذفش نکند' : 'خودتان حذفش نکنید'} کار می‌کند.`}
              skipLabel="حذف فقط از فروشگاه"
              cancelLabel="لغو حذف"
              destructive
              busy={ops.running !== null}
              onSkip={() => ops.run({ action: 'delete', note: ops.note, force: true })}
              onCancel={() => {
                setPanelDown(null)
                ops.close()
              }}
            >
              {giving !== null && <LeaveRefund amount={giving} on={leaveRefund} onChange={setLeaveRefund} />}
            </SkipServerPrompt>
          )
        }
      />
      <DetailFooter user={subscription.user} busy={ops.running !== null} onClose={onClose} />
    </div>
  )
}

/** Said under what a service keeps but its server does not hand its customers: what the server's «تحویل سرویس» is. */
const notHanded = (what: string, delivery: Delivery) => `مشتری ${what} را نمی‌گیرد: «تحویل سرویس» سرورش «${DELIVERY_LABELS[delivery]}» است.`

/**
 * The customer's subscription link: a click selects it, the button copies it. A dead link (client or service gone) is
 * still shown — a customer may paste it to support — but marked dead and not copyable. One the server does not hand its
 * customers (its `delivery` hands configs or a username and password alone) is said to be the panel's alone. None kept
 * while the server hands it (its panel gave none — a server that delivered configs alone until now) is said to be so,
 * pointing at «به‌روزرسانی از پنل», which reads it, where the service offers it (`syncable`).
 */
function LinkBox({ link, dead, delivery, syncable }: { link: string | null; dead: boolean; delivery: Delivery; syncable: boolean }) {
  const handed = handsLink(delivery)
  if (link === null) {
    return (
      <div className="grid gap-1.5">
        <span className="text-footnote text-muted-foreground">لینک اشتراک</span>
        <div className="rounded-lg border border-dashed border-border p-3 text-footnote text-muted-foreground">
          {dead ? 'پنل لینک اشتراکی برای این سرویس نداده بود.' : `پنل هنوز لینک اشتراکی برای این کلاینت نداده است${syncable ? '؛ «به‌روزرسانی از پنل» را بزنید.' : '.'}`}
        </div>
      </div>
    )
  }

  return (
    <div className="grid gap-1.5">
      <span className="text-footnote text-muted-foreground">لینک اشتراک</span>
      <div className="flex items-center gap-2 rounded-lg border border-border bg-fill p-2 ps-3">
        <span dir="ltr" className={cn('min-w-0 flex-1 text-footnote break-all select-all', dead && 'text-muted-foreground')}>
          {link}
        </span>
        {!dead && (
          <Button size="sm" variant="secondary" icon={Copy} onClick={() => void copyText(link, 'لینک اشتراک کپی شد')}>
            کپی
          </Button>
        )}
      </div>
      {dead ? (
        <span className="text-footnote text-muted-foreground">این لینک دیگر کار نمی‌کند.</span>
      ) : (
        !handed && <span className="text-footnote text-muted-foreground">{notHanded('این لینک', delivery)}</span>
      )}
    </div>
  )
}

/**
 * The client's configs, for a server that hands them to its customers: each under its name and protocol, a click selects
 * it, its button copies it; all of them at once beside the title (a line each, as an app imports them). Configs never
 * read — or not now — are said to be so, pointing at «به‌روزرسانی از پنل», which reads them, where the service offers it
 * (`syncable`); a gone service's are marked dead, and one gone before they were read says so.
 */
function ConfigsBox({ configs, dead, syncable }: { configs: string[] | null; dead: boolean; syncable: boolean }) {
  return (
    <div className="grid gap-1.5">
      <div className="flex min-h-7 items-center justify-between gap-2">
        <span className="text-footnote text-muted-foreground">کانفیگ‌ها{configs !== null && configs.length > 0 && ` (${formatNumber(configs.length)})`}</span>
        {!dead && configs !== null && configs.length > 1 && (
          <Button size="sm" variant="ghost" icon={Copy} onClick={() => void copyText(configsText(configs), 'همه کانفیگ‌ها کپی شد')}>
            کپی همه
          </Button>
        )}
      </div>
      {configs === null || configs.length === 0 ? (
        <div className="rounded-lg border border-dashed border-border p-3 text-footnote text-muted-foreground">
          {configs !== null
            ? 'پنل برای این کلاینت کانفیگی نداد.'
            : dead
              ? 'کانفیگ‌های این سرویس از پنل خوانده نشده بود.'
              : `کانفیگ‌ها هنوز از پنل خوانده نشده یا الان در دسترس نیست${syncable ? '؛ «به‌روزرسانی از پنل» را بزنید.' : '.'}`}
        </div>
      ) : (
        <ul className="grid max-h-80 gap-1.5 overflow-y-auto">
          {configs.map((config, index) => (
            <li key={`${index}:${config}`} className="flex items-center gap-2 rounded-lg border border-border bg-fill p-2 ps-3">
              <span className="grid min-w-0 flex-1 gap-0.5">
                <span className="flex min-w-0 items-center gap-1.5 text-caption text-muted-foreground">
                  <bdi className="truncate">{configTitle(config, index)}</bdi>
                  {configProtocol(config) !== '' && (
                    <span dir="ltr" className="shrink-0">
                      · {configProtocol(config)}
                    </span>
                  )}
                </span>
                <span dir="ltr" className={cn('line-clamp-2 text-footnote break-all select-all', dead && 'text-muted-foreground')}>
                  {config}
                </span>
              </span>
              {!dead && (
                <Button size="sm" variant="secondary" icon={Copy} aria-label={`کپی ${configTitle(config, index)}`} onClick={() => void copyText(config, 'کانفیگ کپی شد')}>
                  کپی
                </Button>
              )}
            </li>
          ))}
        </ul>
      )}
      {dead && configs !== null && configs.length > 0 && <span className="text-footnote text-muted-foreground">این کانفیگ‌ها دیگر کار نمی‌کنند.</span>}
    </div>
  )
}

/**
 * The username and password the customer signs in with, as the panel last gave them — or as the shop made them —, each
 * selected by a click and copied by its button; a part the panel never gave is a dash. Kept for a server whose delivery
 * no longer hands them over, they are said to be the panel's alone; a gone service's are marked dead, not copyable. None
 * read while the server hands them is said to be so, pointing at «به‌روزرسانی از پنل» where the service offers it.
 */
function CredentialsBox({ credentials, dead, delivery, syncable }: { credentials: ServiceCredentials | null; dead: boolean; delivery: Delivery; syncable: boolean }) {
  if (credentials === null) {
    return (
      <div className="grid gap-1.5">
        <span className="text-footnote text-muted-foreground">نام کاربری و رمز</span>
        <div className="rounded-lg border border-dashed border-border p-3 text-footnote text-muted-foreground">
          {dead ? 'نام کاربری و رمز این سرویس از پنل خوانده نشده بود.' : `نام کاربری و رمز هنوز از پنل خوانده نشده است${syncable ? '؛ «به‌روزرسانی از پنل» را بزنید.' : '.'}`}
        </div>
      </div>
    )
  }

  return (
    <div className="grid gap-1.5">
      <span className="text-footnote text-muted-foreground">نام کاربری و رمز</span>
      <ul className="grid gap-1.5">
        <CredentialRow label="نام کاربری" value={credentials.username} dead={dead} done="نام کاربری کپی شد" />
        <CredentialRow label="رمز" value={credentials.password} dead={dead} done="رمز کپی شد" />
      </ul>
      {dead ? (
        <span className="text-footnote text-muted-foreground">این نام کاربری و رمز دیگر کار نمی‌کنند.</span>
      ) : (
        !handsCredentials(delivery) && <span className="text-footnote text-muted-foreground">{notHanded('نام کاربری و رمز', delivery)}</span>
      )}
    </div>
  )
}

/** One part of a username and password: its name over it, a click selects it, its button copies it; a dash when none. */
function CredentialRow({ label, value, dead, done }: { label: string; value: string | null; dead: boolean; done: string }) {
  return (
    <li className="flex items-center gap-2 rounded-lg border border-border bg-fill p-2 ps-3">
      <span className="grid min-w-0 flex-1 gap-0.5">
        <span className="text-caption text-muted-foreground">{label}</span>
        {value === null ? (
          <span className="text-footnote text-faint">—</span>
        ) : (
          <span dir="ltr" className={cn('text-footnote break-all select-all', dead && 'text-muted-foreground')}>
            {value}
          </span>
        )}
      </span>
      {!dead && value !== null && (
        <Button size="sm" variant="secondary" icon={Copy} aria-label={`کپی ${label}`} onClick={() => void copyText(value, done)}>
          کپی
        </Button>
      )}
    </li>
  )
}

/**
 * Everything known about the service, as of the panel's last answer — and when the shop removes it by itself, if it does
 * —, as every detail dialog's facts read: a value in the text's own ink, a moment something happened in the quieter one,
 * what a value says more on a smaller line of its own.
 */
function Facts({ subscription, serverPage }: { subscription: SubscriptionRow; serverPage?: (id: number) => string }) {
  return (
    <FactList>
      <Fact label="وضعیت">
        <StatusBadge status={SUBSCRIPTION_STATUS[subscription.status]} />
        {subscription.status === 'disabled' && subscription.disabled_at && <span className="ms-2 text-footnote text-muted-foreground">از {formatDate(subscription.disabled_at)}</span>}
      </Fact>
      <CustomerFacts user={subscription.user} />
      <Fact label="پلن">{subscription.is_test ? 'اکانت تست رایگان' : (subscription.plan?.name ?? <NoPlan claimed={subscription.claimed_at !== null} />)}</Fact>
      <Fact label="سرور">{serverPage ? <TextLink to={serverPage(subscription.server.id)}>{subscription.server.name}</TextLink> : subscription.server.name}</Fact>
      <Fact label="مصرف">
        <UsageMeter traffic={subscription.traffic} className="max-w-64" />
      </Fact>
      <Fact label="پایان">
        <ServiceExpiry subscription={subscription} />
      </Fact>
      {subscription.removes_at && (
        <Fact label="حذف خودکار">
          <ServiceRemoval at={subscription.removes_at} />
        </Fact>
      )}
      <Fact label="مدت">{formatDuration(subscription.duration_hours)}</Fact>
      {subscription.duration_hours > 0 && !subscription.is_test && <Fact label="تمدید خودکار">{subscription.auto_renew ? 'روشن' : 'خاموش'}</Fact>}
      {subscription.next_period && (
        <Fact label="دوره بعدی">
          از {formatDate(subscription.next_period.starts_at, { dateStyle: 'medium' })}، حداکثر {formatBytes(subscription.next_period.traffic)}
          <span className="block text-footnote text-muted-foreground">تمدید شده؛ حجم مصرف‌نشده دوره فعلی تا آن روز قابل استفاده است.</span>
        </Fact>
      )}
      <Fact label="کاربر هم‌زمان">
        {formatDevices(subscription.ip_limit)}
        {/* A renewal's limit queued behind the period in use: the devices it has (extra ones bought included) last until then. */}
        {subscription.next_devices && (
          <span className="block text-footnote text-muted-foreground">
            از {formatDate(subscription.next_devices.from, { dateStyle: 'medium' })}: {formatDevices(subscription.next_devices.devices)}
          </span>
        )}
      </Fact>
      {subscription.starts_at && (
        <Fact label="اولین اتصال">
          <span className="text-muted-foreground">{formatDate(subscription.starts_at)}</span>
        </Fact>
      )}
      {subscription.claimed_at === null ? (
        <Fact label="خرید">
          <span className="text-muted-foreground">{formatDate(subscription.created_at)}</span>
        </Fact>
      ) : (
        <Fact label="افزودن با لینک">
          <span className="text-muted-foreground">{formatDate(subscription.claimed_at)}</span>
        </Fact>
      )}
      <Fact label="آخرین پرسش از پنل">
        <span className="text-muted-foreground">{subscription.last_synced_at ? timeAgo(subscription.last_synced_at) : 'هنوز نه'}</span>
      </Fact>
    </FactList>
  )
}

/**
 * A service without a plan, as the bot's service card words it: one its customer built is «سرویس دلخواه»; one the
 * customer added by its link, not renewed yet, has the customer pick a plan sold on its server when renewing it.
 */
function NoPlan({ claimed }: { claimed: boolean }) {
  if (!claimed) return BUILT

  return (
    <>
      {PLAN_AT_RENEWAL}
      <span className="block text-footnote text-muted-foreground">مشتری هنگام تمدید یکی از پلن‌هایی را که روی سرور این سرویس فروخته می‌شوند انتخاب می‌کند.</span>
    </>
  )
}
