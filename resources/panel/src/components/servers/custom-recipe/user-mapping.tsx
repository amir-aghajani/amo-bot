import type { ReactNode } from 'react'
import { Field } from '@/components/field'
import { CodeInput, Hints, ParsedInput } from '@/components/servers/custom-recipe/parts'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { PAGE_SIZE, type Hint } from '@/lib/custom-panel/check'
import { CREDENTIAL_LABELS, PACKAGE_FIELDS, TRAFFIC, VALUE_FIELD_ORDER, VALUE_FIELDS, type Unit, type ValueField } from '@/lib/custom-panel/fields'
import { sends, type PackagesMap, type Recipe, type RecipeFlag, type RecipeRequest, type RecipeValue } from '@/lib/custom-panel/recipe'
import { readScalars, scalarsText } from '@/lib/custom-panel/scalars'
import { formatNumber } from '@/lib/format'

interface MappingProps {
  recipe: Recipe
  onChange: (recipe: Recipe) => void
  hints: readonly Hint[]
  id: string
}

/** One place of the mapping: its words, its path field and what goes beside it (a unit), its hints under. */
function Row({
  id,
  label,
  required,
  about,
  path,
  onPath,
  placeholder,
  beside,
  hints,
}: {
  id: string
  label: string
  required?: boolean
  about?: ReactNode
  path: string
  onPath: (path: string) => void
  placeholder: string
  beside?: ReactNode
  hints: Hint[]
}) {
  return (
    <div className="grid gap-1.5">
      <div className="grid items-end gap-2 sm:grid-cols-[minmax(0,1fr)_11rem]">
        <Field id={id} label={label} optional={!required} hint={about}>
          <CodeInput value={path} onChange={(event) => onPath(event.target.value)} placeholder={placeholder} />
        </Field>
        {beside}
      </div>
      <Hints hints={hints} />
    </div>
  )
}

