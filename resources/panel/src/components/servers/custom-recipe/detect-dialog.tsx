import { useEffect, useId, useRef, useState } from 'react'
import { Check, CircleCheck, CircleX, FileCode, FileUp, Globe, Info, Link, LoaderCircle, Plug, RotateCcw, TriangleAlert, WandSparkles, type LucideIcon } from 'lucide-react'
import { Callout } from '@/components/callout'
import { ConfirmActions } from '@/components/confirm-modal'
import { ErrorState } from '@/components/error-state'
import { FilePick, PickedFile } from '@/components/file-pick'
import { SHEET_FOOT } from '@/components/form-footer'
import { Modal, useHoldOpen } from '@/components/modal'
import type { RecipeHost } from '@/components/servers/custom-recipe/host'
import { CODE_FACE, CodeBlock, FoldCard } from '@/components/servers/custom-recipe/parts'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { useRadioGroup } from '@/components/use-radio-group'
import { api } from '@/lib/api'
import type { CustomPanelDetectRequest } from '@/lib/api-types'
import {
  addressToOffer,
  applyQuestion,
  canApply,
  DETECT_MS,
  detectFailureWords,
  detectRequest,
  DOCUMENT_ACCEPT,
  DOCUMENT_MOST,
  documentProblem,
  documentText,
  failedChecks,
  findingGroups,
  panelLine,
  unconfirmed,
  type ApplyQuestion,
  type DetectAsk,
  type DetectCheck,
  type DetectFinding,
  type DetectResult,
  type DetectSource,
  type FindingGroup,
} from '@/lib/custom-panel/detect'
import { readRecipe, type Recipe } from '@/lib/custom-panel/recipe'
import { answerShown } from '@/lib/custom-panel/trial'
import { formatBytes, formatNumber } from '@/lib/format'
import { useProbe } from '@/lib/use-probe'
import { useUnsavedGuard } from '@/lib/use-unsaved-guard'
import { cn } from '@/lib/utils'

/** «ساخت خودکار»'s request: the draft's connection with what was asked, given up when the owner cancels the wait. */
function postDetect(body: CustomPanelDetectRequest, signal: AbortSignal): Promise<DetectResult> {
  return api.post('/servers/custom/detect', body, { timeoutMs: DETECT_MS, signal })
}

interface DetectDialogProps {
  open: boolean
  onClose: () => void
  /** The server form around the editor: its draft, its address, and whether a run or a save holds it. */
  host: RecipeHost
  /** The recipe the editor holds: one of the owner's is put aside only once asked. */
  current: Recipe
  /** Takes the built recipe into the editor; `result` says what it found. */
  onApply: (recipe: Recipe, result: DetectResult) => void
}

/**
 * «ساخت خودکار»: the panel's API description — a file picked, or one found at the form's address — read by the server
 * into a recipe, with the form's credentials for a few read-only checks on the panel (never shown). The result says the
 * panel, a connector of the shop's own that speaks it, the address the recipe's paths go after, what was found,
 * guessed, to confirm and not found, and what the checks saw; the recipe goes into the editor once every part to
 * confirm is ticked.
 */
export function DetectDialog({ open, onClose, host, current, onApply }: DetectDialogProps) {
  return (
    <Modal
      open={open}
      onClose={onClose}
      size="lg"
      title="ساخت خودکار دستورها"
      description="دستورها از روی توضیح API پنل (استاندارد OpenAPI یا Swagger) ساخته می‌شود؛ شما فقط چند مورد را بررسی و تایید می‌کنید."
    >
      <DetectBody host={host} current={current} onApply={onApply} onClose={onClose} />
    </Modal>
  )
}

/** A file picked: its name and size to show, its text to send. */
interface Picked {
  name: string
  size: number
  text: string
}

