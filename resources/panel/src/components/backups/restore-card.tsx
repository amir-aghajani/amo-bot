import { useEffect, useId, useRef, useState, type ReactNode } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CircleAlert, CircleCheck, Download, FileUp, RotateCcw, TriangleAlert } from 'lucide-react'
import { toast } from 'sonner'
import { ShopName } from '@/components/backups/shop-name'
import { TABLE_NAMES } from '@/components/backups/table-names'
import { BACKUP_TIMEOUT_MS, keptPath, useSaveBackup } from '@/components/backups/use-save-backup'
import { Callout } from '@/components/callout'
import { Disclosure } from '@/components/disclosure'
import { Fact, FactList } from '@/components/fact-list'
import { FilePick } from '@/components/file-pick'
import { FormError } from '@/components/form-footer'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { api, unanswered } from '@/lib/api'
import type { BackupInspection, BackupRestoreResponse, BackupsStatus } from '@/lib/api-types'
import { messageOf } from '@/lib/failure'
import { formatBytes, formatDate, formatNumber, timeAgo } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { usePressHold } from '@/lib/use-press-hold'
import { useUnloadGuard } from '@/lib/use-unsaved-guard'

/** What the picker offers; the server reads the bytes, not the name, and says what it refuses. */
const ACCEPT = '.gz,.json.gz,application/gzip'

/** How often the kept states are read again while nobody knows what became of a restore. */
const KEPT_AGAIN_MS = 10_000

/** A file checked by the server, waiting to be restored: its name as picked, and what the server read in it. */
interface Picked {
  name: string
  inspection: BackupInspection
}

/** What the scope is, as a sentence's subject: «کل نصب», «فروشگاه @shop». */
function Subject({ status }: { status: Pick<BackupsStatus, 'scope' | 'shop'> }) {
  return status.scope === 'installation' ? (
    <>کل نصب</>
  ) : (
    <>
      فروشگاه <ShopName shop={status.shop} />
    </>
  )
}

/**
 * «بازگردانی»: a backup file picked — the host's upload limit said up front, and held to before anything goes —, checked
 * by the server and described (when it was made, by which version, of what, its rows and what a restore leaves out),
 * then restored only once the admin ticks that what changed since is lost; or dropped. A restore's answer stays on the
 * card with the state kept from just before, to save; every read is asked again, as everything changed. With no answer
 * the file is dropped too, and the card says what to look at before another restore (Unsure). A restore ends
 * the customers' sign-ins on the websites and mini apps, the half-way chats with the bots and the queued reports — every
 * shop's for the whole installation, the shop's alone for a shop —; the panels' own sign-ins stay.
 */
