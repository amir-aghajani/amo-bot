import { Field, FieldGroup } from '@/components/field'
import { PageTabs } from '@/components/page-tabs'
import { CodeInput, Hints, SectionIntro, WholeInput } from '@/components/servers/custom-recipe/parts'
import { SwitchRow } from '@/components/switch-row'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { hintsAt, MAX_MOST, MIN_MOST, type Hint } from '@/lib/custom-panel/check'
import { NAME_CHARS, newSecret, SECRET_CHARS, SECRET_LENGTH, sellsPackages, type Absent, type NameChars, type Recipe, type SecretChars } from '@/lib/custom-panel/recipe'
import { formatNumber } from '@/lib/format'

/** Each set of characters a name may hold, in words. */
const CHARS_LABELS: Record<NameChars, string> = {
  'a-z0-9_': 'حروف کوچک انگلیسی، عدد و _',
  'a-zA-Z0-9_': 'حروف کوچک و بزرگ انگلیسی، عدد و _',
  'a-zA-Z0-9_-': 'حروف انگلیسی، عدد، _ و -',
  'a-zA-Z0-9_.-': 'حروف انگلیسی، عدد، _ و - و .',
}

const ABSENT: { value: Absent; label: string }[] = [
  { value: 'zero', label: 'صفر (0)' },
  { value: 'null', label: 'null' },
  { value: 'omit', label: 'کلید فرستاده نشود' },
]

/** Under a status word: what `{{status}}` becomes, and that a switch's own word does too. */
function statusHint(state: string, word: string) {
  return (
    <>
      آنچه <bdi dir="ltr">{'{{status}}'}</bdi> برای کاربر {state} می‌شود؛ <bdi dir="ltr">{word}</bdi> هم می‌شود.
    </>
  )
}

interface SectionProps {
  recipe: Recipe
  onChange: (recipe: Recipe) => void
  hints: readonly Hint[]
  id: string
}

