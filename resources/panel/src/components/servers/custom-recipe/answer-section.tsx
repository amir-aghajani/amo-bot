import { useMemo, useState, type KeyboardEvent } from 'react'
import { Download } from 'lucide-react'
import { Field, FieldGroup } from '@/components/field'
import { FormError } from '@/components/form-footer'
import { useHoldOpen } from '@/components/modal'
import { PageTabs } from '@/components/page-tabs'
import { AnswerTree } from '@/components/servers/custom-recipe/answer-tree'
import type { RecipeHost, TryAction } from '@/components/servers/custom-recipe/host'
import { CODE_FACE, CodeInput, FaultCount, refusalWords, SectionIntro } from '@/components/servers/custom-recipe/parts'
import { StepView } from '@/components/servers/custom-recipe/step-view'
import { BalanceMapping, ConfigsMapping, ListMapping, PackagesMapping, UserMapping } from '@/components/servers/custom-recipe/user-mapping'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import type { CustomPanelStep } from '@/lib/api-types'
import { faultsOf, hintsAt, type Hint } from '@/lib/custom-panel/check'
import type { AnswerKind } from '@/lib/custom-panel/fields'
import { readPath } from '@/lib/custom-panel/paths'
import { findUser, previewBalance, previewPackages, previewUser, type Read, type UserPreview } from '@/lib/custom-panel/preview'
import type { Recipe } from '@/lib/custom-panel/recipe'
import { answerShown, MASK } from '@/lib/custom-panel/trial'
import { isolate } from '@/lib/direction'
import { formatBytes, formatDate, formatNumber, formatSpan, UNLIMITED } from '@/lib/format'
import { useProbe } from '@/lib/use-probe'
import { cn, originOf } from '@/lib/utils'

/** Each answer that can be mapped, by the request that brings it. */
const KINDS: Record<AnswerKind, { label: string; action: TryAction; about: string }> = {
  get: { label: 'خواندن کاربر', action: 'get', about: 'جواب درخواست خواندن یک کاربر: جای کاربر و هر مقدارش.' },
  list: { label: 'لیست کاربرها', action: 'list', about: 'جواب درخواست لیست: جای کاربرها و تعداد کل؛ مقدارهای کاربر در هر مورد همان جاهای خواندن کاربر است.' },
  configs: { label: 'کانفیگ‌ها', action: 'configs', about: 'جواب درخواست کانفیگ‌ها: جای لینک کانفیگ‌ها.' },
  packages: { label: 'پکیج‌ها', action: 'packages', about: 'جواب درخواست خواندن پکیج‌ها: جای پکیج‌ها و مقدارهای هر پکیج. هر پکیج یکی از گزینه‌های پلن روی این سرور می‌شود.' },
  balance: { label: 'اعتبار پنل', action: 'balance', about: 'جواب درخواست اعتبار پنل: اعتبار مانده و مسدود بودن حساب فروشگاه در پنل؛ یکی از این دو لازم است.' },
  login: { label: 'ورود', action: 'login', about: 'جواب درخواست ورود: جای توکن.' },
}

/** A pasted or fetched answer, read: nothing yet, JSON, or text that is none. */
type Sample = { state: 'empty' } | { state: 'json'; value: unknown } | { state: 'text' }

function sampleOf(text: string): Sample {
  if (text.trim() === '') return { state: 'empty' }
  try {
    return { state: 'json', value: JSON.parse(text) }
  } catch {
    return { state: 'text' }
  }
}

interface AnswerSectionProps {
  recipe: Recipe
  onChange: (recipe: Recipe) => void
  hints: readonly Hint[]
  id: string
  host: RecipeHost | undefined
}

/**
 * «خواندن جواب»: where the shop finds things in the panel's answers. A sample answer — pasted, or fetched from the panel
 * by a read-only request (`try`) — is drawn as a tree whose nodes write their paths where they are picked for; the
 * places are also typed in, each with its unit; and what the shop would read from the sample is shown as it changes.
 */
