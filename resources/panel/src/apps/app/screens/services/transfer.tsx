import { useMutation } from '@tanstack/react-query'
import { ArrowLeftRight, WifiOff } from 'lucide-react'
import { useNavigate, useParams } from 'react-router'
import { judged } from '@/apps/app/lib/attempt'
import { keys, queryClient } from '@/apps/app/lib/query'
import { withRecentSignIn } from '@/apps/app/lib/recent'
import { useShop } from '@/apps/app/lib/session'
import { fieldProblem, problemOf, store } from '@/apps/app/lib/store'
import { RecipientCard, RecipientField, recipientName, useRecipient } from '@/apps/app/parts/recipient'
import { serviceTitle, useService } from '@/apps/app/parts/service'
import { serviceId } from '@/apps/app/screens/services/parts/service'
import { result } from '@/apps/app/telegram/haptics'
import { Button, MainAction } from '@/apps/app/ui/button'
import { Screen } from '@/apps/app/ui/screen'
import { Empty, FirstRead, LoadingBlocks, Notice, Refusal } from '@/apps/app/ui/states'
import { told } from '@/apps/app/ui/toaster'
import { ApiError } from '@/lib/api'
import type { StoreSubscription } from '@/lib/api-types'
import type { Delivery } from '@/lib/config-links'
import { isolate } from '@/lib/direction'

/*
 * «انتقال سرویس»: the service handed to another customer of the shop, free, as the bot does it — their numeric Telegram
 * id typed (Persian digits too), the customer they are shown to confirm (`GET …/transfer`, nothing changes), then the
 * service handed over (`POST …/transfer`) once the customer proved it is them again (lib/recent: a leaked token gives no
 * service away). The service is theirs from then on: the customer goes back to their services. What goes with it — its
 * link, configs or username and password, so the giver's devices stay connected until the recipient changes it — is
 * said before they confirm.
 */

/** What goes with the service, by what its server hands over: «با همان …», «با این … وصل‌اند». */
const HANDED: Record<Delivery, string> = {
  subscription: 'لینک',
  configs: 'کانفیگ‌ها',
  both: 'لینک و کانفیگ‌ها',
  credentials: 'نام کاربری و رمز',
  subscription_credentials: 'لینک و نام کاربری و رمز',
}

/** What the recipient changes to cut the giver's devices off — «تغییر لینک», or «تغییر رمز» where a password is all there is. */
const CHANGED: Record<Delivery, string> = { subscription: 'لینک', configs: 'لینک', both: 'لینک', credentials: 'رمز', subscription_credentials: 'لینک' }

export default function TransferScreen() {
  const navigate = useNavigate()
  const id = serviceId(useParams().id)
  const query = useService(id)
  const { data: shop } = useShop()
  const service = query.data?.subscription
  const gone = Number.isNaN(id) || (query.error instanceof ApiError && query.error.status === 404)

  return (
    <Screen back title="انتقال سرویس" subtitle={service === undefined ? undefined : serviceTitle(service)}>
      {gone ? (
        <Empty icon={WifiOff} title="این سرویس در حساب شما نیست" text="شاید منتقل یا حذف شده باشد." action={<Button onClick={() => navigate('/services', { replace: true })}>سرویس‌های من</Button>} />
      ) : shop !== undefined && !shop.shop.service_transfers ? (
        <Empty icon={ArrowLeftRight} title="انتقال سرویس در این فروشگاه فعال نیست" />
      ) : service !== undefined ? (
        <Transfer service={service} />
      ) : (
        <FirstRead of={[query]}>
          <LoadingBlocks count={2} />
        </FirstRead>
      )}
    </Screen>
  )
}

function Transfer({ service }: { service: StoreSubscription }) {
  const navigate = useNavigate()
  const lookup = useRecipient(`/subscriptions/${service.id}/transfer`)
  const { found } = lookup
  const hand = useMutation({
    mutationFn: (telegramId: string) => withRecentSignIn('تایید انتقال سرویس', () => store.post(`/subscriptions/${service.id}/transfer`, { telegram_id: telegramId })),
    meta: { quiet: true },
    onSuccess: ({ recipient: to }) => {
      told(`سرویس ${isolate(serviceTitle(service))} به ${isolate(recipientName(to))} منتقل شد.`)
      queryClient.removeQueries({ queryKey: keys.subscription(service.id) })
      void queryClient.invalidateQueries({ queryKey: keys.subscriptions })
    },
    onError: (error) => {
      result('error')
      // No word of what became of it: it may be the recipient's by now — read again, the page says so.
      if (!judged(error)) void queryClient.invalidateQueries({ queryKey: keys.subscription(service.id), exact: true })
    },
  })
  const failure = hand.error ?? lookup.error
  const handed = HANDED[service.delivery]
  const idProblem = failure === null ? undefined : fieldProblem(failure, 'telegram_id')

  return (
    <>
      <Notice tone="warning">
        {`سرویس با همان ${handed}، زمان و حجم به حساب گیرنده می‌رود و دیگر در حساب شما نیست. دستگاه‌هایی که با این ${handed} وصل‌اند تا وقتی گیرنده ${CHANGED[service.delivery]} را عوض نکند وصل می‌مانند؛ تمدید خودکار هم خاموش می‌شود.`}
      </Notice>

      <RecipientField
        lookup={{
          ...lookup,
          type: (text) => {
            lookup.type(text)
            if (hand.isError) hand.reset()
          },
        }}
        error={idProblem}
        held={hand.isPending}
      />

      {failure !== null && idProblem === undefined && <Refusal>{problemOf(failure)}</Refusal>}

      {found !== null && <RecipientCard found={found} />}

      {/* The recipient's name stays in their card: a Telegram name is longer than the main button takes. */}
      <MainAction
        text={found === null ? 'ادامه' : 'تایید انتقال'}
        enabled={lookup.id !== ''}
        busy={lookup.busy || hand.isPending}
        // On to the services from this screen alone: a customer who left it meanwhile stays where they are.
        onClick={() => (found === null ? lookup.find() : hand.mutate(found.id, { onSuccess: () => navigate('/services', { replace: true }) }))}
      />
    </>
  )
}