/** «نام کاربرها»: what the panel takes as a user's name — the shop makes every name it sends fit. */
export function NamesSection({ recipe, onChange, hints, id }: SectionProps) {
  const names = recipe.names
  const set = (changes: Partial<Recipe['names']>) => onChange({ ...recipe, names: { ...names, ...changes } })

  return (
    <div className="grid grid-cols-1 gap-4">
      <SectionIntro>نامی که فروشگاه برای هر کاربر در پنل می‌سازد با این قاعده جور می‌شود، تا پنل آن را رد نکند.</SectionIntro>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field id={`${id}-min`} label="کوتاه‌ترین نام (حرف)" hint={`حداکثر ${formatNumber(MIN_MOST)} حرف، تا نامی که خریدار برای سرویس خودش می‌نویسد پذیرفته شود.`}>
          <WholeInput value={names.min} onChange={(min) => set({ min })} />
        </Field>
        <Field id={`${id}-max`} label="بلندترین نام (حرف)" hint={`حداکثر ${formatNumber(MAX_MOST)} حرف.`}>
          <WholeInput value={names.max} onChange={(max) => set({ max })} />
        </Field>
        <Field id={`${id}-chars`} label="حرف‌های مجاز" className="sm:col-span-2">
          {(control) => (
            <Select value={names.chars} onValueChange={(chars) => set({ chars: chars as NameChars })}>
              <SelectTrigger {...control} className="w-full sm:max-w-sm">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {NAME_CHARS.map((chars) => (
                  <SelectItem key={chars} value={chars} hint={<bdi dir="ltr">{chars}</bdi>}>
                    {CHARS_LABELS[chars]}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
        </Field>
      </div>
      <SwitchRow label="فقط حروف کوچک" hint="پنل حروف بزرگ را در نام نمی‌پذیرد." checked={names.lowercase} onCheckedChange={(lowercase) => set({ lowercase })} bordered={false} />
      <Hints hints={hints} />
    </div>
  )
}

/** Each set of characters the shop's secret for a user is made of, in words. */
const SECRET_CHARS_LABELS: Record<SecretChars, string> = {
  '0-9': 'فقط عدد',
  'a-z0-9': 'حروف کوچک انگلیسی و عدد',
  'a-zA-Z0-9': 'حروف کوچک و بزرگ انگلیسی و عدد',
}

/**
 * «مقدارها»: how "no limit" and "never ends" are sent (a terms panel's: a package panel sends no terms), what
 * `{{status}}` becomes for on and off, and «رمز کاربرها» — the rule of the secret the shop makes for a user
 * (`{{secret}}`), turned on or off.
 */
export function ValuesSection({ recipe, onChange, hints, id }: SectionProps) {
  const values = recipe.values
  const set = (changes: Partial<Recipe['values']>) => onChange({ ...recipe, values: { ...values, ...changes } })
  const secret = recipe.secret
  const setSecret = (changes: Partial<NonNullable<Recipe['secret']>>) => onChange({ ...recipe, secret: { ...(secret ?? newSecret()), ...changes } })
  const packages = sellsPackages(recipe)

  return (
    <div className="grid grid-cols-1 gap-4">
      <SectionIntro>
        {packages
          ? 'این مقدارها در درخواست‌ها فرستاده می‌شوند. حجم و زمان را پکیج پنل تعیین می‌کند و فروشگاه آن‌ها را نمی‌فرستد؛ مقدارهای روشن بودن در «خواندن جواب» گفته می‌شوند.'
          : 'این مقدارها در درخواست‌ها فرستاده می‌شوند. در جواب پنل، ۰، null یا نبودن مقدار همیشه یعنی بی‌حد یا بدون پایان؛ مقدارهای روشن بودن هم در «خواندن جواب» گفته می‌شوند.'}
      </SectionIntro>
      {!packages && (
        <>
          <FieldGroup label="حجم نامحدود فرستاده شود به شکل">
            <PageTabs
              as="choice"
              size="sm"
              className="w-fit"
              aria-label="حجم نامحدود فرستاده شود به شکل"
              value={values.unlimited_traffic}
              tabs={ABSENT}
              onChange={(value) => set({ unlimited_traffic: value })}
            />
          </FieldGroup>
          <FieldGroup label="بدون تاریخ پایان فرستاده شود به شکل">
            <PageTabs
              as="choice"
              size="sm"
              className="w-fit"
              aria-label="بدون تاریخ پایان فرستاده شود به شکل"
              value={values.never_expires}
              tabs={ABSENT}
              onChange={(value) => set({ never_expires: value })}
            />
          </FieldGroup>
        </>
      )}
      <div className="grid gap-4 sm:grid-cols-2">
        <Field id={`${id}-on`} label="وضعیت روشن" hint={statusHint('روشن', 'true')}>
          <CodeInput value={values.on} onChange={(event) => set({ on: event.target.value })} placeholder="active" />
        </Field>
        <Field id={`${id}-off`} label="وضعیت خاموش" hint={statusHint('خاموش', 'false')}>
          <CodeInput value={values.off} onChange={(event) => set({ off: event.target.value })} placeholder="disabled" />
        </Field>
      </div>
      <Hints hints={hintsAt(hints, 'values')} />

      <div className="grid gap-3">
        <SwitchRow
          label="رمز کاربرها"
          hint={
            <>
              فروشگاه برای هر کاربر رمز می‌سازد: <bdi dir="ltr">{'{{secret}}'}</bdi> در هر درخواست یک رمز تصادفی تازه با این قاعده است و همانی که فرستاده شود رمز مشتری می‌ماند؛ در ساخت کاربر و تغییر
              لینک به کار می‌رود.
            </>
          }
          checked={secret !== undefined}
          bordered={false}
          onCheckedChange={(on) => {
            if (on) {
              setSecret({})
            } else {
              const next = { ...recipe }
              delete next.secret
              onChange(next)
            }
          }}
        />
        {secret && (
          <div className="grid gap-4 sm:grid-cols-2">
            <Field id={`${id}-secret-length`} label="طول رمز (حرف)" hint={`از ${formatNumber(SECRET_LENGTH.min)} تا ${formatNumber(SECRET_LENGTH.max)} حرف.`}>
              <WholeInput value={secret.length} onChange={(length) => setSecret({ length })} />
            </Field>
            <Field id={`${id}-secret-chars`} label="حرف‌های مجاز">
              {(control) => (
                <Select value={secret.chars} onValueChange={(chars) => setSecret({ chars: chars as SecretChars })}>
                  <SelectTrigger {...control} className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {SECRET_CHARS.map((chars) => (
                      <SelectItem key={chars} value={chars} hint={<bdi dir="ltr">{chars}</bdi>}>
                        {SECRET_CHARS_LABELS[chars]}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              )}
            </Field>
          </div>
        )}
        <Hints hints={hintsAt(hints, 'secret')} />
      </div>
    </div>
  )
}
