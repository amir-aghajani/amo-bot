import { Check } from 'lucide-react'
import { toast } from 'sonner'
import { StandingFacts } from '@/components/agency/agency-standing'
import { AgencyTermsFields, termsBody, termsRead, type AgencyTerms } from '@/components/agency/agency-terms-fields'
import { AgentBotName } from '@/components/agency/agent-bot-name'
import { sellingTermsChanges, sellingTermsDraft, SellingTermsFields, sellingTermsRead, type SellingTermsDraft } from '@/components/agency/selling-terms-fields'
import { TrafficLedger } from '@/components/agency/traffic-ledger'
import { Balance } from '@/components/balance'
import { BalanceAdjust } from '@/components/balance-adjust'
import { Fact, FactList } from '@/components/fact-list'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { Modal } from '@/components/modal'
import { userLabel } from '@/components/user-identity'
import { api } from '@/lib/api'
import type { AgentBot, AgentRow } from '@/lib/api-types'
import { amountDraft, formatGb, formatNumber, formatTrafficBalance } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { EMAILED, NOT_DELIVERED } from '@/lib/statuses'
import { useRowForm } from '@/lib/use-row-form'

/**
 * An agent: their bot and what it sold, what they owe, their terms of selling, and their level, credit, end and monthly
 * minimum to change — the agent is notified. `agent` is the row as the list has it now (useRowForm).
 */
export function AgentModal({ agent, onClose, onSaved }: { agent: AgentRow | null; onClose: () => void; onSaved: (agent: AgentRow) => void }) {
  return (
    <Modal open={agent !== null} onClose={onClose} size="md" title={agent ? `نماینده ${userLabel(agent.user)}` : 'نماینده'}>
      {agent && <AgentForm key={agent.id} agent={agent} onClose={onClose} onSaved={onSaved} />}
    </Modal>
  )
}

