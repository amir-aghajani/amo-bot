import { Field, FieldGroup } from '@/components/field'
import { CodeInput, Hints, ParsedInput, SectionIntro } from '@/components/servers/custom-recipe/parts'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import type { Hint } from '@/lib/custom-panel/check'
import { keptMatch, sellsPackages, type Recipe, type RecipeMatch } from '@/lib/custom-panel/recipe'
import { readStatuses } from '@/lib/custom-panel/scalars'

interface ErrorsSectionProps {
  recipe: Recipe
  onChange: (recipe: Recipe) => void
  hints: readonly Hint[]
  id: string
}

/**
 * «خطاها»: how get says there is no such user (required), how create says the name is taken, how a create or a package
 * panel's renewal says the shop's credit on the panel is not enough — each by a status, the panel's words, or both at
 * once —, and where the panel's own words of a refusal are, shown to the owner cut short.
 */
export function ErrorsSection({ recipe, onChange, hints, id }: ErrorsSectionProps) {
  const errors = recipe.errors
  const set = (changes: Partial<Recipe['errors']>) => onChange({ ...recipe, errors: { ...errors, ...changes } })
  const hintsOf = (at: string) => hints.filter((hint) => hint.at === at)

  return (
    <div className="grid grid-cols-1 gap-5">
      <SectionIntro>
        هر کدام با کد وضعیت جواب، با متنی که جواب دارد (بدون توجه به حروف بزرگ و کوچک؛ مسیر خالی یعنی کل جواب)، یا با هر دو گفته می‌شود — با هر دو، هر دو باید درست باشند. یک صفحه وب (جوابی که با &lt;
        شروع می‌شود) هیچ‌وقت حرف پنل نیست، با هر کد و متنی: یعنی پنل در دسترس نیست.
      </SectionIntro>

      <FieldGroup
        label="کاربر پیدا نشد"
        description="جواب درخواست خواندن کاربر وقتی چنین کاربری نیست؛ فروشگاه با آن می‌فهمد کاربر حذف شده است. کنار کد وضعیت، متن پنل را هم بنویسید؛ وگرنه اگر مسیر درخواست در پنل نباشد و همان کد برگردد، فروشگاه کاربر را حذف‌شده حساب می‌کند."
      >
        <MatchEditor id={`${id}-not-found`} match={errors.not_found} onChange={(not_found) => set({ not_found })} />
        <Hints hints={hintsOf('errors.not_found')} />
      </FieldGroup>

      <div className="grid gap-2">
        <div className="flex items-center gap-2">
          <Checkbox id={`${id}-taken`} checked={errors.taken !== undefined} onCheckedChange={(checked) => set({ taken: checked === true ? { status: [409] } : undefined })} />
          <Label htmlFor={`${id}-taken`}>نام تکراری است</Label>
        </div>
        <p className="text-footnote text-muted-foreground">جواب درخواست ساخت کاربر وقتی این نام در پنل هست؛ بدون آن، چنین جوابی یک خطای معمولی است.</p>
        {errors.taken && (
          <div className="grid gap-2 ps-6">
            <MatchEditor id={`${id}-taken-match`} match={errors.taken} onChange={(taken) => set({ taken })} />
            <Hints hints={hintsOf('errors.taken')} />
          </div>
        )}
      </div>

      <div className="grid gap-2">
        <div className="flex items-center gap-2">
          <Checkbox id={`${id}-no-credit`} checked={errors.no_credit !== undefined} onCheckedChange={(checked) => set({ no_credit: checked === true ? { status: [403] } : undefined })} />
          <Label htmlFor={`${id}-no-credit`}>اعتبار کافی نیست</Label>
        </div>
        <p className="text-footnote text-muted-foreground">
          {sellsPackages(recipe)
            ? 'جواب ساخت کاربر یا تمدید با پکیج وقتی اعتبار فروشگاه در پنل کافی نیست؛ کار با «اعتبار حساب فروشگاه در پنل برای این کار کافی نیست.» ناموفق می‌شود، نه با خطای معمولی.'
            : 'جواب ساخت کاربر وقتی اعتبار فروشگاه در پنل کافی نیست؛ کار با «اعتبار حساب فروشگاه در پنل برای این کار کافی نیست.» ناموفق می‌شود، نه با خطای معمولی.'}
        </p>
        {errors.no_credit && (
          <div className="grid gap-2 ps-6">
            <MatchEditor id={`${id}-no-credit-match`} match={errors.no_credit} onChange={(no_credit) => set({ no_credit })} />
            <Hints hints={hintsOf('errors.no_credit')} />
          </div>
        )}
      </div>

      <Field id={`${id}-message`} label="جای متن خطای پنل" optional hint="در گزارش خطا کوتاه‌شده نشان داده می‌شود.">
        <CodeInput value={errors.message ?? ''} onChange={(event) => set({ message: event.target.value === '' ? undefined : event.target.value })} placeholder="detail" />
      </Field>
      <Hints hints={hintsOf('errors.message')} />
    </div>
  )
}

interface MatchEditorProps {
  id: string
  match: RecipeMatch
  onChange: (match: RecipeMatch) => void
}

/**
 * One match: the statuses it takes, and a path with the words its value holds — either, or both together. The words keep
 * a blank path (the whole answer) while they are there (keptMatch).
 */
function MatchEditor({ id, match, onChange }: MatchEditorProps) {
  const set = (changes: Partial<RecipeMatch>) => onChange(keptMatch({ ...match, ...changes }))
  const statuses = (match.status ?? []).length > 0
  const words = (match.contains ?? '') !== ''

  return (
    <div className="grid gap-2">
      <div className="grid gap-3 sm:grid-cols-3">
        <Field id={`${id}-status`} label="کدهای وضعیت" hint="مثلا 404 یا 404, 410">
          {/* No numeric keypad: a phone's has no comma or space between the codes. */}
          <ParsedInput value={match.status ?? []} format={(codes) => codes.join(', ')} parse={readStatuses} onChange={(status) => set({ status })} placeholder="404" />
        </Field>
        <Field id={`${id}-path`} label="مسیر در جواب" hint="خالی یعنی کل جواب.">
          <CodeInput value={match.path ?? ''} onChange={(event) => set({ path: event.target.value })} placeholder="detail" />
        </Field>
        <Field id={`${id}-contains`} label="که این متن را دارد">
          <CodeInput value={match.contains ?? ''} onChange={(event) => set({ contains: event.target.value })} placeholder="not found" />
        </Field>
      </div>
      {statuses && words && <p className="text-footnote text-muted-foreground">هر دو باید درست باشند: کد وضعیت در لیست باشد و جواب این متن را داشته باشد.</p>}
      {statuses && !words && (
        <p className="text-footnote text-muted-foreground">
          هر جوابی با این کد، جز صفحه وب، حساب می‌شود؛ متن پنل را هم بنویسید تا جواب دیگری با همین کد (مثلا مسیری که در پنل نیست) اشتباه گرفته نشود.
        </p>
      )}
    </div>
  )
}
