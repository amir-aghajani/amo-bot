import { useState } from 'react'
import { CircleCheck, CircleMinus, CircleX, FlaskConical, TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { FormError } from '@/components/form-footer'
import type { RecipeHost } from '@/components/servers/custom-recipe/host'
import { refusalWords, SectionIntro } from '@/components/servers/custom-recipe/parts'
import { StepView } from '@/components/servers/custom-recipe/step-view'
import { Button } from '@/components/ui/button'
import type { CustomPanelStep } from '@/lib/api-types'
import { stepLabel } from '@/lib/custom-panel/trial'
import { isolate } from '@/lib/direction'
import { messageOf } from '@/lib/failure'
import { cn } from '@/lib/utils'

/**
 * «آزمایش کامل»: the whole draft run on the real panel — sign in, make a test user, read, change, switch off and on,
 * reset, rotate, list, delete — each step listed as passed, failed or skipped, and opened to its request and answer. A run
 * that passed keeps its pass while the recipe, address and delivery stay as it ran on: the save then makes the server
 * sellable.
 */
export function TrialSection({ host }: { host: RecipeHost | undefined }) {
  if (!host) return <SectionIntro>آزمایش کامل در فرم سرور اجرا می‌شود.</SectionIntro>
  const { busy, held, result, failure, pass, run } = host.trial
  const failed = result?.steps.find((step) => !step.ok && !step.skipped)

  return (
    <div className="grid grid-cols-1 gap-4">
      <SectionIntro>
        همه درخواست‌ها روی خود پنل آزمایش می‌شوند: یک کاربر آزمایشی ساخته، خوانده، ویرایش، خاموش و روشن و در آخر حذف می‌شود. تا این آزمایش با دستورها، آدرس و تحویل سرویس فعلی موفق نشود، این سرور قابل
        فروش نیست.
      </SectionIntro>

      <div className="flex flex-wrap items-center gap-3">
        {/* Held, not disabled, while a connection test, a save or a try runs: the button keeps the focus. */}
        <Button variant="secondary" icon={FlaskConical} busy={busy} aria-disabled={held} onClick={run}>
          اجرای آزمایش کامل
        </Button>
        {busy && <span className="text-footnote text-muted-foreground">آزمایش در حال اجراست؛ چند درخواست پشت سر هم به پنل فرستاده می‌شود.</span>}
      </div>

      {failure && <FormError message={failure.status === 422 ? `آزمایش اجرا نشد؛ این‌ها را در فرم درست کنید:\n${refusalWords(failure)}` : messageOf(failure)} failure={failure} />}

      {result && !busy && (
        <div className="grid gap-3">
          {pass === 'kept' ? (
            <Callout tone="success" icon={CircleCheck} role="status">
              همه مرحله‌ها موفق بود. با ذخیره، این سرور قابل فروش می‌شود.
            </Callout>
          ) : pass === 'stale' ? (
            <Callout tone="warning" icon={TriangleAlert} role="status">
              آزمایش موفق بود، ولی دستورها، آدرس پنل یا تحویل سرویس بعد از آن عوض شده؛ دوباره آزمایش کنید.
            </Callout>
          ) : (
            <Callout tone="danger" icon={CircleX} role="status">
              <span className="whitespace-pre-line">{failed ? `آزمایش در مرحله «${stepLabel(failed.step)}» ناموفق بود.${failed.problem ? `\n${failed.problem}` : ''}` : 'آزمایش موفق نبود.'}</span>
            </Callout>
          )}
          {result.test_user !== null && !result.ok && (
            <p className="text-footnote text-muted-foreground">کاربر آزمایشی {isolate(result.test_user)} ساخته شده بود؛ اگر مرحله حذف ناموفق است، آن را در خود پنل حذف کنید.</p>
          )}
          <ol className="grid gap-1.5">
            {result.steps.map((step, index) => (
              <StepRow key={`${step.step}-${index}`} step={step} />
            ))}
          </ol>
        </div>
      )}
    </div>
  )
}

/** One step: passed, failed or skipped, its problem, and its request and answer behind a press. */
function StepRow({ step }: { step: CustomPanelStep }) {
  const [open, setOpen] = useState(!step.ok && !step.skipped)
  const Icon = step.skipped ? CircleMinus : step.ok ? CircleCheck : CircleX
  const state = step.skipped ? 'انجام نشد' : step.ok ? 'موفق' : 'ناموفق'
  const inspectable = step.request !== null || step.status !== null

  return (
    <li className="grid gap-2 rounded-lg border border-border px-3 py-2">
      <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
        <Icon className={cn('size-4 shrink-0', step.skipped ? 'text-faint' : step.ok ? 'text-success' : 'text-danger')} aria-hidden />
        <span className={cn('text-body', step.skipped && 'text-muted-foreground')}>{stepLabel(step.step)}</span>
        <span className="sr-only">: {state}</span>
        {step.status !== null && (
          <bdi dir="ltr" className="text-caption text-muted-foreground">
            HTTP {step.status}
          </bdi>
        )}
        {inspectable && (
          <Button variant="link" size="sm" className="ms-auto" aria-expanded={open} onClick={() => setOpen(!open)}>
            {open ? 'بستن' : 'درخواست و جواب'}
          </Button>
        )}
      </div>
      {step.problem && <p className="text-footnote whitespace-pre-line text-danger">{step.problem}</p>}
      {open && inspectable && <StepView step={step} />}
    </li>
  )
}
