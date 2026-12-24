import { useId, useMemo, useState } from 'react'
import { FileDown, FileUp, ListChecks, TriangleAlert, WandSparkles } from 'lucide-react'
import { toast } from 'sonner'
import { Callout } from '@/components/callout'
import { ConfirmModal } from '@/components/confirm-modal'
import { recipeOfDraft } from '@/components/driver-form/draft'
import { FilePick } from '@/components/file-pick'
import { FilterSelect } from '@/components/filter-select'
import { FormError } from '@/components/form-footer'
import { PageTabs, tabPanel } from '@/components/page-tabs'
import { AnswerSection } from '@/components/servers/custom-recipe/answer-section'
import { AuthSection } from '@/components/servers/custom-recipe/auth-section'
import { DetectDialog } from '@/components/servers/custom-recipe/detect-dialog'
import { ErrorsSection } from '@/components/servers/custom-recipe/errors-section'
import type { RecipeHost } from '@/components/servers/custom-recipe/host'
import { FaultCount, Hints } from '@/components/servers/custom-recipe/parts'
import { RequestsSection } from '@/components/servers/custom-recipe/requests-section'
import { NamesSection, ValuesSection } from '@/components/servers/custom-recipe/rules-sections'
import { TrialSection } from '@/components/servers/custom-recipe/trial-section'
import { Button } from '@/components/ui/button'
import { faultsOf, hintsAt, recipeHints, type Hint } from '@/lib/custom-panel/check'
import { holdsOwnRecipe, type DetectFinding, type DetectResult } from '@/lib/custom-panel/detect'
import { readRecipeFile, recipeFile, recipeFileName } from '@/lib/custom-panel/file'
import type { Recipe } from '@/lib/custom-panel/recipe'
import { formatNumber } from '@/lib/format'
import { saveFile } from '@/lib/save-file'
import { PHONE, useMediaQuery } from '@/lib/use-media-query'

type Section = 'auth' | 'names' | 'values' | 'requests' | 'answer' | 'errors' | 'trial'

/** The sections in order: their names, and the parts of the recipe whose hints they show. */
const SECTIONS: { value: Section; label: string; parts: string[] }[] = [
  { value: 'auth', label: 'ورود به پنل', parts: ['auth'] },
  { value: 'names', label: 'نام کاربرها', parts: ['names'] },
  { value: 'values', label: 'مقدارها', parts: ['values', 'secret'] },
  { value: 'requests', label: 'درخواست‌ها', parts: ['requests'] },
  { value: 'answer', label: 'خواندن جواب', parts: ['user', 'list', 'configs_answer', 'packages', 'balance'] },
  { value: 'errors', label: 'خطاها', parts: ['errors'] },
  { value: 'trial', label: 'آزمایش کامل', parts: [] },
]

/** The largest recipe file read: far past any recipe the server keeps. */
const FILE_MOST = 512 * 1024

interface CustomRecipeEditorProps {
  /** The field's id: its parts' ids begin with it. */
  id: string
  label: string
  hint?: string
  /** The recipe as the draft holds it: its JSON text. */
  value: string
  onChange: (value: string) => void
  /** The server's refusal of the recipe: every problem, one a line. */
  error?: string
  /** The server form around it: the draft's other values and the requests only it can send. */
  host?: RecipeHost
}

/**
 * «پنل سفارشی»'s recipe, edited in sections — the sign-in, the name rule, the values, the requests, reading the answers,
 * the errors, and the full test run —, each tab counting the faults the live check finds in it (hints only: the
 * server's check, on a save or a run, is the one that counts, and its refusal stands at the top). The recipe goes to a
 * JSON file and comes back from one; it never holds a secret. «ساخت خودکار» builds it from the panel's API description
 * (DetectDialog). Either asks before it puts a recipe of the owner's aside.
 */
