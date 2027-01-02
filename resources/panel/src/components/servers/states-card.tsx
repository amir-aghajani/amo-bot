import { useState } from 'react'
import { queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Info, Pencil, Play, ServerOff, Snowflake } from 'lucide-react'
import { toast } from 'sonner'
import { Callout } from '@/components/callout'
import { ConfirmModal } from '@/components/confirm-modal'
import { Field } from '@/components/field'
import { FormActions } from '@/components/form-footer'
import { LastFailure } from '@/components/grants/grant-card'
import { GrantOption } from '@/components/grants/grant-terms'
import { Modal } from '@/components/modal'
import { NoteInput } from '@/components/note-input'
import { ReadFailure, useReadFailure } from '@/components/page'
import { ProgressBar } from '@/components/progress-bar'
import { serverQuery } from '@/components/servers/queries'
import { SwitchRow } from '@/components/switch-row'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { api } from '@/lib/api'
import type { ServerClosedRequest, ServerDetailResponse, ServerFreeze, ServerFreezeResponse, ServerRow } from '@/lib/api-types'
import { formatDate, formatNumber } from '@/lib/format'
import { putSaved } from '@/lib/query-client'
import { queryKeys } from '@/lib/query-keys'
import { useForm } from '@/lib/use-form'
import { useJobRunner } from '@/lib/use-job-runner'

const freezeQuery = (serverId: number) => queryOptions({ queryKey: queryKeys.serverFreeze(serverId), queryFn: () => api.get<ServerFreezeResponse>(`/servers/${serverId}/freeze`) })

/** The page's server and its freeze as an answer has them, each put in its own read. */
function useAnswers(serverId: number) {
  const queryClient = useQueryClient()

  return {
    putServer: (server: ServerRow) => putSaved<ServerDetailResponse>(queryClient, serverQuery(serverId).queryKey, (current) => current && { ...current, server }),
    putFreeze: (freeze: ServerFreeze) => putSaved<ServerFreezeResponse>(queryClient, freezeQuery(serverId).queryKey, () => ({ freeze })),
  }
}

/**
 * «فروش و توقف سرویس‌ها» on a server's page, the owner's, for every shop at once: its new purchases closed («بستن خرید»),
 * its renewals closed («بستن تمدید»), and its services frozen («توقف سرویس‌ها») — their time and traffic standing still
 * until they are let run again. The switches save as they are turned; the freeze is a dialog's, and the way back is asked
 * first. What is left to do on the panel is worked from this card while it is open; the scheduler carries on otherwise.
 */
export function StatesCard({ server }: { server: ServerRow }) {
  return (
    <Card>
      <CardHeader>
        <CardHeading>
          <CardTitle>فروش و توقف سرویس‌ها</CardTitle>
          <CardDescription>برای وقتی که سرور مشکل دارد یا نمی‌خواهید سرویس تازه‌ای بگیرد؛ در همه فروشگاه‌ها، از جمله نماینده‌ها.</CardDescription>
        </CardHeading>
      </CardHeader>
      <CardContent className="grid gap-3">
        <Closed server={server} />
        <Freeze server={server} />
      </CardContent>
    </Card>
  )
}

/** Since when it is closed, before what closing it does. */
const since = (at: string | null) => (at === null ? '' : `بسته از ${formatDate(at)}. `)

