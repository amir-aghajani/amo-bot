import { Copy, Download } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { copyText } from '@/lib/clipboard'
import { configFile, configProtocol, configTitle } from '@/lib/config-links'
import { saveFile, textFile } from '@/lib/save-file'

/**
 * A config of the service that is a file (a WireGuard `.conf`), a row of ConfigsBox: its name, the file to download and
 * its text to copy — its QR code comes to the customer from the bot and the mini app. A gone service's (`dead`) is its
 * name alone; a line that holds no whole file is said so, never shown.
 */
export function ConfigFileRow({ config, index, dead }: { config: string; index: number; dead: boolean }) {
  const file = configFile(config)
  const title = configTitle(config, index)

  return (
    <li className="grid gap-2 rounded-lg border border-border bg-fill p-2 ps-3">
      <span className="grid min-w-0 gap-0.5">
        <span className="text-caption text-muted-foreground">{configProtocol(config)}</span>
        <bdi className="truncate text-footnote">{title}</bdi>
      </span>
      {!dead && file === null && <span className="text-footnote text-muted-foreground">فایل این کانفیگ خوانده نشد؛ «به‌روزرسانی از پنل» را بزنید.</span>}
      {!dead && file !== null && (
        <span className="flex flex-wrap gap-2">
          <Button size="sm" variant="secondary" icon={Download} aria-label={`دانلود فایل ${title}`} onClick={() => saveFile(textFile(file.text, file.name), file.name)}>
            دانلود فایل
          </Button>
          <Button size="sm" variant="secondary" icon={Copy} aria-label={`کپی متن ${title}`} onClick={() => void copyText(file.text, 'متن فایل کپی شد')}>
            کپی متن
          </Button>
        </span>
      )}
    </li>
  )
}
