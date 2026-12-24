import { useIsFetching, useQueryClient } from '@tanstack/react-query'
import { CloudOff, FileImage, RotateCcw, Send, TriangleAlert, type LucideIcon } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import type { TutorialMedia } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'

/** Whether a media item is only the bot's: Telegram holds it by its file id, the host has no file (the mini app and the website say to see it in the bot). */
export function inBotOnly(media: TutorialMedia): boolean {
  return media.kind !== 'link' && media.in_telegram && !media.has_file
}

/** Whether a media item's file is gone: neither the host nor the bot's Telegram file id holds it — it is skipped wherever shown. */
export function fileMissing(media: TutorialMedia): boolean {
  return media.kind !== 'link' && !media.check_failed && !media.in_telegram && !media.has_file
}

/** Whether where a media item's file is could not be read this time (the host refused the check): nothing is known of the file itself. */
export function checkFailed(media: TutorialMedia): boolean {
  return media.kind !== 'link' && media.check_failed
}

/** Whether the bot sends a picture as a file, on its own and out of the album: Telegram takes it as no photo for its size. */
export function sentAsFile(media: TutorialMedia): boolean {
  return media.as_file
}

/** «در ربات به صورت فایل» — a picture too large or too long for Telegram's photos; the mini app and the website show it as it is. */
export function AsFileBadge() {
  return (
    <Badge title="تلگرام عکسی با این اندازه (خیلی بزرگ یا خیلی کشیده) را به صورت عکس قبول نمی‌کند؛ ربات آن را جدا و به صورت فایل می‌فرستد. مینی‌اپ و وب‌سایت خود عکس را نشان می‌دهند.">
      <FileImage aria-hidden />
      در ربات به صورت فایل
    </Badge>
  )
}

/** A mark on a media item: what it says, its icon and its ink. */
export interface Mark {
  label: string
  icon: LucideIcon
  ink: string
}

const BOT_ONLY: Mark = { label: 'فقط در ربات', icon: Send, ink: 'text-info' }
const MISSING: Mark = { label: 'فایل در دسترس نیست', icon: CloudOff, ink: 'text-danger' }
const UNREAD: Mark = { label: 'وضعیت فایل خوانده نشد', icon: TriangleAlert, ink: 'text-warning' }

/** What not every surface shows of an item: its file's state not read this time, only the bot's, or gone. Null when all is well. */
export function markOf(media: TutorialMedia): Mark | null {
  if (checkFailed(media)) return UNREAD
  if (inBotOnly(media)) return BOT_ONLY
  if (fileMissing(media)) return MISSING
  return null
}

/** «فقط در ربات» — what the bot alone can send. */
export function BotOnlyBadge({ count }: { count?: number }) {
  return (
    <Badge variant="info" title="فایل در تلگرام است و فقط ربات آن را می‌فرستد؛ مینی‌اپ و وب‌سایت می‌گویند آن را در ربات ببینید.">
      <Send aria-hidden />
      {count === undefined ? BOT_ONLY.label : `${formatNumber(count)} رسانه فقط در ربات`}
    </Badge>
  )
}

/** «فایل در دسترس نیست» — a file no surface can show any more: send or upload it again. */
export function MissingBadge({ count }: { count?: number }) {
  return (
    <Badge variant="danger" title="فایل نه روی هاست هست و نه در تلگرام؛ جایی نشان داده نمی‌شود تا دوباره آپلود یا به ربات فرستاده شود.">
      <CloudOff aria-hidden />
      {count === undefined ? MISSING.label : `${formatNumber(count)} فایل در دسترس نیست`}
    </Badge>
  )
}

/** «وضعیت فایل خوانده نشد» — the host would not say where a file is this time; a warning of the check, not of the file. */
export function CheckFailedBadge({ count }: { count?: number }) {
  return (
    <Badge variant="warning" title="این بار معلوم نشد فایل روی هاست یا در تلگرام هست یا نه؛ شاید خود فایل مشکلی نداشته باشد. با «تلاش دوباره» از نو بررسی می‌شود.">
      <TriangleAlert aria-hidden />
      {count === undefined ? UNREAD.label : `وضعیت ${formatNumber(count)} فایل خوانده نشد`}
    </Badge>
  )
}

/** «تلاش دوباره»: «آموزش‌ها» read again (as `useTutorials().refetch` does), each file's place checked anew; it waits while that runs. */
export function ReadAgain() {
  const queryClient = useQueryClient()
  const reading = useIsFetching({ queryKey: queryKeys.tutorials }) > 0

  return (
    <Button variant="ghost" size="sm" icon={RotateCcw} busy={reading} onClick={() => void queryClient.invalidateQueries({ queryKey: queryKeys.tutorials })}>
      تلاش دوباره
    </Button>
  )
}

/**
 * A guide's media that not every surface shows, counted: what only the bot sends, what is gone, and what could not be
 * checked this time (with the way to read it again). Nothing when all is well.
 */
export function MediaHints({ media }: { media: TutorialMedia[] }) {
  const botOnly = media.filter(inBotOnly).length
  const missing = media.filter(fileMissing).length
  const unread = media.filter(checkFailed).length
  if (botOnly === 0 && missing === 0 && unread === 0) return null

  return (
    <div className="flex flex-wrap items-center gap-1.5">
      {botOnly > 0 && <BotOnlyBadge count={botOnly} />}
      {missing > 0 && <MissingBadge count={missing} />}
      {unread > 0 && (
        <>
          <CheckFailedBadge count={unread} />
          <ReadAgain />
        </>
      )}
    </div>
  )
}