function Closed({ server }: { server: ServerRow }) {
  const { putServer } = useAnswers(server.id)
  const close = useMutation({
    mutationFn: (changes: ServerClosedRequest) => api.patch(`/servers/${server.id}/closed`, changes),
    // Whether plans, tests and moves are on offer there; whether its services can be renewed.
    meta: { invalidates: [queryKeys.servers, queryKeys.serverChoices, queryKeys.plans, queryKeys.planOptions, queryKeys.testServers, queryKeys.subscriptions] },
    onSuccess: (answer, changes) => {
      putServer(answer.server)
      if (changes.sales_closed !== undefined) toast.success(changes.sales_closed ? 'خرید تازه روی این سرور بسته شد' : 'خرید تازه روی این سرور باز شد')
      else toast.success(changes.renewals_closed ? 'تمدید سرویس‌های این سرور بسته شد' : 'تمدید سرویس‌های این سرور باز شد')
    },
  })
  // While one is being saved, each shows what was asked of it.
  const asked = close.isPending ? close.variables : undefined

  return (
    <>
      <SwitchRow
        label="بستن خرید"
        hint={`${since(server.sales_closed_at)}هیچ‌کس سرویس تازه‌ای روی این سرور نمی‌خرد و اکانت تست نمی‌گیرد. روی سرویس‌های موجود و تحویل سفارش‌های پرداخت‌شده اثری ندارد.`}
        checked={asked?.sales_closed ?? server.sales_closed_at !== null}
        onCheckedChange={(sales_closed) => close.mutate({ sales_closed })}
        held={close.isPending}
      />
      <SwitchRow
        label="بستن تمدید"
        hint={`${since(server.renewals_closed_at)}هیچ‌کس سرویسی را روی این سرور تمدید نمی‌کند و زمان اضافه نمی‌خرد؛ تمدید خودکار هم انجام نمی‌شود. تا باز شدن دوباره، سرویس‌های تمام‌شده خودکار حذف نمی‌شوند.`}
        checked={asked?.renewals_closed ?? server.renewals_closed_at !== null}
        onCheckedChange={(renewals_closed) => close.mutate({ renewals_closed })}
        held={close.isPending}
      />
    </>
  )
}

/** Something is left to do on the panel: now, or once it answers again. */
const unfinished = (freeze: ServerFreeze) => freeze.working || freeze.waiting_reason !== null

