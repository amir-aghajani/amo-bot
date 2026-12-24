import { Component, Suspense, type ErrorInfo, type ReactNode } from 'react'
import { NameEmoji } from '@/components/bot-texts/name-emoji'
import { Disclosure } from '@/components/disclosure'
import { isRecipeField, isSecretState, leftBehind, NOTHING_KEPT, shownFields, type DriverDraft } from '@/components/driver-form/draft'
import { reportFailure } from '@/components/error-boundary'
import { ErrorState } from '@/components/error-state'
import { Field, FieldGroup } from '@/components/field'
import { PageTabs } from '@/components/page-tabs'
import { SecretField } from '@/components/secret-field'
import type { RecipeHost } from '@/components/servers/custom-recipe/host'
import { SwitchRow } from '@/components/switch-row'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Textarea } from '@/components/ui/textarea'
import type { DriverDescription, DriverValues, FieldDescription, FieldType } from '@/lib/api-types'
import { digitsOnly, formatCardNumber } from '@/lib/format'
import { lazyPage } from '@/lib/lazy-page'

/** The kinds whose content is Latin whatever the field says: drawn left to right. */
const LTR: ReadonlySet<FieldType> = new Set(['number', 'amount', 'list', 'email', 'url', 'host', 'path'])

/** The keyboard a phone offers for a kind. */
const INPUT_MODES: Partial<Record<FieldType, 'numeric' | 'decimal' | 'email' | 'url'>> = { number: 'numeric', amount: 'decimal', email: 'email', url: 'url', host: 'url' }

/** The most choices drawn side by side (a mode, an encryption); more go in a list. */
const SIDE_BY_SIDE = 3

/** A bank card's digits: what a card field holds at most. */
const CARD_DIGITS = 16

/** «پنل سفارشی»'s recipe editor, in a chunk of its own: only a custom server's form loads it. */
const CustomRecipeEditor = lazyPage(
  () => import('@/components/servers/custom-recipe/custom-recipe-editor'),
  (module) => module.CustomRecipeEditor,
)

interface DriverFieldsProps {
  driver: DriverDescription
  /**
   * What the server keeps for the driver — a secret's state, the values a bound secret was saved with —; undefined while
   * nothing is (the installer, a driver other than the one saved).
   */
  stored?: DriverValues
  draft: DriverDraft
  set: (name: string, value: string | boolean) => void
  error: (name: string) => string | undefined
  /** What the fields' ids begin with: unique on the page (`db`, `mail`). */
  idPrefix: string
  /** For «پنل سفارشی»'s recipe field: the server form around it (its draft, its test run and tries). */
  recipeHost?: RecipeHost
}

/**
 * A driver's form drawn from its description alone: each shown field by its type (a choice of three or fewer side by
 * side, more in a list; a secret kept unless typed again or cleared; a card number in groups of four; a premium emoji
 * picked for the name it is bound to, its plain emoji put at that name's start), Latin content
 * left to right, the `advanced` fields under «تنظیمات پیشرفته». A kept secret whose bound field moved shows the server's
 * `moved` words before the save would be refused. «پنل سفارشی»'s recipe is drawn by its own editor, the whole row wide.
 */
export function DriverFields({ driver, stored, draft, set, error, idPrefix, recipeHost }: DriverFieldsProps) {
  const shown = shownFields(driver, draft)
  const control = (field: FieldDescription) => (
    <DriverField
      key={field.name}
      id={`${idPrefix}_${field.name}`}
      field={field}
      draft={draft}
      set={set}
      error={error(field.name)}
      stored={stored}
      movedHint={leftBehind(driver, field, draft, stored)}
      recipeHost={recipeHost}
    />
  )
  const basic = shown.filter((field) => !field.advanced)
  const advanced = shown.filter((field) => field.advanced)

  return (
    <>
      {basic.length > 0 && <div className="grid gap-4 sm:grid-cols-2">{basic.map(control)}</div>}
      {advanced.length > 0 && (
        <Disclosure label="تنظیمات پیشرفته">
          <div className="grid gap-4 sm:grid-cols-2">{advanced.map(control)}</div>
        </Disclosure>
      )}
    </>
  )
}

interface DriverFieldProps {
  id: string
  field: FieldDescription
  draft: DriverDraft
  set: (name: string, value: string | boolean) => void
  error: string | undefined
  stored: DriverValues | undefined
  /** A secret kept for an address that moved: its `moved` words in place of its hint, and a value asked. */
  movedHint: boolean
  recipeHost: RecipeHost | undefined
}

