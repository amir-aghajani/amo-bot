import { useEffect, useState } from 'react'
import { useMutation, useMutationState, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query'
import { Circle, CircleAlert, CircleCheck, Download, LoaderCircle, RotateCw, Undo2 } from 'lucide-react'
import { Callout } from '@/components/callout'
import { ConfirmModal } from '@/components/confirm-modal'
import { FormError } from '@/components/form-footer'
import { ReadFailure, useReadFailure } from '@/components/page'
import { ProgressBar } from '@/components/progress-bar'
import { useSectionShown } from '@/components/sectioned-page'
import { TextLink } from '@/components/text-link'
import { Button } from '@/components/ui/button'
import { Card, CardAction, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { api, unanswered } from '@/lib/api'
import type { ReleaseInfo, UpdateResponse, UpdateRun, UpdateStep } from '@/lib/api-types'
import { messageOf } from '@/lib/failure'
import { formatDate, formatPercent, timeAgo } from '@/lib/format'
import { updateQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'
import { reloadForNewBuild } from '@/lib/stale-build'

/** The page's words over the section: what an update here is, and is not. */
export const UPDATE_DESCRIPTION = 'نسخه تازه AmoBot از GitHub، با یک دکمه. فقط نسخه‌ای نصب می‌شود که امضای سازنده AmoBot را دارد؛ تنظیمات و فایل‌های فروشگاه دست نمی‌خورند.'

/** The update by hand — a host the shop cannot update itself on: the guide's page. */
const BY_HAND = 'https://github.com/amir-aghajani/amo-bot/wiki/Upgrading'

/** An update's steps, in the order a run takes them, worded for the owner. */
const STEPS: { step: UpdateStep; title: string }[] = [
  { step: 'download', title: 'دانلود و بررسی امضا' },
  { step: 'extract', title: 'باز کردن بسته' },
  { step: 'preflight', title: 'بررسی هاست' },
  { step: 'install', title: 'نصب' },
]

/** The loop of steps, by name: it goes on when the section goes, and the section come back finds it. */
const DRIVE = ['update', 'drive']

/** How often the run is read again after a step that got no answer: the host may still be at it. */
const LOST_STEP_MS = 5_000

const STEP_NO_ANSWER =
  'جوابی نرسید و معلوم نیست این مرحله تمام شد یا نه؛ شاید هنوز روی هاست در حال انجام باشد. وضعیت خودکار دوباره خوانده می‌شود. اگر تا یک دقیقه دیگر به‌روزرسانی تمام نشد، «تلاش دوباره» را بزنید؛ از همان‌جا که مانده ادامه پیدا می‌کند.'

/** Whether a run is under way: a step of it still to take. */
export function underWay(run: UpdateRun | null): boolean {
  return run !== null && run.step !== 'done' && run.step !== 'rolled_back'
}

/**
 * «به‌روزرسانی»: the running version, the newest release and its notes, and the one-press update — driven one step per
 * request (a shared host gives a request half a minute) until installed, then the page reloads on the new build. A failed
 * step offers a retry (and a cancel before the install starts); a done update can be rolled back while the server allows.
 * A step, or a rollback, whose answer was lost is read again until it is known, and once over ends as an answered one.
 */
export function UpdateSection() {
  const queryClient = useQueryClient()
  const shown = useSectionShown()
  // The last loop of steps, this section's or one it left running.
  const driven = useMutationState({ filters: { mutationKey: DRIVE }, select: (mutation) => mutation.state }).at(-1)
  const driving = driven?.status === 'pending'
  const stepError = driven?.status === 'error' ? driven.error : null
  const lost = unanswered(stepError)
  const read = useQuery({ ...updateQuery, enabled: shown, refetchInterval: (query) => (lost && underWay(query.state.data?.run ?? null) ? LOST_STEP_MS : false) })
  const failure = useReadFailure(read)
  const [asking, setAsking] = useState<'start' | 'rollback' | null>(null)
  const put = (answer: UpdateResponse) => queryClient.setQueryData(updateQuery.queryKey, answer.update)
  const readAgain = () => void queryClient.invalidateQueries({ queryKey: updateQuery.queryKey })

  // The run taken a step a request until it is over — or a step is refused: what the refusal left is read again then.
  const drive = useMutation({
    mutationKey: DRIVE,
    mutationFn: async () => {
      for (;;) {
        const answer = await api.post('/system/update/step')
        put(answer)
        if (!underWay(answer.update.run)) return answer.update.run
      }
    },
    meta: { quiet: true },
    onSuccess: (run) => {
      if (run?.step === 'done') finish(queryClient)
    },
    onError: readAgain,
  })
  const check = useMutation({ mutationFn: () => api.post('/system/update/check'), onSuccess: put })
  const start = useMutation({
    mutationFn: (version: string) => api.post('/system/update/start', { version }),
    meta: { quiet: true },
    onSuccess: (answer) => {
      put(answer)
      setAsking(null)
      drive.mutate()
    },
    // With no answer it may have begun: the run read then takes the question's place.
    onError: readAgain,
  })
  const cancel = useMutation({ mutationFn: () => api.post('/system/update/cancel'), onSuccess: put, onError: readAgain })
  const rollback = useMutation({
    mutationFn: () => api.post('/system/update/rollback'),
    meta: { quiet: true },
    onSuccess: (answer) => {
      put(answer)
      setAsking(null)
      finish(queryClient)
    },
    onError: readAgain,
  })
  // Over, though the request that ended it failed here: its answer was lost, or another tab was first.
  const step = read.data?.run?.step
  const over = (stepError !== null && step === 'done') || (rollback.error !== null && step === 'rolled_back')
  useEffect(() => {
    if (over) finish(queryClient)
  }, [over, queryClient])
  const ask = (what: 'start' | 'rollback') => {
    start.reset()
    rollback.reset()
    setAsking(what)
  }

  const update = read.data
  if (!update) {
    return failure.error ? <ReadFailure what="وضعیت به‌روزرسانی" failure={failure} /> : <Skeleton className="h-48 w-full rounded-xl" aria-busy="true" aria-label="در حال بارگذاری وضعیت به‌روزرسانی" />
  }
  const { latest, run } = update
  // What was asked is done, or no longer possible: the question goes (state adjusted during render).
  if ((asking === 'start' && underWay(run)) || (asking === 'rollback' && run?.step !== 'done')) setAsking(null)

  return (
    <>
      <ReadFailure what="وضعیت به‌روزرسانی" failure={failure} />
      <Card>
        <CardHeader>
          <CardHeading>
            <CardTitle className="text-heading">به‌روزرسانی</CardTitle>
            <CardDescription>
              نسخه <bdi dir="ltr">{update.current}</bdi> روی این فروشگاه است. {update.checked_at ? `آخرین بررسی: ${timeAgo(update.checked_at)}` : 'هنوز بررسی نشده است.'}
            </CardDescription>
          </CardHeading>
          <CardAction>
            <Button variant="secondary" icon={RotateCw} busy={check.isPending} onClick={() => check.mutate()}>
              بررسی دوباره
            </Button>
          </CardAction>
        </CardHeader>
        <CardContent className="grid gap-4">
          <NewestRelease latest={latest} checked={update.checked_at !== null} newer={update.available || (underWay(run) && latest?.version !== update.current)} />
          {update.mismatch && (
            <Callout tone="danger" icon={CircleAlert}>
              {update.mismatch}
            </Callout>
          )}
          {update.missing_keys && (
            <Callout tone="warning" icon={CircleAlert}>
              <p className="font-medium">بعضی محافظ‌های دیتابیس ساخته نشد</p>
              <p className="whitespace-pre-line">{update.missing_keys}</p>
            </Callout>
          )}
          {update.blocker && (
            <Callout tone="warning" icon={CircleAlert}>
              {update.blocker}{' '}
              <TextLink inline href={BY_HAND}>
                راهنمای به‌روزرسانی دستی
              </TextLink>
            </Callout>
          )}
          {update.available && latest && !update.blocker && (
            <div>
              <Button icon={Download} onClick={() => ask('start')}>
                به‌روزرسانی به نسخه <bdi dir="ltr">{latest.version}</bdi>
              </Button>
            </div>
          )}
        </CardContent>
      </Card>

      {run && (
        <RunCard run={run} driving={driving} error={stepError} onDrive={() => drive.mutate()} cancelling={cancel.isPending} onCancel={() => cancel.mutate()} onRollback={() => ask('rollback')} />
      )}

      <ConfirmModal
        open={asking === 'start' && latest !== null}
        onClose={() => setAsking(null)}
        title={`به‌روزرسانی به نسخه ${latest?.version ?? ''}`}
        confirmLabel="به‌روزرسانی"
        pending={start.isPending}
        failure={start.error}
        onConfirm={() => latest && start.mutate(latest.version)}
      >
        پیش از به‌روزرسانی از دیتابیس نسخه پشتیبان بگیرید. فایل‌های نسخه تازه از GitHub دانلود و امضایشان بررسی می‌شود، بعد فایل‌های برنامه عوض می‌شوند؛ در این چند لحظه فروشگاه به همه درخواست‌ها جواب
        «در حال به‌روزرسانی» می‌دهد. تنظیمات (config.php) و فایل‌های پوشه storage دست نمی‌خورند.
      </ConfirmModal>
      <ConfirmModal
        open={asking === 'rollback' && run !== null}
        onClose={() => setAsking(null)}
        title={`بازگرداندن نسخه ${run?.from ?? ''}`}
        confirmLabel="بازگرداندن"
        destructive
        pending={rollback.isPending}
        failure={rollback.error}
        onConfirm={() => rollback.mutate()}
      >
        {`نسخه ${run?.version ?? ''} برداشته می‌شود و نسخه ${run?.from ?? ''} که پیش از به‌روزرسانی روی فروشگاه بود برمی‌گردد؛ در این چند لحظه فروشگاه به همه درخواست‌ها جواب «در حال به‌روزرسانی» می‌دهد.`}
      </ConfirmModal>
    </>
  )
}

/** An update or its rollback is over: the page is reloaded on the build in place — or, reloaded a moment ago, asks again whether the shop is open, as this screen may stand alone. */
function finish(queryClient: QueryClient): void {
  if (!reloadForNewBuild()) void queryClient.invalidateQueries({ queryKey: queryKeys.app })
}

/** The newest release as last read: its version, when it came out and its notes (plain text, as written, each paragraph in its own direction) — or that none is `newer` than the running version. Nothing before the first check: no release read is not "none published". */
function NewestRelease({ latest, checked, newer }: { latest: ReleaseInfo | null; checked: boolean; newer: boolean }) {
  if (latest === null) return checked ? <p className="text-body text-muted-foreground">نسخه‌ای منتشر نشده است.</p> : null
  if (!newer) return <p className="text-body text-muted-foreground">این تازه‌ترین نسخه است.</p>

  return (
    <div className="grid gap-2">
      <p className="text-body">
        نسخه <bdi dir="ltr">{latest.version}</bdi> منتشر شده است{latest.published_at && <span className="text-muted-foreground"> · {formatDate(latest.published_at, { dateStyle: 'medium' })}</span>}.
      </p>
      {latest.notes && (
        <div
          dir="auto"
          role="region"
          aria-label="یادداشت‌های نسخه"
          tabIndex={0}
          className="max-h-64 overflow-y-auto rounded-lg border border-border bg-fill px-3 py-2.5 text-start text-footnote wrap-anywhere whitespace-pre-line [unicode-bidi:plaintext]"
        >
          {latest.notes}
        </div>
      )}
      {latest.notes_cut && <p className="text-footnote text-muted-foreground">یادداشت‌های این نسخه ادامه دارد؛ بقیه‌اش را در صفحه نسخه در GitHub بخوانید.</p>}
      <TextLink href={latest.url} className="w-fit text-footnote">
        این نسخه در GitHub
      </TextLink>
    </div>
  )
}

interface RunCardProps {
  run: UpdateRun
  /** A step of it is being taken now. */
  driving: boolean
  /** Why the last step this screen asked for was refused. */
  error: unknown
  onDrive: () => void
  cancelling: boolean
  onCancel: () => void
  onRollback: () => void
}

/** The update under way — its steps, how far the one at hand is, a refusal and the ways on — or the last one, over. */
function RunCard({ run, driving, error, onDrive, cancelling, onCancel, onRollback }: RunCardProps) {
  const refusal = error ? (unanswered(error) ? STEP_NO_ANSWER : messageOf(error)) : run.error

  if (run.step === 'rolled_back') {
    return (
      <Callout tone="info" role="status">
        نسخه <bdi dir="ltr">{run.version}</bdi> برداشته شد و نسخه <bdi dir="ltr">{run.from}</bdi> برگشت ({formatDate(run.finished_at)}).
      </Callout>
    )
  }
  if (run.step === 'done') {
    return (
      <Callout tone="success" icon={CircleCheck} role="status">
        <div className="grid gap-2">
          <span>
            فروشگاه از نسخه <bdi dir="ltr">{run.from}</bdi> به نسخه <bdi dir="ltr">{run.version}</bdi> به‌روز شد ({formatDate(run.finished_at)}).
          </span>
          {run.rollback && (
            <div>
              <Button variant="secondary" size="sm" icon={Undo2} onClick={onRollback}>
                بازگرداندن نسخه قبلی
              </Button>
            </div>
          )}
        </div>
      </Callout>
    )
  }

  const at = STEPS.findIndex(({ step }) => step === run.step)

  return (
    <Card>
      <CardHeader>
        <CardHeading>
          <CardTitle className="text-heading">
            به‌روزرسانی به نسخه <bdi dir="ltr">{run.version}</bdi>
          </CardTitle>
          <CardDescription>تا پایان کار این صفحه را باز نگه دارید؛ هر مرحله یک درخواست است و اگر بسته شود، از همان‌جا ادامه می‌دهید.</CardDescription>
        </CardHeading>
      </CardHeader>
      <CardContent className="grid gap-4">
        <ol className="grid gap-2" aria-label="مرحله‌های به‌روزرسانی">
          {STEPS.map(({ step, title }, index) => (
            <li key={step} className="flex items-center gap-2.5 text-body" aria-current={index === at ? 'step' : undefined}>
              <StepMark state={index < at ? 'done' : index > at ? 'waiting' : driving ? 'working' : refusal ? 'refused' : 'waiting'} />
              <span className={index === at ? 'font-medium' : 'text-muted-foreground'}>{title}</span>
              {index === at && run.progress > 0 && <span className="text-footnote text-muted-foreground">{formatPercent(run.progress)}</span>}
            </li>
          ))}
        </ol>
        {run.progress > 0 && <ProgressBar label={run.step === 'install' ? 'به‌روزرسانی دیتابیس' : 'باز کردن بسته'} value={run.progress} max={100} />}
        {run.step === 'install' && driving && (
          <p className="text-footnote text-muted-foreground">اگر سفارش‌های فروشگاه زیاد باشد، به‌روزرسانی دیتابیس چند دقیقه طول می‌کشد؛ کار خودش تا آخر جلو می‌رود و لازم نیست چیزی بزنید.</p>
        )}
        {!driving && <FormError message={refusal} failure={error ?? undefined} />}
        <div className="flex flex-wrap gap-2">
          <Button icon={RotateCw} busy={driving} onClick={onDrive}>
            {refusal ? 'تلاش دوباره' : 'ادامه به‌روزرسانی'}
          </Button>
          {run.cancel && !driving && (
            <Button variant="secondary" busy={cancelling} onClick={onCancel}>
              لغو به‌روزرسانی
            </Button>
          )}
        </div>
      </CardContent>
    </Card>
  )
}

/** A step's mark: done, being taken, refused, or still to come. */
function StepMark({ state }: { state: 'done' | 'working' | 'refused' | 'waiting' }) {
  switch (state) {
    case 'done':
      return <CircleCheck className="size-4 shrink-0 text-success" aria-label="انجام شد" />
    case 'working':
      return <LoaderCircle className="size-4 shrink-0 text-selected motion-safe:animate-spin" aria-label="در حال انجام" />
    case 'refused':
      return <CircleAlert className="size-4 shrink-0 text-danger" aria-label="متوقف شد" />
    default:
      return <Circle className="size-4 shrink-0 text-faint" aria-label="مانده" />
  }
}
