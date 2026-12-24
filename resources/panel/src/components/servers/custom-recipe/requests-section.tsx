import { useRef, useState } from 'react'
import { Plus, Trash2 } from 'lucide-react'
import { ConfirmModal } from '@/components/confirm-modal'
import { IconButton } from '@/components/icon-button'
import { FaultCount, FoldCard, Hints, SectionIntro } from '@/components/servers/custom-recipe/parts'
import { RequestEditor } from '@/components/servers/custom-recipe/request-editor'
import { SwitchRow } from '@/components/switch-row'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { faultsOf, hintsAt, type Hint } from '@/lib/custom-panel/check'
import {
  addedRequest,
  ALL_REQUESTS,
  lostWith,
  optionalRequests,
  requestAbout,
  requestLabel,
  requiredRequests,
  sellsPackages,
  withoutPackages,
  withPackages,
  type Recipe,
  type RecipeRequest,
  type RequestKey,
} from '@/lib/custom-panel/recipe'
import { formatNumber, listed } from '@/lib/format'
import { sameData } from '@/lib/utils'

interface RequestsSectionProps {
  recipe: Recipe
  onChange: (recipe: Recipe) => void
  hints: readonly Hint[]
  id: string
}

/**
 * «درخواست‌ها»: whether the panel sells packages — a switch that makes the recipe a package panel's or a terms panel's —,
 * then a card per request — those the kind requires first, then the optional ones added —, each folded to its method
 * and path with its faults counted; an optional one is added from a menu that says what it is for, and removed again.
 * What takes away something written — a request removed, the kind switched — is asked first.
 * A request the kind never has (read from a file) stands with its fault, to be removed.
 */
