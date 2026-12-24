import { useEffect, useId, useRef, useState } from 'react'
import type { QueryKey } from '@tanstack/react-query'
import { UsersRound } from 'lucide-react'
import { toast } from 'sonner'
import { ConfirmActions } from '@/components/confirm-modal'
import { Field } from '@/components/field'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { InfoBadge } from '@/components/info-tip'
import { SwitchRow } from '@/components/switch-row'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import type { CustomerGroupRequest, CustomerGroupResponse, CustomerGroupRow, CustomerGroupSavedResponse } from '@/lib/api-types'
import { useMainShop } from '@/lib/auth'
import { formatNumber } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { useRowForm } from '@/lib/use-row-form'
import { useUnsavedGuard } from '@/lib/use-unsaved-guard'

interface GroupFormProps {
  /** The group as the list has it now (useRowForm). */
  group: CustomerGroupRow | null
  /** Other reads to refresh once it is saved (useRows' `invalidates`). */
  invalidates: readonly QueryKey[]
  onSaved: (group: CustomerGroupRow) => void
  onCancel: () => void
}

/**
 * What a customer of a «همکار» group pays, in the words the group's form and its list's badge say it in: an agent's shop
 * has no agents to be like (`mainShop` false).
 */
export function agentPricingHint(mainShop: boolean): string {
  return mainShop ? 'مشتری‌های این گروه مثل نماینده‌ها قیمت نماینده پلن‌ها را می‌پردازند.' : 'مشتری‌های این گروه قیمت نماینده پلن‌ها را می‌پردازند.'
}

/** Who joins a group that takes its members' referrals in (CustomerGroups), in the words its form and its mark say it in. */
const WITH_REFERRALS_HINT =
  'کسی که با لینک یا کد دعوت یکی از اعضا ثبت‌نام کند به این گروه هم می‌آید، و مشتری‌ای که در گروه می‌گذارید زیرمجموعه‌هایی را که از قبل دارد، و زیرمجموعه‌های آن‌ها را، با خودش می‌آورد. بیرون آوردن کسی از گروه زیرمجموعه‌هایش را بیرون نمی‌آورد، و مدیران ربات و نماینده‌ها هیچ‌وقت این‌طور عضو گروه نمی‌شوند و کسی هم از راه آن‌ها نمی‌آید.'

/** The mark of a group its members' referrals join — in its list, and in a customer's «گروه‌ها» —, who comes in behind a press. */
export function WithReferralsMark() {
  return (
    <InfoBadge variant="neutral" info={WITH_REFERRALS_HINT}>
      با زیرمجموعه‌ها
    </InfoBadge>
  )
}

/** The switch's label: the form's, and the question asked before it is switched on for a group with members. */
const WITH_REFERRALS = 'زیرمجموعه‌ها هم عضو شوند'

/**
 * Create/edit form for a customer group: its name, whether its members pay agent prices («همکار») and whether their
 * referrals join it too («زیرمجموعه‌ها هم عضو شوند»). Both switches are always sent. Switched on for a group that has
 * members, the save brings their referrals in, down the chain, and switching it off later takes nobody out: the form
 * says so while it would, the save asks first (as the bot does) — on the form itself, in its actions' place, no dialog
 * over the group's —, and once saved says how many came in.
 */