function DriverField({ id, field, draft, set, error, stored, movedHint, recipeHost }: DriverFieldProps) {
  const value = draft[field.name]
  const text = typeof value === 'string' ? value : ''
  const label = field.unit === null ? field.label : `${field.label} (${field.unit})`
  const hint = field.hint ?? undefined

  if (isRecipeField(field)) {
    return (
      <EditorBoundary label={label}>
        <Suspense fallback={<Skeleton className="h-64 w-full rounded-xl sm:col-span-2" aria-busy="true" aria-label={`در حال بارگذاری ${label}`} />}>
          <CustomRecipeEditor id={id} label={label} hint={hint} value={text} onChange={(next) => set(field.name, next)} error={error} host={recipeHost} />
        </Suspense>
      </EditorBoundary>
    )
  }

  switch (field.type) {
    case 'toggle':
      return <SwitchRow label={label} hint={hint} checked={value === true} onCheckedChange={(checked) => set(field.name, checked)} error={error} bordered={false} className="sm:col-span-2" />
    case 'secret': {
      const kept = stored?.[field.name]
      return (
        <SecretField
          id={id}
          label={label}
          stored={isSecretState(kept) ? kept : NOTHING_KEPT}
          value={text}
          onChange={(next) => set(field.name, next)}
          clear={draft[`clear_${field.name}`] === true}
          onClear={(clear) => set(`clear_${field.name}`, clear)}
          error={error}
          hint={movedHint ? (field.moved ?? hint) : hint}
          stays={!movedHint}
          optional={!field.required}
          // One the form cannot go without (an online gateway's token) is typed anew, never emptied: the server refuses that.
          clearable={!field.required}
        />
      )
    }
    case 'choice':
      return field.options.length <= SIDE_BY_SIDE ? (
        <ChoiceRow field={field} label={label} value={text} set={set} error={error} hint={hint} />
      ) : (
        <Field id={id} label={label} hint={hint} error={error} optional={!field.required}>
          {(control) => (
            <Select value={text} onValueChange={(next) => set(field.name, next)}>
              <SelectTrigger {...control} className="w-full sm:max-w-xs">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {field.options.map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    <bdi>{option.label}</bdi>
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
        </Field>
      )
    case 'textarea':
      return (
        <Field id={id} label={label} hint={hint} error={error} optional={!field.required} className="sm:col-span-2">
          <Textarea dir={field.ltr ? 'ltr' : undefined} value={text} onChange={(e) => set(field.name, e.target.value)} placeholder={field.placeholder ?? undefined} />
        </Field>
      )
    case 'premium_emoji': {
      // For the name it is bound to (a server's): picked, its plain emoji leads that name.
      const named = field.bound_to[0] ?? 'name'
      const name = draft[named]
      return (
        <div className="sm:col-span-2">
          <NameEmoji
            id={id}
            name={typeof name === 'string' ? name : ''}
            emojiId={text === '' ? null : text}
            error={error}
            onChange={(changes) => {
              if (changes.name !== undefined) set(named, changes.name)
              set(field.name, changes.emoji_id ?? '')
            }}
          />
        </div>
      )
    }
    case 'card':
      // As the card is printed — its digits in groups of four, typed on a phone's number pad —, kept as its digits alone.
      return (
        <Field id={id} label={label} hint={hint} error={error} optional={!field.required}>
          <Input
            dir="ltr"
            inputMode="numeric"
            autoComplete="off"
            spellCheck={false}
            value={formatCardNumber(text)}
            onChange={(e) => set(field.name, digitsOnly(e.target.value).slice(0, CARD_DIGITS))}
            placeholder={field.placeholder ?? undefined}
          />
        </Field>
      )
    default:
      return (
        <Field id={id} label={label} hint={hint} error={error} optional={!field.required}>
          <Input
            dir={field.ltr || LTR.has(field.type) ? 'ltr' : undefined}
            inputMode={INPUT_MODES[field.type]}
            autoComplete="off"
            spellCheck={false}
            value={text}
            onChange={(e) => set(field.name, e.target.value)}
            placeholder={field.placeholder ?? undefined}
          />
        </Field>
      )
  }
}

/**
 * The recipe editor's own net: its file that did not load (offline, a build gone) or an editor that failed to draw is
 * said in its place, the rest of the form and its draft kept — «تلاش دوباره» asks for the file again (a stale build
 * reloads first, lib/lazy-page) and draws the editor afresh. A failure is reported as a page's is.
 */
class EditorBoundary extends Component<{ label: string; children: ReactNode }, { error: unknown; failed: boolean }> {
  state = { error: null as unknown, failed: false }

  static getDerivedStateFromError(error: unknown): { error: unknown; failed: boolean } {
    return { error, failed: true }
  }

  componentDidCatch(error: unknown, info: ErrorInfo): void {
    CustomRecipeEditor.preload()
    reportFailure(error, info)
  }

  private retry = (): void => {
    this.setState({ error: null, failed: false })
  }

  render(): ReactNode {
    if (!this.state.failed) return this.props.children
    return <ErrorState error={this.state.error ?? new Error(String(this.state.error))} what={this.props.label} onRetry={this.retry} className="sm:col-span-2" />
  }
}

interface ChoiceRowProps {
  field: FieldDescription
  label: string
  value: string
  set: (name: string, value: string) => void
  error: string | undefined
  hint: string | undefined
}

/** A few choices side by side (PageTabs as a radio group): one field of the form, focused whole when it is refused. */
function ChoiceRow({ field, label, value, set, error, hint }: ChoiceRowProps) {
  return (
    <FieldGroup label={label} error={error} hint={hint} className="sm:col-span-2">
      <PageTabs as="choice" size="sm" className="w-fit" aria-label={field.label} value={value} tabs={field.options} onChange={(next) => set(field.name, next)} />
    </FieldGroup>
  )
}
