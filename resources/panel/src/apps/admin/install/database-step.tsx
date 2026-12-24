import { CircleCheck } from 'lucide-react'
import { installApi } from '@/apps/admin/install/install-api'
import type { StepProps } from '@/apps/admin/install/steps'
import { databaseDraft, databaseDriver, databaseRequest } from '@/apps/admin/settings/database-form'
import { Callout } from '@/components/callout'
import { DriverFields } from '@/components/driver-form/driver-fields'
import { DriverPicker } from '@/components/driver-form/driver-picker'
import { FormError } from '@/components/form-footer'
import { PublicPanel } from '@/components/public-screen'
import { Button } from '@/components/ui/button'
import { useForm } from '@/lib/use-form'

/** The most requests the tables are asked for in: each makes one at least, and the shop has fewer than this. */
const MOST_REQUESTS = 100

/** The database step: written to config.php once its driver's probe answers, then the tables made. A blank secret is empty here. */
export function DatabaseStep({ status, onDone }: StepProps) {
  const { database } = status
  const { values, set, patch, error, formError, failure, busy, submit, handleSubmit } = useForm(() => databaseDraft(database))
  const driver = databaseDriver(database, String(values.driver))

  const connect = handleSubmit(async () => {
    // The tables are made by the next request, which runs on what this one wrote; a slow host needs several of them.
    const fresh = await submit(async () => {
      await installApi.post('/database', databaseRequest(database, values))
      let made = await installApi.post('/tables')
      for (let more = 0; !made.database.tables && more < MOST_REQUESTS; more++) made = await installApi.post('/tables')
      return made
    })
    if (fresh) onDone(fresh, 'admin')
  })

  return (
    <PublicPanel title="دیتابیس" description={driver.description}>
      {database.tables && (
        <Callout tone="success" icon={CircleCheck}>
          {database.older === null ? (
            'دیتابیس وصل است و جدول‌ها ساخته شده‌اند.'
          ) : (
            <>
              دیتابیس وصل است و یک فروشگاه با نسخه <bdi dir="ltr">{database.older}</bdi> در آن هست؛ اطلاعاتش می‌ماند و بعد از نصب، از صفحه به‌روزرسانی به نسخه تازه می‌رسد.
            </>
          )}
        </Callout>
      )}
      <form onSubmit={connect} noValidate className="grid gap-4">
        <DriverPicker id="db_driver" label="نوع دیتابیس" drivers={database.drivers} value={driver.key} onChange={(key) => patch(databaseDraft(database, key))} error={error('driver')} />
        <DriverFields driver={driver} draft={values} set={set} error={error} idPrefix="db" />
        <FormError message={formError ?? (database.tables ? null : database.error)} failure={failure} />
        <div className="flex flex-wrap items-center gap-2">
          <Button type="submit" className="w-fit" busy={busy}>
            {busy ? 'در حال اتصال و ساخت جدول‌ها…' : 'اتصال و ساخت جدول‌ها'}
          </Button>
          {database.tables && (
            <Button variant="secondary" onClick={() => onDone(status, 'admin')} disabled={busy}>
              ادامه بدون تغییر
            </Button>
          )}
        </div>
      </form>
    </PublicPanel>
  )
}
