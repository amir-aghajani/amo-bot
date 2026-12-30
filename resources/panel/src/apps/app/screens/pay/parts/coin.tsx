import { useState, type Dispatch, type FormEvent, type ReactNode, type SetStateAction } from 'react'
import { useMutation } from '@tanstack/react-query'
import { SearchCheck, TriangleAlert, WalletMinimal } from 'lucide-react'
import { answered, checkedPayment, coinName, givenUp, hashFailed, hashSaid, walletLink, type Answered } from '@/apps/app/lib/coin'
import { useHold } from '@/apps/app/lib/hold'
import { keys, queryClient } from '@/apps/app/lib/query'
import { fieldProblem, store } from '@/apps/app/lib/store'
import { result } from '@/apps/app/telegram/haptics'
import { openLink } from '@/apps/app/telegram/webapp'
import { Button, MainAction } from '@/apps/app/ui/button'
import { CopyValue, Field, TextInput } from '@/apps/app/ui/fields'
import { Fact, Section } from '@/apps/app/ui/section'
import { Notice } from '@/apps/app/ui/states'
import type { StoreCoinTransfer, StorePayment } from '@/lib/api-types'

/*
 * Paying straight on a blockchain, in place of a gateway's page: what to send and where — each value copied by a tap —,
 * and the hash of the transfer, given by the customer when the shop did not find it by itself (HashForm).
 */

/** Text shown whole, on as many lines as it takes: an address is compared to its last letter. */
const whole = (text: string) => <span className="block break-all whitespace-normal">{text}</span>

/** A label that is an instruction, no caption: in the text's own colour, its mark in the warning's (a transfer without its comment is not found by itself). */
function Must({ children }: { children: ReactNode }) {
  return (
    <span className="text-text flex items-center gap-1.5 text-footnote font-semibold">
      <span className="shrink-0" style={{ color: 'color-mix(in srgb, var(--app-warning) 60%, var(--app-text))' }}>
        <TriangleAlert aria-hidden className="size-4" />
      </span>
      {children}
    </span>
  )
}

/** What to send: the coin and its network, the exact amount, the address with its QR code, the comment, and a wallet to open. */
export function CoinToSend({ coin }: { coin: StoreCoinTransfer }) {
  const wallet = walletLink(coin.uri)
  const openWallet = () => {
    if (coin.uri === null) return
    if (wallet === 'web') openLink(coin.uri)
    else window.location.href = coin.uri
  }

  return (
    <>
      <Section title="از کیف پول یا صرافی خودتان بفرستید">
        <Fact label="ارز">{coinName(coin.currency)}</Fact>
        <Fact label="شبکه">
          <bdi dir="ltr">{coin.network}</bdi>
        </Fact>
        <div className="flex flex-col gap-3 p-4">
          <CopyValue label="مقدار دقیق" value={coin.amount} done="مقدار کپی شد" />
          <CopyValue label="آدرس" value={coin.address} shown={whole(coin.address)} done="آدرس کپی شد" />
          {coin.memo !== null && <CopyValue label={<Must>کامنت (Memo)؛ حتما وارد کنید</Must>} value={coin.memo} shown={whole(coin.memo)} done="کامنت کپی شد" />}
          <img src={coin.qr} alt="کد QR آدرس" className="rounded-control mx-auto w-44 bg-white" />
          {wallet !== null && (
            <Button variant="secondary" block icon={<WalletMinimal />} onClick={openWallet}>
              باز کردن در کیف پول
            </Button>
          )}
        </div>
      </Section>
      <Notice tone="warning">دقیقا همین مقدار باید به آدرس برسد، تا آخرین رقم اعشار و فقط روی همین شبکه. اگر صرافی کارمزد را از مقدار کم می‌کند، کارمزد را به آن اضافه کنید.</Notice>
    </>
  )
}

interface HashFormProps {
  orderId: number
  payment: StorePayment
  /** Whether it is open: the screen's main action is then its own, so the screen draws none beside it. */
  open: boolean
  onOpen: (open: boolean) => void
  /** Whether a hash given is kept while its network is silent (Said `hash`): nothing to give now. */
  kept: boolean
  /** Whether a transfer of it came short, now or earlier on this screen: the whole sum is what its hash is looked for with. */
  short?: boolean
  /** What came of the hash, for the screen to say: the payment may have moved on to another part of it. */
  onSaid: Dispatch<SetStateAction<Answered | null>>
}