function Freeze({ server }: { server: ServerRow }) {
  const read = useQuery(freezeQuery(server.id))
  const failure = useReadFailure(read)
  const { putServer, putFreeze } = useAnswers(server.id)
  const [editing, setEditing] = useState(false)
  // What its dialog was opened for: what customers are told, or the freeze — it stays that, whatever another admin does meanwhile.
  const [telling, setTelling] = useState(false)
  const [thawing, setThawing] = useState(false)
  const freeze = read.data?.freeze
  const frozen = freeze !== undefined && freeze.frozen_at !== null
  // The services' state and their customers', this card's own read (how far the panel is), the server's row, whether
  // plans and moves are on offer there.
  const changes = [
    queryKeys.subscriptions,
    queryKeys.serverFreeze(server.id),
    queryKeys.server(server.id),
    queryKeys.servers,
    queryKeys.serverChoices,
    queryKeys.serverGrants(server.id),
    queryKeys.plans,
    queryKeys.planOptions,
    queryKeys.testServers,
    queryKeys.dashboards,
  ]

  useJobRunner({
    id: freeze && unfinished(freeze) ? server.id : null,
    run: async (id) => (await api.post(`/servers/${id}/freeze/run`)).freeze,
    workable: unfinished,
    waiting: (job) => job.waiting_reason !== null,
    put: putFreeze,
    ended: (job) => {
      // The run may end with some left for the scheduler: the card says how many.
      if (job.frozen_at === null) {
        if (job.services === 0) toast.success('سرویس‌های این سرور دوباره راه افتادند')
      } else if (job.services > 0 && job.off === job.services) toast.success(`${formatNumber(job.services)} سرویس متوقف شد`)
    },
    invalidates: changes,
  })

  const thaw = useMutation({
    mutationFn: () => api.post(`/servers/${server.id}/unfreeze`),
    meta: { quiet: true, invalidates: changes },
    onSuccess: (answer) => {
      putServer(answer.server)
      putFreeze(answer.freeze)
      setThawing(false)
      toast.success('سرویس‌ها دوباره راه می‌افتند')
    },
  })
  const edit = (what: 'freeze' | 'tell') => {
    setTelling(what === 'tell')
    setEditing(true)
  }
  const keep = () => {
    setThawing(false)
    thaw.reset()
  }

  if (!freeze) {
    return failure.error ? <ReadFailure what="توقف سرویس‌ها" failure={failure} /> : <Skeleton className="h-16 w-full" aria-busy="true" aria-label="در حال بارگذاری توقف سرویس‌ها" />
  }

  return (
    <div className="grid gap-3 border-t border-border pt-3">
      <ReadFailure what="توقف سرویس‌ها" failure={failure} />
      {frozen ? (
        <Callout tone="info" icon={Snowflake} className="text-footnote leading-relaxed">
          <div className="grid gap-1">
            <span className="font-medium">سرویس‌ها متوقف شده‌اند · از {formatDate(freeze.frozen_at)}</span>
            <span>زمان و حجم سرویس‌های متوقف نگه داشته می‌شود. خرید و تمدید هم تا راه افتادن دوباره بسته است.</span>
            <span dir="auto">دلیل: {freeze.reason ?? 'نوشته نشده'}</span>
            <span>{freeze.notify ? 'به مشتری‌ها خبر داده می‌شود.' : 'بدون خبر به مشتری‌ها.'}</span>
          </div>
        </Callout>
      ) : (
        <div className="grid gap-0.5">
          <span className="text-body font-medium">توقف سرویس‌ها</span>
          <span className="text-footnote text-muted-foreground">
            {freeze.refusal ?? 'زمان و حجم همه سرویس‌های فعال این سرور نگه داشته می‌شود و سرویس‌ها روی پنل خاموش می‌شوند؛ هر وقت خواستید، با همان زمان و حجم دوباره راه می‌افتند.'}
          </span>
        </div>
      )}
      <FreezeProgress freeze={freeze} />
      <div className="flex flex-wrap gap-2">
        {frozen ? (
          <>
            <Button icon={Play} onClick={() => setThawing(true)}>
              راه انداختن سرویس‌ها
            </Button>
            <Button variant="secondary" icon={Pencil} onClick={() => edit('tell')}>
              دلیل و خبر
            </Button>
          </>
        ) : (
          freeze.refusal === null && (
            <Button variant="danger-outline" icon={Snowflake} onClick={() => edit('freeze')}>
              توقف سرویس‌ها
            </Button>
          )
        )}
      </div>

      <Modal
        open={editing}
        onClose={() => setEditing(false)}
        size="md"
        title={telling ? 'دلیل و خبر به مشتری‌ها' : 'توقف سرویس‌ها'}
        description={telling ? `سرویس‌های متوقف «${server.name}»` : `همه سرویس‌های فعال «${server.name}»، در همه فروشگاه‌ها`}
      >
        {editing && (
          <FreezeForm
            serverId={server.id}
            freeze={freeze}
            telling={telling}
            active={server.counts.active_subscriptions}
            changes={changes}
            onCancel={() => setEditing(false)}
            onSaved={(saved, row) => {
              putFreeze(saved)
              if (row) putServer(row)
              setEditing(false)
              toast.success(row ? 'توقف سرویس‌ها شروع شد' : 'ذخیره شد')
            }}
          />
        )}
      </Modal>

      <ConfirmModal
        open={thawing}
        onClose={keep}
        title="راه انداختن سرویس‌ها"
        description={`سرویس‌های «${server.name}» دوباره راه بیفتند؟`}
        confirmLabel="راه بیفتند"
        pending={thaw.isPending}
        failure={thaw.error}
        onConfirm={() => thaw.mutate()}
      >
        هر سرویس روی پنل روشن می‌شود و با همان زمان و حجمی که پیش از توقف داشت ادامه می‌دهد. مشتری‌هایی که خبر توقف را گرفته‌اند، خبر راه افتادن را هم می‌گیرند.
      </ConfirmModal>
    </div>
  )
}

