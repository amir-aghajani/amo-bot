import { useRef, type ComponentProps, type Ref } from 'react'
import { Button } from '@/components/ui/button'
import { formatBytes } from '@/lib/format'
import { cn } from '@/lib/utils'

/*
 * A file picked from the device: a button of the panel's look over a hidden file input (FilePick), or the input alone
 * where something else opens it (FileInput: a list's own menu, several files at once). The server judges a file by its
 * bytes; `accept` only narrows what the device offers.
 */

interface FileInputProps {
  /** Its name for assistive tech, which reaches it past the button. */
  'aria-label': string
  accept?: string
  multiple?: boolean
  disabled?: boolean
  /** The files picked, one at least. */
  onPick: (files: File[]) => void
  ref: Ref<HTMLInputElement>
}

/** The hidden input. Emptied after each pick, so the same file can be picked again after a refusal. */
export function FileInput({ onPick, ...props }: FileInputProps) {
  return (
    <input
      {...props}
      type="file"
      className="sr-only"
      // The button that opens it is the keyboard's stop: no second one.
      tabIndex={-1}
      onChange={(event) => {
        const files = [...(event.target.files ?? [])]
        event.target.value = ''
        if (files.length > 0) onPick(files)
      }}
    />
  )
}

interface FilePickProps extends Omit<ComponentProps<typeof Button>, 'onClick' | 'asChild' | 'type'> {
  /** What is picked, for the input behind the button: «انتخاب فایل پشتیبان». */
  inputLabel: string
  accept?: string
  /** The largest file taken; 0 or none where there is no limit to hold it to (the host does not say). */
  maxBytes?: number
  /** The file picked, and whether it fits `maxBytes` — one that does not is the screen's to refuse, in its own words. */
  onPick: (file: File, fits: boolean) => void
}

/** The button that picks one file. Held (`busy`, `aria-disabled`), the input behind it is out of reach too. */
export function FilePick({ inputLabel, accept, maxBytes = 0, onPick, variant = 'secondary', ...button }: FilePickProps) {
  const input = useRef<HTMLInputElement>(null)
  const held = button.busy === true || button.disabled === true || button['aria-disabled'] === true || button['aria-disabled'] === 'true'

  return (
    <>
      <FileInput
        ref={input}
        aria-label={inputLabel}
        accept={accept}
        disabled={held}
        onPick={([file]) => {
          if (file) onPick(file, maxBytes <= 0 || file.size <= maxBytes)
        }}
      />
      <Button variant={variant} {...button} onClick={() => input.current?.click()} />
    </>
  )
}

/** The file picked, beside its button: its name and size. */
export function PickedFile({ file, className }: { file: Pick<File, 'name' | 'size'>; className?: string }) {
  return (
    <span className={cn('min-w-0 text-footnote wrap-anywhere text-muted-foreground', className)}>
      <bdi dir="ltr" className="text-foreground">
        {file.name}
      </bdi>{' '}
      · {formatBytes(file.size)}
    </span>
  )
}