export function RestoreCard({ status }: { status: BackupsStatus }) {
  const queryClient = useQueryClient()
  const pick = useRef<HTMLButtonElement>(null)
  const done = useRef<HTMLDivElement>(null)
  const [picked, setPicked] = useState<Picked | null>(null)
  const [tooLarge, setTooLarge] = useState<string | null>(null)
  const [confirmed, setConfirmed] = useState(false)
  const [result, setResult] = useState<BackupRestoreResponse['restore'] | null>(null)
  // A restore got no answer: said until one goes through, over a file picked meanwhile too.
  const [unsure, setUnsure] = useState(false)
  const limit = status.upload_max_bytes

  const inspect = useMutation({
    mutationFn: (file: File) => api.post('/backups/inspect', { file }, { timeoutMs: BACKUP_TIMEOUT_MS }),
    meta: { quiet: true },
    onSuccess: (answer, file) => setPicked({ name: file.name, inspection: answer.inspection }),
  })
  const restore = useMutation({
    mutationFn: (token: string) => api.post('/backups/restore', { token, confirm: true }, { timeoutMs: BACKUP_TIMEOUT_MS }),
    meta: { quiet: true },
    onSuccess: (answer) => {
      setPicked(null)
      setConfirmed(false)
      setResult(answer.restore)
      if (status.scope === 'installation') {
        toast.success('نصب به حالت پشتیبان برگشت', { description: 'کاربران وب‌سایت‌ها و مینی‌اپ‌ها باید دوباره وارد شوند. حالت پیش از بازگردانی در «پیش از بازگردانی‌ها» نگه داشته شد.' })
      } else {
        toast.success('فروشگاه به حالت پشتیبان برگشت', { description: 'مشتری‌های این فروشگاه باید دوباره وارد وب‌سایت و مینی‌اپ شوند. حالت پیش از بازگردانی در «پیش از بازگردانی‌ها» نگه داشته شد.' })
      }
      setUnsure(false)
      // Everything the panel read is of the state before.
      void queryClient.invalidateQueries()
    },
    // The host cut the request while PHP goes on, or finished: the file's token is spent, and a second restore of it
    // would lose what the shop sold since the first.
    onError: (error) => {
      if (!unanswered(error)) return
      setPicked(null)
      setConfirmed(false)
      setUnsure(true)
      // Said already of the restore before: the focus goes to it from the button gone with the file.
      done.current?.focus()
      void queryClient.invalidateQueries()
    },
  })

  // Under way still, maybe: the states kept from before a restore are what tells it.
  useEffect(() => {
    if (!unsure) return
    const timer = window.setInterval(() => void queryClient.invalidateQueries({ queryKey: queryKeys.backups }), KEPT_AGAIN_MS)
    return () => window.clearInterval(timer)
  }, [unsure, queryClient])

  // A double click restores once.
  const { press } = usePressHold()

  // The restore's button goes with the file: the focus goes to what it did.
  useEffect(() => {
    if (result !== null || unsure) done.current?.focus()
  }, [result, unsure])

  const choose = (file: File, fits: boolean) => {
    inspect.reset()
    restore.reset()
    setPicked(null)
    setConfirmed(false)
    setResult(null)
    if (!fits) {
      setTooLarge(`حجم این فایل ${formatBytes(file.size)} است؛ هاست فایل بزرگ‌تر از ${formatBytes(limit)} را نمی‌پذیرد.`)
      return
    }
    setTooLarge(null)
    inspect.mutate(file)
  }

  const drop = () => {
    setPicked(null)
    setConfirmed(false)
    restore.reset()
    pick.current?.focus()
  }

  const busy = inspect.isPending || restore.isPending
  // The tab closed now would cut the upload short, or leave a restore whose outcome nobody saw: it asks first.
  useUnloadGuard(busy)

  return (
    <Card>
      <CardHeader>
        <CardHeading>
          <CardTitle className="text-heading">بازگردانی</CardTitle>
          <CardDescription>
            <Subject status={status} /> را به حالت یک فایل پشتیبان برگردانید. اول فایل بررسی و محتوایش نشان داده می‌شود؛ تا تایید نکنید، چیزی تغییر نمی‌کند.
          </CardDescription>
        </CardHeading>
      </CardHeader>
      <CardContent className="grid gap-4">
        <div className="grid gap-2">
          <div>
            {/* Held while either runs — held, not disabled, so the one pressed keeps the focus. */}
            <FilePick ref={pick} inputLabel="انتخاب فایل پشتیبان" accept={ACCEPT} maxBytes={limit} icon={FileUp} busy={inspect.isPending} aria-disabled={busy} onPick={choose}>
              {picked ? 'انتخاب فایل دیگر' : 'انتخاب فایل پشتیبان'}
            </FilePick>
          </div>
          {/* A large file over a slow connection goes up for minutes: said, as the download's making is. */}
          <p role="status" className="text-footnote text-muted-foreground empty:hidden">
            {inspect.isPending ? 'فایل در حال بارگذاری و بررسی است؛ برای فایل بزرگ ممکن است چند دقیقه طول بکشد.' : ''}
          </p>
          <p className="text-footnote leading-relaxed text-muted-foreground">
            فایل پشتیبانی (<bdi dir="ltr">.json.gz</bdi>) که از همین‌جا گرفته شده است{limit > 0 && <>؛ هاست فایل بزرگ‌تر از {formatBytes(limit)} را نمی‌پذیرد</>}.
          </p>
          <FormError message={tooLarge ?? (inspect.error ? messageOf(inspect.error, 'file') : null)} failure={inspect.error ?? undefined} />
        </div>

        {unsure && (
          <div ref={done} tabIndex={-1} className="rounded-lg outline-none focus-visible:focus-ring">
            <Unsure />
          </div>
        )}

        {picked && (
          <Inspection
            picked={picked}
            status={status}
            confirmed={confirmed}
            onConfirm={setConfirmed}
            restoring={restore.isPending}
            error={restore.error}
            onRestore={() => press(() => restore.mutate(picked.inspection.token))}
            onDrop={drop}
          />
        )}

        {result && (
          <div ref={done} tabIndex={-1} className="rounded-lg outline-none focus-visible:focus-ring">
            <Restored result={result} status={status} />
          </div>
        )}
      </CardContent>
    </Card>
  )
}