/** How far the panel is with the freeze, or with the way back from it, and what holds it up; nothing once no service waits for it. */
function FreezeProgress({ freeze }: { freeze: ServerFreeze }) {
  const { services, off } = freeze
  const frozen = freeze.frozen_at !== null

  return (
    <>
      {frozen && services === 0 && <p className="text-footnote text-muted-foreground">الان سرویس متوقفی روی این سرور نیست.</p>}
      {frozen && services > 0 && (
        <div className="grid gap-1">
          <ProgressBar label="خاموش شدن روی پنل" value={off} max={services} tone={off === services ? 'success' : 'info'} />
          <span className="text-footnote text-muted-foreground tabular">
            {off === services
              ? `هر ${formatNumber(services)} سرویس روی پنل خاموش است.`
              : `${formatNumber(off)} از ${formatNumber(services)} سرویس روی پنل خاموش شده است؛ مصرف هر سرویس تا خاموش شدنش حساب می‌شود.`}
          </span>
        </div>
      )}
      {!frozen && services > 0 && (
        <p className="text-footnote text-muted-foreground tabular" role="status">
          {formatNumber(services)} سرویس هنوز روی پنل روشن نشده است؛ تا روشن شدن، زمانش نگه داشته می‌شود.
        </p>
      )}
      {freeze.waiting_reason !== null && (
        <Callout tone="warning" icon={ServerOff} role="status" className="text-footnote">
          <div className="grid gap-0.5">
            <span>تا این مشکل پنل رفع نشود، کار روی این سرور منتظر می‌ماند؛ خودکار دوباره امتحان می‌شود.</span>
            <span className="break-words" dir="auto">
              {freeze.waiting_reason}
            </span>
          </div>
        </Callout>
      )}
      {freeze.last_failure !== null && <LastFailure failure={freeze.last_failure} />}
    </>
  )
}

interface FreezeFormProps {
  serverId: number
  freeze: ServerFreeze
  /** What customers are told of a server frozen already; the freeze itself otherwise. */
  telling: boolean
  /** How many services a freeze would hold, as the shop last knew. */
  active: number
  changes: readonly (readonly unknown[])[]
  onCancel: () => void
  /** What was saved; with the server's row when its services were frozen by it. */
  onSaved: (freeze: ServerFreeze, server?: ServerRow) => void
}

/** What the customers are told — and, unless that alone is changed, the freeze itself. */
function FreezeForm({ serverId, freeze, telling, active, changes, onCancel, onSaved }: FreezeFormProps) {
  const { values, set, error, formError, failure, busy, dirty, submit, handleSubmit } = useForm(() => (telling ? { reason: freeze.reason ?? '', notify: freeze.notify } : { reason: '', notify: true }))

  const save = handleSubmit(async () => {
    if (telling) {
      const result = await submit(() => api.patch(`/servers/${serverId}/freeze`, values))
      if (result) onSaved(result.freeze)
      return
    }
    const result = await submit(() => api.post(`/servers/${serverId}/freeze`, values), { invalidates: changes })
    if (result) onSaved(result.freeze, result.server)
  })

  return (
    <form onSubmit={save} noValidate className="grid gap-4">
      {!telling && (
        <>
          <p className="text-body leading-relaxed text-muted-foreground">
            {active > 0 ? `زمان و حجم ${formatNumber(active)} سرویس فعال` : 'فعلا سرویس فعالی روی این سرور نیست؛ زمان و حجم سرویس‌های فعال'} از همین حالا نگه داشته می‌شود و سرویس‌ها یکی‌یکی روی پنل
            خاموش می‌شوند. تا راه انداختن دوباره، خرید و تمدید روی این سرور بسته است.
          </p>
          <Callout tone="info" icon={Info} className="text-footnote">
            مصرف هر سرویس تا لحظه‌ای که روی پنل خاموش شود حساب می‌شود. اگر پنل الان جواب نمی‌دهد، زمان از همین حالا نگه داشته می‌شود و خاموش شدن خودکار دوباره امتحان می‌شود.
          </Callout>
        </>
      )}
      <Field id="freeze_reason" label="دلیل" optional error={error('reason')} hint="مشتری آن را در پیام و در صفحه سرویسش می‌بیند.">
        <NoteInput rows={2} value={values.reason} onChange={(event) => set('reason', event.target.value)} placeholder="مثلا: اختلال در شبکه سرور" autoFocus data-autofocus />
      </Field>
      <GrantOption
        label="خبر به مشتری‌ها"
        hint="هر مشتری در تلگرام یا با ایمیل می‌بیند که سرویسش فعلا متوقف شده و چیزی از آن کم نمی‌شود؛ راه افتادنش هم خبر داده می‌شود."
        checked={values.notify}
        onCheckedChange={(notify) => set('notify', notify)}
      />
      <FormActions
        error={formError}
        failure={failure}
        onCancel={onCancel}
        submitLabel={telling ? 'ذخیره' : 'توقف سرویس‌ها'}
        busy={busy}
        held={telling && !dirty}
        icon={telling ? undefined : Snowflake}
        dirty={dirty}
      />
    </form>
  )
}
