import { useEffect, useRef, type ReactNode } from 'react'
import { ArrowLeftRight, Check, Circle, CircleSlash, LoaderCircle, TriangleAlert, X } from 'lucide-react'
import { Callout } from '@/components/callout'
import { Field } from '@/components/field'
import { Modal, useHoldOpen } from '@/components/modal'
import { ReadFailure, useReadFailure } from '@/components/page'
import { useServerChoices, type ServerChoices } from '@/components/subscriptions/server-choices'
import { SkipServerPrompt } from '@/components/subscriptions/skip-server-prompt'
import { useMoveBatch, type MoveBatch, type Outcome } from '@/components/subscriptions/use-move-batch'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { SubscriptionRow } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { formatNumber } from '@/lib/format'
import { NO_QUOTA_MOVE } from '@/lib/quota'

interface MoveDialogProps {
  /** The services to move — one from its details window, or the list's selection; null when closed. */
  subscriptions: SubscriptionRow[] | null
  /** Where the panel reads the servers to move to. */
  servers: ServerChoices
  onClose: () => void
  /** One service moved: its fresh row. */
  onMoved: (subscription: SubscriptionRow) => void
}

/** Why no service is moved onto a server that sells fixed packages (ServerSelector::NO_MOVE_TO_PACKAGES). */
const NO_MOVE_TO_PACKAGES = 'این سرور پکیجی است؛ سرویسی به آن منتقل نمی‌شود.'

/**
 * Moves services to another server, one request each so the admin sees each one go or fail. The batch itself lives in
 * useMoveBatch; the dialog cannot be closed while it runs.
 */
export function MoveDialog({ subscriptions, servers, onClose, onMoved }: MoveDialogProps) {
  const batch = useMoveBatch(subscriptions, onMoved)

  return (
    <Modal open={subscriptions !== null} onClose={onClose} title="انتقال به سرور دیگر">
      {subscriptions && <MoveBody subscriptions={subscriptions} batch={batch} servers={servers} onClose={onClose} />}
    </Modal>
  )
}