export function AnswerSection({ recipe, onChange, hints, id, host }: AnswerSectionProps) {
  const offered: Record<AnswerKind, boolean> = {
    get: true,
    list: recipe.requests.list !== undefined,
    configs: recipe.requests.configs !== undefined,
    packages: recipe.requests.packages !== undefined && recipe.packages !== undefined,
    balance: recipe.requests.balance !== undefined,
    login: recipe.auth.mode === 'login',
  }
  const kinds = (Object.keys(KINDS) as AnswerKind[]).filter((kind) => offered[kind])
  const [chosen, setChosen] = useState<AnswerKind>('get')
  const kind = kinds.includes(chosen) ? chosen : 'get'
  const [samples, setSamples] = useState<Record<AnswerKind, string>>({ get: '', list: '', configs: '', packages: '', balance: '', login: '' })
  const [tried, setTried] = useState<Partial<Record<AnswerKind, CustomPanelStep>>>({})
  const [username, setUsername] = useState('')
  const sample = useMemo(() => sampleOf(samples[kind]), [samples, kind])
  const needsUser = kind === 'get' || kind === 'configs'
  const step = tried[kind]

  const fetcher = useProbe(() => (host ? host.tryRequest(KINDS[kind].action, username.trim()) : Promise.reject(new Error('no host'))))
  useHoldOpen(fetcher.busy)
  // Held, not disabled: no name to read yet, or a test run (or a save) of the form under way.
  const held = (needsUser && username.trim() === '') || (host?.tryHeld ?? false)
  const fetchAnswer = async () => {
    const answered = await fetcher.run()
    if (answered === undefined) return
    setTried((current) => ({ ...current, [kind]: answered }))
    if (answered.answer !== null && answered.answer !== '') setSamples((current) => ({ ...current, [kind]: answerShown(answered.answer ?? '').text }))
  }
  // Enter in the username fetches the answer — it would save the server form around it — as the held button would not.
  const onEnter = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key !== 'Enter') return
    event.preventDefault()
    if (!fetcher.busy && !held) void fetchAnswer()
  }
  // Each answer's choice counts the faults of what is mapped from it, which only that choice shows.
  const faultsIn: Record<AnswerKind, number> = {
    get: faultsOf(hintsAt(hints, 'user')).length,
    list: faultsOf(hintsAt(hints, 'list')).length,
    configs: faultsOf(hintsAt(hints, 'configs_answer')).length,
    packages: faultsOf(hintsAt(hints, 'packages')).length,
    balance: faultsOf(hintsAt(hints, 'balance')).length,
    login: 0,
  }

  return (
    <div className="grid grid-cols-1 gap-5">
      <SectionIntro>
        جواب نمونه‌ای از پنل را اینجا بگذارید یا از خود پنل بگیرید؛ روی هر بخش آن بزنید تا بگویید جای کدام مقدار است. جاها را پایین‌تر دستی هم می‌شود نوشت. مسیرها بخش‌هایی جدا با نقطه‌اند (
        <bdi dir="ltr">data.user.name</bdi>) و عدد یعنی خانه‌ای از یک لیست.
      </SectionIntro>

      {kinds.length > 1 && (
        <FieldGroup label="جواب کدام درخواست">
          <PageTabs
            as="choice"
            size="sm"
            className="w-fit max-w-full"
            aria-label="جواب کدام درخواست"
            value={kind}
            tabs={kinds.map((value) => ({
              value,
              label: (
                <span className="flex items-center gap-1.5">
                  {KINDS[value].label}
                  <FaultCount count={faultsIn[value]} label={`${formatNumber(faultsIn[value])} ایراد`} />
                </span>
              ),
            }))}
            onChange={setChosen}
          />
        </FieldGroup>
      )}
      <SectionIntro>{KINDS[kind].about}</SectionIntro>

      {host && (
        <div className="grid gap-2 rounded-xl border border-border p-3">
          <div className="flex flex-wrap items-end gap-2">
            {needsUser && (
              <Field id={`${id}-try-user`} label="نام یک کاربر موجود در پنل" className="min-w-48 flex-1">
                <CodeInput value={username} onChange={(event) => setUsername(event.target.value)} onKeyDown={onEnter} placeholder="test_user" />
              </Field>
            )}
            <Button variant="secondary" icon={Download} busy={fetcher.busy} aria-disabled={held} onClick={() => void fetchAnswer()}>
              گرفتن جواب از پنل
            </Button>
          </div>
          <p className="text-footnote text-muted-foreground">فقط یک درخواست خواندنی با دستورها و اطلاعات اتصال همین فرم فرستاده می‌شود؛ چیزی در پنل تغییر نمی‌کند.</p>
          {fetcher.failure && <FormError message={refusalWords(fetcher.failure)} failure={fetcher.failure} />}
          {step && <TriedStep step={step} />}
        </div>
      )}

      <div className="grid gap-1.5">
        <Label htmlFor={`${id}-sample`}>جواب نمونه</Label>
        <Textarea
          id={`${id}-sample`}
          dir="ltr"
          data-code=""
          spellCheck={false}
          autoComplete="off"
          className={cn(CODE_FACE, 'max-h-60 min-h-24 text-start text-footnote')}
          value={samples[kind]}
          onChange={(event) => setSamples((current) => ({ ...current, [kind]: event.target.value }))}
          placeholder={'{\n  "username": "user1",\n  "used_traffic": 0\n}'}
        />
        {sample.state === 'text' && <p className="text-footnote text-warning">این متن JSON نیست، یا کامل نیست؛ جاها را پایین‌تر دستی بنویسید.</p>}
      </div>

      {sample.state === 'json' && <AnswerTree answer={sample.value} recipe={recipe} kind={kind} onChange={onChange} />}

      {sample.state === 'json' && (kind === 'get' || kind === 'list') && (
        <PreviewLine recipe={recipe} kind={kind} answer={sample.value} username={username.trim()} address={host?.address ?? ''} subscriptionUrl={host?.subscriptionUrl ?? ''} />
      )}
      {sample.state === 'json' && kind === 'packages' && <PackagesPreview recipe={recipe} answer={sample.value} />}
      {sample.state === 'json' && kind === 'balance' && <BalancePreviewLine recipe={recipe} answer={sample.value} />}

      {kind === 'list' ? (
        <ListMapping recipe={recipe} onChange={onChange} hints={hints} id={`${id}-list`} />
      ) : kind === 'configs' ? (
        <ConfigsMapping recipe={recipe} onChange={onChange} hints={hints} id={`${id}-configs`} />
      ) : kind === 'packages' ? (
        <FieldGroup label="جای مقدارهای پکیج" description="هر مقدار در هر مورد لیست پکیج‌ها.">
          <PackagesMapping recipe={recipe} onChange={onChange} hints={hints} id={`${id}-packages`} />
        </FieldGroup>
      ) : kind === 'balance' ? (
        <BalanceMapping recipe={recipe} onChange={onChange} hints={hints} id={`${id}-balance`} />
      ) : kind === 'login' ? (
        <p className="text-footnote text-muted-foreground">جای توکن در بخش «ورود به پنل» نوشته می‌شود؛ روی توکن در جواب بزنید تا آنجا نوشته شود.</p>
      ) : null}

      {(kind === 'get' || kind === 'list') && (
        <FieldGroup label="جای مقدارهای کاربر" description="در جواب خواندن کاربر، و در هر مورد جواب لیست.">
          <UserMapping recipe={recipe} onChange={onChange} hints={hints} id={`${id}-user`} />
        </FieldGroup>
      )}
    </div>
  )
}