function AgentForm({ agent, onClose, onSaved }: { agent: AgentRow; onClose: () => void; onSaved: (agent: AgentRow) => void }) {
  const kept = sellingTermsDraft(agent.standing?.expires_at ?? null, agent.standing?.monthly_minimum ?? null)
  // A change is what the server would read otherwise: «۵۰۰٬۰۰۰» is no other credit than 500000.
  const { values, set, revert, error, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm<AgencyTerms & SellingTermsDraft>(
    agent,
    {
      level_id: String(agent.level.id),
      credit_limit: amountDraft(agent.credit_limit),
      ...kept,
    },
    { list: queryKeys.agents, reads: (draft) => ({ ...termsRead(draft), ...sellingTermsRead(draft) }) },
  )

  // Another level moves the agent between the levels' counts. The terms of selling go only where they differ from the
  // agent's now — a shop without its row yet (no standing) keeps its own.
  const save = handleSubmit(async () => {
    const body = agent.standing ? { ...termsBody(values), ...sellingTermsChanges(values, kept) } : termsBody(values)
    const data = await submit(() => api.put(`/agency/agents/${agent.id}`, { ...body, ...opened }), { invalidates: [queryKeys.agencyLevels] })
    if (data) {
      // Saved as they were: nothing changed, so nobody was told.
      if (data.delivery === null) toast.success('شرایط نماینده تغییری نکرد')
      else if (data.delivery === 'told') toast.success('نمایندگی به‌روز شد و به نماینده خبر داده شد')
      else if (data.delivery === 'emailed') toast.success(`نمایندگی به‌روز شد و خبرش به نماینده ${EMAILED}`)
      else if (data.delivery === 'unsure') toast.warning('نمایندگی به‌روز شد، ولی تلگرام جواب نداد و معلوم نیست خبرش به نماینده رسیده باشد')
      else
        toast.warning('نمایندگی به‌روز شد، ولی به نماینده خبر داده نشد', {
          description: NOT_DELIVERED[data.delivery]('نماینده', agent.user.telegram_id !== null),
        })
      onSaved(data.agent)
    }
  })

  return (
    <form onSubmit={save} noValidate className="grid gap-5">
      <FactList>
        <Fact label="ربات">{agent.bot ? <AgentBotName bot={agent.bot} /> : 'هنوز ندارد'}</Fact>
        {agent.bot && <Fact label="حجم باقی‌مانده">{formatTrafficBalance(agent.bot.traffic_balance)}</Fact>}
        <Fact label="مشتری‌های ربات">{formatNumber(agent.counts.customers)}</Fact>
        <Fact label="سرویس‌های فروخته‌شده">
          {formatNumber(agent.counts.sold)} · {formatNumber(agent.counts.active)} فعال
        </Fact>
        <Fact label="موجودی کیف پول">
          <Balance balance={agent.balance} />
        </Fact>
        {agent.standing && <StandingFacts standing={agent.standing} />}
      </FactList>
      <AgencyTermsFields values={values} set={set} error={error} />
      {agent.standing && <SellingTermsFields values={values} onExpires={(expires) => set('expires', expires)} onMinimum={(minimum) => set('monthly_minimum', minimum)} error={error} />}
      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      <FormActions error={formError} failure={failure} onCancel={onClose} submitLabel="ذخیره تغییرات" busy={busy} dirty={dirty} onRevert={revert} icon={Check} />
    </form>
  )
}

/** An agent's traffic: what their bot may still sell, a manual adjustment (with a ledger note) and the full ledger. */
export function TrafficModal({ agent, onClose, onSaved }: { agent: AgentRow | null; onClose: () => void; onSaved: (agent: AgentRow) => void }) {
  return (
    <Modal open={agent !== null} onClose={onClose} size="md" title={agent ? `حجم ${userLabel(agent.user)}` : 'حجم نماینده'}>
      {agent?.bot && <TrafficBody key={agent.id} agent={agent} bot={agent.bot} onClose={onClose} onSaved={onSaved} />}
    </Modal>
  )
}

function TrafficBody({ agent, bot, onClose, onSaved }: { agent: AgentRow; bot: AgentBot; onClose: () => void; onSaved: (agent: AgentRow) => void }) {
  return (
    <div className="grid gap-5">
      <BalanceAdjust
        balanceLabel="حجم باقی‌مانده ربات"
        balance={formatTrafficBalance(bot.traffic_balance)}
        fields={{ amount: 'gb', note: 'note' }}
        amountLabel="حجم (گیگابایت)"
        amountPlaceholder="50"
        amountHint={(gb) => (Number(gb) > 0 ? `= ${formatGb(Number(gb))}` : undefined)}
        noteHint="نماینده این متن را در گردش حجمش می‌بیند."
        notePlaceholders={{ add: 'مثلا: هدیه شروع کار', remove: 'مثلا: اصلاح اشتباه' }}
        submitLabels={{ add: 'افزایش حجم', remove: 'کاهش حجم' }}
        // The API takes the change signed: a negative gb takes away. The answer is the agent; the ledger under it is read again.
        send={(direction, gb, note, key) => api.post(`/agency/agents/${agent.id}/traffic`, { gb: direction === 'remove' ? `-${gb}` : gb, note }, { idempotencyKey: key })}
        invalidates={[queryKeys.agentTraffic(agent.id)]}
        onDone={(result, direction) => {
          onSaved(result.agent)
          toast.success(`حجم ${direction === 'add' ? 'اضافه' : 'کم'} شد · باقی‌مانده: ${formatTrafficBalance(result.agent.bot?.traffic_balance ?? 0)}`)
        }}
        onCancel={onClose}
      />

      <section className="grid gap-2.5">
        <h3 className="text-body font-medium">گردش حجم</h3>
        <TrafficLedger queryKey={queryKeys.agentTraffic(agent.id)} url={`/agency/agents/${agent.id}/traffic`} />
      </section>
    </div>
  )
}
