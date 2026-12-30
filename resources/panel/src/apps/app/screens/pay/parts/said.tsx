import type { Said } from '@/apps/app/lib/coin'
import { Button } from '@/apps/app/ui/button'
import { Refusal } from '@/apps/app/ui/states'

/** What a payment's screen says of the last thing asked of it, with support's door where it is theirs to settle; nothing for null. */
export function SaidWords({ said, toSupport }: { said: Said | null; toSupport: () => void }) {
  if (said === null) return null

  return (
    <Refusal
      tone={said.tone}
      rise
      action={
        said.support && (
          <Button variant="secondary" block onClick={toSupport}>
            پیام به پشتیبانی
          </Button>
        )
      }
    >
      {said.text}
    </Refusal>
  )
}
