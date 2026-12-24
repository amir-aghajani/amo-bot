import { useMutation, useQuery } from '@tanstack/react-query'
import { Send, Wallet } from 'lucide-react'
import { useNavigate } from 'react-router'
import { toast } from 'sonner'
import { judged } from '@/apps/app/lib/attempt'
import { formatPrice, NOT_WHOLE_TOMAN, notWholeToman, priceBalance, priceDraft, priceExample, priceInFull, typedPriceHint } from '@/apps/app/lib/prices'
import { keys, queryClient } from '@/apps/app/lib/query'
import { withRecentSignIn } from '@/apps/app/lib/recent'
import { useShop, useTypedPrice } from '@/apps/app/lib/session'
import { fieldProblem, problemOf, store } from '@/apps/app/lib/store'
import { useAttempt } from '@/apps/app/parts/checkout/attempt'
import { RecipientCard, RecipientField, recipientName, useRecipient } from '@/apps/app/parts/recipient'
import { result } from '@/apps/app/telegram/haptics'
import { confirmBox } from '@/apps/app/telegram/webapp'
import { Button, MainAction } from '@/apps/app/ui/button'
import { AmountInput, Chip, Field, FieldError } from '@/apps/app/ui/fields'
import { Screen } from '@/apps/app/ui/screen'
import { Empty, FirstRead, LoadingBlocks, Refusal } from '@/apps/app/ui/states'
import { told } from '@/apps/app/ui/toaster'
import { IconTile } from '@/apps/app/ui/visuals'
import type { StoreAccountResponse, StoreWalletResponse } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { CANONICAL_PRICE_STYLE, latinPriceUnit, priceUnit, readPrice, showsFullToman } from '@/lib/prices'

/*
 * «انتقال موجودی»: money from the wallet to another customer of the shop, as the bot sends it. The recipient is found by
 * their numeric Telegram id and shown by their name to be sure of them; then the amount, within what the wallet may
 * send now (the shop's bounds, the balance, what today's cap leaves), typed in the unit the shop shows prices in — once
 * the shop's style is known (`GET /`), what was typed dropped should it read otherwise later — and sent as whole Toman,
 * confirmed with both — in full Toman too where the shop's style is not full Toman. Sending it asks a recent
 * sign-in (lib/recent proves one when the session's is old), and a key of its own: pressed again after no answer came, it
 * finds the transfer made rather than making another — whatever the wallet has left by then, which that transfer may have
 * emptied.
 */