/** Seconds counted while `running`, from 0 at each start: how long the wait has been. */
function useElapsed(running: boolean): number {
  const [seconds, setSeconds] = useState(0)
  const [ran, setRan] = useState(running)
  // A new wait counts from 0 (state adjusted during render, React's way to follow a prop).
  if (ran !== running) {
    setRan(running)
    if (running) setSeconds(0)
  }

  useEffect(() => {
    if (!running) return
    const timer = window.setInterval(() => setSeconds((counted) => counted + 1), 1000)
    return () => window.clearInterval(timer)
  }, [running])

  return seconds
}

function DetectBody({ host, current, onApply, onClose }: Omit<DetectDialogProps, 'open'>) {
  const id = useId()
  // The address while the form has one — nothing to pick —, else a file.
  const [source, setSource] = useState<DetectSource>(() => (host.address.trim() === '' ? 'file' : 'address'))
  const [picked, setPicked] = useState<Picked | null>(null)
  const [fileProblem, setFileProblem] = useState<string | null>(null)
  const [check, setCheck] = useState(true)
  const [result, setResult] = useState<DetectResult | null>(null)
  const [ticked, setTicked] = useState<ReadonlySet<number>>(() => new Set())
  const [asking, setAsking] = useState<ApplyQuestion | null>(null)
  const [taken, setTaken] = useState<string | null>(null)

  // What the request sends: set as it starts, read by the probe — and what the wait says it does.
  const asked = useRef<DetectAsk>({ source: 'address', check: true })
  const [waitFor, setWaitFor] = useState<{ source: DetectSource; check: boolean }>({ source, check })
  const aborter = useRef<AbortController | null>(null)
  // Left while it waits (the page left): the request goes with it.
  useEffect(() => () => aborter.current?.abort(), [])
  const probe = useProbe(() => {
    const controller = new AbortController()
    aborter.current = controller
    return postDetect(detectRequest(host.draft(), asked.current), controller.signal)
  })
  useHoldOpen(probe.busy)
  const seconds = useElapsed(probe.busy)
  // A result looked over is not dropped by the ✕, Escape or the backdrop without a question; «بستن» is asked nothing.
  // While the wait runs they do nothing (useHoldOpen): «انصراف» gives it up.
  useUnsavedGuard(result !== null && ticked.size > 0)

  // Back at the ask — a refusal, the wait given up, «از نو» —: the focus goes to the start button, not the page.
  const startButton = useRef<HTMLButtonElement>(null)
  const backToAsk = useRef(false)
  useEffect(() => {
    if (!backToAsk.current || probe.busy || result !== null) return
    backToAsk.current = false
    startButton.current?.focus()
  })

  const ready = !host.tryHeld && (source === 'file' ? picked !== null : host.address.trim() !== '')

  const pick = async (file: File) => {
    // The file picked before goes at once: a start pressed while this one is read never sends the other.
    setPicked(null)
    const problem = documentProblem(file)
    setFileProblem(problem)
    if (problem !== null) return
    let bytes: Uint8Array
    try {
      bytes = new Uint8Array(await file.arrayBuffer())
    } catch {
      // Moved or locked since it was picked: the browser could not read it.
      setFileProblem('این فایل خوانده نشد؛ دوباره انتخابش کنید.')
      return
    }
    const read = documentText(bytes)
    if ('problem' in read) {
      setFileProblem(read.problem)
      return
    }
    setPicked({ name: file.name, size: file.size, text: read.text })
  }

  const start = async () => {
    if (!ready || probe.busy) return
    asked.current = source === 'file' && picked !== null ? { source: 'file', document: picked.text, check } : { source: 'address', check }
    setWaitFor({ source: asked.current.source, check })
    backToAsk.current = true
    const data = await probe.run()
    if (data === undefined) return
    setResult(data)
    setTicked(new Set())
    setAsking(null)
    setTaken(null)
  }

  // The wait given up: the answer, whenever it comes, is dropped; the form is as it was.
  const cancel = () => {
    aborter.current?.abort()
    probe.clear()
  }

  if (probe.busy) return <Waiting source={waitFor.source} check={waitFor.check} seconds={seconds} onCancel={cancel} />

  if (result !== null) {
    // Taken with the suggested address when `address` is given: the form's first, then the editor's.
    const take = (address: string | null) => {
      if (result.recipe === null) return
      if (address !== null) host.takeAddress(address)
      onApply(readRecipe(result.recipe), result)
    }
    const apply = () => {
      if (!canApply(result, ticked)) return
      const question = applyQuestion(result, current, host.address)
      if (question === null) take(null)
      else setAsking(question)
    }
    return (
      <Outcome
        id={id}
        result={result}
        checked={waitFor.check}
        address={host.address}
        ticked={ticked}
        onTick={(index, on) => {
          setTicked((was) => {
            const next = new Set(was)
            if (on) next.add(index)
            else next.delete(index)
            return next
          })
          // A tick taken back while the second look is asked: the recipe is not taken without it.
          setAsking(null)
        }}
        taken={taken}
        onTakeAddress={(address) => {
          host.takeAddress(address)
          setTaken(address)
          // The question on screen spoke of the address the form had.
          setAsking(null)
        }}
        asking={asking}
        onApply={apply}
        onTake={take}
        onKeep={() => setAsking(null)}
        onAgain={() => {
          backToAsk.current = true
          setResult(null)
          probe.clear()
        }}
        onClose={onClose}
      />
    )
  }

  return (
    <div className="grid gap-5">
      <SourcePick
        value={source}
        onChange={(next) => {
          setSource(next)
          // What the last try said was about the other source.
          probe.clear()
        }}
      />

      {source === 'file' ? (
        <FileRow
          picked={picked}
          problem={fileProblem}
          onPick={(file) => {
            probe.clear()
            void pick(file)
          }}
        />
      ) : host.address.trim() === '' ? (
        <p className="text-footnote text-warning">آدرس پنل در فرم خالی است؛ اول آن را بنویسید.</p>
      ) : (
        <p className="text-footnote leading-relaxed text-muted-foreground">
          جاهای معمول توضیح API زیر این آدرس جستجو می‌شود:{' '}
          <bdi dir="ltr" className="wrap-anywhere text-foreground">
            {host.address.trim()}
          </bdi>
        </p>
      )}

      <div className="flex items-start gap-2">
        <Checkbox id={`${id}-check`} className="mt-0.5" checked={check} onCheckedChange={(checked) => setCheck(checked === true)} />
        <Label htmlFor={`${id}-check`} className="grid gap-0.5 font-normal">
          <span>امتحان روی خود پنل</span>
          <span className="text-footnote leading-relaxed text-muted-foreground">با اطلاعات ورود فرم، چند درخواست خواندنی به پنل فرستاده می‌شود؛ چیزی در پنل ساخته یا عوض نمی‌شود.</span>
        </Label>
      </div>

      {/* A refusal says a line a field: kept as lines. */}
      {probe.failure && <ErrorState variant="inline" error={probe.failure} description={detectFailureWords(probe.failure, waitFor)} />}

      <div className={cn('flex flex-wrap items-center gap-2 pt-1', SHEET_FOOT)}>
        {host.tryHeld && <span className="text-footnote text-muted-foreground">تا آزمایش یا ذخیره فرم تمام شود صبر کنید.</span>}
        <div className="ms-auto flex flex-wrap items-center justify-end gap-2">
          <Button variant="secondary" onClick={onClose} className="max-md:h-11">
            انصراف
          </Button>
          <Button ref={startButton} icon={WandSparkles} aria-disabled={!ready} onClick={() => void start()} className="max-md:h-11">
            ساختن دستورها
          </Button>
        </div>
      </div>
    </div>
  )
}