export function GroupForm({ group, invalidates, onSaved, onCancel }: GroupFormProps) {
  const { values, set, revert, error, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm<Required<Omit<CustomerGroupRequest, 'updated_at'>>>(
    group,
    {
      name: group?.name ?? '',
      agent_pricing: group?.agent_pricing ?? false,
      with_referrals: group?.with_referrals ?? false,
    },
    { list: queryKeys.customerGroups },
  )
  const mainShop = useMainShop()
  const [asking, setAsking] = useState(false)
  // Asked and gone back: the submit, back in its place, takes the focus again.
  const back = useRef(false)
  const form = useRef<HTMLFormElement>(null)
  useEffect(() => {
    if (asking || !back.current) return
    back.current = false
    form.current?.querySelector<HTMLButtonElement>('button[type="submit"]')?.focus()
  }, [asking])
  // Switched on in the form for a group that was off and has members: their referrals come in on the save.
  const members = group?.counts.users ?? 0
  const pulling = group !== null && !group.with_referrals && values.with_referrals && members > 0

  const send = async () => {
    // Both answers as they are: a new group's has no `brought`.
    const data = await submit<CustomerGroupResponse | CustomerGroupSavedResponse>(
      () => (group ? api.put(`/customer-groups/${group.id}`, { ...values, ...opened }) : api.post('/customer-groups', values)),
      { invalidates },
    )
    // Refused, the form says why in the actions' place.
    setAsking(false)
    if (!data) return
    // Who came in with the switch, as the server counted them on this save (none on any other, nor on a new group's).
    const brought = 'brought' in data ? data.brought : 0
    if (brought > 0) toast.success('گروه ذخیره شد', { description: brought === 1 ? 'یک زیرمجموعه هم به گروه آمد.' : `${formatNumber(brought)} زیرمجموعه هم به گروه آمدند.` })
    else toast.success(group ? 'گروه ذخیره شد' : 'گروه اضافه شد')
    onSaved(data.group)
  }

  const save = handleSubmit(() => (pulling ? setAsking(true) : send()))

  return (
    <form ref={form} onSubmit={save} noValidate className="grid gap-5">
      <Field id="group_name" label="نام گروه" error={error('name')} hint="فقط برای شما؛ مشتری آن را نمی‌بیند. پیام همگانی را می‌شود فقط برای یک گروه فرستاد.">
        <Input value={values.name} onChange={(e) => set('name', e.target.value)} placeholder="VIP" autoFocus={!group} />
      </Field>
      <SwitchRow
        label="همکار"
        hint={agentPricingHint(mainShop)}
        checked={values.agent_pricing}
        onCheckedChange={(checked) => set('agent_pricing', checked)}
        error={error('agent_pricing')}
        bordered={false}
      />
      <SwitchRow
        label={WITH_REFERRALS}
        hint={pulling ? `${WITH_REFERRALS_HINT} روشن کردنش با ذخیره، زیرمجموعه‌های ${formatNumber(members)} عضو فعلی را هم به گروه می‌آورد.` : WITH_REFERRALS_HINT}
        checked={values.with_referrals}
        onCheckedChange={(checked) => {
          set('with_referrals', checked)
          // Switched back off while asked: the question goes, and switched on again it asks only with the next save.
          if (!checked) setAsking(false)
        }}
        error={error('with_referrals')}
        bordered={false}
      />
      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      {/* Asked only while the save would still switch it on. */}
      {asking && pulling && group ? (
        <PullInQuestion
          name={group.name}
          members={members}
          agentPricing={values.agent_pricing}
          busy={busy}
          onCancel={() => {
            back.current = true
            setAsking(false)
          }}
          onConfirm={() => {
            // Refused, the submit back beside the form's error takes the focus this button had (saved, the form closes).
            back.current = true
            void send()
          }}
        />
      ) : (
        <FormActions error={formError} failure={failure} onCancel={onCancel} submitLabel={group ? 'ذخیره تغییرات' : 'افزودن گروه'} busy={busy} dirty={dirty} onRevert={revert} />
      )}
    </form>
  )
}

interface PullInQuestionProps {
  name: string
  members: number
  /** «همکار» on in the form: those who come in pay agent prices too. */
  agentPricing: boolean
  busy: boolean
  onCancel: () => void
  onConfirm: () => void
}

/**
 * The second look before «زیرمجموعه‌ها هم عضو شوند» is switched on for a group with members, in the bot's words: their
 * referrals, down the chain, join now, and switching it off later takes nobody out. In the form's actions' place, it keeps
 * what they kept: leaving asks first (the form is changed), and the dialog waits for the save.
 */
function PullInQuestion({ name, members, agentPricing, busy, onCancel, onConfirm }: PullInQuestionProps) {
  useUnsavedGuard(!busy)
  const title = useId()

  return (
    <div role="group" aria-labelledby={title} className="grid gap-3 rounded-xl border border-border bg-fill p-4">
      <p id={title} className="flex items-center gap-2 text-body font-medium">
        <UsersRound className="size-4" aria-hidden />«{WITH_REFERRALS}» روشن شود؟
      </p>
      <p className="text-body text-muted-foreground">
        زیرمجموعه‌های {formatNumber(members)} عضو فعلی «<bdi>{name}</bdi>»، و زیرمجموعه‌های آن‌ها تا آخر زنجیره، همین حالا عضو گروه می‌شوند؛ خاموش کردنش بعدا کسی را بیرون نمی‌آورد. مدیران ربات و
        نماینده‌ها این‌طور عضو نمی‌شوند.
      </p>
      {agentPricing && <p className="text-body text-muted-foreground">این گروه «همکار» است؛ آن‌ها هم قیمت نماینده می‌پردازند.</p>}
      <ConfirmActions size="sm" cancelLabel="برگشت" confirmLabel="روشن شود" busy={busy} focusCancel onCancel={onCancel} onConfirm={onConfirm} />
    </div>
  )
}
