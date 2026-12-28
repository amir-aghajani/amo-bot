import { queryOptions } from '@tanstack/react-query'
import { Gift } from 'lucide-react'
import { toast } from 'sonner'
import { FormActions } from '@/components/form-footer'
import { GrantCard, GrantItem } from '@/components/grants/grant-card'
import { GRANT_TERMS, GrantTermsFields, reachOf, type GrantAmountHint } from '@/components/grants/grant-terms'
import { useGrants } from '@/components/grants/use-grants'
import { Card, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { api } from '@/lib/api'
import type { GrantReach, ServerGrantRow, ServerGrantsResponse, ServerRow } from '@/lib/api-types'
import { idLabel } from '@/lib/direction'
import { queryKeys } from '@/lib/query-keys'
import { NO_QUOTA_TRAFFIC, noQuota } from '@/lib/quota'
import { useForm } from '@/lib/use-form'
import { requestParts, useRequestKey } from '@/lib/use-request-key'

const grantsQuery = (serverId: number) => queryOptions({ queryKey: queryKeys.serverGrants(serverId), queryFn: () => api.get<ServerGrantsResponse>(`/servers/${serverId}/grants`) })

/** Its panel is out of reach: the runner asks again in half a minute. */
const waiting = (grant: ServerGrantRow) => grant.waiting_reason !== null

/** A package server's services take no traffic (SubscriptionActions::PACKAGE_TRAFFIC): its field is held so. */
const PACKAGE_TRAFFIC: GrantAmountHint = { hint: 'این سرور پکیجی است؛ حجم به سرویس‌هایش اضافه نمی‌شود.', off: true }

/** Nor do those of a server whose panel holds no traffic limit (SubscriptionActions::NO_QUOTA_TRAFFIC). */
const UNLIMITED_TRAFFIC: GrantAmountHint = { hint: NO_QUOTA_TRAFFIC, off: true }

/**
 * «افزودن زمان و حجم» on a server's page: days and traffic for the services running on it (optionally those not started
 * yet), with a reason customers read, and the latest grants — mass gifts' parts here included. The grant under way is
 * worked from this page while it is open; the scheduler carries on otherwise. A server whose panel holds no traffic limit
 * (`no_quota`) takes days alone, and so does a package server where its panel adds them (`add_days`) — nothing at all
 * where it does not: the card says so.
 */
export function GrantsCard({ server }: { server: ServerRow }) {
  if (server.capabilities.packages === true && server.capabilities.add_days !== true) {
    return (
      <Card>
        <CardHeader>
          <CardHeading>
            <CardTitle>افزودن زمان و حجم</CardTitle>
            <CardDescription>این سرور پکیجی است؛ زمان و حجم به سرویس‌هایش اضافه نمی‌شود.</CardDescription>
          </CardHeading>
        </CardHeader>
      </Card>
    )
  }

  return <Grants server={server} />
}

function Grants({ server }: { server: ServerRow }) {
  const packages = server.capabilities.packages === true
  const grants = useGrants({
    query: grantsQuery(server.id),
    run: (id) => api.post(`/servers/${server.id}/grants/${id}/run`),
    cancel: (id) => api.post(`/servers/${server.id}/grants/${id}/cancel`),
    waiting,
    // The services it extended — and any its panel had ended, now marked so —, the server's counts, the dashboard.
    invalidates: [queryKeys.subscriptions, queryKeys.server(server.id), queryKeys.servers, queryKeys.dashboards],
    noun: 'افزودن زمان و حجم',
  })
  const audience = grants.read.data?.audience

  return (
    <GrantCard
      title="افزودن زمان و حجم"
      description={
        packages
          ? 'روز اضافه برای سرویس‌های فعال این سرور، مثلا برای جبران قطعی؛ این سرور پکیجی است و حجم به سرویس‌هایش اضافه نمی‌شود.'
          : noQuota(server.capabilities)
            ? `روز اضافه برای سرویس‌های فعال این سرور، مثلا برای جبران قطعی. ${NO_QUOTA_TRAFFIC}`
            : 'روز و حجم اضافه برای سرویس‌های فعال این سرور، مثلا برای جبران قطعی.'
      }
      noun="افزودن زمان و حجم"
      addLabel="افزودن به سرویس‌ها"
      listLabel="موارد قبلی"
      read={grants.read}
      running={grants.running}
      cancel={grants.cancel}
      item={(grant, stop) => (
        <GrantItem
          grant={grant}
          waiting={grant.waiting_reason ? [grant.waiting_reason] : []}
          waitingNote="تا این مشکل پنل رفع نشود، کار روی این سرور منتظر می‌ماند؛ خودکار دوباره امتحان می‌شود."
          failure={grant.last_failure}
          notes={[...(grant.mass_grant_id !== null ? [`بخشی از هدیه همگانی ${idLabel(grant.mass_grant_id)}`] : []), ...(grant.agents_only ? ['فقط سرویس‌های نماینده‌ها'] : [])]}
          onStop={stop}
        />
      )}
      add={{
        title: 'افزودن زمان و حجم',
        description: `به سرویس‌های «${server.name}»`,
        form: (close) =>
          audience && (
            <GrantForm
              server={server}
              reach={audience}
              onCancel={close}
              onStarted={(grant) => {
                grants.put(grant)
                close()
                toast.success('افزودن زمان و حجم شروع شد')
              }}
            />
          ),
      }}
      stopDetails="سرویس‌هایی که تا این لحظه گرفته‌اند همان را نگه می‌دارند."
    />
  )
}

interface GrantFormProps {
  server: ServerRow
  reach: GrantReach
  onCancel: () => void
  onStarted: (grant: ServerGrantRow) => void
}

function GrantForm({ server, reach, onCancel, onStarted }: GrantFormProps) {
  const { values, patch, error, formError, failure, busy, dirty, submit, handleSubmit } = useForm(GRANT_TERMS)
  const requestKey = useRequestKey()

  const start = handleSubmit(async () => {
    // Sent again after no answer, the same grant goes under the same key: it is given once.
    const idempotencyKey = requestKey.keyFor(requestParts(values))
    const result = await submit(() => api.post(`/servers/${server.id}/grants`, values, { idempotencyKey }))
    if (!result) return
    requestKey.done()
    onStarted(result.grant)
  })

  return (
    <form onSubmit={start} noValidate className="grid gap-4">
      <GrantTermsFields
        values={values}
        change={patch}
        error={error}
        reach={reach}
        where="روی این سرور"
        reasonPlaceholder="مثلا: جبران قطعی سرور"
        traffic={server.capabilities.packages === true ? PACKAGE_TRAFFIC : noQuota(server.capabilities) ? UNLIMITED_TRAFFIC : undefined}
      />
      <FormActions error={formError} failure={failure} keyed onCancel={onCancel} submitLabel="افزودن به سرویس‌ها" busy={busy} disabled={reachOf(reach, values) === 0} icon={Gift} dirty={dirty} />
    </form>
  )
}