/** What a try brought back, in a line — its status and its problem —, with its request and answer behind a press. */
function TriedStep({ step }: { step: CustomPanelStep }) {
  const [open, setOpen] = useState(false)

  return (
    <div className="grid gap-2">
      <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-footnote">
        <span className={step.ok ? 'text-success' : 'text-danger'}>
          {step.ok ? 'جواب گرفته شد' : 'درخواست موفق نبود'}
          {step.status !== null && <bdi dir="ltr"> (HTTP {step.status})</bdi>}
        </span>
        <Button variant="link" size="sm" aria-expanded={open} onClick={() => setOpen(!open)}>
          {open ? 'بستن درخواست و جواب' : 'دیدن درخواست و جواب'}
        </Button>
      </div>
      {step.problem && <p className="text-footnote whitespace-pre-line text-danger">{step.problem}</p>}
      {open && <StepView step={step} />}
    </div>
  )
}

/** One value of the preview, in words — or why it is not read. */
function said<T>(read: Read<T>, words: (value: T) => string, missing = 'در جواب نیست'): { text: string; warn: boolean } | null {
  switch (read.state) {
    case 'unmapped':
      return null
    case 'missing':
      return { text: missing, warn: true }
    case 'bad':
      return { text: `خوانده نشد: ${isolate(JSON.stringify(read.raw) ?? '')}`, warn: true }
    case 'ok':
      return { text: words(read.value), warn: false }
  }
}

