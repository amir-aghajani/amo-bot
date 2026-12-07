import type { ReactNode } from 'react'
import { Field } from '@/components/field'
import { CodeInput, Hints, ParsedInput } from '@/components/servers/custom-recipe/parts'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { Hint } from '@/lib/custom-panel/check'
import { VALUE_FIELD_ORDER, VALUE_FIELDS, type ValueField } from '@/lib/custom-panel/fields'
import type { Recipe, RecipeValue } from '@/lib/custom-panel/recipe'
import { readScalars, scalarsText } from '@/lib/custom-panel/scalars'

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

/**
 * Where a user's fields are in get's answer (and in each item of list's): the user's place — one user, or a list where
 * it is found by its name —, then each field's path under it and its unit. An optional field without a path is not
 * read (nor sent: recipeToSend), though the draft keeps its unit — or the link's prefix — for when a path comes back.
 */
export function UserMapping({ recipe, onChange, hints, id }: MappingProps) {
  const user = recipe.user
  const setUser = (changes: Partial<Recipe['user']>) => onChange({ ...recipe, user: { ...user, ...changes } })
  const hintsOf = (at: string) => hints.filter((hint) => hint.at === at)

  // A value field's unit is one of its own (the selects offer no other): the user's fields are written as one record.
  const setValue = (field: ValueField, value: RecipeValue | undefined) => {
    const next: Record<string, unknown> = { ...user }
    if (value === undefined) delete next[field]
    else next[field] = value
    onChange({ ...recipe, user: next as unknown as Recipe['user'] })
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
            <Field id={`${id}-${field}-unit`} label={`واحد ${about.label}`}>
              {(control) => (
                <Select value={unit} onValueChange={(next) => setValue(field, { path: value?.path ?? '', unit: next })}>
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
        onPath={(path) => setUser({ id: path === '' ? undefined : path })}
        placeholder="id"
        hints={hintsOf('user.id')}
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
    </div>
  )
}

/** Where the users and their count are in list's answer. */
export function ListMapping({ recipe, onChange, hints, id }: MappingProps) {
  const list = recipe.list ?? { items: '' }
  const hintsOf = (at: string) => hints.filter((hint) => hint.at === at)

  return (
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
        onPath={(total) => onChange({ ...recipe, list: total === '' ? { items: list.items } : { ...list, total } })}
        placeholder="data.total"
        hints={hintsOf('list.total')}
      />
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
