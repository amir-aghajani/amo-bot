import { useState } from 'react'
import { ChevronDown } from 'lucide-react'
import { CODE_FACE } from '@/components/servers/custom-recipe/parts'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { applyChoice, choicesFor, mappedAt, type AnswerKind } from '@/lib/custom-panel/fields'
import { childPath } from '@/lib/custom-panel/paths'
import type { Recipe } from '@/lib/custom-panel/recipe'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/utils'

/** The most items of a list, and keys of an object, drawn: a long answer is cut, the rest counted. */
const SHOWN = 30

/** How deep the tree opens at first. */
const OPEN_DEPTH = 3

/** A scalar as JSON writes it, cut short. */
function scalarText(value: unknown): string {
  const text = JSON.stringify(value) ?? String(value)
  return text.length > 80 ? `${text.slice(0, 80)}…` : text
}

interface AnswerTreeProps {
  answer: unknown
  recipe: Recipe
  kind: AnswerKind
  onChange: (recipe: Recipe) => void
}

/**
 * A panel's answer as a tree, left to right as JSON reads: each node that can fill a place of the recipe is a button
 * whose menu offers those places — the path written as the server reads it —, and a node already read is marked with
 * what reads it. A key no path can say (empty, or holding a dot) offers nothing, nor anything under it.
 */
export function AnswerTree({ answer, recipe, kind, onChange }: AnswerTreeProps) {
  return (
    <div dir="ltr" className={cn(CODE_FACE, 'max-h-[28rem] overflow-auto rounded-lg border border-border bg-fill/40 p-2 text-footnote')}>
      <ul aria-label="جواب پنل">
        <TreeNode label="(کل جواب)" value={answer} path="" depth={0} recipe={recipe} kind={kind} onChange={onChange} />
      </ul>
    </div>
  )
}

interface TreeNodeProps {
  label: string
  value: unknown
  /** Null when no path can say it. */
  path: string | null
  depth: number
  recipe: Recipe
  kind: AnswerKind
  onChange: (recipe: Recipe) => void
}

function TreeNode({ label, value, path, depth, recipe, kind, onChange }: TreeNodeProps) {
  const [open, setOpen] = useState(depth < OPEN_DEPTH)
  const container = typeof value === 'object' && value !== null
  const entries: [string | number, unknown][] = container ? (Array.isArray(value) ? value.map((item, index): [number, unknown] => [index, item]) : Object.entries(value)) : []
  const choices = choicesFor(recipe, kind, path, value)
  const marks = mappedAt(recipe, kind, path)

  return (
    <li className="grid">
      {/* A finger's row on a phone, 44px: its toggle's and its node's presses at least that big (`touch-target`). */}
      <div className="flex min-h-7 min-w-0 items-center gap-1 max-md:min-h-11" style={{ paddingInlineStart: `${depth * 0.875}rem` }}>
        {container ? (
          <button
            type="button"
            onClick={() => setOpen(!open)}
            aria-expanded={open}
            aria-label={open ? `بستن ${label}` : `باز کردن ${label}`}
            className="touch-target flex size-5 shrink-0 items-center justify-center rounded-sm text-muted-foreground outline-none hover:text-foreground focus-visible:focus-ring"
          >
            <ChevronDown className={cn('size-3.5 transition-transform duration-150', !open && '-rotate-90')} aria-hidden />
          </button>
        ) : (
          <span className="size-5 shrink-0" aria-hidden />
        )}

        {choices.length > 0 ? (
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <button
                type="button"
                className="touch-target shrink-0 self-stretch rounded-sm px-1 text-link underline-offset-2 outline-none hover:underline focus-visible:focus-ring"
                aria-label={`${label}: انتخاب برای دستورها`}
              >
                {label}
              </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="w-64">
              <DropdownMenuLabel>
                <bdi dir="ltr">{path === '' ? '(کل جواب)' : path}</bdi> جای کدام است؟
              </DropdownMenuLabel>
              {choices.map((choice) => (
                <DropdownMenuItem key={`${choice.target.kind}:${choice.label}`} onSelect={() => onChange(applyChoice(recipe, choice, value))}>
                  {choice.label}
                  {choice.path !== path && (
                    <bdi dir="ltr" className="ms-auto text-caption text-muted-foreground">
                      {choice.path}
                    </bdi>
                  )}
                </DropdownMenuItem>
              ))}
            </DropdownMenuContent>
          </DropdownMenu>
        ) : (
          <span className={cn('shrink-0 px-1', path === null ? 'text-faint' : 'text-foreground')}>{label}</span>
        )}

        <span className="min-w-0 truncate text-muted-foreground">{container ? (Array.isArray(value) ? `[${formatNumber(entries.length)}]` : '{…}') : scalarText(value)}</span>

        {marks.map((mark) => (
          <span key={mark} dir="rtl" className="shrink-0 rounded-[5px] bg-success-soft px-1.5 text-caption text-success">
            {mark}
          </span>
        ))}
      </div>

      {container && open && entries.length > 0 && (
        <ul className="grid">
          {entries.slice(0, SHOWN).map(([key, item]) => (
            <TreeNode key={key} label={String(key)} value={item} path={childPath(path, key)} depth={depth + 1} recipe={recipe} kind={kind} onChange={onChange} />
          ))}
          {entries.length > SHOWN && (
            // Under its siblings' labels, left to right as the tree reads (past a toggle's width): the words alone read right to left.
            <li className="text-muted-foreground" style={{ paddingInlineStart: `${(depth + 1) * 0.875 + 1.5}rem` }}>
              <span dir="rtl">و {formatNumber(entries.length - SHOWN)} مورد دیگر…</span>
            </li>
          )}
        </ul>
      )}
    </li>
  )
}