/** The preview's lines: each value the shop reads, by its words. */
function previewLines(preview: UserPreview): { label: string; text: string; warn: boolean; ltr?: true }[] {
  const lines = [
    { label: 'نام', said: said(preview.name, (name) => name), ltr: true as const },
    { label: 'شناسه', said: said(preview.id, (value) => value), ltr: true as const },
    { label: 'مصرف', said: said(preview.used, formatBytes) },
    { label: 'حجم', said: said(preview.limit, (bytes) => (bytes === null ? UNLIMITED : formatBytes(bytes)), 'در جواب نیست؛ نامحدود خوانده می‌شود') },
    { label: 'انقضا', said: said(preview.expire, (date) => (date === null ? 'بدون پایان' : formatDate(date)), 'در جواب نیست؛ بدون پایان خوانده می‌شود') },
    { label: 'در انتظار اولین اتصال', said: said(preview.onHold, (seconds) => (seconds === 0 ? 'ندارد' : formatSpan(seconds))) },
    { label: 'وضعیت', said: said(preview.enabled, (on) => (on ? 'روشن' : 'خاموش')) },
    { label: 'لینک', said: said(preview.link, (link) => link), ltr: true as const },
    { label: 'کانفیگ‌ها', said: said(preview.configs, (links) => `${formatNumber(links.length)} کانفیگ`) },
    { label: 'آنلاین', said: said(preview.online, (online) => (online ? 'آنلاین' : 'آفلاین')) },
    { label: 'کاربر هم‌زمان', said: said(preview.ipLimit, (count) => (count === 0 ? UNLIMITED : formatNumber(count))) },
    { label: 'شناسه دوم', said: said(preview.secondId, (value) => value), ltr: true as const },
    { label: 'تمام شده', said: said(preview.ended, (ended) => (ended ? 'بله' : 'خیر'), 'در جواب نیست؛ تمام‌نشده خوانده می‌شود') },
    ...credentialLines(preview),
  ]
  return lines.flatMap(({ label, said: line, ltr }) => (line === null ? [] : [{ label, ...line, ...(ltr && !line.warn ? { ltr } : {}) }]))
}

/** The username and password lines of the preview: the username read (or the shop's own name), the password never shown. */
function credentialLines(preview: UserPreview): { label: string; said: { text: string; warn: boolean } | null; ltr?: true }[] {
  const credentials = preview.credentials
  if (!credentials) return []
  const username = said(credentials.username, (name) => name)
  const password =
    credentials.passwordFrom === 'answer'
      ? said(credentials.password, () => MASK)
      : credentials.passwordFrom === 'secret'
        ? { text: 'رمزی که فروشگاه می‌سازد', warn: false }
        : { text: 'ندارد', warn: true }
  return [
    { label: credentials.ownName ? 'نام کاربری (نام فروشگاه)' : 'نام کاربری', said: username, ltr: true as const },
    { label: 'رمز', said: password },
  ]
}

interface PreviewLineProps {
  recipe: Recipe
  kind: 'get' | 'list'
  answer: unknown
  username: string
  address: string
  /** The draft's «آدرس اشتراک»: a link read goes after it, as the shop gives it. */
  subscriptionUrl: string
}

/** What the shop would read of the user in the sample — get's user by the name typed, or the list's first item. */
function PreviewLine({ recipe, kind, answer, username, address, subscriptionUrl }: PreviewLineProps) {
  let found: { found: true; user: unknown } | { found: false; problem: string }
  if (kind === 'get') {
    found = findUser(recipe, answer, username)
  } else {
    const items = recipe.list?.items === undefined ? undefined : readPath(answer, recipe.list.items).value
    found = Array.isArray(items) && items.length > 0 ? { found: true, user: items[0] } : { found: false, problem: 'جای کاربرهای لیست گفته نشده، یا لیست خالی است.' }
  }

  return (
    <div className="grid grid-cols-1 gap-2 rounded-xl border border-border bg-fill/40 p-3">
      <span className="text-footnote font-medium">آنچه فروشگاه از این جواب می‌خواند{kind === 'list' && ' (اولین کاربر لیست)'}</span>
      {found.found ? (
        // A long value (the link) is cut short in its line, never widening the box.
        <dl className="flex min-w-0 flex-wrap gap-x-4 gap-y-1.5 text-footnote">
          {previewLines(previewUser(recipe, found.user, { origin: originOf(address), subscriptionUrl })).map((line) => (
            <div key={line.label} className="flex min-w-0 items-baseline gap-1">
              <dt className="shrink-0 text-muted-foreground">{line.label}:</dt>
              <dd className={line.warn ? 'text-warning' : 'min-w-0 truncate'} dir={line.ltr ? 'ltr' : undefined}>
                {line.text}
              </dd>
            </div>
          ))}
        </dl>
      ) : (
        <p className="text-footnote text-warning">{found.problem}</p>
      )}
    </div>
  )
}