interface InspectionProps {
  picked: Picked
  status: BackupsStatus
  confirmed: boolean
  onConfirm: (confirmed: boolean) => void
  restoring: boolean
  /** Why the restore was refused (the confirm missing, the file waited too long). */
  error: unknown
  onRestore: () => void
  onDrop: () => void
}

/** The file as the server read it, what a restore of it loses, and the admin's yes — or the file dropped. */
function Inspection({ picked, status, confirmed, onConfirm, restoring, error, onRestore, onDrop }: InspectionProps) {
  const titleId = useId()
  const { inspection } = picked
  const made = formatDate(inspection.made_at)

  return (
    <div role="group" aria-labelledby={titleId} className="grid gap-4 rounded-xl border border-border p-4">
      <div className="grid gap-0.5">
        <h3 id={titleId} className="text-body font-medium">
          فایل انتخاب‌شده
        </h3>
        <p className="text-footnote break-all text-muted-foreground">
          <bdi dir="ltr">{picked.name}</bdi>
        </p>
      </div>

      <FactList>
        <Fact label="زمان پشتیبان">
          {made} <span className="text-muted-foreground">({timeAgo(inspection.made_at)})</span>
        </Fact>
        <Fact label="نسخه AmoBot">
          <bdi dir="ltr">{inspection.app_version}</bdi>
        </Fact>
        <Fact label="محتوا">{inspection.scope === 'installation' ? 'کل نصب: همه فروشگاه‌ها، سرورها و نماینده‌ها' : <Subject status={inspection} />}</Fact>
        <Fact label="ردیف‌ها">
          {formatNumber(inspection.rows)} ردیف در {formatNumber(inspection.tables.length)} جدول
        </Fact>
      </FactList>

      {inspection.tables.length > 0 && (
        <Disclosure label="ردیف‌های هر جدول">
          <ul aria-label="ردیف‌های هر جدول" className="grid gap-x-6 gap-y-1.5 text-footnote sm:grid-cols-2">
            {inspection.tables.map(({ table, rows }) => (
              <li key={table} className="flex min-w-0 items-baseline justify-between gap-3">
                {TABLE_NAMES[table] ? (
                  <span className="min-w-0">{TABLE_NAMES[table]}</span>
                ) : (
                  <code dir="ltr" className="min-w-0 break-all">
                    {table}
                  </code>
                )}
                <span className="shrink-0 text-muted-foreground tabular">{formatNumber(rows)}</span>
              </li>
            ))}
          </ul>
        </Disclosure>
      )}

      {inspection.warnings.length > 0 && (
        <Callout tone="warning" icon={TriangleAlert}>
          <p className="font-medium">پیش از بازگردانی بدانید:</p>
          <ul className="mt-1 grid list-disc gap-1 ps-4">
            {inspection.warnings.map((warning) => (
              <li key={warning}>{warning}</li>
            ))}
          </ul>
        </Callout>
      )}

      <Callout tone="danger" icon={CircleAlert} role="status">
        {status.scope === 'installation' ? (
          <>
            <span className="font-medium">همه داده‌های نصب، یعنی همه فروشگاه‌ها، سرورها و نماینده‌ها، به حالت {made} برمی‌گردد</span> و هرچه از آن زمان تغییر کرده، از سفارش‌ها و پرداخت‌ها تا کاربران
            تازه، از دست می‌رود. پس از بازگردانی، کاربرانی که در وب‌سایت‌ها و مینی‌اپ‌ها وارد شده‌اند باید دوباره وارد شوند، گفت‌وگوهای نیمه‌کاره با ربات‌ها از اول شروع می‌شود و گزارش‌های در صف
            فرستاده نمی‌شوند.
          </>
        ) : (
          <>
            <span className="font-medium">
              داده‌های فروشگاه <ShopName shop={status.shop} /> به حالت {made} برمی‌گردد
            </span>{' '}
            و هرچه از آن زمان در این فروشگاه تغییر کرده، از سفارش‌ها و پرداخت‌ها تا کاربران تازه، از دست می‌رود. مشتری‌هایی که در وب‌سایت و مینی‌اپ این فروشگاه وارد شده‌اند باید دوباره وارد شوند،
            گفت‌وگوهای نیمه‌کاره با ربات این فروشگاه از اول شروع می‌شود و گزارش‌های در صفش فرستاده نمی‌شوند. فروشگاه‌های دیگر و سرورها دست نمی‌خورند.
          </>
        )}{' '}
        حالت فعلی پیش از بازگردانی نگه داشته می‌شود تا اگر لازم شد، فایلش را دریافت کنید.
      </Callout>

      <label className="flex cursor-pointer items-start gap-2.5 text-body">
        <Checkbox checked={confirmed} onCheckedChange={(on) => onConfirm(on === true)} className="mt-[3px]" />
        می‌دانم هرچه بعد از این پشتیبان تغییر کرده، از دست می‌رود.
      </label>

      <FormError message={error ? messageOf(error, 'confirm', 'file', 'token') : null} failure={error ?? undefined} />

      <div className="flex flex-wrap items-center gap-2">
        {/* Held until the admin's yes is ticked: the button stays where the focus can reach it. */}
        <Button variant="destructive" icon={RotateCcw} busy={restoring} aria-disabled={!confirmed} onClick={onRestore}>
          بازگردانی
        </Button>
        <Button variant="secondary" aria-disabled={restoring} onClick={onDrop}>
          انصراف
        </Button>
      </div>
      <p role="status" className="text-footnote text-muted-foreground empty:hidden">
        {restoring ? 'بازگردانی در حال انجام است؛ ممکن است چند دقیقه طول بکشد.' : ''}
      </p>
      <p className="text-footnote text-faint">این فایل تا {formatDate(inspection.expires_at, { timeStyle: 'short' })} آماده بازگردانی می‌ماند؛ پس از آن باید دوباره انتخاب شود.</p>
    </div>
  )
}