function MoveBody({ subscriptions, batch, servers: readServers, onClose }: { subscriptions: SubscriptionRow[]; batch: MoveBatch; servers: ServerChoices; onClose: () => void }) {
  // The dialog stays while the batch runs.
  useHoldOpen(batch.running)
  const servers = useServerChoices(readServers)
  const serversFailure = useReadFailure(servers)
  const { movable, queue, running, started, question } = batch
  // The way out takes the focus whenever the button pressed has gone: the start, once the batch runs; the prompt's, once
  // it is answered (while it asks, the prompt has it).
  const way = useRef<HTMLButtonElement>(null)
  const asking = question !== null
  useEffect(() => {
    if (running && !asking) way.current?.focus()
  }, [running, asking])
  // What stays, by why: no longer running, or — running — on a server that sells packages.
  const staying = subscriptions.filter((s) => !s.actions.move)
  const inactive = staying.filter((s) => s.status !== 'active').length
  const packaged = staying.length - inactive
  const already = movable.length - queue.length
  // Those with a traffic limit stay off a server whose panel holds none: it is no target when all of them have one.
  const limited = movable.filter((s) => s.traffic.limit > 0).length
  const onlyUnlimited = (servers.data ?? []).some((server) => server.noQuota && String(server.id) === batch.target)
  // A server every service is on already is no target — but one whose last move was cut short may be made anew there.
  const cutShort = movable.filter((s) => s.move_cut_short)
  const options = (servers.data ?? []).filter((server) => !movable.every((s) => s.server.id === server.id) || cutShort.some((s) => s.server.id === server.id))

  const summary = running
    ? `در حال انتقال… ${formatNumber(batch.moved + batch.failed)} از ${formatNumber(queue.length)}`
    : started
      ? [`${formatNumber(batch.moved)} منتقل شد`, batch.failed > 0 && `${formatNumber(batch.failed)} ناموفق`, batch.unknown && 'یکی نامعلوم', batch.cancelled && 'انتقال لغو شد']
          .filter(Boolean)
          .join(' · ')
      : ''

  return (
    <div className="grid gap-4">
      <div className="grid gap-1 text-body text-muted-foreground">
        <p>
          هر سرویس با زمان و حجم باقی‌مانده‌اش روی سرور مقصد ساخته و از سرور قبلی حذف می‌شود؛ لینک، کانفیگ‌ها و نام کاربری و رمزش عوض می‌شود و آنچه سرور مقصد تحویل می‌دهد (لینک اشتراک، کانفیگ‌ها یا
          نام کاربری و رمز) در تلگرام یا با ایمیل برای مشتری می‌رود. اگر سرور قبلی جواب ندهد، می‌پرسیم بدون حذف از آن ادامه دهیم یا انتقال لغو شود.
        </p>
        {inactive > 0 && <p>{formatNumber(inactive)} سرویس انتخاب‌شده فعال نیست و منتقل نمی‌شود.</p>}
        {packaged > 0 && <p>{formatNumber(packaged)} سرویس انتخاب‌شده روی سرور پکیجی است و منتقل نمی‌شود.</p>}
        {already > 0 && <p>{formatNumber(already)} سرویس از قبل روی این سرور است.</p>}
        {onlyUnlimited && limited > 0 && <p>پنل سرور مقصد حجم را محدود نمی‌کند؛ {formatNumber(limited)} سرویس حجم‌دار از این انتخاب به آن منتقل نمی‌شود.</p>}
      </div>

      {cutShort.length > 0 && !started && (
        <Callout tone="warning" icon={TriangleAlert}>
          انتقال قبلی {movable.length === 1 ? 'این سرویس' : `${formatNumber(cutShort.length)} سرویس`} نیمه‌کاره مانده است. اگر سرور مقصد آن انتقال دیگر جواب نمی‌دهد، می‌توانید همان سرور فعلی را هم
          انتخاب کنید تا سرویس همان‌جا دوباره ساخته شود. لینک مشتری عوض می‌شود و مصرفی که بعد از آخرین همگام‌سازی داشته حساب نمی‌شود.
        </Callout>
      )}

      <ReadFailure what="لیست سرورها" failure={serversFailure} />

      <Field id="move_target" label="سرور مقصد">
        {(control) => (
          <Select value={batch.target} onValueChange={batch.setTarget} disabled={running || started || movable.length === 0}>
            <SelectTrigger {...control} data-autofocus className="w-full">
              <SelectValue placeholder={servers.isPending ? 'در حال بارگذاری…' : 'یک سرور انتخاب کنید'} />
            </SelectTrigger>
            <SelectContent>
              {options.map((server) => {
                // A server that cannot take a service now shows the server's reason; one selling fixed packages takes none moved,
                // one whose panel holds no traffic limit none that has one.
                const refused = server.unsellable_reason ?? (server.packages ? NO_MOVE_TO_PACKAGES : server.noQuota && limited > 0 && limited === movable.length ? NO_QUOTA_MOVE : null)
                return (
                  <SelectItem
                    key={server.id}
                    value={String(server.id)}
                    disabled={refused !== null}
                    hint={refused ?? (server.active !== null ? `${formatNumber(server.active)} سرویس فعال` : undefined)}
                  >
                    {server.name}
                  </SelectItem>
                )
              })}
            </SelectContent>
          </Select>
        )}
      </Field>

      {queue.length > 0 && (
        <ul aria-label="سرویس‌ها" className="grid max-h-64 scrollbar-thin gap-px overflow-y-auto rounded-xl border border-border p-1.5 text-body">
          {queue.map((subscription) => (
            <OutcomeLine key={subscription.id} subscription={subscription} outcome={batch.outcomes[subscription.id]} />
          ))}
        </ul>
      )}

      {/* A client left on the previous server is written down and removed by itself once that server answers again. */}
      {question && (
        <SkipServerPrompt
          reason={question.reason}
          question={
            question.others > 0
              ? `این سرویس و ${formatNumber(question.others)} سرویس دیگر همین سرور بدون حذف از «${isolate(question.subscription.server.name)}» منتقل شوند؟ کلاینت‌های قبلی روی آن سرور می‌مانند تا سرور دوباره جواب بدهد، بعد خودکار حذف می‌شوند.`
              : String(question.subscription.server.id) === batch.target
                ? `سرویس روی همین سرور «${isolate(question.subscription.server.name)}» دوباره ساخته شود؟ کلاینت‌های قبلی، هر وقت پنلشان جواب بدهد، خودکار حذف می‌شوند.`
                : `بدون حذف از «${isolate(question.subscription.server.name)}» منتقل شود؟ کلاینت قبلی روی آن سرور می‌ماند تا سرور دوباره جواب بدهد، بعد خودکار حذف می‌شود.`
          }
          skipLabel="انتقال بدون حذف از سرور قبلی"
          cancelLabel="لغو انتقال"
          onSkip={() => batch.reply(true)}
          onCancel={() => batch.reply(false)}
        />
      )}

      {/* Why is on the service's own line; here, what it meant for the rest. */}
      {batch.stopped && (
        <Callout tone="danger" icon={CircleSlash}>
          انتقال بعد از خطای <bdi dir="ltr">{batch.stopped.subscription.name}</bdi> متوقف شد:{' '}
          {batch.stopped.by === 'leave'
            ? `سرور «${isolate(batch.stopped.subscription.server.name)}» جواب می‌دهد، پس بقیه سرویس‌هایش هم بدون حذف از آن منتقل نمی‌شوند. برای سرویس‌های باقی‌مانده، انتقال را دوباره شروع کنید.`
            : 'سرویس‌های بعدی هم به همین دلیل منتقل نمی‌شدند.'}
        </Callout>
      )}
      {batch.unknown && (
        <Callout tone="warning" icon={TriangleAlert} role="status">
          جوابی نرسید و معلوم نیست <bdi dir="ltr">{batch.unknown.name}</bdi> منتقل شد یا نه. انتقال همین‌جا متوقف شد و سرویس‌های بعدی همان‌جا که بودند ماندند. چند لحظه دیگر در لیست سرویس‌ها ببینید این
          سرویس روی کدام سرور است، بعد بقیه را منتقل کنید.
        </Callout>
      )}

      <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border pt-4">
        <span role="status" className="text-footnote text-muted-foreground">
          {summary}
        </span>
        <div className="flex gap-2">
          {/* One way out the whole time — «انصراف», then «توقف بعد از این سرویس» while the batch runs, «بستن» once it is
              over —: the same button, so the focus it has stays with it as the batch moves on (one taking another's
              place would leave the focus on the dialog). Out of sight while the prompt asks, which has its own. */}
          <Button ref={way} variant="ghost" size="sm" hidden={running && asking} onClick={running ? batch.stopAfterThis : onClose}>
            {running ? 'توقف بعد از این سرویس' : started ? 'بستن' : 'انصراف'}
          </Button>
          {/* Held, not disabled, until a server is picked (and from the press on): it keeps the focus it has. */}
          {!started && (
            <Button size="sm" icon={ArrowLeftRight} aria-disabled={batch.target === '' || queue.length === 0 || running} onClick={batch.start}>
              انتقال {formatNumber(queue.length)} سرویس
            </Button>
          )}
        </div>
      </div>
    </div>
  )
}

