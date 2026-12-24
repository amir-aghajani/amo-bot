import { useState } from 'react'
import { CircleCheck, CircleMinus, CircleX, Download, FlaskConical, TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { Field } from '@/components/field'
import { FormError } from '@/components/form-footer'
import { useHoldOpen } from '@/components/modal'
import type { RecipeHost } from '@/components/servers/custom-recipe/host'
import { refusalWords, SectionIntro } from '@/components/servers/custom-recipe/parts'
import { StepView } from '@/components/servers/custom-recipe/step-view'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { CustomPanelStep } from '@/lib/api-types'
import { pages, sellsPackages, type Recipe } from '@/lib/custom-panel/recipe'
import { packagesRead, packageToTry, stepLabel, type PackageOffer } from '@/lib/custom-panel/trial'
import { isolate } from '@/lib/direction'
import { messageOf } from '@/lib/failure'
import { formatNumber, listed } from '@/lib/format'
import { packageTerms } from '@/lib/packages'
import { useProbe } from '@/lib/use-probe'
import { cn } from '@/lib/utils'

/**
 * «آزمایش کامل»: the whole draft run on the real panel — sign in, make a test user, read, change, switch off and on,
 * reset, rotate, list, delete; a package panel's on a package picked from its catalogue, once its cost is agreed —
 * each step listed as passed, failed or skipped, and opened to its request and answer. A run that passed keeps its pass
 * while the recipe, address and delivery stay as it ran on: the save then makes the server sellable. Beside it,
 * «بدون آزمایش کامل بفروش»: the save makes it sellable without one, once its read-only checks of the panel pass.
 */
export function TrialSection({ recipe, host, id }: { recipe: Recipe; host: RecipeHost | undefined; id: string }) {
  if (!host) return <SectionIntro>آزمایش کامل در فرم سرور اجرا می‌شود.</SectionIntro>
  return <Trial recipe={recipe} host={host} id={id} />
}

/** A package's terms in a line — its traffic, days and devices, as the server's page says them —, and its price. */
function termsOf({ title, totalBytes, days, ipLimit, price }: PackageOffer): string {
  const terms = packageTerms({ title, total_bytes: totalBytes, days, ip_limit: ipLimit, price })
  return price === null ? terms : `${terms} · قیمت ${isolate(price)}`
}

function Trial({ recipe, host, id }: { recipe: Recipe; host: RecipeHost; id: string }) {
  const { busy, held, result, failure, pass, run } = host.trial
  const failed = result?.steps.find((step) => !step.ok && !step.skipped)
  const packages = sellsPackages(recipe)
  // A package panel's run buys a real package and renews it once: the package picked and the cost agreed, each time.
  // Another panel's address typed since, it is none of that panel's: its key there may be another package's.
  const [pick, setPick] = useState<{ offer: PackageOffer | null; address: string } | null>(null)
  const picked = pick?.address === host.address ? pick.offer : null
  const [agreed, setAgreed] = useState(false)
  const ready = !packages || (picked !== null && agreed)

  const start = () => {
    if (held || busy || !ready) return
    if (packages && picked) {
      // Agreed for this run alone: another run asks again.
      setAgreed(false)
      run({ package: picked.key, confirm_cost: true })
    } else {
      run()
    }
  }

  return (
    <div className="grid grid-cols-1 gap-4">
      <SectionIntro>
        {packages
          ? 'همه درخواست‌ها روی خود پنل آزمایش می‌شوند: پکیج‌ها خوانده می‌شوند و یک کاربر آزمایشی روی پکیجی که انتخاب می‌کنید ساخته، خوانده، تمدید، خاموش و روشن و در آخر حذف می‌شود؛ ویرایش مشخصات و افزودن یک روز هم، وقتی درخواستشان هست. تا این آزمایش با دستورها، آدرس و تحویل سرویس فعلی موفق نشود، این سرور فروخته نمی‌شود؛ مگر «بدون آزمایش کامل بفروش» را بزنید.'
          : 'همه درخواست‌ها روی خود پنل آزمایش می‌شوند: یک کاربر آزمایشی ساخته، خوانده، ویرایش، خاموش و روشن و در آخر حذف می‌شود. تا این آزمایش با دستورها، آدرس و تحویل سرویس فعلی موفق نشود، این سرور فروخته نمی‌شود؛ مگر «بدون آزمایش کامل بفروش» را بزنید.'}
      </SectionIntro>

      {packages && (
        <PackagePick
          key={host.address}
          id={id}
          host={host}
          paged={pages(recipe.requests.packages)}
          addsDays={recipe.requests.add_days !== undefined}
          picked={picked}
          onPick={(offer) => {
            setPick({ offer, address: host.address })
            setAgreed(false)
          }}
          agreed={agreed}
          onAgree={setAgreed}
        />
      )}

      <div className="flex flex-wrap items-center gap-3">
        {/* Held, not disabled, while a connection test, a save or a try runs — or a package run lacks its package or
            the cost agreed: the button keeps the focus. */}
        <Button variant="secondary" icon={FlaskConical} busy={busy} aria-disabled={held || !ready} onClick={start}>
          اجرای آزمایش کامل
        </Button>
        {busy && <span className="text-footnote text-muted-foreground">آزمایش در حال اجراست؛ چند درخواست پشت سر هم به پنل فرستاده می‌شود.</span>}
        {!busy && !ready && <span className="text-footnote text-muted-foreground">پکیج را انتخاب و هزینه را تایید کنید.</span>}
      </div>

      <Untried recipe={recipe} host={host} id={id} />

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
              <span className="whitespace-pre-line">
                {failed ? `آزمایش در مرحله «${stepLabel(failed.step, packages)}» ناموفق بود.${failed.problem ? `\n${failed.problem}` : ''}` : 'آزمایش موفق نبود.'}
              </span>
            </Callout>
          )}
          {result.test_user !== null && !result.ok && (
            <p className="text-footnote text-muted-foreground">کاربر آزمایشی {isolate(result.test_user)} ساخته شده بود؛ اگر مرحله حذف ناموفق است، آن را در خود پنل حذف کنید.</p>
          )}
          <ol className="grid gap-1.5">
            {result.steps.map((step, index) => (
              <StepRow key={`${step.step}-${index}`} step={step} packages={packages} />
            ))}
          </ol>
        </div>
      )}
    </div>
  )
}

