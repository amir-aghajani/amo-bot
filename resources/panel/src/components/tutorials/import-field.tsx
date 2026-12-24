import type { ReactNode } from 'react'
import { Field } from '@/components/field'
import { Input } from '@/components/ui/input'
import { formatNumber } from '@/lib/format'
import { BUILT_IN_IMPORTS, fillImport, IMPORT_MAX, importProblem, type ImportProblem } from '@/lib/import-address'
import { cn } from '@/lib/utils'

/** Each of the server's refusals of an import address (lib/import-address), in the panel's words. */
function problemWords(problem: ImportProblem): string {
  switch (problem.kind) {
    case 'long':
      return `آدرس حداکثر ${formatNumber(IMPORT_MAX)} کاراکتر است.`
    case 'blank':
      return 'آدرس فاصله یا کاراکتر نامرئی ندارد؛ آن را بدون فاصله بنویسید.'
    case 'scheme':
      return 'آدرس باید با نام برنامه و دو نقطه شروع شود؛ مثل happ://'
    case 'case':
      return 'نام برنامه در آدرس با حروف کوچک نوشته می‌شود؛ مثل happ:// به جای Happ://'
    case 'refused':
      return 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'
    case 'placeholder':
      return `{${problem.placeholder}} معنایی ندارد؛ فقط {link}، {link_encoded} و {name} پر می‌شوند.`
    case 'link':
      return 'آدرس باید {link} یا {link_encoded} را داشته باشد تا لینک اشتراک جای آن بنشیند.'
    case 'address':
      return 'آدرس جز لینک اشتراک آدرس دیگری (مثل vless:// یا https://) ندارد؛ لینک فقط جای {link} یا {link_encoded} می‌نشیند.'
  }
}

/**
 * What is wrong with an import address as typed — the server's rules, the ends trimmed as it trims them —, or null; none
 * for an empty one: the guide has no «اتصال سریع».
 */
export function importFieldProblem(template: string): string | null {
  const value = template.trim()
  const problem = value === '' ? null : importProblem(value)
  return problem === null ? null : problemWords(problem)
}

/** A sample subscription and its service's name, to show what an address becomes (as the mini app fills it in). */
const SAMPLE_LINK = 'https://sub.example.com/s/abc123'
const SAMPLE_NAME = 'my-service'

/** A placeholder as typed in the address, set apart from the Persian sentence around it. */
function Placeholder({ children }: { children: string }) {
  return (
    <bdi dir="ltr" className="font-mono rounded bg-fill px-1 text-caption">
      {children}
    </bdi>
  )
}

interface ImportFieldProps {
  value: string
  onChange: (value: string) => void
  /** The server's refusal. */
  error?: string
}

/**
 * «اتصال سریع»: the address that hands a customer's subscription link to the app — the mini app opens it from «سرویس‌های
 * من» —, picked from the apps AmoBot knows or written for another, its placeholders explained, what it becomes shown on
 * a sample link, and what the server would refuse said as it is typed. The bot does not use it.
 */
export function ImportField({ value, onChange, error }: ImportFieldProps) {
  const problem = error ?? importFieldProblem(value) ?? undefined
  const template = value.trim()

  return (
    <div className="grid gap-2" data-field="">
      <div className="grid gap-0.5">
        <p className="text-body font-medium">
          اتصال سریع <span className="text-caption font-normal text-faint">(اختیاری)</span>
        </p>
        <p className="text-footnote leading-relaxed text-muted-foreground">
          آدرسی که لینک اشتراک مشتری را به برنامه می‌دهد. مینی‌اپ کنار هر سرویس دکمه اتصال سریع همین برنامه را نشان می‌دهد؛ ربات از آن استفاده نمی‌کند.
        </p>
      </div>
      <div className="flex flex-wrap gap-1.5" role="group" aria-label="برنامه‌های آشنا">
        {BUILT_IN_IMPORTS.map(({ app, template: preset }) => (
          <PresetButton key={app} pressed={template === preset} onClick={() => onChange(preset)}>
            <bdi dir="ltr">{app}</bdi>
          </PresetButton>
        ))}
        <PresetButton pressed={template === ''} onClick={() => onChange('')}>
          بدون اتصال سریع
        </PresetButton>
      </div>
      <Field
        id="guide_import_url"
        label={<span className="sr-only">آدرس اتصال سریع</span>}
        error={problem}
        hint={
          <>
            <Placeholder>{'{link}'}</Placeholder> لینک اشتراک همان‌طور که هست، <Placeholder>{'{link_encoded}'}</Placeholder> لینک برای نشستن داخل آدرس، <Placeholder>{'{name}'}</Placeholder> نام سرویس.
            یکی از دو اولی لازم است.
          </>
        }
      >
        <Input dir="ltr" value={value} onChange={(event) => onChange(event.target.value)} placeholder="app://import/{link}" className="font-mono text-left text-footnote" spellCheck={false} />
      </Field>
      {template !== '' && importFieldProblem(template) === null && (
        <p className="grid gap-0.5 text-caption text-muted-foreground">
          <span>
            نمونه، برای لینک اشتراک <bdi dir="ltr">{SAMPLE_LINK}</bdi>:
          </span>
          <bdi dir="ltr" className="block text-left break-all text-foreground/80">
            {fillImport(template, SAMPLE_LINK, SAMPLE_NAME)}
          </bdi>
        </p>
      )}
    </div>
  )
}

/** One of the known apps (or none) as a toggle chip: pressed while the address is its own. */
function PresetButton({ pressed, onClick, children }: { pressed: boolean; onClick: () => void; children: ReactNode }) {
  return (
    <button
      type="button"
      aria-pressed={pressed}
      onClick={onClick}
      className={cn(
        'h-7 rounded-full border px-3 text-footnote transition-colors duration-150 outline-none focus-visible:focus-ring max-md:h-9',
        pressed ? 'border-selected bg-info-soft/50 text-foreground' : 'border-border text-muted-foreground hover:bg-fill hover:text-foreground',
      )}
    >
      {children}
    </button>
  )
}
