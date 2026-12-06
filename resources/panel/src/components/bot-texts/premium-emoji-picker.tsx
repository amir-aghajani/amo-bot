import { useEffect, useRef, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { TriangleAlert, X } from 'lucide-react'
import { useCustomEmojis } from '@/components/bot-texts/custom-emojis'
import { PremiumEmoji } from '@/components/bot-texts/premium-emoji'
import { Callout } from '@/components/callout'
import { ConfirmModal } from '@/components/confirm-modal'
import { ErrorState } from '@/components/error-state'
import { useReadFailure } from '@/components/page'
import { Skeleton } from '@/components/ui/skeleton'
import { api } from '@/lib/api'
import type { CustomEmojiRow, CustomEmojisResponse } from '@/lib/api-types'
import { messageOf } from '@/lib/failure'
import { queryKeys } from '@/lib/query-keys'
import { cn } from '@/lib/utils'

/** A premium emoji as a text carries it: its id, and the plain emoji Telegram shows where the premium one cannot be. */
export function premiumEmojiTag(emoji: CustomEmojiRow): string {
  return `<tg-emoji emoji-id="${emoji.id}">${emoji.emoji}</tg-emoji>`
}

interface PremiumEmojiPickerProps {
  onPick: (emoji: CustomEmojiRow) => void
  /** The one chosen, when the picker is a choice (a keyboard button's icon): it is marked. Left out, a tap inserts. */
  selected?: string | null
  /** The ids not offered: ones taken already (the premium texts' map). */
  except?: readonly string[]
}

/**
 * A picker of the premium emoji the bot knows, latest first (the texts editor inserts one, the keyboards editor makes one
 * an icon); the cross removes one from the list — any but the one chosen —, asked first: the removal applies at once.
 * Warns when Telegram is stripping premium emoji from the bot's messages: the bot's owner needs Telegram Premium.
 */
export function PremiumEmojiPicker({ onPick, selected, except = [] }: PremiumEmojiPickerProps) {
  const queryClient = useQueryClient()
  const read = useCustomEmojis()
  const { data, refetch } = read
  const failure = useReadFailure(read)
  const choosing = selected !== undefined
  const offered = data?.emojis.filter((emoji) => !except.includes(emoji.id)) ?? []

  /** The emoji whose removal is asked, and its list item. */
  const [asking, setAsking] = useState<CustomEmojiRow | null>(null)
  const leaving = useRef<HTMLElement | null>(null)
  /**
   * Where the focus goes as the question closes: given up, the emoji asked about (its cross, drawn only while its emoji
   * is hovered or focused, is gone meanwhile); on a removal, the emoji after it (or before it).
   */
  const handTo = useRef<HTMLElement | null>(null)

  const forget = useMutation({
    mutationFn: (emoji: CustomEmojiRow) => api.delete(`/bot/custom-emojis/${emoji.id}`),
    onSuccess: (_, emoji) => {
      const item = leaving.current
      handTo.current = (item?.nextElementSibling ?? item?.previousElementSibling)?.querySelector('button') ?? null
      setAsking(null)
      queryClient.setQueryData<CustomEmojisResponse>(queryKeys.customEmojis, (current) => current && { ...current, emojis: current.emojis.filter((row) => row.id !== emoji.id) })
    },
    meta: { quiet: true },
  })

  // As the question closes the focus goes there (after the dialog hands it back — the dialog is a child, its effect runs
  // first), never to the page — unless, given up, the cross that asked took it back (a touch screen's, always drawn). A
  // removal moves it on all the same: the emoji leaves a tick later (the list's read is told after), its cross with it.
  useEffect(() => {
    if (asking !== null) return
    const to = handTo.current
    handTo.current = null
    const item = leaving.current
    if (to !== null && !(item?.contains(to) && item.contains(document.activeElement))) to.focus()
  }, [asking])

  const ask = (emoji: CustomEmojiRow, item: HTMLElement | null) => {
    leaving.current = item
    handTo.current = item?.querySelector('button') ?? null
    forget.reset()
    setAsking(emoji)
  }

  return (
    <div className="grid gap-2.5 rounded-lg border border-border p-2.5">
      {data?.status?.ok === false && (
        <Callout tone="warning" icon={TriangleAlert}>
          آخرین بار تلگرام ایموجی‌های پرمیوم را از پیام ربات برداشت. ربات فقط وقتی ایموجی پرمیوم می‌فرستد که حسابی که آن را در <bdi dir="ltr">@BotFather</bdi> ساخته تلگرام پرمیوم داشته باشد؛ تا آن
          موقع مشتری‌ها جایشان ایموجی معمولی می‌بینند.
        </Callout>
      )}

      {!data ? (
        failure.error ? (
          <ErrorState what="ایموجی‌های پرمیوم" error={failure.error} onRetry={() => void refetch()} retrying={failure.retrying} />
        ) : (
          <Skeleton className="h-9 w-full" aria-busy="true" aria-label="در حال بارگذاری ایموجی‌های پرمیوم" />
        )
      ) : data.emojis.length === 0 ? (
        <p className="text-footnote text-muted-foreground">هنوز ایموجی پرمیومی ذخیره نشده است.</p>
      ) : offered.length === 0 ? (
        <p className="text-footnote text-muted-foreground">همه ایموجی‌های پرمیوم ربات انتخاب شده‌اند.</p>
      ) : (
        // A long list scrolls in place, so the form under it stays in reach; its padding is the room the crosses take.
        // On a touch screen each cross stands beside its emoji, a pair set apart from the next.
        <ul className="flex max-h-48 flex-wrap gap-1 overflow-y-auto p-2 pointer-coarse:gap-x-3" aria-label="ایموجی‌های پرمیوم">
          {offered.map((emoji) => {
            const chosen = choosing && emoji.id === selected
            return (
              <li key={emoji.id} className="group relative flex items-center">
                <button
                  type="button"
                  onClick={() => onPick(emoji)}
                  title={emoji.emoji}
                  aria-label={choosing ? `ایموجی پرمیوم ${emoji.emoji}` : `افزودن ایموجی پرمیوم ${emoji.emoji}`}
                  aria-pressed={choosing ? chosen : undefined}
                  className={cn(
                    'grid size-9 place-items-center rounded-lg border transition-colors duration-150 outline-none focus-visible:focus-ring',
                    chosen ? 'border-selected bg-info-soft/40' : 'border-transparent hover:border-border hover:bg-fill',
                  )}
                >
                  <PremiumEmoji id={emoji.id} fallback={emoji.emoji} className="size-6 text-lg leading-none" />
                </button>
                {/* A 24px target — what a finger needs — around the small cross: with a mouse, drawn on the emoji's corner
                    while it is hovered or focused; on a touch screen always there, beside the emoji, so the tap that picks
                    it never lands on it. None on the one chosen: it is in use. */}
                {!chosen && (
                  <button
                    type="button"
                    onClick={(event) => ask(emoji, event.currentTarget.closest('li'))}
                    aria-label={`برداشتن ${emoji.emoji} از لیست`}
                    className="group/remove absolute -end-2 -top-2 hidden size-6 place-items-center rounded-full outline-none group-focus-within:grid group-hover:grid focus-visible:focus-ring pointer-coarse:static pointer-coarse:grid"
                  >
                    <span className="grid size-4 place-items-center rounded-full border border-border bg-background text-muted-foreground transition-colors group-hover/remove:text-danger">
                      <X className="size-2.5" aria-hidden />
                    </span>
                  </button>
                )}
              </li>
            )
          })}
        </ul>
      )}

      <p className="text-caption leading-relaxed text-muted-foreground">
        برای ایموجی تازه، در ربات <bdi dir="ltr">/emoji</bdi> را بفرستید و بعد پیامی با ایموجی‌های پرمیوم — همان‌طور که می‌خواهید مشتری ببیند. ایموجی‌ها همین‌جا اضافه می‌شوند و ربات همان پیام را به
        صورت متن آماده هم برمی‌گرداند. (فقط مدیرهای ربات)
      </p>

      <ConfirmModal
        open={asking !== null}
        onClose={() => setAsking(null)}
        title="برداشتن ایموجی پرمیوم"
        description={
          asking && (
            <>
              ایموجی <PremiumEmoji id={asking.id} fallback={asking.emoji} /> از لیست ایموجی‌های پرمیوم ربات برداشته می‌شود.
            </>
          )
        }
        confirmLabel="برداشتن"
        destructive
        pending={forget.isPending}
        error={forget.error && messageOf(forget.error)}
        onConfirm={() => asking && forget.mutate(asking)}
      >
        <p className="text-body text-muted-foreground">
          هر جا که تا حالا به کار رفته همان‌طور می‌ماند. برای برگرداندنش به لیست، آن را دوباره با <bdi dir="ltr">/emoji</bdi> به ربات بفرستید.
        </p>
      </ConfirmModal>
    </div>
  )
}
