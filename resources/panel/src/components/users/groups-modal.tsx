import { useQuery, type QueryKey } from '@tanstack/react-query'
import { Check } from 'lucide-react'
import { toast } from 'sonner'
import { FormActions } from '@/components/form-footer'
import { Modal } from '@/components/modal'
import { ReadFailure, useReadFailure } from '@/components/page'
import { TextLink } from '@/components/text-link'
import { Checkbox } from '@/components/ui/checkbox'
import { Skeleton } from '@/components/ui/skeleton'
import { userLabel } from '@/components/user-identity'
import { WithReferralsMark } from '@/components/users/group-form'
import { NewGroup } from '@/components/users/new-group'
import { api } from '@/lib/api'
import type { UserRow } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import { customerGroupsQuery } from '@/lib/queries'
import { asSet, useForm } from '@/lib/use-form'

interface GroupsModalProps {
  /** The customer whose groups are set; null = closed. */
  user: UserRow | null
  /**
   * What the save changes beside the customer's row, which `onSaved` puts in its place: the groups' counts, and the
   * screen's other copy of the customer (the users table, under their page).
   */
  invalidates: readonly QueryKey[]
  onClose: () => void
  onSaved: (user: UserRow) => void
}

/**
 * Which groups a customer is in, saved as a whole; a group their referrals would join with them is marked so. A group
 * is made there and then too («گروه تازه»), ticked for the customer at once; with no group yet it says so.
 */
export function GroupsModal({ user, invalidates, onClose, onSaved }: GroupsModalProps) {
  return (
    <Modal open={user !== null} onClose={onClose} size="sm" title={user ? `گروه‌های ${userLabel(user)}` : 'گروه‌ها'}>
      {user && <GroupsForm key={user.id} user={user} invalidates={invalidates} onCancel={onClose} onSaved={onSaved} />}
    </Modal>
  )
}

function GroupsForm({ user, invalidates, onCancel, onSaved }: { user: UserRow; invalidates: readonly QueryKey[]; onCancel: () => void; onSaved: (user: UserRow) => void }) {
  const groups = useQuery(customerGroupsQuery)
  // The customer's groups are a set: ticked off and on again, a group is no change, wherever it came back in the list.
  const {
    values,
    set,
    revert,
    error,
    formError,
    failure: refusal,
    busy,
    dirty,
    submit,
    handleSubmit,
  } = useForm({ group_ids: user.groups.map((group) => group.id) }, { reads: ({ group_ids }) => asSet(group_ids) })

  const toggle = (id: number, on: boolean) => set('group_ids', on ? [...values.group_ids, id] : values.group_ids.filter((groupId) => groupId !== id))

  const save = handleSubmit(async () => {
    const result = await submit(() => api.put(`/users/${user.id}/groups`, values), { invalidates })
    if (result) {
      toast.success('گروه‌های مشتری ذخیره شد')
      onSaved(result.user)
    }
  })

  const { data } = groups
  const failure = useReadFailure(groups)
  // Nothing to choose — no group yet, or none read —: nothing to save.
  const choosable = data !== undefined && data.groups.length > 0

  return (
    <form onSubmit={save} noValidate className="grid gap-4">
      {failure.error && !data ? (
        <ReadFailure what="گروه‌ها" failure={failure} />
      ) : !data ? (
        <Skeleton className="h-24 w-full" aria-busy="true" aria-label="در حال بارگذاری گروه‌ها" />
      ) : (
        // The new group's control first, in one place whatever the list holds: made, it is ticked at once.
        <div className="grid gap-2">
          <NewGroup onCreated={(group) => toggle(group.id, true)} />
          {data.groups.length === 0 ? (
            <p className="text-body text-muted-foreground">
              هنوز گروهی نساخته‌اید؛ همین‌جا یا در بخش{' '}
              <TextLink to="/users/groups" inline>
                «گروه‌ها»
              </TextLink>{' '}
              یکی بسازید، بعد مشتری را در آن بگذارید.
            </p>
          ) : (
            <ul className="-mx-2 grid gap-px" aria-label="گروه‌ها">
              {data.groups.map((group) => (
                // A group its members' referrals join is marked — a button, so beside the label, not in it.
                <li key={group.id} className="flex items-center gap-2 rounded-lg px-2 transition-colors hover:bg-fill">
                  <label className="flex min-w-0 flex-1 cursor-pointer items-center gap-3 py-2">
                    <Checkbox checked={values.group_ids.includes(group.id)} onCheckedChange={(checked) => toggle(group.id, checked === true)} aria-label={group.name} />
                    <span className="min-w-0 flex-1 wrap-anywhere">{group.name}</span>
                  </label>
                  {group.with_referrals && <WithReferralsMark />}
                  <span className="text-footnote text-faint tabular">{formatNumber(group.counts.users)} نفر</span>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
      {/* An unknown group (deleted meanwhile) is refused on the list as a whole. */}
      <FormActions
        error={error('group_ids') ?? formError}
        failure={refusal}
        onCancel={onCancel}
        submitLabel="ذخیره گروه‌ها"
        busy={busy}
        disabled={!choosable}
        icon={Check}
        dirty={dirty}
        onRevert={revert}
      />
    </form>
  )
}