const SOURCES: { value: DetectSource; title: string; about: string; icon: LucideIcon }[] = [
  { value: 'file', title: 'فایل توضیح API', about: 'فایل OpenAPI یا Swagger پنل، به شکل JSON یا YAML؛ معمولا در مستندات پنل هست.', icon: FileCode },
  { value: 'address', title: 'پیدا کردن در آدرس پنل', about: 'جاهای معمول این فایل در آدرس پنل جستجو می‌شود.', icon: Globe },
]

/** The two sources side by side (one under the other on a phone): a radio group of cards, arrows moving the pick. */
function SourcePick({ value, onChange }: { value: DetectSource; onChange: (value: DetectSource) => void }) {
  const label = useId()
  const choice = useRadioGroup({ values: SOURCES.map((source) => source.value), value, onChange })

  return (
    <div className="grid gap-2">
      <p id={label} className="text-body font-medium">
        توضیح API از کجا خوانده شود؟
      </p>
      <div {...choice.group} aria-labelledby={label} className="grid gap-2.5 sm:grid-cols-2">
        {SOURCES.map(({ value: each, title, about, icon: Icon }) => {
          const selected = each === value
          return (
            <button
              key={each}
              {...choice.radio(each)}
              // Named by its title, what it does read after it.
              aria-labelledby={`${label}-${each}`}
              aria-describedby={`${label}-${each}-about`}
              className={cn(
                'flex items-start gap-3 rounded-xl border p-3.5 text-start transition-colors duration-150 outline-none focus-visible:focus-ring',
                selected ? 'border-selected bg-info-soft/40' : 'border-border hover:bg-fill',
              )}
            >
              <Icon className={cn('mt-0.5 size-5 shrink-0', selected ? 'text-selected' : 'text-muted-foreground')} aria-hidden />
              <span className="grid min-w-0 flex-1 gap-1">
                <span id={`${label}-${each}`} className="text-body font-medium">
                  {title}
                </span>
                <span id={`${label}-${each}-about`} className="text-footnote leading-relaxed text-muted-foreground">
                  {about}
                </span>
              </span>
              {selected && <Check className="mt-1 size-4 shrink-0 text-selected" aria-hidden />}
            </button>
          )
        })}
      </div>
    </div>
  )
}

