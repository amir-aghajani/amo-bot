import { X } from 'lucide-react'
import { AddRow, useRowFocus } from '@/components/add-row'
import { FieldGroup } from '@/components/field'
import { IconButton } from '@/components/icon-button'
import { CodeInput } from '@/components/servers/custom-recipe/parts'
import { ROWS_MOST } from '@/lib/custom-panel/check'
import type { Pair } from '@/lib/custom-panel/recipe'
import { formatNumber } from '@/lib/format'

interface PairRowsProps {
  /** The list's name: «پارامترهای query», «هدرها». */
  label: string
  /** What a row is called on the add button: «پارامتر», «هدر». */
  noun: string
  rows: Pair[]
  onChange: (rows: Pair[]) => void
  /** The names' and values' placeholders: guidance, in Latin. */
  examples: Pair
}

/**
 * A request's rows of a name and its template (a query's parameters, its headers, a form body's fields), each removed
 * by its button, then an add button. The focus never falls to the document as rows come and go.
 */
export function PairRows({ label, noun, rows, onChange, examples }: PairRowsProps) {
  const { block, added, removed } = useRowFocus((index: number) => index)

  const add = () => {
    added(rows.length, 'name')
    onChange([...rows, ['', '']])
  }
  const remove = (index: number) => {
    removed(
      rows.slice(1).map((_, i) => i),
      index,
    )
    onChange(rows.filter((_, i) => i !== index))
  }
  const edit = (index: number, part: 0 | 1, value: string) => onChange(rows.map((row, i): Pair => (i !== index ? row : part === 0 ? [value, row[1] ?? ''] : [row[0] ?? '', value])))

  return (
    <div ref={block}>
      <FieldGroup label={label} optional className="gap-2">
        {rows.length > 0 && (
          <ul className="grid gap-3 sm:gap-2">
            {rows.map(([name = '', value = ''], index) => {
              const place = formatNumber(index + 1)
              return (
                // Rows have no identity of their own: a removed one hands its place, and its focus, to the next. On a
                // phone the name stands over its value, each the row's width; side by side from sm up.
                <li key={index} data-row={index} className="grid grid-cols-[minmax(0,1fr)_2rem] items-center gap-2">
                  <div className="grid min-w-0 gap-1.5 sm:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] sm:gap-2">
                    <CodeInput data-part="name" aria-label={`نام ${noun} ${place}`} placeholder={examples[0]} value={name} onChange={(event) => edit(index, 0, event.target.value)} />
                    <CodeInput aria-label={`مقدار ${noun} ${place}`} placeholder={examples[1]} value={value} onChange={(event) => edit(index, 1, event.target.value)} />
                  </div>
                  <IconButton data-part="remove" aria-label={`حذف ${noun} ${place}`} onClick={() => remove(index)}>
                    <X className="size-4" aria-hidden />
                  </IconButton>
                </li>
              )
            })}
          </ul>
        )}
        <AddRow noun={noun} count={rows.length} most={ROWS_MOST} onAdd={add} />
      </FieldGroup>
    </div>
  )
}
