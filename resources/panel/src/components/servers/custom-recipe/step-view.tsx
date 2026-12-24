import { CodeBlock } from '@/components/servers/custom-recipe/parts'
import type { CustomPanelStep } from '@/lib/api-types'
import { answerShown, maskedRead } from '@/lib/custom-panel/trial'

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