/** The file to read: a button to pick it, its name and size once picked, or why it is not taken. */
function FileRow({ picked, problem, onPick }: { picked: Picked | null; problem: string | null; onPick: (file: File) => void }) {
  return (
    <div className="grid gap-2">
      <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
        {/* Its limit is judged with the rest of what a description may be (documentProblem()). */}
        <FilePick inputLabel="انتخاب فایل توضیح API" accept={DOCUMENT_ACCEPT} icon={FileUp} onPick={onPick} className="max-md:h-11">
          {picked ? 'انتخاب فایل دیگر' : 'انتخاب فایل'}
        </FilePick>
        {picked && <PickedFile file={picked} />}
      </div>
      {problem !== null && (
        <p role="alert" className="text-footnote text-danger">
          {problem}
        </p>
      )}
      {!picked && problem === null && <p className="text-footnote text-muted-foreground">فایل JSON یا YAML، تا {formatBytes(DOCUMENT_MOST)}.</p>}
    </div>
  )
}

/** The wait, up to two minutes: what is being done, how long it has been, and a way to give it up. */
function Waiting({ source, check, seconds, onCancel }: { source: DetectSource; check: boolean; seconds: number; onCancel: () => void }) {
  const doing = source === 'file' ? 'فایل خوانده می‌شود و دستورها از روی آن ساخته می‌شود' : 'جاهای معمول توضیح API در آدرس پنل جستجو می‌شود و دستورها از روی آن ساخته می‌شود'

  return (
    <div className="grid gap-5">
      <div role="status" className="flex items-start gap-3 rounded-xl border border-border p-4">
        <LoaderCircle className="mt-0.5 size-5 shrink-0 animate-spin text-muted-foreground" aria-hidden />
        <div className="grid min-w-0 gap-1.5">
          <p className="text-body font-medium">در حال ساختن دستورها…</p>
          <p className="text-footnote leading-relaxed text-muted-foreground">
            {doing}
            {check ? '؛ بعد چند درخواست خواندنی روی پنل امتحان می‌شود.' : '.'} ممکن است تا دو دقیقه طول بکشد.
          </p>
          {/* Counted aloud would be noise: the seconds are for the eye. */}
          <p className="text-footnote text-muted-foreground tabular" aria-hidden>
            {formatNumber(seconds)} ثانیه گذشته
          </p>
        </div>
      </div>
      <div className={cn('flex justify-end', SHEET_FOOT)}>
        <Button variant="secondary" onClick={onCancel} autoFocus className="max-md:h-11">
          انصراف
        </Button>
      </div>
    </div>
  )
}

