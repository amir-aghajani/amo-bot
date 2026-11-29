import { CloudOff, FileImage, Send } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import type { TutorialMedia } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'

/** Whether a media item is only the bot's: Telegram holds it by its file id, the host has no file (the mini app and the website say to see it in the bot). */
export function inBotOnly(media: TutorialMedia): boolean {
  return media.kind !== 'link' && media.in_telegram && !media.has_file
}

/** Whether a media item's file is gone: neither the host nor the bot's Telegram file id holds it — it is skipped wherever shown. */
export function fileMissing(media: TutorialMedia): boolean {
  return media.kind !== 'link' && !media.in_telegram && !media.has_file
}

/** Whether the bot sends a picture as a file, on its own and out of the album: Telegram takes it as no photo for its size. */
export function sentAsFile(media: TutorialMedia): boolean {
  return media.as_file
}

/** «در ربات به صورت فایل» — a picture too large or too long for Telegram's photos; the mini app and the website show it as it is. */
export function AsFileBadge() {
  return (
    <Badge title="تلگرام عکسی با این اندازه (خیلی بزرگ یا خیلی کشیده) را عکس نمی‌گیرد؛ ربات آن را جدا و به صورت فایل می‌فرستد. مینی‌اپ و وب‌سایت آن را عکس نشان می‌دهند.">
      <FileImage aria-hidden />
      در ربات به صورت فایل
    </Badge>
  )
}

/** «فقط در ربات» — what the bot alone can send. */
export function BotOnlyBadge({ count }: { count?: number }) {
  return (
    <Badge variant="info" title="فایل در تلگرام است و فقط ربات آن را می‌فرستد؛ مینی‌اپ و وب‌سایت می‌گویند آن را در ربات ببینید.">
      <Send aria-hidden />
      {count === undefined ? 'فقط در ربات' : `${formatNumber(count)} رسانه فقط در ربات`}
    </Badge>
  )
}

/** «فایل در دسترس نیست» — a file no surface can show any more: send or upload it again. */
export function MissingBadge({ count }: { count?: number }) {
  return (
    <Badge variant="danger" title="فایل نه روی هاست هست و نه در تلگرام؛ جایی نشان داده نمی‌شود تا دوباره آپلود یا به ربات فرستاده شود.">
      <CloudOff aria-hidden />
      {count === undefined ? 'فایل در دسترس نیست' : `${formatNumber(count)} فایل در دسترس نیست`}
    </Badge>
  )
}

/** A guide's media that not every surface shows, counted: what only the bot sends, and what is gone. Nothing when all is well. */
export function MediaHints({ media }: { media: TutorialMedia[] }) {
  const botOnly = media.filter(inBotOnly).length
  const missing = media.filter(fileMissing).length
  if (botOnly === 0 && missing === 0) return null

  return (
    <div className="flex flex-wrap gap-1.5">
      {botOnly > 0 && <BotOnlyBadge count={botOnly} />}
      {missing > 0 && <MissingBadge count={missing} />}
    </div>
  )
}
