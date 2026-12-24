import { useId, useState } from 'react'
import { Plus, Trash2 } from 'lucide-react'
import { useRowFocus } from '@/components/add-row'
import { FieldGroup } from '@/components/field'
import { IconButton } from '@/components/icon-button'
import { OrderControls } from '@/components/order-controls'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import type { FieldErrors } from '@/lib/api'
import type { TutorialLink } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import { TUTORIAL_WORDS, TUTORIALS } from '@/lib/limits'
import { nextKey } from '@/lib/next-key'
import { cn } from '@/lib/utils'

/** What the server's address rule says against a button's address (Tutorials\Support\Words::webAddressProblem), in its words. */
const WEB_ADDRESS = {
  hidden: 'آدرس فاصله یا کاراکتر نامرئی دارد؛ آدرس را دوباره کپی کنید یا بنویسید.',
  whole: 'آدرس باید یک آدرس کامل باشد که با https:// یا http:// شروع می‌شود.',
  login: 'آدرس نباید نام کاربری یا رمز داشته باشد (بخشی که پیش از @ می‌آید).',
  domain: 'آدرس باید به یک دامنه، مثل example.com، برود؛ localhost و آدرس IP پذیرفته نمی‌شود.',
}

/**
 * What is wrong with an address for a Telegram URL button, as the server judges it: http or https, written whole, to a
 * domain (not localhost, not an IP), with no login before an @ and no space or invisible mark (a zero-width non-joiner
 * aside, which Persian paths carry); null when nothing.
 */
