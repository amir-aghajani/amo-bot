import { useQuery } from '@tanstack/react-query'
import { PowerOff } from 'lucide-react'
import { Callout } from '@/components/callout'
import { TextLink } from '@/components/text-link'
import { walletOffQuery } from '@/lib/queries'

/**
 * Why no «پرداخت به ازای مصرف» plan is sold though the shop sells them: its wallet, which pays for the use, is switched
 * off as a way to pay — on the plan's form and on their settings. Nothing while the wallet is on (or not yet known).
 */
export function WalletOffNotice() {
  const { data: off = false } = useQuery(walletOffQuery)
  if (!off) return null
  return (
    <Callout tone="warning" icon={PowerOff}>
      روش پرداخت «کیف پول» خاموش است و هزینه مصرف از کیف پول برداشته می‌شود؛ تا در{' '}
      <TextLink to="/payment-methods" inline>
        روش‌های پرداخت
      </TextLink>{' '}
      روشن نشود، پلن «پرداخت به ازای مصرف» به مشتری پیشنهاد نمی‌شود. سرویس‌هایی که قبلا ساخته شده‌اند مثل قبل حساب می‌شوند.
    </Callout>
  )
}
