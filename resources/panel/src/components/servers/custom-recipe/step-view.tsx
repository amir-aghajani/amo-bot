import { CODE_FACE } from '@/components/servers/custom-recipe/parts'
import type { CustomPanelStep } from '@/lib/api-types'
import { answerShown, maskedRead } from '@/lib/custom-panel/trial'
import { cn } from '@/lib/utils'

/** A block of code-like text: left to right, kept as written, scrolled within its height rather than stretching the page. */
function CodeBlock({ label, children }: { label: string; children: string }) {
  return (
    <div className="grid gap-1">
      <span className="text-caption text-muted-foreground">{label}</span>
      <pre dir="ltr" className={cn(CODE_FACE, 'max-h-64 overflow-auto rounded-lg border border-border bg-fill/40 px-3 py-2 text-start text-caption leading-relaxed break-all whitespace-pre-wrap')}>
        {children}
      </pre>
    </div>
  )
}

/**
 * One step's request and answer as the panel saw them — the method and address, the headers, the body; the answer's
 * status and text (JSON pretty; past 16 KB shortened by the server) —, secrets masked by the server; and what was read
 * (a second id, whether the user ended, its username with the password masked, the packages counted and listed).
 */
export function StepView({ step }: { step: CustomPanelStep }) {
  const request = step.request
  const read = step.read && Object.keys(step.read).length > 0 ? JSON.stringify(maskedRead(step.read), null, 2) : null

  return (
    <div className="grid gap-3">
      {request && (
        <CodeBlock label="درخواست">
          {[`${request.method} ${request.url}`, ...request.headers.map(([name = '', value = '']) => `${name}: ${value}`), ...(request.body ? ['', answerShown(request.body).text] : [])].join('\n')}
        </CodeBlock>
      )}
      {step.status !== null && (
        <CodeBlock label={`جواب (HTTP ${step.status})${step.cut ? '، کوتاه‌شده' : ''}`}>{step.answer === null || step.answer === '' ? '(بدون متن)' : answerShown(step.answer).text}</CodeBlock>
      )}
      {read !== null && <CodeBlock label="مقدارهای خوانده‌شده">{read}</CodeBlock>}
    </div>
  )
}
