import { useState, type DragEvent } from 'react'
import type { Position } from '@/components/keyboards/use-keyboard-draft'
import { isRtl } from '@/lib/direction'

/** How far apart, in pixels, the middles of two chips on one line may be: less than half a chip. */
const SAME_LINE = 12

/**
 * Dragging a keyboard's buttons (native drag and drop): where the button came from and where it would land — before the
 * first chip past the pointer in reading order; the zone under the last row makes a new row.
 */
export function useRowDrag(move: (from: Position, to: Position) => unknown) {
  const [dragging, setDragging] = useState<Position | null>(null)
  const [over, setOver] = useState<Position | null>(null)

  const end = () => {
    setDragging(null)
    setOver(null)
  }

  return {
    dragging,
    /** Where the dragged button would land in row `r`; null when not over it. */
    insertAt: (r: number) => (dragging && over?.row === r ? over.index : null),
    chip: (position: Position) => ({
      draggable: true,
      onDragStart: (event: DragEvent) => {
        event.dataTransfer.effectAllowed = 'move'
        event.dataTransfer.setData('text/plain', `${position.row}:${position.index}`)
        setDragging(position)
      },
      onDragEnd: end,
    }),
    row: (r: number) => ({
      onDragOver: (event: DragEvent<HTMLElement>) => {
        if (!dragging) return
        event.preventDefault()
        event.dataTransfer.dropEffect = 'move'
        // The index: how many chips sit before the pointer in reading order — those on the lines above its own (a long
        // row wraps), and those before it on that line (to its right, on an RTL screen).
        const rtl = isRtl()
        const { clientX, clientY } = event
        const centres = Array.from(event.currentTarget.querySelectorAll<HTMLElement>('[data-chip]'), (chip) => {
          const { left, top, width, height } = chip.getBoundingClientRect()
          return { x: left + width / 2, y: top + height / 2 }
        })
        const line = centres.reduce((nearest, { y }) => (Math.abs(y - clientY) < Math.abs(nearest - clientY) ? y : nearest), Infinity)
        const index = centres.filter(({ x, y }) => (Math.abs(y - line) > SAME_LINE ? y < line : rtl ? x > clientX : x < clientX)).length
        if (over?.row !== r || over.index !== index) setOver({ row: r, index })
      },
      onDragLeave: () => {
        if (over?.row === r) setOver(null)
      },
      onDrop: (event: DragEvent<HTMLElement>) => {
        event.preventDefault()
        if (dragging && over?.row === r) move(dragging, over)
        end()
      },
    }),
  }
}