export function CustomRecipeEditor({ id, label, hint, value, onChange, error, host }: CustomRecipeEditorProps) {
  const recipe = useMemo(() => recipeOfDraft(value), [value])
  const delivery = host?.delivery
  const hints = useMemo(() => recipeHints(recipe, delivery), [recipe, delivery])
  // The draft's text as the editor last wrote it: any other (the form's revert, a newer copy taken) came from outside.
  const [written, setWritten] = useState(value)
  const update = (next: Recipe) => {
    const text = JSON.stringify(next)
    setWritten(text)
    onChange(text)
  }
  const [section, setSection] = useState<Section>('auth')
  const tabs = useId()
  const phone = useMediaQuery(PHONE)
  const [fileProblem, setFileProblem] = useState<string | null>(null)
  // A file's recipe, read while the editor holds one of the owner's: taken once agreed.
  const [offered, setOffered] = useState<Recipe | null>(null)
  const [detecting, setDetecting] = useState(false)
  // What the last built recipe could not find: listed over the sections until put away — or the recipe changed from
  // outside the editor (the form reverted, a newer copy taken), when the list speaks of another recipe.
  const [toFill, setToFill] = useState<DetectFinding[]>([])
  if (toFill.length > 0 && value !== written) setToFill([])

  const hintsOf = (parts: string[]): Hint[] => parts.flatMap((part) => hintsAt(hints, part))
  const faults = faultsOf(hints).length

  const exportFile = () => saveFile(new Blob([recipeFile(recipe)], { type: 'application/json' }), recipeFileName(host?.serverName ?? ''))
  const importFile = async (picked: File, fits: boolean) => {
    if (!fits) {
      setFileProblem('این فایل برای دستورهای یک پنل بیش از حد بزرگ است.')
      return
    }
    let text: string
    try {
      text = await picked.text()
    } catch {
      // Moved or locked since it was picked: the browser could not read it.
      setFileProblem('این فایل خوانده نشد؛ دوباره انتخابش کنید.')
      return
    }
    const read = readRecipeFile(text)
    if ('problem' in read) {
      setFileProblem(read.problem)
      return
    }
    setFileProblem(null)
    if (holdsOwnRecipe(recipe)) setOffered(read.recipe)
    else takeFile(read.recipe)
  }
  const takeFile = (read: Recipe) => {
    setOffered(null)
    setToFill([])
    update(read)
    toast.success('دستورها از فایل خوانده شد', { description: 'برای ماندن، آزمایش کامل را اجرا و فرم را ذخیره کنید.' })
  }
  // A built recipe taken: in the editor at once, what it could not find said for the sections to fill in.
  const takeBuilt = (built: Recipe, result: DetectResult) => {
    setDetecting(false)
    setFileProblem(null)
    update(built)
    const missing = result.findings.filter((finding) => finding.state === 'missing')
    setToFill(missing)
    toast.success('دستورها ساخته شد', {
      description: missing.length > 0 ? 'جاهای خالی بالای بخش‌ها آمده است؛ کاملشان کنید، بعد آزمایش کامل را اجرا و فرم را ذخیره کنید.' : 'برای ماندن، آزمایش کامل را اجرا و فرم را ذخیره کنید.',
    })
  }

  const sectionProps = { recipe, onChange: update }
  // Each section by its name and the faults the live check finds in it: the tabs' labels, and the phone's pick's.
  const sectionTabs = SECTIONS.map(({ value: tab, label: name, parts }) => {
    const count = faultsOf(hintsOf(parts)).length
    return {
      value: tab,
      label: (
        <span className="flex items-center gap-1.5">
          {name}
          <FaultCount count={count} label={`${formatNumber(count)} ایراد`} />
        </span>
      ),
    }
  })

  return (
    <div
      role="group"
      aria-labelledby={`${id}-label`}
      aria-describedby={hint ? `${id}-about` : undefined}
      data-field=""
      // Refused by the server: one field to fix, which a refused save gives the focus.
      data-invalid={error ? '' : undefined}
      tabIndex={error ? -1 : undefined}
      // Enter in one of its fields would save the server form around it — the editor's fields have nothing to submit.
      onKeyDown={(event) => {
        if (event.key === 'Enter' && event.target instanceof HTMLInputElement) event.preventDefault()
      }}
      // One column that never grows past the form: a long value in a section (a sample's link) wraps or scrolls in its
      // own box instead of widening the editor off a phone's screen.
      className="grid min-w-0 grid-cols-1 gap-4 rounded-xl border border-border p-3 outline-none focus-visible:focus-ring sm:col-span-2 sm:p-4"
    >
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="grid min-w-0 gap-0.5">
          <span id={`${id}-label`} className="text-body font-medium">
            {label}
          </span>
          {hint && (
            <p id={`${id}-about`} className="text-footnote leading-relaxed text-muted-foreground">
              {hint}
            </p>
          )}
          <p className="text-footnote text-muted-foreground">{faults === 0 ? 'ایرادی در دستورها دیده نمی‌شود.' : `${formatNumber(faults)} ایراد در دستورها؛ هر بخش ایرادهای خودش را نشان می‌دهد.`}</p>
        </div>
        <div className="flex flex-wrap items-center gap-1">
          {host && (
            <Button variant="ghost" size="sm" icon={WandSparkles} onClick={() => setDetecting(true)}>
              ساخت خودکار
            </Button>
          )}
          <FilePick inputLabel="انتخاب فایل دستورها" accept=".json,application/json" maxBytes={FILE_MOST} variant="ghost" size="sm" icon={FileUp} onPick={(file, fits) => void importFile(file, fits)}>
            خواندن از فایل
          </FilePick>
          <Button variant="ghost" size="sm" icon={FileDown} onClick={exportFile}>
            ذخیره در فایل
          </Button>
        </div>
      </div>

      {host && <DetectDialog open={detecting} onClose={() => setDetecting(false)} host={host} current={recipe} onApply={takeBuilt} />}
      <ConfirmModal
        open={offered !== null}
        onClose={() => setOffered(null)}
        title="خواندن دستورها از فایل"
        description="دستورهایی که الان در ویرایشگر است کنار گذاشته می‌شود و دستورهای فایل جایش را می‌گیرد."
        confirmLabel="جایگزین کردن"
        onConfirm={() => offered && takeFile(offered)}
      />

      {toFill.length > 0 && (
        <Callout tone="info" icon={ListChecks}>
          <div className="grid gap-2">
            <span>این‌ها در توضیح API پیدا نشد؛ در بخش‌ها کاملشان کنید:</span>
            <ul className="grid gap-1 text-footnote leading-relaxed">
              {toFill.map((finding, index) => (
                <li key={`${finding.part}-${index}`}>
                  <span className="font-medium">{finding.label}</span>
                  {finding.note !== '' && <span className="text-muted-foreground">: {finding.note}</span>}
                </li>
              ))}
            </ul>
            <Button variant="secondary" size="sm" className="w-fit" onClick={() => setToFill([])}>
              بستن فهرست
            </Button>
          </div>
        </Callout>
      )}

      {error && (
        <Callout tone="danger" icon={TriangleAlert}>
          <span className="whitespace-pre-line">{error}</span>
        </Callout>
      )}
      <FormError message={fileProblem} />
      {/* What is about the whole recipe (its size) is no section's. */}
      <Hints hints={hintsAt(hints, 'recipe')} />

      {/* On a phone the seven sections are a pick, as a sectioned page's are: a row of them would scroll, most of it out
          of sight. From md up, the tabs. */}
      <div className="md:hidden">
        <FilterSelect label="بخش" value={section} options={sectionTabs} onChange={setSection} className="w-full" />
      </div>
      <PageTabs id={tabs} aria-label="بخش‌های دستورها" className="max-md:hidden" value={section} onChange={setSection} tabs={sectionTabs} />

      {SECTIONS.map(({ value: tab, label: name, parts }) => (
        // A tab's panel from md up; on a phone, whose pick names no tab, a region by the section's name.
        <section key={tab} {...(phone ? { 'aria-label': name } : tabPanel(tabs, tab))} hidden={tab !== section} className="min-w-0">
          {tab === 'auth' && <AuthSection {...sectionProps} hints={hintsOf(parts)} id={`${id}-auth`} />}
          {tab === 'names' && <NamesSection {...sectionProps} hints={hintsOf(parts)} id={`${id}-names`} />}
          {tab === 'values' && <ValuesSection {...sectionProps} hints={hintsOf(parts)} id={`${id}-values`} />}
          {tab === 'requests' && <RequestsSection {...sectionProps} hints={hintsOf(parts)} id={`${id}-requests`} />}
          {tab === 'answer' && <AnswerSection {...sectionProps} hints={hintsOf(parts)} id={`${id}-answer`} host={host} />}
          {tab === 'errors' && <ErrorsSection {...sectionProps} hints={hintsOf(parts)} id={`${id}-errors`} />}
          {tab === 'trial' && <TrialSection recipe={recipe} host={host} id={`${id}-trial`} />}
        </section>
      ))}
    </div>
  )
}