interface OutcomeProps {
  id: string
  result: DetectResult
  /** The checks on the panel were asked for: their absence is said. */
  checked: boolean
  /** The form's address now: the suggested one is offered while it differs. */
  address: string
  ticked: ReadonlySet<number>
  onTick: (index: number, on: boolean) => void
  /** The suggested address once put in the form. */
  taken: string | null
  onTakeAddress: (address: string) => void
  /** What taking the recipe asks first, once pressed: the editor's own recipe put aside, the suggested address left out. */
  asking: ApplyQuestion | null
  onApply: () => void
  /** Takes the recipe — with the suggested address when it is given. */
  onTake: (address: string | null) => void
  onKeep: () => void
  onAgain: () => void
  onClose: () => void
}

/** What the server made of the description: the panel, the callouts, the findings by group, the checks and the notes. */
function Outcome({ id, result, checked, address, ticked, onTick, taken, onTakeAddress, asking, onApply, onTake, onKeep, onAgain, onClose }: OutcomeProps) {
  const heading = useRef<HTMLParagraphElement>(null)
  const applyButton = useRef<HTMLButtonElement>(null)
  const groups = findingGroups(result.findings)
  const offer = addressToOffer(result, address)
  // The form's address is blank: an address the description gives is offered for the owner to own, not as a must.
  const blank = address.trim() === ''
  const left = unconfirmed(result.findings, ticked)
  const failed = failedChecks(result)
  const applicable = canApply(result, ticked)

  // The ask and the wait are gone (drawn anew for each answer): the focus goes to what came back.
  useEffect(() => heading.current?.focus(), [])
  // The second look given up: the focus goes back to the button it came from — not when a tick or the address taken
  // ended it, which has the focus.
  const gaveUp = useRef(false)
  useEffect(() => {
    if (asking !== null || !gaveUp.current) return
    gaveUp.current = false
    applyButton.current?.focus()
  }, [asking])

  const keep = () => {
    gaveUp.current = true
    onKeep()
  }

  return (
    <div className="grid gap-5">
      <div className="grid gap-1">
        <p ref={heading} tabIndex={-1} className="text-body font-medium wrap-anywhere outline-none">
          {panelLine(result.panel)}
        </p>
        {result.source.kind === 'address' && result.source.url !== null && (
          <p className="text-footnote text-muted-foreground">
            توضیح API در این آدرس پیدا شد:{' '}
            <bdi dir="ltr" className="wrap-anywhere">
              {result.source.url}
            </bdi>
          </p>
        )}
      </div>

      {result.connector !== null && (
        <Callout tone="info" icon={Plug}>
          این پنل در فروشگاه کانکتور خودش را دارد: «<bdi>{result.connector.label}</bdi>». این فرم کانکتور را عوض نمی‌کند؛ بهتر است سرور تازه‌ای با کانکتور «<bdi>{result.connector.label}</bdi>» اضافه
          کنید، که نوشتن دستورها را لازم ندارد.
        </Callout>
      )}

      {result.recipe === null && (
        <Callout tone="danger" icon={CircleX} role="status">
          در این توضیح، درخواستی برای کاربرها پیدا نشد؛ دستورهای این پنل را باید دستی نوشت.
        </Callout>
      )}

      {offer !== null ? (
        <Callout tone="warning" icon={Link}>
          <div className="grid gap-2">
            <span>
              {blank
                ? 'آدرس پنل در فرم خالی است. توضیح API این آدرس را برای پنل می‌گوید؛ اگر آدرس پنل شماست، از آن استفاده کنید:'
                : 'آدرس پنل در فرم باید این باشد تا مسیرهای این دستورها درست کار کند:'}
            </span>
            <bdi dir="ltr" className={cn(CODE_FACE, 'block text-start text-footnote wrap-anywhere')}>
              {offer}
            </bdi>
            {result.address.note !== '' && <span className="text-footnote text-muted-foreground">{result.address.note}</span>}
            <Button
              variant="secondary"
              size="sm"
              className="w-fit"
              onClick={() => {
                onTakeAddress(offer)
                // The callout goes with the press: the focus goes to the result's head.
                heading.current?.focus()
              }}
            >
              استفاده از این آدرس
            </Button>
          </div>
        </Callout>
      ) : taken !== null ? (
        <p role="status" className="flex items-center gap-1.5 text-footnote text-success">
          <CircleCheck className="size-3.5 shrink-0" aria-hidden />
          آدرس پنل در فرم عوض شد.
        </p>
      ) : (
        result.address.note !== '' && (
          <p className="flex items-start gap-1.5 text-footnote leading-relaxed text-muted-foreground">
            <Info className="mt-[3px] size-3.5 shrink-0" aria-hidden />
            <span className="min-w-0 wrap-anywhere">{result.address.note}</span>
          </p>
        )
      )}

      {groups.map((group) => (
        <Group key={group.state} id={id} group={group} ticked={ticked} onTick={onTick} />
      ))}

      {result.checks !== null ? (
        <section className="grid gap-2" aria-labelledby={`${id}-checks`}>
          <p id={`${id}-checks`} className="text-body font-medium">
            امتحان روی پنل
          </p>
          <ol className="grid gap-1.5">
            {result.checks.map((each, index) => (
              <CheckRow key={`${each.step}-${index}`} check={each} />
            ))}
          </ol>
        </section>
      ) : (
        checked &&
        result.recipe !== null && (
          <p className="text-footnote leading-relaxed text-muted-foreground">{result.notes.length > 0 ? 'امتحانی روی پنل انجام نشد؛ دلیلش در یادداشت‌ها آمده است.' : 'امتحانی روی پنل انجام نشد.'}</p>
        )
      )}

      {result.notes.length > 0 && (
        <section className="grid gap-1.5" aria-labelledby={`${id}-notes`}>
          <p id={`${id}-notes`} className="text-body font-medium">
            یادداشت‌ها
          </p>
          <ul className="grid gap-1 text-footnote leading-relaxed text-muted-foreground">
            {result.notes.map((note) => (
              <li key={note} className="flex gap-2 wrap-anywhere">
                <span aria-hidden className="mt-[7px] size-1 shrink-0 rounded-full bg-faint" />
                <span className="min-w-0">{note}</span>
              </li>
            ))}
          </ul>
        </section>
      )}

      <div className={cn('grid gap-2 pt-1', SHEET_FOOT)}>
        {asking !== null ? (
          <AskFirst question={asking} blank={blank} onTake={onTake} onKeep={keep} />
        ) : (
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="ghost" icon={RotateCcw} onClick={onAgain} className="max-md:h-11">
              از نو
            </Button>
            <div className="ms-auto flex flex-wrap items-center justify-end gap-2">
              {result.recipe !== null && left > 0 && (
                <span className="flex items-center gap-1.5 text-footnote text-warning">
                  <TriangleAlert className="size-3.5 shrink-0" aria-hidden />
                  {left === 1 ? 'یک مورد هنوز تایید نشده' : `${formatNumber(left)} مورد هنوز تایید نشده`}
                </span>
              )}
              {/* A warning, never a hold: what failed on the panel may be the form's credentials, not the recipe. */}
              {result.recipe !== null && failed > 0 && (
                <span className="flex items-center gap-1.5 text-footnote text-warning">
                  <TriangleAlert className="size-3.5 shrink-0" aria-hidden />
                  {`${formatNumber(failed)} بررسی روی پنل ناموفق بود`}
                </span>
              )}
              <Button variant="secondary" onClick={onClose} className="max-md:h-11">
                بستن
              </Button>
              {result.recipe !== null && (
                // Held, not disabled, while a part to confirm is unticked: the press keeps the focus, the line beside says why.
                <Button ref={applyButton} icon={WandSparkles} aria-disabled={!applicable} onClick={onApply} className="max-md:h-11">
                  استفاده از این دستورها
                </Button>
              )}
            </div>
          </div>
        )}
      </div>
    </div>
  )
}

