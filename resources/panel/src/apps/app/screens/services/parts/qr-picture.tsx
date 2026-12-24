import { KeepPicture } from '@/apps/app/parts/keep-picture'
import { cn } from '@/lib/utils'

interface QrPictureProps {
  /** The card as the shop drew it: an object URL of the page's own. */
  url: string
  alt: string
  /** The name a computer saves it under. */
  file: string
  /** Under a config's row rather than in a sheet of its own. */
  small?: boolean
}

/** A service's QR card — its link's, or a config's —, large, and how it is kept. */
export function QrPicture({ url, alt, file, small = false }: QrPictureProps) {
  const width = small ? 'max-w-64' : 'max-w-sm'

  return (
    <div className={cn('flex flex-col items-center', small ? 'gap-2' : 'gap-3')}>
      <img src={url} alt={alt} className={cn('rounded-card w-full bg-white', width)} />
      <KeepPicture url={url} file={file} scan small={small} className={width} />
    </div>
  )
}