/** What the save checks on the panel before it sells untried, in a phrase: the connection, the packages and the credit where the recipe reads them. */
function checkedWords(recipe: Recipe): string {
  const besides = [...(sellsPackages(recipe) ? ['پکیج‌ها'] : []), ...(recipe.requests.balance !== undefined ? ['اعتبار پنل'] : [])]
  return besides.length === 0 ? 'اتصال پنل' : listed(['اتصال', ...besides])
}

/**
 * «بدون آزمایش کامل بفروش»: the save makes the server sellable without a full test run — what a mistake in the recipe
 * then costs said plainly, what the save checks on the panel first (read-only), and what a blocked account on the panel
 * means then; a check that failed is said here too, as the save's refusal of it. A server a pass of the draft sells
 * already is told so instead: there is nothing to tick.
 */
function Untried({ recipe, host, id }: { recipe: Recipe; host: RecipeHost; id: string }) {
  const { checked, set, error, checking, passed } = host.untried
  const packages = sellsPackages(recipe)

  if (passed) {
    return <p className="text-footnote text-muted-foreground">آزمایش کامل با همین دستورها، آدرس پنل و تحویل سرویس موفق بوده و سرور با همان فروخته می‌شود؛ «بدون آزمایش کامل بفروش» لازم نیست.</p>
  }

  return (
    <div className="grid gap-3 rounded-xl border border-border p-3">
      <div className="flex items-start gap-2">
        <Checkbox id={`${id}-untried`} className="mt-0.5" checked={checked} onCheckedChange={(value) => set(value === true)} aria-describedby={`${id}-untried-hint`} />
        <Label htmlFor={`${id}-untried`} className="grid gap-1 leading-relaxed font-normal">
          <span>بدون آزمایش کامل بفروش</span>
          <span id={`${id}-untried-hint`} className="text-footnote text-muted-foreground">
            {packages ? 'برای وقتی که نمی‌خواهید آزمایش کامل اجرا شود؛ روی این پنل، آزمایش کامل یک پکیج واقعی می‌خرد و یک بار تمدیدش می‌کند.' : 'برای وقتی که نمی‌خواهید آزمایش کامل اجرا شود.'}
          </span>
        </Label>
      </div>
      {checked && (
        <Callout tone="warning" icon={TriangleAlert} className="text-footnote leading-relaxed">
          بدون آزمایش کامل، اگر دستورها اشتباهی داشته باشند، در اولین خرید یا تمدید یک مشتری معلوم می‌شود. پیش از ذخیره، {checkedWords(recipe)} بررسی می‌شود (چیزی روی پنل ساخته یا خریده نمی‌شود)؛ اگر
          ناموفق باشد، ذخیره انجام نمی‌شود.
          {recipe.requests.balance !== undefined && ' اگر حساب فروشگاه در پنل مسدود باشد، سرور ذخیره می‌شود ولی تا پرداخت صورتحساب فروخته نمی‌شود.'}
        </Callout>
      )}
      {checking && (
        <span role="status" className="text-footnote text-muted-foreground">
          در حال بررسی {checkedWords(recipe)}؛ ممکن است تا یک دقیقه و نیم طول بکشد.
        </span>
      )}
      <FormError message={error} />
    </div>
  )
}