/**
 * The second look before the recipe is taken, in place of the buttons: the editor's own recipe put aside, and the
 * suggested address not in the form yet — taken with it, or the recipe alone.
 */
function AskFirst({ question, blank, onTake, onKeep }: { question: ApplyQuestion; blank: boolean; onTake: (address: string | null) => void; onKeep: () => void }) {
  const { replaces, address } = question
  if (address === null) {
    return (
      <>
        <p className="text-footnote leading-relaxed">دستورهایی که الان در ویرایشگر است کنار گذاشته می‌شود و این دستورها جایش را می‌گیرد.</p>
        <ConfirmActions confirmLabel="جایگزین کردن" focusCancel onCancel={onKeep} onConfirm={() => onTake(null)} />
      </>
    )
  }
  return (
    <>
      <div className="grid gap-1 text-footnote leading-relaxed">
        <p>
          {blank
            ? 'آدرس پنل در فرم خالی است. توضیح API این آدرس را برای پنل می‌گوید؛ اگر آدرس پنل شماست، آن را هم با دستورها بگیرید:'
            : 'آدرس پنل در فرم هنوز آدرس این دستورها نیست و بدون آن مسیرها درست کار نمی‌کنند:'}
        </p>
        <p>
          <bdi dir="ltr" className="wrap-anywhere">
            {address}
          </bdi>
        </p>
        {replaces && <p>دستورهایی هم که الان در ویرایشگر است کنار گذاشته می‌شود.</p>}
      </div>
      <div className="flex flex-wrap items-center justify-end gap-2">
        <Button variant="secondary" onClick={onKeep} autoFocus className="max-md:h-11">
          انصراف
        </Button>
        <Button variant="secondary" onClick={() => onTake(null)} className="max-md:h-11">
          فقط دستورها
        </Button>
        <Button icon={WandSparkles} onClick={() => onTake(address)} className="max-md:h-11">
          دستورها با این آدرس
        </Button>
      </div>
    </>
  )
}

