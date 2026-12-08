import { useRef } from 'react'
import { WandSparkles } from 'lucide-react'
import { Field, FieldGroup } from '@/components/field'
import { PageTabs } from '@/components/page-tabs'
import { PairRows } from '@/components/servers/custom-recipe/pair-rows'
import { CODE_FACE, CodeInput, Hints, ParsedInput } from '@/components/servers/custom-recipe/parts'
import { PlaceholderMenu } from '@/components/servers/custom-recipe/placeholder-menu'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { jsonProblem, type Hint } from '@/lib/custom-panel/check'
import { hasRows, METHODS, type BodyType, type HttpMethod, type RecipeRequest, type RequestSlot, type Scalar } from '@/lib/custom-panel/recipe'
import { readScalar, scalarText } from '@/lib/custom-panel/scalars'
import { cn } from '@/lib/utils'

const BODY_TYPES: { value: BodyType; label: string }[] = [
  { value: 'none', label: 'بدون بدنه' },
  { value: 'json', label: 'JSON' },
  { value: 'form', label: 'فرم' },
  { value: 'multipart', label: 'فرم چندبخشی' },
]

interface RequestEditorProps {
  /** Which request it is: the placeholders it may hold. */
  slot: RequestSlot
  /** Of a package panel's recipe: its create and update hold no terms, its create the package. */
  packages?: boolean
  request: RecipeRequest
  onChange: (request: RecipeRequest) => void
  /** The recipe's path to it (`requests.create`): its hints are found by it. */
  at: string
  hints: readonly Hint[]
  /** What its fields' ids begin with: unique on the page. */
  id: string
}

/**
 * One request to the panel: its method and path, its query and header rows, its body — none, a JSON text checked as it
 * is typed, or a form's rows sent URL-encoded or as multipart —, and an optional success test on a 2xx answer.
 * «جای‌نما» puts in the placeholders the request may hold; each part's hints stand under it.
 */