export default function TransferScreen() {
  const navigate = useNavigate()
  const shopRead = useShop()
  /** The shop's style — null until it answered —, and what was typed in it. */
  const { style, typed, setTyped } = useTypedPrice()
  const wallet = useQuery({ queryKey: keys.wallet, queryFn: () => store.get<StoreWalletResponse>('/wallet') })
  const lookup = useRecipient('/wallet/transfer')
  const { found } = lookup
  const attempt = useAttempt()

  const send = useMutation({
    mutationFn: (body: { telegram_id: string; amount: string }) => {
      const key = attempt.key(body)
      return withRecentSignIn('تایید انتقال موجودی', () => store.post('/wallet/transfer', body, { idempotencyKey: key }))
    },
    meta: { quiet: true },
    onSuccess: ({ transfer, wallet: now }, body) => {
      attempt.done(body)
      queryClient.setQueryData(keys.wallet, now)
      queryClient.setQueryData<StoreAccountResponse>(keys.me, (account) => (account === undefined ? account : { ...account, customer: { ...account.customer, balance: now.balance } }))
      void queryClient.invalidateQueries({ queryKey: keys.transactions })
      void queryClient.invalidateQueries({ queryKey: keys.me })
      // A transfer is sent only once the shop's style is known: full Toman is never fallen back on here.
      told(`${formatPrice(transfer.amount, style ?? CANONICAL_PRICE_STYLE)} به ${isolate(recipientName(transfer.recipient))} منتقل شد.`)
      navigate('/wallet', { replace: true })
    },
    onError: (error, body) => {
      attempt.failed(error, body)
      result('error')
      // Refused: the wallet may send otherwise than the screen says (its balance, today's cap).
      if (judged(error)) void queryClient.invalidateQueries({ queryKey: keys.wallet })
      if (fieldProblem(error, 'amount') === undefined && fieldProblem(error, 'telegram_id') === undefined) toast.error(problemOf(error))
    },
  })

  // The form stays while there is a wallet read: one read again that failed takes neither it nor what was typed away.
  if (wallet.data === undefined) {
    return (
      <Screen back title="انتقال موجودی">
        <FirstRead of={wallet}>
          <LoadingBlocks count={2} />
        </FirstRead>
      </Screen>
    )
  }
  // The shop unread: its style unknown, no amount is shown or read — never in full Toman meanwhile.
  if (style === null) {
    return (
      <Screen back title="انتقال موجودی">
        <FirstRead of={[shopRead]}>
          <LoadingBlocks count={2} />
        </FirstRead>
      </Screen>
    )
  }

  const limits = wallet.data.transfer
  if (limits === null) {
    return (
      <Screen back title="انتقال موجودی">
        <Empty icon={Send} title="انتقال موجودی فعال نیست" text="انتقال موجودی در این فروشگاه فعال نیست." />
      </Screen>
    )
  }

  // The bounds in whole Toman, as an amount is sent: a balance with a fraction sends the whole of it.
  const min = Math.ceil(Number(limits.min))
  const most = Math.floor(Number(limits.most))
  const amount = typed.trim() === '' ? null : readPrice(typed, style)
  const request = found === null || amount === null ? null : { telegram_id: found.id, amount: String(amount) }
  // Sent before and never answered: the shop may have made it, so what the wallet has left does not judge it.
  const again = request !== null && attempt.open(request)
  if (most < min && !again) {
    const capped = limits.left_today !== null && Number(limits.left_today) < min

    return (
      <Screen back title="انتقال موجودی">
        <Empty
          icon={Wallet}
          title="فعلا انتقالی ممکن نیست"
          text={
            capped
              ? 'سقف انتقال روزانه شما برای امروز پر شده است؛ فردا دوباره امتحان کنید.'
              : `برای انتقال، دست‌کم ${formatPrice(min, style)} موجودی در کیف پول لازم است. موجودی شما ${priceBalance(wallet.data.balance, style)} است.`
          }
          action={!capped && <Button onClick={() => navigate('/wallet/top-up')}>شارژ کیف پول</Button>}
        />
      </Screen>
    )
  }

  const amountProblem =
    typed.trim() !== '' && amount === null
      ? `${showsFullToman(style) ? 'مبلغ را به تومان و بدون اعشار بنویسید.' : typedPriceHint(style)}${notWholeToman(typed, style) ? ` ${NOT_WHOLE_TOMAN}` : ''}`
      : amount !== null && amount < min && !again
        ? `کمترین مبلغ انتقال ${formatPrice(min, style)} است.`
        : amount !== null && amount > most && !again
          ? `بیشترین مبلغی که الان می‌توانید منتقل کنید ${formatPrice(most, style)} است.`
          : send.isError
            ? fieldProblem(send.error, 'amount')
            : undefined
  const ready = amount !== null && amountProblem === undefined
  const idProblem = fieldProblem(lookup.error, 'telegram_id') ?? fieldProblem(lookup.error, 'amount')
  const recipientProblem = send.isError ? fieldProblem(send.error, 'telegram_id') : undefined

  /** A new amount: the last refusal was of another. None while a transfer is on its way: what it sends stays what is shown. */
  const type = (value: string) => {
    if (send.isPending) return
    if (send.isError) send.reset()
    setTyped(value)
  }
  const confirmAndSend = async () => {
    if (found === null || amount === null || request === null) return
    const confirmed = await confirmBox(`${priceInFull(amount, style)} به ${isolate(recipientName(found.recipient))} منتقل شود؟ این کار برگشت ندارد.`)
    // The whole Toman it read as: the API reads full Toman, not the unit shown.
    if (confirmed) send.mutate(request)
  }

  return (
    <Screen back title="انتقال موجودی" subtitle={`موجودی: ${priceBalance(wallet.data.balance, style)}`}>
      {found === null ? (
        <>
          <div className="flex flex-col items-center gap-3 px-6 pt-2 text-center">
            <IconTile icon={Send} size="2xl" look="soft" round />
            <p className="text-hint max-w-xs text-footnote">موجودی کیف پول خود را بدون کارمزد به مشتری دیگری از همین فروشگاه بفرستید.</p>
          </div>
          <RecipientField lookup={lookup} error={idProblem} />
          {lookup.error !== null && idProblem === undefined && <Refusal>{problemOf(lookup.error)}</Refusal>}
          <MainAction text="ادامه" enabled={lookup.id !== ''} busy={lookup.busy} onClick={lookup.find} />
        </>
      ) : (
        <>
          <RecipientCard
            found={found}
            action={
              <Button
                variant="secondary"
                size="sm"
                disabled={send.isPending}
                onClick={() => {
                  send.reset()
                  lookup.forget()
                }}
              >
                تغییر
              </Button>
            }
          />
          {recipientProblem !== undefined && <FieldError className="-mt-3">{recipientProblem}</FieldError>}
          <Field
            label="مبلغ انتقال"
            error={amountProblem}
            hint={
              amount !== null
                ? `${priceInFull(amount, style)} منتقل می‌شود`
                : `از ${formatPrice(min, style)} تا ${formatPrice(most, style)}${limits.left_today === null ? '' : ` · باقی‌مانده سقف امروز: ${formatPrice(limits.left_today, style)}`}`
            }
          >
            {(id) => (
              <AmountInput
                id={id}
                unit={priceUnit(style)}
                ltr={latinPriceUnit(style)}
                inputMode={style.zeros > 0 ? 'decimal' : 'numeric'}
                autoComplete="off"
                placeholder={`مثلا ${priceExample(50_000, style)}`}
                value={typed}
                invalid={amountProblem !== undefined}
                onChange={(event) => type(event.target.value)}
              />
            )}
          </Field>
          {/* Each on a line of its own when the two do not fit side by side (a 320px phone). */}
          <div className="flex flex-wrap gap-2">
            {/* Written in the unit the field reads. */}
            <Chip active={amount === min} onClick={() => type(priceDraft(min, style))}>
              {`کمترین: ${formatPrice(min, style)}`}
            </Chip>
            <Chip active={amount === most} onClick={() => type(priceDraft(most, style))}>
              {`بیشترین: ${formatPrice(most, style)}`}
            </Chip>
          </div>
          <MainAction text={ready ? `انتقال ${formatPrice(amount, style)}` : 'انتقال'} enabled={ready} busy={send.isPending} onClick={() => void confirmAndSend()} />
        </>
      )}
    </Screen>
  )
}