/** One group of findings in a card that folds: the ones to act on open, the settled ones folded. */
function Group({ id, group, ticked, onTick }: { id: string; group: FindingGroup; ticked: ReadonlySet<number>; onTick: (index: number, on: boolean) => void }) {
  const [open, setOpen] = useState(group.state === 'confirm' || group.state === 'missing')
  const confirming = group.state === 'confirm'
  const done = group.items.filter(({ index }) => ticked.has(index)).length
  const count = confirming ? `${formatNumber(done)} از ${formatNumber(group.items.length)}` : formatNumber(group.items.length)

  return (
    <FoldCard
      open={open}
      onOpenChange={setOpen}
      title={
        <>
          <span className="text-body font-medium">{group.title}</span>
          <span className="text-footnote leading-relaxed text-muted-foreground">{group.about}</span>
        </>
      }
      aside={
        <span
          className={cn(
            'shrink-0 rounded-full px-2 py-0.5 text-caption font-medium tabular',
            confirming ? (done === group.items.length ? 'bg-success-soft text-success' : 'bg-warning-soft text-warning') : 'bg-fill text-muted-foreground',
          )}
        >
          {count}
        </span>
      }
    >
      <ul className="grid gap-3">
        {group.items.map(({ finding, index }) =>
          confirming ? (
            <li key={index} className="flex items-start gap-2">
              {/* Named by the part alone, its note and source read after it: the whole label would be a long name. */}
              <Checkbox
                id={`${id}-confirm-${index}`}
                className="mt-1"
                aria-labelledby={`${id}-confirm-${index}-label`}
                aria-describedby={`${id}-confirm-${index}-about`}
                checked={ticked.has(index)}
                onCheckedChange={(checked) => onTick(index, checked === true)}
              />
              <Label htmlFor={`${id}-confirm-${index}`} className="block min-w-0 font-normal">
                <FindingWords finding={finding} ids={{ label: `${id}-confirm-${index}-label`, about: `${id}-confirm-${index}-about` }} />
              </Label>
            </li>
          ) : (
            <li key={index} className="min-w-0">
              <FindingWords finding={finding} />
            </li>
          ),
        )}
      </ul>
    </FoldCard>
  )
}