export function RequestEditor({ slot, packages = false, request, onChange, at, hints, id }: RequestEditorProps) {
  const path = useRef<HTMLInputElement>(null)
  const json = useRef<HTMLTextAreaElement>(null)
  const set = (changes: Partial<RecipeRequest>) => onChange({ ...request, ...changes })
  const setBody = (changes: Partial<RecipeRequest['body']>) => set({ body: { ...request.body, ...changes } })
  const hintsOf = (part: string) => hints.filter((hint) => hint.at === `${at}.${part}`)
  const own = hints.filter((hint) => hint.at === at)
  const bodyValid = request.body.type === 'json' && jsonProblem(request.body.json) === null

  return (
    <div className="grid grid-cols-1 gap-4">
      <div className="grid gap-1.5">
        <div className="flex flex-wrap items-end gap-2">
          <Field id={`${id}-method`} label="متد" className="w-28">
            {(control) => (
              <Select value={request.method} onValueChange={(method) => set({ method: method as HttpMethod })}>
                <SelectTrigger {...control} className="w-full" dir="ltr">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {METHODS.map((method) => (
                    <SelectItem key={method} value={method}>
                      {method}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            )}
          </Field>
          <Field id={`${id}-path`} label="مسیر" className="min-w-48 flex-1">
            <CodeInput ref={path} value={request.path} onChange={(event) => set({ path: event.target.value })} placeholder="/api/user/{{username}}" />
          </Field>
          <PlaceholderMenu slot={slot} packages={packages} target={path} value={request.path} onChange={(value) => set({ path: value })} label="جای‌نما برای مسیر" />
        </div>
        <Hints hints={[...hintsOf('method'), ...hintsOf('path')]} />
      </div>

      <div className="grid gap-1.5">
        <PairRows label="پارامترهای query" noun="پارامتر" rows={request.query} onChange={(query) => set({ query })} examples={['page', '{{random}}']} />
        <Hints hints={hintsOf('query')} />
      </div>

      <div className="grid gap-1.5">
        <PairRows label="هدرها" noun="هدر" rows={request.headers} onChange={(headers) => set({ headers })} examples={['Accept', 'application/json']} />
        <Hints hints={hintsOf('headers')} />
      </div>

      <FieldGroup label="بدنه درخواست" className="gap-2">
        <PageTabs as="choice" size="sm" className="w-fit max-w-full" aria-label="نوع بدنه درخواست" value={request.body.type} tabs={BODY_TYPES} onChange={(type) => setBody({ type })} />
        {request.body.type === 'json' && (
          <div className="grid gap-1.5">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <Label htmlFor={`${id}-json`} className="text-footnote font-normal text-muted-foreground">
                متن JSON
              </Label>
              <div className="flex items-center gap-1">
                {bodyValid && (
                  <Button variant="ghost" size="sm" icon={WandSparkles} onClick={() => setBody({ json: JSON.stringify(JSON.parse(request.body.json), null, 2) })}>
                    مرتب کردن
                  </Button>
                )}
                <PlaceholderMenu slot={slot} packages={packages} target={json} value={request.body.json} onChange={(value) => setBody({ json: value })} json label="جای‌نما برای بدنه JSON" />
              </div>
            </div>
            <Textarea
              ref={json}
              id={`${id}-json`}
              dir="ltr"
              data-code=""
              spellCheck={false}
              autoCapitalize="off"
              autoComplete="off"
              className={cn(CODE_FACE, 'min-h-32 text-start text-footnote')}
              value={request.body.json}
              onChange={(event) => setBody({ json: event.target.value })}
              placeholder={'{\n  "username": "{{username}}"\n}'}
              aria-describedby={`${id}-json-about`}
            />
            <p id={`${id}-json-about`} className="text-footnote leading-relaxed text-muted-foreground">
              هر جای‌نما داخل گیومه می‌آید (<bdi dir="ltr">&quot;{'{{traffic_bytes}}'}&quot;</bdi>
              )؛ رشته‌ای که فقط یک جای‌نما است با نوع خودش (عدد، true یا false) فرستاده می‌شود.
            </p>
            <Hints hints={hintsOf('body.json')} />
          </div>
        )}
        {hasRows(request) && (
          <div className="grid gap-1.5">
            <PairRows label="فیلدهای فرم" noun="فیلد" rows={request.body.form} onChange={(form) => setBody({ form })} examples={['username', '{{username}}']} />
            {request.body.type === 'multipart' && <p className="text-footnote text-muted-foreground">فیلدها به شکل multipart/form-data فرستاده می‌شوند (فقط متن، بدون فایل).</p>}
            <Hints hints={hintsOf('body.form')} />
          </div>
        )}
      </FieldGroup>

      <OkTest id={id} request={request} set={set} hints={hintsOf('ok')} />

      <Hints hints={own} />
    </div>
  )
}

/** An `ok` test's value as typed: blank while a file read gave none (the check says it is missing). */
const equalsText = (equals: Scalar | undefined): string => (equals === undefined ? '' : scalarText(equals))

interface OkTestProps {
  id: string
  request: RecipeRequest
  set: (changes: Partial<RecipeRequest>) => void
  hints: Hint[]
}

/** The success test on a 2xx answer, for a panel that answers 200 to a refusal: a path and the value it must hold there. */
function OkTest({ id, request, set, hints }: OkTestProps) {
  const ok = request.ok

  return (
    <div className="grid gap-2">
      <div className="flex items-center gap-2">
        <Checkbox
          id={`${id}-ok`}
          checked={ok !== undefined}
          onCheckedChange={(checked) => {
            if (checked === true) {
              set({ ok: { path: 'success', equals: true } })
            } else {
              set({ ok: undefined })
            }
          }}
        />
        <Label htmlFor={`${id}-ok`} className="font-normal">
          آزمون موفقیت روی جواب ۲xx (برای پنلی که خطا را هم با ۲۰۰ جواب می‌دهد)
        </Label>
      </div>
      {ok && (
        <div className="grid gap-3 ps-6 sm:grid-cols-2">
          <Field id={`${id}-ok-path`} label="مسیر در جواب">
            <CodeInput value={ok.path} onChange={(event) => set({ ok: { ...ok, path: event.target.value } })} placeholder="success" />
          </Field>
          <Field id={`${id}-ok-equals`} label="برابر با" hint="true، عدد، یا متن">
            <ParsedInput value={ok.equals} format={equalsText} parse={readScalar} onChange={(equals) => set({ ok: { ...ok, equals } })} placeholder="true" />
          </Field>
        </div>
      )}
      <Hints hints={hints} />
    </div>
  )
}
