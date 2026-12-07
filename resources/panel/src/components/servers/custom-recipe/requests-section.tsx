import { useRef, useState } from 'react'
import { Plus, Trash2 } from 'lucide-react'
import { IconButton } from '@/components/icon-button'
import { FaultCount, FoldCard, SectionIntro } from '@/components/servers/custom-recipe/parts'
import { RequestEditor } from '@/components/servers/custom-recipe/request-editor'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { faultsOf, hintsAt, type Hint } from '@/lib/custom-panel/check'
import { newRequest, OPTIONAL_REQUESTS, REQUEST_ABOUT, REQUEST_LABELS, REQUIRED_REQUESTS, type OptionalRequest, type Recipe, type RecipeRequest, type RequestKey } from '@/lib/custom-panel/recipe'
import { formatNumber } from '@/lib/format'

/** What an optional request starts as once added: its likely method — the term-on-hold ones as a copy of their twin. */
function startOf(recipe: Recipe, key: OptionalRequest): RecipeRequest {
  switch (key) {
    case 'create_on_hold':
      return structuredClone(recipe.requests.create)
    case 'update_on_hold':
      return structuredClone(recipe.requests.update)
    case 'list':
    case 'configs':
    case 'test':
      return newRequest('GET', '/')
    default:
      return newRequest('POST', '/')
  }
}

interface RequestsSectionProps {
  recipe: Recipe
  onChange: (recipe: Recipe) => void
  hints: readonly Hint[]
  id: string
}

/**
 * «درخواست‌ها»: a card per request — the four required first, then the optional ones added —, each folded to its method
 * and path with its faults counted; an optional one is added from a menu that says what it is for, and removed again.
 */
export function RequestsSection({ recipe, onChange, hints, id }: RequestsSectionProps) {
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
  const missing = OPTIONAL_REQUESTS.filter((key) => recipe.requests[key] === undefined)
  const present: RequestKey[] = [...REQUIRED_REQUESTS, ...OPTIONAL_REQUESTS.filter((key) => recipe.requests[key] !== undefined)]

  // The focus once the cards have changed: an added request's path, or — its card gone — the add button.
  const adding = useRef<OptionalRequest | null>(null)
  const addButton = useRef<HTMLButtonElement>(null)

  const add = (key: OptionalRequest) => {
    adding.current = key
    toggle(key, true)
    onChange({ ...recipe, requests: { ...recipe.requests, [key]: startOf(recipe, key) } })
  }
  const remove = (key: OptionalRequest) => {
    const requests = { ...recipe.requests }
    delete requests[key]
    toggle(key, false)
    onChange({ ...recipe, requests })
    requestAnimationFrame(() => addButton.current?.focus())
  }

  return (
    <div className="grid grid-cols-1 gap-3">
      <SectionIntro>
        هر کار فروشگاه با یک درخواست به API پنل انجام می‌شود. ساخت، خواندن، ویرایش و حذف کاربر لازم است؛ بقیه اختیاری‌اند و بدون آن‌ها فروشگاه راه دیگری می‌رود. جواب ساخت و ویرایش خوانده نمی‌شود:
        فروشگاه بعد از آن‌ها کاربر را دوباره می‌خواند.
      </SectionIntro>

      {present.map((key) => {
        const request = recipe.requests[key]
        if (request === undefined) return null
        const at = `requests.${key}`
        const own = hintsAt(hints, at)
        const faults = faultsOf(own).length
        const optional = (OPTIONAL_REQUESTS as readonly string[]).includes(key)
        return (
          <FoldCard
            key={key}
            open={open.has(key)}
            onOpenChange={(shown) => toggle(key, shown)}
            title={
              <>
                <span className="flex flex-wrap items-baseline gap-x-2 text-body font-medium">
                  {REQUEST_LABELS[key]}
                  {!optional && <span className="text-caption font-normal text-faint">(لازم)</span>}
                </span>
                <bdi dir="ltr" className="truncate text-footnote text-muted-foreground">
                  {request.method} {request.path}
                </bdi>
              </>
            }
            aside={<FaultCount count={faults} label={`${formatNumber(faults)} ایراد در ${REQUEST_LABELS[key]}`} />}
            action={
              optional && (
                <IconButton aria-label={`حذف درخواست ${REQUEST_LABELS[key]}`} onClick={() => remove(key as OptionalRequest)}>
                  <Trash2 className="size-4" aria-hidden />
                </IconButton>
              )
            }
          >
            {optional && <SectionIntro>{REQUEST_ABOUT[key as OptionalRequest]}</SectionIntro>}
            <RequestEditor slot={key} request={request} onChange={(next) => setRequest(key, next)} at={at} hints={own} id={`${id}-${key}`} />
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
                <span className="text-body">{REQUEST_LABELS[key]}</span>
                <span className="text-caption text-muted-foreground">{REQUEST_ABOUT[key]}</span>
              </DropdownMenuItem>
            ))}
          </DropdownMenuContent>
        </DropdownMenu>
      )}
    </div>
  )
}