/**
 * A finding in words: the part in the editor's words, why, and from what in the description (Latin, left to right) —
 * with `ids`, the part and the rest each by an id, a tick box's name and description.
 */
function FindingWords({ finding, ids }: { finding: DetectFinding; ids?: { label: string; about: string } }) {
  return (
    <span className="grid gap-0.5 wrap-anywhere">
      <span id={ids?.label} className="text-body font-medium">
        {finding.label}
      </span>
      <span id={ids?.about} className="grid gap-0.5">
        {finding.note !== '' && <span className="text-footnote leading-relaxed text-muted-foreground">{finding.note}</span>}
        {finding.source !== null && (
          <span className="text-caption text-faint">
            <bdi dir="ltr" className={CODE_FACE}>
              {finding.source}
            </bdi>
          </span>
        )}
      </span>
    </span>
  )
}

/** One read-only check: passed or failed, its note, and what was sent and what the panel answered (masked) behind a press. */
function CheckRow({ check }: { check: DetectCheck }) {
  const [open, setOpen] = useState(false)
  const Icon = check.ok ? CircleCheck : CircleX
  const inspectable = check.request !== null || check.excerpt !== null

  return (
    <li className="grid gap-2 rounded-lg border border-border px-3 py-2">
      <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
        <Icon className={cn('size-4 shrink-0', check.ok ? 'text-success' : 'text-danger')} aria-hidden />
        <span className="text-body">{check.label}</span>
        <span className="sr-only">: {check.ok ? 'موفق' : 'ناموفق'}</span>
        {check.status !== null && (
          <bdi dir="ltr" className="text-caption text-muted-foreground">
            HTTP {check.status}
          </bdi>
        )}
        {inspectable && (
          <Button variant="link" size="sm" className="ms-auto" aria-expanded={open} onClick={() => setOpen(!open)}>
            {open ? 'بستن' : 'درخواست و جواب'}
          </Button>
        )}
      </div>
      {check.note !== '' && <p className={cn('text-footnote leading-relaxed whitespace-pre-line', check.ok ? 'text-muted-foreground' : 'text-danger')}>{check.note}</p>}
      {open && (
        <div className="grid gap-3">
          {check.request !== null && <CodeBlock label="درخواست">{check.request}</CodeBlock>}
          {check.excerpt !== null && <CodeBlock label={check.status === null ? 'جواب' : `جواب (HTTP ${check.status})`}>{answerShown(check.excerpt).text}</CodeBlock>}
        </div>
      )}
    </li>
  )
}