/**
 * «ثبت هش تراکنش»: put aside until asked for, then the hash's field, with the screen's main action: «ثبت و بررسی», which
 * asks the network with it. An answer closes it, as does a hash kept while its network is silent; what was typed outlives
 * «انصراف» — which forgets a try that kept nothing (lib/coin's givenUp()) —, and a hash that was not found. Drawn where
 * takesHash() (lib/coin) says, by a screen that closes it (`open`) where it is not.
 */
export function HashForm({ orderId, payment, open, onOpen, kept, short = false, onSaid }: HashFormProps) {
  const [typed, setTyped] = useState('')
  const { held: resting, hold } = useHold()
  const send = useMutation({
    mutationFn: (transaction: string) => store.post(`/payments/${payment.id}/transaction`, { transaction }),
    meta: { quiet: true },
    onSuccess: ({ check }) => {
      queryClient.setQueryData(keys.order(orderId), { order: check.order })
      result(check.state === 'paid' ? 'success' : 'warning')
      const said = hashSaid(check, payment.id)
      // Not found: the hash stays, to be looked at and mended.
      if (said === null) setTyped('')
      onOpen(false)
      onSaid((before) => answered(said, checkedPayment(check, payment.id) ?? payment, before))
    },
    onError: (error) => {
      const said = hashFailed(error, short)
      result(said?.hash === 'kept' ? 'warning' : 'error')
      hold(error)
      // The payment may have moved on (a 422 on `status`), or the network have said that money is in before it failed:
      // the order read again says either.
      void queryClient.invalidateQueries({ queryKey: keys.order(orderId) })
      if (said === null) return
      if (said.hash === 'kept') {
        setTyped('')
        onOpen(false)
      }
      onSaid((before) => answered(said, payment, before))
    },
  })

  // Kept, to be asked with again by the shop itself: giving it again would only spend one of the payment's few tries.
  if (kept) return null
  if (!open) {
    return (
      <div className="rounded-card flex flex-col items-start gap-3 bg-fill p-4">
        <span className="flex items-start gap-3">
          <SearchCheck aria-hidden className="text-hint size-5 shrink-0" />
          <span className="text-footnote">اگر فرستادید و تا چند دقیقه تایید نشد، هش تراکنش را بدهید تا فروشگاه همان تراکنش را پیدا کند.</span>
        </span>
        <Button variant="secondary" size="sm" onClick={() => onOpen(true)} className="ms-8">
          ثبت هش تراکنش
        </Button>
      </div>
    )
  }

  const hash = typed.trim()
  const give = () => {
    if (hash === '' || resting || send.isPending) return
    // Nothing is said while it is asked; a hash given before is remembered all the same.
    onSaid((before) => answered(null, payment, before))
    send.mutate(hash)
  }
  const cancel = () => {
    onOpen(false)
    onSaid(givenUp)
  }
  // The keyboard's own «Go»: the form has no button of its own to press.
  const submit = (event: FormEvent) => {
    event.preventDefault()
    give()
  }

  return (
    <form onSubmit={submit} noValidate className="card flex flex-col gap-4 p-4">
      <Field
        label="هش تراکنش (TxID) یا لینک آن"
        hint={<span className="text-text">کیف پول یا صرافی، هش را بعد از ارسال در جزئیات تراکنش یا برداشت نشان می‌دهد.</span>}
        error={send.error === null ? undefined : fieldProblem(send.error, 'transaction')}
      >
        {(id) => (
          <TextInput
            id={id}
            ltr
            autoFocus
            autoComplete="off"
            autoCapitalize="none"
            autoCorrect="off"
            spellCheck={false}
            maxLength={2000}
            value={typed}
            invalid={send.error !== null && fieldProblem(send.error, 'transaction') !== undefined}
            onChange={(event) => {
              setTyped(event.target.value)
              if (send.isError) send.reset()
            }}
            className="bg-fill shadow-none"
          />
        )}
      </Field>
      <Button variant="plain" block disabled={send.isPending} onClick={cancel}>
        انصراف
      </Button>
      <MainAction text="ثبت و بررسی" enabled={hash !== '' && !resting} busy={send.isPending} onClick={give} />
    </form>
  )
}