/**
 * No answer came to a restore: what to look at before anything else. The state from before is kept as a restore begins,
 * so one missing says it never did; one there does not say that it went through — the shop's own latest orders do.
 */
function Unsure() {
  return (
    <Callout tone="warning" icon={TriangleAlert} role="alert">
      <div className="grid gap-1.5">
        <p className="font-medium">جوابی نرسید و معلوم نیست بازگردانی انجام شد یا نه؛ شاید هنوز در جریان باشد.</p>
        <p>
          چند دقیقه صبر کنید و بعد کارت «پیش از بازگردانی‌ها» را در همین صفحه ببینید. اگر حالتی با زمان همین بازگردانی در آن نیست، بازگردانی شروع نشده و چیزی عوض نشده است. اگر هست، سفارش‌ها را نگاه
          کنید: اگر سفارش‌های بعد از پشتیبان دیگر نیستند، بازگردانی انجام شده است.
        </p>
        <p>تا مطمئن نشده‌اید، فایل را دوباره بازگردانی نکنید؛ اگر بار اول انجام شده باشد، هرچه بعد از آن در فروشگاه ثبت شده از دست می‌رود.</p>
      </div>
    </Callout>
  )
}

/** Rows a restore left out, or brought back with a reference emptied, by table; nothing when there are none. */
function NotWhole({ tables = {}, children }: { tables?: Record<string, number>; children: ReactNode }) {
  const counts = Object.entries(tables)
  if (counts.length === 0) {
    return null
  }

  return (
    <div>
      <p>{children}</p>
      <ul className="list-disc ps-5">
        {counts.map(([table, count]) => (
          <li key={table}>
            {TABLE_NAMES[table] ?? <bdi dir="ltr">{table}</bdi>}: {formatNumber(count)} ردیف
          </li>
        ))}
      </ul>
    </div>
  )
}

/** What a restore did: the rows put back, those it could not, and the state from just before, kept, to save. */
function Restored({ result, status }: { result: BackupRestoreResponse['restore']; status: BackupsStatus }) {
  const { save, saving } = useSaveBackup()
  const counts = Object.values(result.rows)
  const rows = counts.reduce((sum, count) => sum + count, 0)
  const path = keptPath(result.kept)

  return (
    <Callout tone="success" icon={CircleCheck} role="status">
      <div className="grid gap-2">
        <p>
          <Subject status={status} /> به حالت پشتیبان برگشت: {formatNumber(rows)} ردیف در {formatNumber(counts.length)} جدول.
        </p>
        <NotWhole tables={result.left_out}>این ردیف‌ها برنگشتند، چون به چیزی وابسته بودند که در پشتیبان نبود:</NotWhole>
        <NotWhole tables={result.unlinked}>این ردیف‌ها برگشتند، ولی به چیزی اشاره می‌کردند که در پشتیبان نبود و جایش خالی ماند:</NotWhole>
        <p>
          حالت پیش از بازگردانی نگه داشته شد:{' '}
          <bdi dir="ltr" className="break-all">
            {result.kept}
          </bdi>
        </p>
        <div>
          <Button variant="secondary" size="sm" icon={Download} busy={saving(path)} onClick={() => save({ path, fallback: result.kept })}>
            دریافت حالت قبل
          </Button>
        </div>
      </div>
    </Callout>
  )
}
