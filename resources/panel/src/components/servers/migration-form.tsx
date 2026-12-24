import { keepPreviousData, useQuery, type QueryKey } from '@tanstack/react-query'
import { ArrowLeftRight, LifeBuoy, TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { Field, FieldGroup } from '@/components/field'
import { FormActions } from '@/components/form-footer'
import { GrantOption } from '@/components/grants/grant-terms'
import { ReadFailure, useReadFailure } from '@/components/page'
import { serversQuery } from '@/components/servers/queries'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { api } from '@/lib/api'
import type { ServerMigrationMode, ServerMigrationPreview, ServerMigrationRow, ServerRow } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { MIGRATION_MODE } from '@/lib/statuses'
import { useForm } from '@/lib/use-form'
import { useSettled } from '@/lib/use-settled'
import { cn, sameData } from '@/lib/utils'

/** The dialog's choices: the target as its select holds it (blank until one is chosen), and the plans ticked (none: every service). */
interface Values {
  target_server_id: string
  mode: ServerMigrationMode
  include_disabled: boolean
  notify: boolean
  plan_ids: number[]
}

/** What each way does, under its choice. */
const MODE_HINTS: Record<ServerMigrationMode, string> = {
  migrate: 'پنل این سرور جواب می‌دهد: هر سرویس از روی پنل خوانده می‌شود، با زمان و حجم باقی‌مانده‌اش روی سرور مقصد ساخته می‌شود و از این سرور حذف می‌شود.',
  rescue:
    'پنل این سرور از دسترس خارج شده است: هر سرویس با آخرین اطلاعاتی که فروشگاه از آن دارد روی سرور مقصد ساخته می‌شود و از پنل این سرور چیزی پرسیده نمی‌شود. کلاینت‌های قبلی روی آن می‌مانند و وقتی دوباره جواب بدهد، خودکار حذف می‌شوند.',
}

interface MigrationFormProps {
  server: ServerRow
  /** What a move started changes elsewhere: its card, the services, the servers. */
  invalidates: readonly QueryKey[]
  onCancel: () => void
  onStarted: (job: ServerMigrationRow) => void
}

/**
 * Starting a move of the server's services: the target (a server that cannot take services now shows why), the way —
 * «نجات» chosen at first when the server's last contact failed —, the services switched off by support, the customers'
 * message, and some plans only. What it would move is read from the server as the choices change, once they settle: how
 * many, of which shops, and whether the target has room for them; a move of nothing does not start.
 */
export function MigrationForm({ server, invalidates, onCancel, onStarted }: MigrationFormProps) {
  const servers = useQuery(serversQuery)
  const serversFailure = useReadFailure(servers)
  const { values, patch, error, formError, failure, busy, dirty, submit, handleSubmit } = useForm<Values>(() => ({
    target_server_id: '',
    mode: server.last_error !== null ? 'rescue' : 'migrate',
    include_disabled: false,
    notify: true,
    plan_ids: [],
  }))
  const target = values.target_server_id === '' ? null : Number(values.target_server_id)
  // Read once the choices settle: plans ticked in a row ask once.
  const choices = { target_server_id: target, include_disabled: values.include_disabled, plan_ids: values.plan_ids }
  const filters = useSettled(choices)
  const preview = useQuery({
    queryKey: queryKeys.migrationPreview(server.id, filters),
    queryFn: () => api.post(`/servers/${server.id}/migrations/preview`, filters),
    placeholderData: keepPreviousData,
  })
  // Until the choices on screen are read, the counts shown are the last choices' (kept meanwhile, dimmed): the move waits
  // for its own, so it never starts on a count — or a target's room — it did not show.
  const stale = !sameData(filters, choices) || preview.isPlaceholderData
  const previewFailure = useReadFailure(preview, filters)
  // Ticked, then off the list as the other choices changed (its services are all switched off, say): still ticked, and
  // said, so what narrows the move is never out of sight.
  const unlisted = preview.data ? values.plan_ids.filter((id) => !preview.data.plans.some((plan) => plan.id === id)) : []
  const others = (servers.data?.servers ?? []).filter((other) => other.id !== server.id)

  const start = handleSubmit(async () => {
    if (target === null) return
    const result = await submit(
      () =>
        api.post(`/servers/${server.id}/migrations`, {
          target_server_id: target,
          mode: values.mode,
          include_disabled: values.include_disabled,
          notify: values.notify,
          plan_ids: values.plan_ids.length > 0 ? values.plan_ids : null,
        }),
      { invalidates },
    )
    if (result) onStarted(result.migration)
  })

  const togglePlan = (id: number, ticked: boolean) => patch({ plan_ids: ticked ? [...values.plan_ids, id] : values.plan_ids.filter((plan) => plan !== id) })

  return (
    <form onSubmit={start} noValidate className="grid gap-4">
      <ReadFailure what="لیست سرورها" failure={serversFailure} />

      <Field id="migration_target" label="سرور مقصد" error={error('target_server_id')}>
        {(control) => (
          <Select value={values.target_server_id} onValueChange={(target_server_id) => patch({ target_server_id })}>
            <SelectTrigger {...control} data-autofocus className="w-full">
              <SelectValue placeholder={servers.isPending ? 'در حال بارگذاری…' : 'یک سرور انتخاب کنید'} />
            </SelectTrigger>
            <SelectContent>
              {others.map((other) => (
                <SelectItem
                  key={other.id}
                  value={String(other.id)}
                  disabled={other.unsellable_reason !== null}
                  hint={other.unsellable_reason ?? `${formatNumber(other.counts.active_subscriptions)} سرویس فعال${other.capacity !== null ? ` از ظرفیت ${formatNumber(other.capacity)}` : ''}`}
                >
                  {other.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        )}
      </Field>

      <Field id="migration_mode" label="روش" error={error('mode')} hint={MODE_HINTS[values.mode]}>
        {(control) => (
          <Select value={values.mode} onValueChange={(mode) => patch({ mode: mode === 'rescue' ? 'rescue' : 'migrate' })}>
            <SelectTrigger {...control} className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="migrate" hint="پنل این سرور جواب می‌دهد">
                {MIGRATION_MODE.migrate}
              </SelectItem>
              <SelectItem value="rescue" hint="پنل این سرور از دسترس خارج شده است">
                {MIGRATION_MODE.rescue}
              </SelectItem>
            </SelectContent>
          </Select>
        )}
      </Field>

      <div className="grid gap-3">
        <GrantOption
          label="سرویس‌های غیرفعال‌شده هم منتقل شوند"
          hint="سرویس‌هایی که پشتیبانی غیرفعال کرده است، غیرفعال روی سرور مقصد ساخته می‌شوند. سرویس‌های تمام‌شده منتقل نمی‌شوند."
          checked={values.include_disabled}
          onCheckedChange={(include_disabled) => patch({ include_disabled })}
        />
        <GrantOption
          label="پیام به مشتری‌ها"
          hint="هر مشتری لینک جدید را در تلگرام، از ربات فروشگاه خودش، یا با ایمیل می‌گیرد."
          checked={values.notify}
          onCheckedChange={(notify) => patch({ notify })}
        />
      </div>

      {preview.data && (preview.data.plans.length > 1 || values.plan_ids.length > 0) && (
        // Its refusal (a plan gone meanwhile) under it, as a field's: the plans are one field of the request.
        <FieldGroup
          label="فقط سرویس‌های این پلن‌ها"
          error={error('plan_ids')}
          hint={
            values.plan_ids.length === 0
              ? 'هیچ‌کدام انتخاب نشده است: همه سرویس‌ها منتقل می‌شوند.'
              : preview.data.unplanned > 0
                ? `${formatNumber(preview.data.unplanned)} سرویس بدون پلن منتقل نمی‌شود.`
                : undefined
          }
        >
          <div className="grid gap-2">
            {preview.data.plans.map((plan) => (
              <GrantOption
                key={plan.id}
                label={plan.name}
                hint={`${plan.shop} · ${formatNumber(plan.services)} سرویس`}
                checked={values.plan_ids.includes(plan.id)}
                onCheckedChange={(ticked) => togglePlan(plan.id, ticked)}
              />
            ))}
            {unlisted.length > 0 && (
              <GrantOption
                label={`${formatNumber(unlisted.length)} پلن دیگر`}
                hint="با این انتخاب‌ها سرویسی برای انتقال ندارند."
                checked
                onCheckedChange={() => patch({ plan_ids: values.plan_ids.filter((id) => !unlisted.includes(id)) })}
              />
            )}
          </div>
        </FieldGroup>
      )}

      {/* A later read of the same choices that failed is said over their counts; other choices' counts are not theirs. */}
      <ReadFailure what="شمار سرویس‌ها" failure={previewFailure} />
      {!(previewFailure.error && stale) && <Reach preview={preview.data} chosen={target !== null} stale={stale} />}

      <FormActions
        error={formError}
        failure={failure}
        onCancel={onCancel}
        submitLabel="شروع انتقال"
        busy={busy}
        disabled={target === null || !preview.data || preview.data.services === 0 || (preview.data.target?.problem ?? null) !== null}
        held={stale}
        icon={values.mode === 'rescue' ? LifeBuoy : ArrowLeftRight}
        dirty={dirty}
      />
    </form>
  )
}

interface ReachProps {
  preview: ServerMigrationPreview | undefined
  chosen: boolean
  /** The choices changed since it was read: shown dimmed until they are. */
  stale: boolean
}

/** What the move would carry, as the server counts it: how many, of which shops — and the target's room, or why it cannot take them. */
function Reach({ preview, chosen, stale }: ReachProps) {
  if (!preview) return null
  if (preview.services === 0) return <p className={cn('text-body text-muted-foreground transition-opacity', stale && 'opacity-60')}>روی این سرور سرویسی با این انتخاب برای انتقال نیست.</p>

  const shops = preview.shops.map((row) => `${row.shop.name} ${formatNumber(row.services)}`).join('، ')
  const room = preview.target?.room ?? null

  return (
    <div className={cn('grid gap-2 transition-opacity', stale && 'opacity-60')} aria-busy={stale || undefined}>
      <p className="text-body text-muted-foreground" role="status">
        {formatNumber(preview.services)} سرویس منتقل می‌شود ({shops})؛ لینک هر کدام عوض می‌شود.
      </p>
      {preview.target?.problem && (
        <Callout tone="danger" icon={TriangleAlert}>
          {preview.target.problem}
        </Callout>
      )}
      {chosen && room !== null && room < preview.services && (
        <Callout tone="warning" icon={TriangleAlert}>
          سرور مقصد فقط برای {formatNumber(room)} سرویس دیگر جا دارد؛ پر که شد، انتقال ناتمام می‌ماند و بقیه روی همین سرور می‌مانند.
        </Callout>
      )}
    </div>
  )
}
