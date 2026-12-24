import { useQuery, useQueryClient, type QueryKey } from '@tanstack/react-query'
import { Receipt } from 'lucide-react'
import { toast } from 'sonner'
import { Balance } from '@/components/balance'
import { BalanceAdjust, type Direction } from '@/components/balance-adjust'
import { EmptyState } from '@/components/empty-state'
import { LedgerList } from '@/components/ledger-list'
import { ListView } from '@/components/list-view'
import { Modal } from '@/components/modal'
import { amountHint } from '@/components/money-field'
import { Reviewer } from '@/components/reviewer'
import { TextLink } from '@/components/text-link'
import { UserLabel, userLabel, userPage } from '@/components/user-identity'
import { api, ApiError } from '@/lib/api'
import type { UserRow, UserWalletResponse } from '@/lib/api-types'
import { isolateIds } from '@/lib/direction'
import { formatAmount, formatBalance, formatDate, isDebt } from '@/lib/format'
import { subtractAmounts } from '@/lib/money'
import { queryKeys } from '@/lib/query-keys'

interface WalletModalProps {
  user: UserRow | null
  onClose: () => void
  /** The row came back with a new balance. */
  onChanged: (user: UserRow) => void
}

/** A customer's wallet from the users table, in a dialog of its own (WalletPanel). */
export function WalletModal({ user, onClose, onChanged }: WalletModalProps) {
  return (
    <Modal open={user !== null} onClose={onClose} size="md" title={user ? `کیف پول ${userLabel(user)}` : 'کیف پول'}>
      {user && <WalletPanel key={user.id} user={user} onCancel={onClose} onChanged={onChanged} />}
    </Modal>
  )
}

interface WalletPanelProps {
  user: UserRow
  /** The row came back with a new balance. */
  onChanged: (user: UserRow) => void
  /** Where else the customer's balance shows that `onChanged` does not reach (the users table, under their page), read again after a change. */
  invalidates?: readonly QueryKey[]
  /** Leave without a change — the dialog's «انصراف»; the card on the customer's page has none. */
  onCancel?: () => void
  /**
   * Whether the one asking may credit or debit it (the customer's page reads it, `wallet_adjustable`): not, the balance
   * and the ledger alone. The users table's row does not say: its dialog offers the change, and a refusal says why.
   */
  adjustable?: boolean
}

/**
 * A debit that takes the wallet below zero, said before it goes — «موجودی پس از کاهش: ۲۰٬۰۰۰ تومان بدهی» —, so a zero
 * too many shows: anyone's wallet may be left a debt by hand (UserActions::adjustWallet()). Nothing for a credit, or a
 * debit the balance covers — under half a Toman short too, which shows as no debt (isDebt).
 */
function debtAfter(direction: Direction, balance: string, amount: string): string | undefined {
  const after = subtractAmounts(balance, amount)
  return direction === 'remove' && isDebt(after) ? `موجودی پس از کاهش: ${formatBalance(after)}` : undefined
}

/**
 * A customer's wallet — in its dialog, or on their page: the balance, a manual credit or debit with a note (only where
 * it is `adjustable`), and the ledger.
 */
export function WalletPanel({ user, onChanged, invalidates, onCancel, adjustable = true }: WalletPanelProps) {
  const queryClient = useQueryClient()
  const read = useQuery({ queryKey: queryKeys.userWallet(user.id), queryFn: () => api.get<UserWalletResponse>(`/users/${user.id}/wallet`) })
  const transactions = read.data?.transactions ?? []
  const balance = read.data?.user.balance ?? user.balance

  // A debit is made at the balance on screen alone, which its warning of a debt was worked out from: another by now is
  // refused (409), the form says so, and the wallet is read again.
  const adjust = async (direction: Direction, amount: string, description: string, key: string) => {
    const body = direction === 'add' ? { type: 'credit' as const, amount, description } : { type: 'debit' as const, amount, description, expected_balance: balance }
    try {
      return await api.post(`/users/${user.id}/wallet`, body, { idempotencyKey: key })
    } catch (error) {
      if (error instanceof ApiError && error.field('expected_balance') !== undefined) void read.refetch()
      throw error
    }
  }

  return (
    <div className="grid gap-5">
      {!adjustable ? (
        // The balance as the adjusting form draws it, with no form under it.
        <div className="flex items-baseline justify-between gap-3 rounded-xl bg-fill px-4 py-3">
          <span className="text-body text-muted-foreground">موجودی فعلی</span>
          <span className="text-title font-medium tabular">
            <Balance balance={balance} />
          </span>
        </div>
      ) : (
        <BalanceAdjust
          balanceLabel="موجودی فعلی"
          balance={<Balance balance={balance} />}
          fields={{ amount: 'amount', note: 'description' }}
          amountLabel="مبلغ (تومان)"
          amountPlaceholder="50000"
          whole
          amountHint={amountHint}
          preview={(direction, amount) => debtAfter(direction, balance, amount)}
          noteHint="مشتری این متن را در تاریخچه کیف پولش می‌بیند."
          notePlaceholders={{ add: 'مثلا: هدیه، جبران قطعی', remove: 'مثلا: اصلاح اشتباه' }}
          submitLabels={{ add: 'افزایش موجودی', remove: 'کاهش موجودی' }}
          send={(direction, amount, description, key) => adjust(direction, amount, description, key)}
          invalidates={invalidates}
          onDone={(result, direction) => {
            queryClient.setQueryData<UserWalletResponse>(queryKeys.userWallet(user.id), { user: result.user, transactions: result.transactions })
            onChanged(result.user)
            toast.success(`${direction === 'add' ? 'افزایش' : 'کاهش'} موجودی ثبت شد · موجودی جدید: ${formatBalance(result.user.balance)}`)
          }}
          onCancel={onCancel}
        />
      )}

      <section className="grid gap-2.5">
        <h3 className="text-body font-medium">تراکنش‌ها</h3>
        <ListView
          list={{ rows: transactions, isPending: read.isPending, isFetching: read.isFetching, error: read.error, refetch: () => void read.refetch() }}
          noun="تراکنش‌ها"
          skeletonRows={3}
          empty={<EmptyState compact framed icon={Receipt} title="هنوز تراکنشی ندارد" description="شارژها، خریدها و تغییرهای دستی اینجا ثبت می‌شوند." />}
        >
          <LedgerList
            entries={transactions.map((row) => ({
              id: row.id,
              credit: row.type === 'credit',
              // The shop's own lines name orders and payments by number («شارژ کیف پول (سفارش #4)»): each kept whole.
              title: row.description === null ? '—' : isolateIds(row.description),
              detail: (
                <>
                  {formatDate(row.created_at)} · مانده {formatBalance(row.balance_after)}
                  {/* «انتقال موجودی»: whom the money went to, or came from — their page a tap away. */}
                  {row.counterpart && (
                    <>
                      {row.type === 'credit' ? ' · از ' : ' · به '}
                      <TextLink to={userPage(row.counterpart.id)} inline>
                        <UserLabel user={row.counterpart} />
                      </TextLink>
                    </>
                  )}
                  {row.reviewer && (
                    <>
                      {' · '}
                      <Reviewer name={row.reviewer} person={row.reviewer_name} />
                    </>
                  )}
                </>
              ),
              amount: formatAmount(row.amount),
            }))}
          />
        </ListView>
      </section>
    </div>
  )
}