/** The most packages the preview lists: the rest are counted. */
const PACKAGES_SHOWN = 10

/** What the shop would read of the packages in the sample: each one's name, traffic, days, devices and price. */
function PackagesPreview({ recipe, answer }: { recipe: Recipe; answer: unknown }) {
  if (!recipe.packages) return null
  const read = previewPackages(recipe.packages, answer)

  return (
    <div className="grid grid-cols-1 gap-2 rounded-xl border border-border bg-fill/40 p-3">
      <span className="text-footnote font-medium">آنچه فروشگاه از این جواب می‌خواند{read.found && ` (${formatNumber(read.packages.length)} پکیج)`}</span>
      {!read.found ? (
        <p className="text-footnote text-warning">{read.problem}</p>
      ) : read.packages.length === 0 ? (
        <p className="text-footnote text-warning">پکیجی با شناسه در این لیست نیست.</p>
      ) : (
        <ul className="grid gap-1.5 text-footnote">
          {read.packages.slice(0, PACKAGES_SHOWN).map((item) => (
            <li key={item.key} className="flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-0.5">
              <span className="min-w-0 font-medium wrap-anywhere">{item.title || <span className="text-warning">بدون نام</span>}</span>
              <bdi dir="ltr" className="text-caption text-muted-foreground">
                {item.key}
              </bdi>
              <span>{item.totalBytes === null ? UNLIMITED : formatBytes(item.totalBytes)}</span>
              <span>{item.days === 0 ? 'بدون پایان' : `${formatNumber(item.days)} روز`}</span>
              <span>{item.ipLimit === 0 ? 'بدون محدودیت کاربر' : `${formatNumber(item.ipLimit)} کاربر`}</span>
              {item.price !== null && (
                <span className="min-w-0 wrap-anywhere text-muted-foreground">
                  قیمت <bdi dir="ltr">{item.price}</bdi>
                </span>
              )}
            </li>
          ))}
          {read.packages.length > PACKAGES_SHOWN && <li className="text-muted-foreground">و {formatNumber(read.packages.length - PACKAGES_SHOWN)} پکیج دیگر…</li>}
        </ul>
      )}
    </div>
  )
}

/** What the shop would read of its credit in the sample: what is left, and whether the account is blocked. */
function BalancePreviewLine({ recipe, answer }: { recipe: Recipe; answer: unknown }) {
  const read = previewBalance(recipe, answer)
  const lines = [
    { label: 'اعتبار مانده', said: said(read.available, (value) => value), ltr: true },
    { label: 'مسدود', said: said(read.blocked, (blocked) => (blocked ? 'بله؛ این سرور نمی‌فروشد' : 'خیر'), 'در جواب نیست؛ مسدود نیست خوانده می‌شود') },
  ].flatMap(({ label, said: line, ltr }) => (line === null ? [] : [{ label, ...line, ltr: ltr === true && !line.warn }]))

  return (
    <div className="grid grid-cols-1 gap-2 rounded-xl border border-border bg-fill/40 p-3">
      <span className="text-footnote font-medium">آنچه فروشگاه از این جواب می‌خواند</span>
      {lines.length === 0 ? (
        <p className="text-footnote text-muted-foreground">جای اعتبار مانده یا مسدود بودن هنوز گفته نشده.</p>
      ) : (
        <dl className="flex min-w-0 flex-wrap gap-x-4 gap-y-1.5 text-footnote">
          {lines.map((line) => (
            <div key={line.label} className="flex min-w-0 items-baseline gap-1">
              <dt className="shrink-0 text-muted-foreground">{line.label}:</dt>
              <dd className={line.warn ? 'text-warning' : 'min-w-0 truncate'} dir={line.ltr ? 'ltr' : undefined}>
                {line.text}
              </dd>
            </div>
          ))}
        </dl>
      )}
    </div>
  )
}
