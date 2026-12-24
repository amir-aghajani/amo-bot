import { Component, type ErrorInfo, type ReactNode } from 'react'
import { RotateCcw, TriangleAlert } from 'lucide-react'
import { reportFailure } from '@/components/error-boundary'
import { Button } from '@/components/ui/button'
import { useFocusReturn } from '@/lib/focus'
import { cn } from '@/lib/utils'

interface ItemBoundaryProps {
  /** What the item is, as the box that takes its place names it: a guide's title, «رسانه ۲». */
  label: string
  /** The item as drawn (the tree's device, guide or media object): another one — fresh data — draws it again. */
  resetKey?: unknown
  children: ReactNode
  className?: string
}

interface ItemBoundaryState {
  failed: boolean
  resetKey: unknown
}

/**
 * One item of «آموزش‌ها» — a device's card, a guide's, a media item's, a part of a guide's page — drawn apart: should it
 * fail to draw, it alone gives way to a box that says so (the failure reported to the shop's log, as a page's is), and
 * the rest of the page stays. «تلاش دوباره», or the item changed (`resetKey`), draws it again.
 */
export class ItemBoundary extends Component<ItemBoundaryProps, ItemBoundaryState> {
  state: ItemBoundaryState = { failed: false, resetKey: this.props.resetKey }

  static getDerivedStateFromError(): Partial<ItemBoundaryState> {
    return { failed: true }
  }

  static getDerivedStateFromProps(props: ItemBoundaryProps, state: ItemBoundaryState): Partial<ItemBoundaryState> | null {
    return Object.is(props.resetKey, state.resetKey) ? null : { failed: false, resetKey: props.resetKey }
  }

  componentDidCatch(error: unknown, info: ErrorInfo): void {
    reportFailure(error, info)
  }

  render(): ReactNode {
    if (!this.state.failed) return this.props.children
    return <NotDrawn label={this.props.label} className={this.props.className} onRetry={() => this.setState({ failed: false })} />
  }
}

/** The box in the item's place; drawn again, the item takes it away, and the focus on its button goes back to the page. */
function NotDrawn({ label, className, onRetry }: { label: string; className?: string; onRetry: () => void }) {
  return (
    <div ref={useFocusReturn()} role="status" className={cn('flex flex-wrap items-center gap-3 rounded-xl border border-danger-line/70 bg-danger-soft/30 p-4', className)}>
      <TriangleAlert className="size-4 shrink-0 text-danger" aria-hidden />
      <p className="min-w-0 flex-1 text-footnote wrap-anywhere">
        «<bdi>{label}</bdi>» نشان داده نشد.
      </p>
      <Button variant="secondary" size="sm" icon={RotateCcw} onClick={onRetry}>
        تلاش دوباره
      </Button>
    </div>
  )
}