export function webAddressProblem(address: string): string | null {
  const url = address.trim()
  if ([...url].length > TUTORIAL_WORDS.URL_MAX) return `آدرس حداکثر ${formatNumber(TUTORIAL_WORDS.URL_MAX)} کاراکتر است.`
  if (/[\s\p{Cc}\p{Z}]|(?!\u200c)\p{Cf}/u.test(url)) return WEB_ADDRESS.hidden
  let parsed: URL
  try {
    parsed = new URL(url)
  } catch {
    return WEB_ADDRESS.whole
  }
  if (!/^https?:\/\//i.test(url) || (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') || parsed.hostname === '') return WEB_ADDRESS.whole
  if (parsed.username !== '' || parsed.password !== '') return WEB_ADDRESS.login
  const host = parsed.hostname.toLowerCase().replace(/\.$/, '')
  const labels = host.split('.')
  const last = labels[labels.length - 1] ?? ''
  if (labels.length < 2 || labels.includes('') || host === 'localhost' || host.endsWith('.localhost') || /^\d+$/.test(last) || host.startsWith('[')) return WEB_ADDRESS.domain

  return null
}

/** What is wrong with a link as typed, under its field's name (`links.0.url`), in the server's words' spirit; empty when nothing. */
export function linkProblems(links: TutorialLink[]): FieldErrors {
  const problems: FieldErrors = {}
  links.forEach((link, index) => {
    const label = link.label.trim()
    const url = link.url.trim()
    if (label === '') problems[`links.${index}.label`] = ['متن دکمه را بنویسید.']
    else if ([...label].length > TUTORIALS.LINK_LABEL_MAX) problems[`links.${index}.label`] = [`متن دکمه حداکثر ${formatNumber(TUTORIALS.LINK_LABEL_MAX)} کاراکتر است.`]
    if (url === '') problems[`links.${index}.url`] = ['آدرس را بنویسید.']
    else {
      const problem = webAddressProblem(url)
      if (problem !== null) problems[`links.${index}.url`] = [problem]
    }
  })
  return problems
}

interface LinksEditorProps {
  links: TutorialLink[]
  onChange: (links: TutorialLink[]) => void
  /** The most a guide holds (`limits.links`). */
  max: number
  /** The refusals: the form's own or the server's, by `links` and `links.N.label` / `links.N.url`. */
  error: (field: string) => string | undefined
}

/**
 * Where a guide's app is installed from: a list of a button's label and its address (http or https), in order — the
 * bot's URL buttons under the guide, the mini app's and the website's install links. A row's address is checked as it
 * is typed; the save checks every row. The focus never falls to the document as rows come and go (useRowFocus): a new
 * link's text takes it.
 */
export function LinksEditor({ links, onChange, max, error }: LinksEditorProps) {
  const ids = useId()
  // Each row's own key, which goes with it as it moves (so its arrows keep the focus): links have no ids of their own.
  const [keys, setKeys] = useState(() => links.map((_, index) => index))
  // The links put back from outside (the form's revert): keys afresh.
  if (keys.length !== links.length) setKeys(links.map((_, index) => nextKey(keys) + index))
  const { block, added, removed } = useRowFocus((key: number) => key)

  const change = (index: number, patch: Partial<TutorialLink>) => onChange(links.map((link, at) => (at === index ? { ...link, ...patch } : link)))
  const move = (index: number, delta: -1 | 1) => {
    const swap = <T,>(rows: T[]): T[] => {
      const next = [...rows]
      const [moved] = next.splice(index, 1)
      if (moved !== undefined) next.splice(index + delta, 0, moved)
      return next
    }
    setKeys(swap(keys))
    onChange(swap(links))
  }
  const add = () => {
    const key = nextKey(keys)
    added(key, 'label')
    setKeys([...keys, key])
    onChange([...links, { label: '', url: '' }])
  }
  const remove = (index: number) => {
    const left = keys.filter((_, at) => at !== index)
    removed(left, index)
    setKeys(left)
    onChange(links.filter((_, at) => at !== index))
  }

  return (
    <FieldGroup label="لینک‌های نصب" optional description="جایی که برنامه از آن نصب می‌شود؛ مثل Google Play، App Store یا صفحه دانلود. هر لینک یک دکمه زیر آموزش در ربات است." error={error('links')}>
      <div ref={block} className="grid gap-1.5">
        {links.length > 0 && (
          <ul className="grid gap-2">
            {links.map((link, index) => {
              const labelError = error(`links.${index}.label`)
              // A typed address that is no web address is said at once; one left empty waits for the save.
              const urlError = error(`links.${index}.url`) ?? (link.url.trim() !== '' ? (webAddressProblem(link.url) ?? undefined) : undefined)
              const name = link.label.trim() || `لینک ${formatNumber(index + 1)}`
              // Each field's refusal read with it: the row's own ids, which go with it as it moves.
              const labelErrorId = `${ids}-${keys[index] ?? index}-label`
              const urlErrorId = `${ids}-${keys[index] ?? index}-url`
              return (
                <li key={keys[index] ?? `new-${index}`} data-row={keys[index]} className="grid gap-1.5 rounded-lg border border-border p-2.5">
                  <div className="flex flex-wrap items-start gap-2">
                    <div className="grid min-w-0 flex-1 basis-36 gap-1">
                      <Input
                        data-part="label"
                        aria-label={`متن دکمه لینک ${formatNumber(index + 1)}`}
                        aria-invalid={labelError !== undefined}
                        aria-describedby={labelError === undefined ? undefined : labelErrorId}
                        value={link.label}
                        placeholder="Google Play"
                        onChange={(event) => change(index, { label: event.target.value })}
                      />
                    </div>
                    <div className="grid min-w-0 flex-[2] basis-56 gap-1">
                      <Input
                        dir="ltr"
                        type="url"
                        inputMode="url"
                        aria-label={`آدرس لینک ${formatNumber(index + 1)}`}
                        aria-invalid={urlError !== undefined}
                        aria-describedby={urlError === undefined ? undefined : urlErrorId}
                        value={link.url}
                        placeholder="https://"
                        className="text-left"
                        onChange={(event) => change(index, { url: event.target.value })}
                      />
                    </div>
                    {/* On a phone the bin keeps the arrows' 12px from them: a finger's 44px press each, not over the other. */}
                    <div className="flex items-center gap-1 pt-1 max-md:gap-3">
                      <OrderControls label={name} index={index} count={links.length} onMove={(delta) => move(index, delta)} />
                      <IconButton data-part="remove" aria-label={`حذف ${name}`} className="size-7 rounded-md max-md:size-8" onClick={() => remove(index)}>
                        <Trash2 className="size-3.5" aria-hidden />
                      </IconButton>
                    </div>
                  </div>
                  {(labelError ?? urlError) && (
                    <div className="grid gap-0.5 text-footnote text-danger">
                      {labelError && <p id={labelErrorId}>{labelError}</p>}
                      {urlError && <p id={urlErrorId}>{urlError}</p>}
                    </div>
                  )}
                </li>
              )
            })}
          </ul>
        )}
        <div className="flex flex-wrap items-center gap-3">
          <Button data-add variant="secondary" size="sm" icon={Plus} aria-disabled={links.length >= max} onClick={add}>
            افزودن لینک
          </Button>
          <span className={cn('text-footnote', links.length >= max ? 'text-warning' : 'text-muted-foreground')}>
            {formatNumber(links.length)} از {formatNumber(max)} لینک
          </span>
        </div>
      </div>
    </FieldGroup>
  )
}