interface PackagePickProps {
  id: string
  host: RecipeHost
  /** The packages request pages: a try reads its first page alone. */
  paged: boolean
  /** The run adds a day: a package of limited traffic is wanted. */
  addsDays: boolean
  picked: PackageOffer | null
  onPick: (offer: PackageOffer | null) => void
  agreed: boolean
  onAgree: (agreed: boolean) => void
}

/**
 * The package a package panel's run buys: the catalogue fetched from the panel by a try of «خواندن پکیج‌ها», one picked
 * with its terms beside it, and its cost agreed — a package bought once and renewed once on the shop's credit.
 */
function PackagePick({ id, host, paged, addsDays, picked, onPick, agreed, onAgree }: PackagePickProps) {
  const fetcher = useProbe(() => host.tryRequest('packages', ''))
  useHoldOpen(fetcher.busy)
  const [step, setStep] = useState<CustomPanelStep | null>(null)
  const offers = packagesRead(step)

  const fetchPackages = async () => {
    if (fetcher.busy || host.tryHeld) return
    const answered = await fetcher.run()
    if (answered === undefined) return
    setStep(answered)
    onPick(packageToTry(packagesRead(answered), picked?.key ?? null, addsDays))
  }

  return (
    <div className="grid gap-3 rounded-xl border border-border p-3">
      <div className="flex flex-wrap items-center gap-2">
        <Button variant="secondary" icon={Download} busy={fetcher.busy} aria-disabled={host.tryHeld} onClick={() => void fetchPackages()}>
          گرفتن پکیج‌ها از پنل
        </Button>
        <span className="text-footnote text-muted-foreground">
          {paged ? 'فقط صفحه اول پکیج‌ها با درخواست «خواندن پکیج‌ها» گرفته می‌شود؛ چیزی خریده نمی‌شود.' : 'با درخواست «خواندن پکیج‌ها» گرفته می‌شوند؛ چیزی خریده نمی‌شود.'}
        </span>
      </div>
      {fetcher.failure && <FormError message={refusalWords(fetcher.failure)} failure={fetcher.failure} />}
      {step && !step.ok && <p className="text-footnote whitespace-pre-line text-danger">{step.problem ?? 'درخواست موفق نبود.'}</p>}
      {step?.ok && offers.length === 0 && <p className="text-footnote text-warning">پکیجی خوانده نشد؛ جای پکیج‌ها را در «خواندن جواب» › «پکیج‌ها» بررسی کنید.</p>}

      {offers.length > 0 && (
        <Field id={`${id}-package`} label="پکیج آزمایش" hint={picked ? termsOf(picked) : `${formatNumber(offers.length)} پکیج خوانده شد.`}>
          {(control) => (
            <Select value={picked?.key ?? ''} onValueChange={(key) => onPick(offers.find((offer) => offer.key === key) ?? null)}>
              <SelectTrigger {...control} className="w-full sm:max-w-md">
                <SelectValue placeholder="یک پکیج انتخاب کنید" />
              </SelectTrigger>
              <SelectContent>
                {offers.map((offer) => (
                  <SelectItem key={offer.key} value={offer.key} hint={termsOf(offer)}>
                    <bdi>{offer.title}</bdi>
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
        </Field>
      )}

      {offers.length > 0 && addsDays && <p className="text-footnote text-muted-foreground">بعضی پنل‌ها به پکیج نامحدود روز اضافه نمی‌کنند؛ برای آزمایش پکیجی با حجم محدود انتخاب کنید.</p>}

      {picked && (
        <div className="flex items-start gap-2">
          <Checkbox id={`${id}-cost`} className="mt-0.5" checked={agreed} onCheckedChange={(checked) => onAgree(checked === true)} />
          <Label htmlFor={`${id}-cost`} className="leading-relaxed font-normal">
            <span>
              این آزمایش یک بار پکیج «<bdi>{picked.title}</bdi>» را می‌خرد و یک بار تمدیدش می‌کند؛ هزینه هر دو از اعتبار فروشگاه در پنل کم می‌شود.
            </span>
          </Label>
        </div>
      )}
    </div>
  )
}

/** One step: passed, failed or skipped, its problem, and its request and answer behind a press. */
function StepRow({ step, packages }: { step: CustomPanelStep; packages: boolean }) {
  const [open, setOpen] = useState(!step.ok && !step.skipped)
  const Icon = step.skipped ? CircleMinus : step.ok ? CircleCheck : CircleX
  const state = step.skipped ? 'انجام نشد' : step.ok ? 'موفق' : 'ناموفق'
  const inspectable = step.request !== null || step.status !== null || (step.read !== null && Object.keys(step.read).length > 0)

  return (
    <li className="grid gap-2 rounded-lg border border-border px-3 py-2">
      <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
        <Icon className={cn('size-4 shrink-0', step.skipped ? 'text-faint' : step.ok ? 'text-success' : 'text-danger')} aria-hidden />
        <span className={cn('text-body', step.skipped && 'text-muted-foreground')}>{stepLabel(step.step, packages)}</span>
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
