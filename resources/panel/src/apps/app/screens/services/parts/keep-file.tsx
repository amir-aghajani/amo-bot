import { useMemo, useState } from 'react'
import { Download } from 'lucide-react'
import { onPhone } from '@/apps/app/telegram/webapp'
import { Button } from '@/apps/app/ui/button'
import type { ConfigFile } from '@/lib/config-links'
import { canShareFile, saveFile, shareFile, textFile } from '@/lib/save-file'

/**
 * How a config's file is kept: a download on a computer. On a phone Telegram's page saves no download of its own bytes
 * (its prompt takes an https address only, and this file holds a private key no open address may serve): the phone's
 * share sheet where it takes the file — «ذخیره در فایل‌ها», or the WireGuard app itself —, else, or when the phone
 * refuses it, the way to the same file in the bot's chat.
 */
export function KeepFile({ file: { name, text } }: { file: ConfigFile }) {
  const file = useMemo(() => textFile(text, name), [text, name])
  const [sharing, setSharing] = useState(false)
  const [refused, setRefused] = useState(false)
  const share = async () => {
    setSharing(true)
    setRefused(!(await shareFile(file)))
    setSharing(false)
  }

  if (!onPhone()) {
    return (
      <Button variant="secondary" block icon={<Download />} onClick={() => saveFile(file, name)}>
        دانلود فایل
      </Button>
    )
  }
  if (refused || !canShareFile(file)) {
    return <p className="text-hint text-caption">این گوشی فایل را از اینجا ذخیره نمی‌کند. در ربات فروشگاه، صفحه همین سرویس را باز کنید و دکمه «کانفیگ‌ها» را بزنید تا فایل برایتان فرستاده شود.</p>
  }

  return (
    <Button variant="secondary" block icon={<Download />} busy={sharing} onClick={() => void share()}>
      ذخیره یا باز کردن فایل
    </Button>
  )
}