export function RequestsSection({ recipe, onChange, hints, id }: RequestsSectionProps) {
  const packages = sellsPackages(recipe)
  // The cards open: none at first, a request just added.
  const [open, setOpen] = useState<ReadonlySet<RequestKey>>(new Set())
  const toggle = (key: RequestKey, shown: boolean) =>
    setOpen((current) => {
      const next = new Set(current)
      if (shown) next.add(key)
      else next.delete(key)
      return next
    })
  const setRequest = (key: RequestKey, request: RecipeRequest) => onChange({ ...recipe, requests: { ...recipe.requests, [key]: request } })
  const required = requiredRequests(packages)
  const missing = optionalRequests(packages).filter((key) => recipe.requests[key] === undefined)
  const present: RequestKey[] = [...required, ...ALL_REQUESTS.filter((key) => !required.includes(key) && recipe.requests[key] !== undefined)]

  // The focus once the cards have changed: an added request's path, or — its card gone — the add button.
  const adding = useRef<RequestKey | null>(null)
  const addButton = useRef<HTMLButtonElement>(null)

  const add = (key: RequestKey) => {
    adding.current = key
    toggle(key, true)
    onChange({ ...recipe, requests: { ...recipe.requests, [key]: addedRequest(recipe, key) } })
  }
  // A removal asked about: a request with something written, or the recipe made its other kind and what that drops.
  const [removing, setRemoving] = useState<RequestKey | null>(null)
  const [switching, setSwitching] = useState<{ next: Recipe; lost: string[] } | null>(null)

  const remove = (key: RequestKey) => {
    setRemoving(null)
    const requests = { ...recipe.requests }
    delete requests[key]
    toggle(key, false)
    onChange({ ...recipe, requests })
    requestAnimationFrame(() => addButton.current?.focus())
  }
  const switchKind = (on: boolean) => {
    const next = on ? withPackages(recipe) : withoutPackages(recipe)
    const lost = lostWith(recipe, next)
    if (lost.length === 0) onChange(next)
    else setSwitching({ next, lost })
  }

  return (
    <div className="grid grid-cols-1 gap-3">
      <SwitchRow
        label="پنل پکیج می‌فروشد"
        hint="حجم، روز و تعداد کاربر را پکیج‌های پنل تعیین می‌کنند؛ هر پلن یک پکیج را می‌فروشد و ساخت و تمدید از اعتبار فروشگاه در پنل کم می‌کند."
        checked={packages}
        onCheckedChange={switchKind}
        bordered={false}
      />
      {packages ? (
        <SectionIntro>
          هر کار فروشگاه با یک درخواست به API پنل انجام می‌شود. ساخت، خواندن و حذف کاربر، روشن و خاموش کردن، خواندن پکیج‌ها و تمدید با پکیج لازم است؛ بقیه اختیاری‌اند. ساخت کاربر پکیج را با{' '}
          <bdi dir="ltr">{'{{package}}'}</bdi> می‌فرستد و حجم و زمان نمی‌فرستد، و تمدید همان پکیج را دوباره می‌خرد. جواب نوشتن‌ها خوانده نمی‌شود: فروشگاه بعد از آن‌ها کاربر را دوباره می‌خواند.
        </SectionIntro>
      ) : (
        <SectionIntro>
          هر کار فروشگاه با یک درخواست به API پنل انجام می‌شود. ساخت، خواندن، ویرایش و حذف کاربر لازم است؛ بقیه اختیاری‌اند و بدون آن‌ها فروشگاه راه دیگری می‌رود. جواب ساخت و ویرایش خوانده نمی‌شود:
          فروشگاه بعد از آن‌ها کاربر را دوباره می‌خواند.
        </SectionIntro>
      )}
      <Hints hints={hints.filter((hint) => hint.at === 'requests')} />

      {present.map((key) => {
        const request = recipe.requests[key]
        if (request === undefined) return null
        const at = `requests.${key}`
        const own = hintsAt(hints, at)
        const faults = faultsOf(own).length
        const optional = !required.includes(key)
        const label = requestLabel(key, packages)
        const about = requestAbout(key, packages)
        return (
          <FoldCard
            key={key}
            open={open.has(key)}
            onOpenChange={(shown) => toggle(key, shown)}
            title={
              <>
                <span className="flex flex-wrap items-baseline gap-x-2 text-body font-medium">
                  {label}
                  {!optional && <span className="text-caption font-normal text-faint">(لازم)</span>}
                </span>
                <bdi dir="ltr" className="truncate text-footnote text-muted-foreground">
                  {request.method} {request.path}
                </bdi>
              </>
            }
            aside={<FaultCount count={faults} label={`${formatNumber(faults)} ایراد در ${label}`} />}
            action={
              optional && (
                <IconButton aria-label={`حذف درخواست ${label}`} onClick={() => (sameData(request, addedRequest(recipe, key)) ? remove(key) : setRemoving(key))}>
                  <Trash2 className="size-4" aria-hidden />
                </IconButton>
              )
            }
          >
            {about && <SectionIntro>{about}</SectionIntro>}
            <RequestEditor slot={key} packages={packages} request={request} onChange={(next) => setRequest(key, next)} at={at} hints={own} id={`${id}-${key}`} />
          </FoldCard>
        )
      })}

      {missing.length > 0 && (
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <Button ref={addButton} variant="secondary" size="sm" icon={Plus} className="w-fit">
              افزودن درخواست اختیاری
            </Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent
            align="start"
            className="w-80"
            onCloseAutoFocus={(event) => {
              const key = adding.current
              if (key === null) return
              adding.current = null
              event.preventDefault()
              requestAnimationFrame(() => document.getElementById(`${id}-${key}-path`)?.focus())
            }}
          >
            {missing.map((key) => (
              <DropdownMenuItem key={key} onSelect={() => add(key)} className="grid items-start gap-0 py-1.5">
                <span className="text-body">{requestLabel(key, packages)}</span>
                <span className="text-caption text-muted-foreground">{requestAbout(key, packages)}</span>
              </DropdownMenuItem>
            ))}
          </DropdownMenuContent>
        </DropdownMenu>
      )}

      <ConfirmModal
        open={removing !== null}
        onClose={() => setRemoving(null)}
        title="حذف درخواست"
        description={removing === null ? undefined : `درخواست «${requestLabel(removing, packages)}» با هر چه در آن نوشته‌اید از دستورها حذف می‌شود.`}
        confirmLabel="حذف"
        destructive
        onConfirm={() => removing !== null && remove(removing)}
      />
      <ConfirmModal
        open={switching !== null}
        onClose={() => setSwitching(null)}
        title="تغییر نوع پنل"
        description={switching === null ? undefined : `با این تغییر، این‌ها از دستورها حذف می‌شود: ${listed(switching.lost)}.`}
        confirmLabel="تغییر نوع پنل"
        destructive
        onConfirm={() => {
          if (switching === null) return
          setSwitching(null)
          onChange(switching.next)
        }}
      />
    </div>
  )
}