/** One service of the batch: its name, where it is, and how its move went. */
function OutcomeLine({ subscription, outcome }: { subscription: SubscriptionRow; outcome: Outcome | undefined }) {
  const { icon, status } = describe(outcome, subscription.server.name)

  return (
    <li className="grid gap-0.5 rounded-md px-2 py-1.5">
      <span className="flex items-center gap-2">
        {icon}
        <bdi dir="ltr">{subscription.name}</bdi>
        <span className="text-footnote text-muted-foreground">{status}</span>
      </span>
      {outcome?.state === 'failed' && <span className="ps-6 text-footnote text-danger">{outcome.message}</span>}
    </li>
  )
}

/** A line's icon and words, `from` being the server the service was on. */
function describe(outcome: Outcome | undefined, from: string): { icon: ReactNode; status: string } {
  if (outcome === undefined) {
    return { icon: <Circle className="size-4 text-faint" aria-hidden />, status: `روی ${isolate(from)}` }
  }
  switch (outcome.state) {
    case 'moving':
      return { icon: <LoaderCircle className="size-4 animate-spin text-muted-foreground" aria-hidden />, status: 'در حال انتقال…' }
    case 'asking':
      return { icon: <TriangleAlert className="size-4 text-warning" aria-hidden />, status: 'منتظر تصمیم شما' }
    case 'moved':
      return {
        icon: <Check className="size-4 text-success" aria-hidden />,
        status: outcome.left ? `منتقل شد به ${isolate(outcome.server)} · کلاینت قبلی روی ${isolate(from)} ماند` : `منتقل شد به ${isolate(outcome.server)}`,
      }
    case 'unknown':
      return { icon: <TriangleAlert className="size-4 text-warning" aria-hidden />, status: 'معلوم نیست منتقل شد یا نه' }
    case 'cancelled':
      return { icon: <CircleSlash className="size-4 text-muted-foreground" aria-hidden />, status: `لغو شد؛ روی ${isolate(from)} ماند` }
    case 'failed':
      return { icon: <X className="size-4 text-danger" aria-hidden />, status: `روی ${isolate(from)}` }
  }
}
