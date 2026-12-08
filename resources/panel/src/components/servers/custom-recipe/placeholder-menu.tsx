import { useRef, type RefObject } from 'react'
import { Braces } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { jsonInsertion, placeholdersOf, written } from '@/lib/custom-panel/placeholders'
import type { RequestSlot } from '@/lib/custom-panel/recipe'

interface PlaceholderMenuProps {
  /** The request the template is of: only its placeholders are offered. */
  slot: RequestSlot
  /** Of a package panel's recipe, whose create and update hold no terms. */
  packages?: boolean
  /** The field the placeholder goes into, at its caret (a field keeps its caret while the menu has the focus). */
  target: RefObject<HTMLInputElement | HTMLTextAreaElement | null>
  value: string
  onChange: (value: string) => void
  /** A JSON body: a placeholder outside a string goes in quoted, as the body holds it. */
  json?: boolean
  /** What the menu's button is called for assistive tech, the field named («جای‌نما برای بدنه JSON»). */
  label: string
}

/**
 * «جای‌نما»: the placeholders the request may hold, each with what it becomes; the one picked goes in at the field's
 * caret (over what is selected there), and the focus goes back to the field after it.
 */
export function PlaceholderMenu({ slot, packages = false, target, value, onChange, json = false, label }: PlaceholderMenuProps) {
  // Where the caret goes once the value is drawn: after what was put in.
  const caret = useRef<number | null>(null)

  const insert = (name: string) => {
    const field = target.current
    const start = field?.selectionStart ?? value.length
    const end = field?.selectionEnd ?? start
    const text = json ? jsonInsertion(value, start, name) : written(name)
    caret.current = start + text.length
    onChange(value.slice(0, start) + text + value.slice(end))
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" size="sm" icon={Braces} aria-label={label}>
          جای‌نما
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent
        align="end"
        className="max-h-80 w-72"
        // Closing gives the focus back to the field, its caret after the placeholder — not to the menu's button.
        onCloseAutoFocus={(event) => {
          const field = target.current
          if (field === null || caret.current === null) return
          event.preventDefault()
          const at = caret.current
          caret.current = null
          field.focus()
          // The value with the placeholder is drawn by the next frame at the latest.
          requestAnimationFrame(() => field.setSelectionRange(at, at))
        }}
      >
        <DropdownMenuLabel>جای‌نماهای این درخواست</DropdownMenuLabel>
        {placeholdersOf(slot, packages).map((placeholder) => (
          <DropdownMenuItem key={placeholder.name} onSelect={() => insert(placeholder.name)} className="grid items-start gap-0 py-1.5">
            <bdi dir="ltr" className="text-footnote text-foreground">
              {written(placeholder.name)}
            </bdi>
            <span className="text-caption text-muted-foreground">{placeholder.about}</span>
          </DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
