import { useQuery } from '@tanstack/react-query'
import { Check } from 'lucide-react'
import { toast } from 'sonner'
import { CheckList } from '@/components/check-list'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { Modal } from '@/components/modal'
import { ReadFailure, useReadFailure } from '@/components/page'
import { Skeleton } from '@/components/ui/skeleton'
import { userLabel } from '@/components/user-identity'
import { api } from '@/lib/api'
import type { AgentHidden, AgentHiddenResponse, AgentRow } from '@/lib/api-types'
import { queryKeys } from '@/lib/query-keys'
import { asSet } from '@/lib/use-form'
import { useRowForm } from '@/lib/use-row-form'

/**
 * «سرورها و پلن‌های پنهان»: the servers of the installation and the agent's own plans, a tick each to keep it from their
 * shop. A hidden server sells none of their plans, gives no free test and takes no service they move to it — what they
 * have there runs on and renews; a hidden plan is not sold, and they cannot show it again.
 */
export function HiddenModal({ agent, onClose, onSaved }: { agent: AgentRow | null; onClose: () => void; onSaved: (agent: AgentRow) => void }) {
  return (
    <Modal open={agent !== null} onClose={onClose} size="md" title={agent ? `سرورها و پلن‌های پنهان ${userLabel(agent.user)}` : 'سرورها و پلن‌های پنهان'}>
      {agent && <HiddenRead key={agent.id} agent={agent} onClose={onClose} onSaved={onSaved} />}
    </Modal>
  )
}

/** The servers and plans, asked for again each time the dialog opens: the last answer shows meanwhile. */
function HiddenRead({ agent, onClose, onSaved }: { agent: AgentRow; onClose: () => void; onSaved: (agent: AgentRow) => void }) {
  const read = useQuery({ queryKey: queryKeys.agentHidden(agent.id), queryFn: () => api.get<AgentHiddenResponse>(`/agency/agents/${agent.id}/hidden`) })
  const failure = useReadFailure(read)

  // A later read that fails is said over the form, which keeps what was ticked.
  return (
    <>
      <ReadFailure what="سرورها و پلن‌ها" failure={failure} className={read.data && 'mb-5'} />
      {!read.data && !failure.error && <Skeleton className="h-48 w-full rounded-xl" aria-busy="true" aria-label="در حال بارگذاری سرورها و پلن‌ها" />}
      {read.data && <HiddenForm agent={agent} hidden={read.data.hidden} onClose={onClose} onSaved={onSaved} />}
    </>
  )
}

/**
 * The two lists of ticks, saved whole: the form follows the server's copy (useRowForm), so one kept from an earlier
 * opening is never saved over a newer one unseen.
 */
function HiddenForm({ agent, hidden, onClose, onSaved }: { agent: AgentRow; hidden: AgentHidden; onClose: () => void; onSaved: (agent: AgentRow) => void }) {
  const { values, set, revert, error, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm(
    hidden,
    {
      server_ids: hidden.servers.filter((server) => server.hidden).map((server) => server.id),
      plan_ids: hidden.plans.filter((plan) => plan.hidden).map((plan) => plan.id),
    },
    // Ticked in any order, the same rows are the same choice.
    { list: queryKeys.agentHidden(agent.id), reads: (draft) => ({ server_ids: asSet(draft.server_ids), plan_ids: asSet(draft.plan_ids) }) },
  )

  const save = handleSubmit(async () => {
    const data = await submit(() => api.put(`/agency/agents/${agent.id}/hidden`, { ...values, ...opened }), { invalidates: [queryKeys.agentHidden(agent.id)] })
    if (data) {
      toast.success('سرورها و پلن‌های پنهان ذخیره شد')
      onSaved(data.agent)
    }
  })

  return (
    <form onSubmit={save} noValidate className="grid gap-5">
      <CheckList
        label="سرورهای پنهان"
        hint="پلن‌های نماینده روی این سرورها فروخته نمی‌شود، اکانت تست در آن‌ها داده نمی‌شود و نماینده سرویسی به آن‌ها منتقل نمی‌کند. سرویس‌هایی که نماینده همین حالا روی آن‌ها دارد مثل قبل کار می‌کنند و تمدید می‌شوند."
        options={hidden.servers.map((server) => ({ value: server.id, label: server.name, hint: server.is_active ? undefined : 'غیرفعال' }))}
        value={values.server_ids}
        onChange={(ids) => set('server_ids', ids)}
        error={error('server_ids')}
      />
      <CheckList
        label="پلن‌های پنهان"
        hint="این پلن‌های نماینده فروخته نمی‌شوند؛ او آن‌ها را «پنهان‌شده توسط پشتیبانی» می‌بیند و نمی‌تواند دوباره نمایششان دهد. سرویس‌هایی که با آن‌ها فروخته شده تمدید می‌شوند."
        options={hidden.plans.map((plan) => ({ value: plan.id, label: plan.name, hint: plan.is_active ? undefined : 'خاموش' }))}
        value={values.plan_ids}
        onChange={(ids) => set('plan_ids', ids)}
        error={error('plan_ids')}
      />
      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      <FormActions error={formError} failure={failure} onCancel={onClose} submitLabel="ذخیره" busy={busy} dirty={dirty} onRevert={revert} icon={Check} />
    </form>
  )
}