/** A unit picked for a place (beside its path). */
function UnitSelect({ id, label, units, value, onChange }: { id: string; label: string; units: Unit[]; value: string | undefined; onChange: (unit: string) => void }) {
  return (
    <Field id={id} label={label}>
      {(control) => (
        <Select value={value} onValueChange={onChange}>
          <SelectTrigger {...control} className="w-full">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {units.map((each) => (
              <SelectItem key={each.value} value={each.value}>
                {each.label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      )}
    </Field>
  )
}

/**
 * A yes or no read from a value (a user ended, an account blocked): its path, and the values meaning yes beside it.
 * Emptied of both, it is gone; a path emptied keeps the values (unsent: recipeToSend) for when one comes back.
 */
function FlagRow({
  id,
  label,
  valuesLabel,
  about,
  flag,
  onChange,
  placeholder,
  hints,
}: {
  id: string
  label: string
  valuesLabel: string
  about: ReactNode
  flag: RecipeFlag | undefined
  onChange: (flag: RecipeFlag | undefined) => void
  placeholder: string
  hints: Hint[]
}) {
  const values = flag?.values ?? []
  const set = (path: string, next: RecipeFlag['values']) => onChange(path === '' && next.length === 0 ? undefined : { path, values: next })
  return (
    <Row
      id={id}
      label={label}
      about={about}
      path={flag?.path ?? ''}
      onPath={(path) => set(path, values)}
      placeholder={placeholder}
      beside={
        <Field id={`${id}-values`} label={valuesLabel} hint="با ویرگول جدا">
          <ParsedInput value={values} format={scalarsText} parse={readScalars} onChange={(next) => set(flag?.path ?? '', next)} placeholder="true" />
        </Field>
      }
      hints={hints}
    />
  )
}

/** Whether a list's or a catalogue's request holds a paging placeholder: its page size is then asked for. */
function holdsPaging(request: RecipeRequest | undefined): boolean {
  return request !== undefined && ['page', 'offset', 'page_size'].some((name) => sends(request, name))
}

/** How many items a page of a paged list or catalogue holds. */
function PageSizeField({ id, label, value, onChange, hints }: { id: string; label: string; value: number | undefined; onChange: (size: number) => void; hints: Hint[] }) {
  return (
    <div className="grid gap-1.5">
      <Field
        id={id}
        label={label}
        className="sm:max-w-xs"
        hint={
          <>
            درخواست صفحه‌به‌صفحه می‌خواند؛ از {formatNumber(PAGE_SIZE.min)} تا {formatNumber(PAGE_SIZE.max)}، همان که <bdi dir="ltr">{'{{page_size}}'}</bdi> می‌شود.
          </>
        }
      >
        <ParsedInput<number | undefined>
          inputMode="numeric"
          value={value}
          format={(size) => (size === undefined ? '' : String(size))}
          parse={(text) => {
            const latin = text.trim().replace(/[۰-۹]/g, (digit) => String(digit.charCodeAt(0) - 0x06f0))
            return /^\d+$/.test(latin) ? Number(latin) : undefined
          }}
          onChange={(size) => {
            if (size !== undefined) onChange(size)
          }}
          placeholder="100"
        />
      </Field>
      <Hints hints={hints} />
    </div>
  )
}

/**
 * Where a user's fields are in get's answer (and in each item of list's): the user's place — one user, or a list where
 * it is found by its name (and how many the answer says match) —, then each field's path under it and its unit, whether
 * the panel says it has ended, and the username and password the customer gets. An optional field without a path is not
 * read (nor sent: recipeToSend), though the draft keeps its unit — or the link's prefix — for when a path comes back.
 */
export function UserMapping({ recipe, onChange, hints, id }: MappingProps) {
  const user = recipe.user
  const setUser = (changes: Partial<Recipe['user']>) => onChange({ ...recipe, user: { ...user, ...changes } })
  const hintsOf = (at: string) => hints.filter((hint) => hint.at === at)
  const credentials = user.credentials

  // A value field's unit is one of its own (the selects offer no other): the user's fields are written as one record.
  const setValue = (field: ValueField, value: RecipeValue | undefined) => {
    const next: Record<string, unknown> = { ...user }
    if (value === undefined) delete next[field]
    else next[field] = value
    onChange({ ...recipe, user: next as unknown as Recipe['user'] })
  }
  // An optional path emptied is gone.
  const setPath = (key: 'id' | 'second_id' | 'total', path: string) => {
    const next: Recipe['user'] = { ...user }
    if (path === '') delete next[key]
    else next[key] = path
    onChange({ ...recipe, user: next })
  }
  const valueRow = (field: ValueField) => {
    const about = VALUE_FIELDS[field]
    const value: RecipeValue | undefined = user[field]
    const units = about.units
    const unit = value?.unit ?? units[0]?.value
    return (
      <Row
        key={field}
        id={`${id}-${field}`}
        label={about.label}
        required={about.required}
        about={about.about}
        path={value?.path ?? ''}
        placeholder={field}
        // A count emptied is gone; a value with a unit keeps it, unread while it has no path.
        onPath={(path) => setValue(field, unit === undefined ? (path === '' && !about.required ? undefined : { path }) : { path, unit })}
        beside={
          units.length > 0 && (
            <UnitSelect id={`${id}-${field}-unit`} label={`واحد ${about.label}`} units={units} value={unit} onChange={(next) => setValue(field, { path: value?.path ?? '', unit: next })} />
          )
        }
        hints={hintsOf(`user.${field}`)}
      />
    )
  }

  return (
    <div className="grid grid-cols-1 gap-4">
      <div className="grid gap-2">
        <Row
          id={`${id}-root`}
          label="جای کاربر در جواب"
          about="خالی یعنی کل جواب خود کاربر است."
          path={user.root}
          onPath={(root) => setUser({ root })}
          placeholder="data.user"
          hints={hintsOf('user.root')}
          required
        />
        <div className="flex items-center gap-2">
          <Checkbox id={`${id}-many`} checked={user.many} onCheckedChange={(checked) => setUser({ many: checked === true })} />
          <Label htmlFor={`${id}-many`} className="font-normal">
            در این جا لیستی از کاربرهاست؛ کاربر با نامش پیدا می‌شود
          </Label>
        </div>
        {/* Shown without the list too while it holds a path: the server refuses it there, and the fault must be in sight. */}
        {(user.many || user.total !== undefined) && (
          <div className="ps-6">
            <Row
              id={`${id}-total`}
              label="تعداد کل در جواب"
              about="جایی که جواب می‌گوید چند کاربر با این نام پیدا شد؛ کاربری که در لیستی کوتاه‌شده نیست، حذف‌شده خوانده نمی‌شود."
              path={user.total ?? ''}
              onPath={(path) => setPath('total', path)}
              placeholder="total"
              hints={hintsOf('user.total')}
            />
          </div>
        )}
      </div>

      <Row id={`${id}-name`} label="نام کاربر" required path={user.name} onPath={(name) => setUser({ name })} placeholder="username" hints={hintsOf('user.name')} />
      <Row
        id={`${id}-id`}
        label="شناسه کاربر"
        about={
          <>
            برای درخواست‌هایی که <bdi dir="ltr">{'{{id}}'}</bdi> دارند.
          </>
        }
        path={user.id ?? ''}
        onPath={(path) => setPath('id', path)}
        placeholder="id"
        hints={hintsOf('user.id')}
      />
      <Row
        id={`${id}-second-id`}
        label="شناسه دوم"
        about={
          <>
            برای درخواست‌هایی که <bdi dir="ltr">{'{{second_id}}'}</bdi> دارند (مثل شناسه پکیج فعلی کاربر).
          </>
        }
        path={user.second_id ?? ''}
        onPath={(path) => setPath('second_id', path)}
        placeholder="active_plan.id"
        hints={hintsOf('user.second_id')}
      />

      {VALUE_FIELD_ORDER.map(valueRow)}

      <Row
        id={`${id}-enabled`}
        label="روشن بودن"
        required
        path={user.enabled.path}
        onPath={(path) => setUser({ enabled: { ...user.enabled, path } })}
        placeholder="status"
        beside={
          <Field id={`${id}-enabled-on`} label="مقدارهای روشن" hint="با ویرگول جدا">
            <ParsedInput value={user.enabled.on} format={scalarsText} parse={readScalars} onChange={(on) => setUser({ enabled: { ...user.enabled, on } })} placeholder="active, true" />
          </Field>
        }
        hints={hintsOf('user.enabled')}
      />

      <FlagRow
        id={`${id}-ended`}
        label="تمام شده"
        valuesLabel="مقدارهای تمام شده"
        about="وقتی این مقدار را دارد، کاربر همین حالا تمام‌شده خوانده می‌شود (پایانی که گذشته، همان می‌ماند)."
        flag={user.ended}
        onChange={(ended) => {
          const next = { ...user, ended }
          if (ended === undefined) delete next.ended
          onChange({ ...recipe, user: next })
        }}
        placeholder="is_expired"
        hints={hintsOf('user.ended')}
      />

      <Row
        id={`${id}-link`}
        label="لینک اشتراک"
        path={user.link?.path ?? ''}
        // Emptied, a link keeps its prefix (unread, unsent) for when its path comes back.
        onPath={(path) => setUser({ link: path === '' && !user.link?.prefix ? undefined : { ...user.link, path } })}
        placeholder="subscription_url"
        beside={
          user.link && (
            <Field id={`${id}-link-prefix`} label="پیشوند لینک نسبی" optional>
              <CodeInput value={user.link.prefix ?? ''} onChange={(event) => setUser({ link: { path: user.link?.path ?? '', prefix: event.target.value } })} placeholder="https://sub.example.com" />
            </Field>
          )
        }
        hints={hintsOf('user.link')}
      />

      <Row
        id={`${id}-configs`}
        label="کانفیگ‌ها"
        about="لیستی از متن‌ها، یا یک متن چندخطی (یا base64 آن)."
        path={user.configs?.path ?? ''}
        onPath={(path) => setUser({ configs: path === '' ? undefined : { path } })}
        placeholder="links"
        hints={hintsOf('user.configs')}
      />

      <div className="grid gap-2">
        <div className="flex items-center gap-2">
          <Checkbox
            id={`${id}-credentials`}
            checked={credentials !== undefined}
            onCheckedChange={(checked) => {
              const next: Recipe['user'] = { ...user }
              if (checked === true) next.credentials = { username: '', password: '' }
              else delete next.credentials
              onChange({ ...recipe, user: next })
            }}
          />
          <Label htmlFor={`${id}-credentials`} className="font-normal">
            نام کاربری و رمز
          </Label>
        </div>
        <p className="text-footnote text-muted-foreground">نام کاربری و رمزی که مشتری با آن وصل می‌شود، برای سروری که «تحویل سرویس» آن نام کاربری و رمز دارد.</p>
        {credentials && (
          <div className="grid gap-3 ps-6 sm:grid-cols-2">
            <Row
              id={`${id}-credentials-username`}
              label={CREDENTIAL_LABELS.username}
              about="خالی یعنی همان نامی که فروشگاه برای کاربر ساخته."
              path={credentials.username ?? ''}
              onPath={(username) => setUser({ credentials: { ...credentials, username } })}
              placeholder="username"
              hints={[]}
            />
            <Row
              id={`${id}-credentials-password`}
              label={CREDENTIAL_LABELS.password}
              about={
                <>
                  خالی یعنی رمزی که فروشگاه با <bdi dir="ltr">{'{{secret}}'}</bdi> فرستاده.
                </>
              }
              path={credentials.password ?? ''}
              onPath={(password) => setUser({ credentials: { ...credentials, password } })}
              placeholder="password"
              hints={[]}
            />
          </div>
        )}
        <Hints hints={hintsOf('user.credentials')} />
      </div>
    </div>
  )
}

/** Where the users and their count are in list's answer — and, its request paging, how many a page holds. */
export function ListMapping({ recipe, onChange, hints, id }: MappingProps) {
  const list = recipe.list ?? { items: '' }
  const hintsOf = (at: string) => hints.filter((hint) => hint.at === at)

  return (
    <div className="grid gap-3">
      <div className="grid gap-3 sm:grid-cols-2">
        <Row
          id={`${id}-items`}
          label="جای کاربرها"
          about="خالی یعنی کل جواب لیست کاربرهاست."
          required
          path={list.items}
          onPath={(items) => onChange({ ...recipe, list: { ...list, items } })}
          placeholder="data.users"
          hints={hintsOf('list.items')}
        />
        <Row
          id={`${id}-total`}
          label="تعداد کل کاربرها"
          about="اگر بیشتر از کاربرهای جواب باشد، کاربرها یکی‌یکی خوانده می‌شوند."
          path={list.total ?? ''}
          onPath={(total) => {
            const next: NonNullable<Recipe['list']> = { ...list, total }
            if (total === '') delete next.total
            onChange({ ...recipe, list: next })
          }}
          placeholder="data.total"
          hints={hintsOf('list.total')}
        />
      </div>
      {holdsPaging(recipe.requests.list) && (
        <PageSizeField
          id={`${id}-page-size`}
          label="کاربرهای هر صفحه"
          value={list.page_size}
          onChange={(page_size) => onChange({ ...recipe, list: { ...list, page_size } })}
          hints={hintsOf('list.page_size')}
        />
      )}
    </div>
  )
}

/**
 * Where the configs are in the configs request's answer, and whether it is JSON or lines of text — the whole body, its
 * path emptied as the text is chosen.
 */
export function ConfigsMapping({ recipe, onChange, hints, id }: MappingProps) {
  const answer = recipe.configs_answer ?? { path: '', format: 'json' as const }

  return (
    <Row
      id={`${id}-configs-path`}
      label="جای کانفیگ‌ها در جواب"
      required
      about={answer.format === 'text' ? 'جواب متنی همه بدنه است؛ خالی بماند.' : 'خالی یعنی کل جواب.'}
      path={answer.path}
      onPath={(path) => onChange({ ...recipe, configs_answer: { ...answer, path } })}
      placeholder="links"
      beside={
        <Field id={`${id}-configs-format`} label="نوع جواب">
          {(control) => (
            <Select value={answer.format} onValueChange={(format) => onChange({ ...recipe, configs_answer: format === 'text' ? { path: '', format } : { ...answer, format: 'json' } })}>
              <SelectTrigger {...control} className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="json">JSON</SelectItem>
                <SelectItem value="text">متن خط‌به‌خط یا base64</SelectItem>
              </SelectContent>
            </Select>
          )}
        </Field>
      }
      hints={hints.filter((hint) => hint.at === 'configs_answer.path')}
    />
  )
}

/** Words typed between commas: each trimmed, none blank. */
const readWords = (typed: string): string[] =>
  typed
    .split(',')
    .map((word) => word.trim())
    .filter((word) => word !== '')

/**
 * Where a package panel's packages are in the «خواندن پکیج‌ها» answer, and each one's values under its item: its key
 * (what `{{package}}` becomes), title, traffic with its unit and the words meaning unlimited, whole days, devices and
 * price — and, its request paging, how many a page holds.
 */
export function PackagesMapping({ recipe, onChange, hints, id }: MappingProps) {
  const map = recipe.packages
  if (!map) return null
  const set = (changes: Partial<PackagesMap>) => onChange({ ...recipe, packages: { ...map, ...changes } })
  // An optional place emptied is gone.
  const setOptional = (key: 'devices' | 'price', path: string) => {
    const next: PackagesMap = { ...map }
    if (path === '') delete next[key]
    else next[key] = path
    onChange({ ...recipe, packages: next })
  }
  const hintsOf = (at: string) => hints.filter((hint) => hint.at === at)

  return (
    <div className="grid grid-cols-1 gap-4">
      <Row
        id={`${id}-items`}
        label="جای پکیج‌ها"
        required
        about="خالی یعنی کل جواب لیست پکیج‌هاست."
        path={map.items ?? ''}
        onPath={(items) => set({ items })}
        placeholder="plans"
        hints={hintsOf('packages.items')}
      />
      <Row
        id={`${id}-key`}
        label={PACKAGE_FIELDS.key}
        required
        about={
          <>
            همان که <bdi dir="ltr">{'{{package}}'}</bdi> می‌شود.
          </>
        }
        path={map.key}
        onPath={(key) => set({ key })}
        placeholder="id"
        hints={hintsOf('packages.key')}
      />
      <Row id={`${id}-title`} label={PACKAGE_FIELDS.title} required path={map.title} onPath={(title) => set({ title })} placeholder="title" hints={hintsOf('packages.title')} />
      <Row
        id={`${id}-traffic`}
        label={PACKAGE_FIELDS.traffic}
        required
        about="۰، null یا نبودن یعنی نامحدود."
        path={map.traffic.path}
        onPath={(path) => set({ traffic: { ...map.traffic, path } })}
        placeholder="traffic"
        beside={
          <UnitSelect
            id={`${id}-traffic-unit`}
            label={`واحد ${PACKAGE_FIELDS.traffic}`}
            units={TRAFFIC}
            value={map.traffic.unit}
            onChange={(unit) => set({ traffic: { ...map.traffic, unit: unit as PackagesMap['traffic']['unit'] } })}
          />
        }
        hints={hintsOf('packages.traffic')}
      />
      <div className="grid gap-1.5">
        <Field id={`${id}-unlimited`} label="مقدارهای حجم نامحدود" optional hint="کلمه‌هایی که پنل در جای حجم برای نامحدود می‌نویسد، با ویرگول جدا.">
          <ParsedInput
            value={map.unlimited ?? []}
            format={(words) => words.join(', ')}
            parse={readWords}
            onChange={(unlimited) => {
              const next: PackagesMap = { ...map, unlimited }
              if (unlimited.length === 0) delete next.unlimited
              onChange({ ...recipe, packages: next })
            }}
            placeholder="Unlimited"
          />
        </Field>
        <Hints hints={hintsOf('packages.unlimited')} />
      </div>
      <Row
        id={`${id}-days`}
        label={PACKAGE_FIELDS.days}
        required
        about="روزهای کل پکیج؛ ۰ یا نبودن یعنی بدون پایان."
        path={map.days}
        onPath={(days) => set({ days })}
        placeholder="days"
        hints={hintsOf('packages.days')}
      />
      <Row
        id={`${id}-devices`}
        label={PACKAGE_FIELDS.devices}
        about="۰ یا نبودن یعنی بدون محدودیت."
        path={map.devices ?? ''}
        onPath={(path) => setOptional('devices', path)}
        placeholder="devices"
        hints={hintsOf('packages.devices')}
      />
      <Row
        id={`${id}-price`}
        label={PACKAGE_FIELDS.price}
        about="فقط به شما نشان داده می‌شود، به واحد پول خود پنل؛ با قیمت‌های فروشگاه مقایسه نمی‌شود."
        path={map.price ?? ''}
        onPath={(path) => setOptional('price', path)}
        placeholder="price"
        hints={hintsOf('packages.price')}
      />
      {holdsPaging(recipe.requests.packages) && (
        <PageSizeField id={`${id}-page-size`} label="پکیج‌های هر صفحه" value={map.page_size} onChange={(page_size) => set({ page_size })} hints={hintsOf('packages.page_size')} />
      )}
    </div>
  )
}

/** Where the shop's credit is in the «اعتبار پنل» answer: what is left, and whether the account is blocked — one at least. */
export function BalanceMapping({ recipe, onChange, hints, id }: MappingProps) {
  const balance = recipe.balance ?? {}
  const hintsOf = (at: string) => hints.filter((hint) => hint.at === at)

  return (
    <div className="grid grid-cols-1 gap-4">
      <Row
        id={`${id}-available`}
        label="اعتبار مانده"
        about="عدد خود پنل، همان‌طور که می‌نویسد در صفحه سرور نشان داده می‌شود."
        path={balance.available ?? ''}
        onPath={(available) => {
          const next: NonNullable<Recipe['balance']> = { ...balance, available }
          if (available === '') delete next.available
          onChange({ ...recipe, balance: next })
        }}
        placeholder="available_credit"
        hints={hintsOf('balance.available')}
      />
      <FlagRow
        id={`${id}-blocked`}
        label="مسدود بودن"
        valuesLabel="مقدارهای مسدود"
        about="وقتی این مقدار را دارد، حساب فروشگاه در پنل مسدود است و این سرور نمی‌فروشد."
        flag={balance.blocked}
        onChange={(blocked) => {
          const next = { ...balance, blocked }
          if (blocked === undefined) delete next.blocked
          onChange({ ...recipe, balance: next })
        }}
        placeholder="is_blocked"
        hints={hintsOf('balance.blocked')}
      />
      <Hints hints={hintsOf('balance')} />
    </div>
  )
}
