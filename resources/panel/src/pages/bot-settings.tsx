import { useQuery } from '@tanstack/react-query'
import { PowerOff } from 'lucide-react'
import { BotAdminsSection } from '@/components/bot/settings/bot-admins-section'
import { ChannelsSection } from '@/components/bot/settings/channels-section'
import { ClientNamesSection } from '@/components/bot/settings/client-names-section'
import { ExpiredServicesSection } from '@/components/bot/settings/expired-services-section'
import { ExtrasSection } from '@/components/bot/settings/extras-section'
import { GeneralSection } from '@/components/bot/settings/general-section'
import { PaygSection } from '@/components/bot/settings/payg-section'
import { PaymentsSection } from '@/components/bot/settings/payments-section'
import { PricesSection } from '@/components/bot/settings/prices-section'
import { QrSection } from '@/components/bot/settings/qr-section'
import { ReferralSection } from '@/components/bot/settings/referral-section'
import { RemindersSection } from '@/components/bot/settings/reminders-section'
import { RenewalSection } from '@/components/bot/settings/renewal-section'
import { ReportsSection } from '@/components/bot/settings/reports-section'
import { ServiceClaimsSection } from '@/components/bot/settings/service-claims-section'
import { ServiceTransfersSection } from '@/components/bot/settings/service-transfers-section'
import { WalletSection } from '@/components/bot/settings/wallet-section'
import { WalletTransfersSection } from '@/components/bot/settings/wallet-transfers-section'
import { Callout } from '@/components/callout'
import { ReadFailure, useReadFailure } from '@/components/page'
import { SectionedPage } from '@/components/sectioned-page'
import { BOT_SETTINGS_SECTIONS, sectionsOfShop } from '@/components/shell/nav'
import { Skeleton } from '@/components/ui/skeleton'
import type { BotSettingsResponse } from '@/lib/api-types'
import { useMainShop } from '@/lib/auth'
import { botSettingsQuery } from '@/lib/queries'

/**
 * «تنظیمات ربات» (both panels): the shop's bot settings, a section per subject, each card saving its own group — but the
 * bot admins', which says what they may do and saves nothing. The running bot picks a change up within seconds; each
 * bot (the shop on screen) has its own, and an agent's shop has none of the main shop's own sections (sectionsOfShop()).
 */
export function BotSettingsPage() {
  const read = useQuery(botSettingsQuery)
  const { data } = read
  const failure = useReadFailure(read)
  const sections = sectionsOfShop(BOT_SETTINGS_SECTIONS, useMainShop())

  return (
    <SectionedPage
      sections={sections}
      width="narrow"
      header={() => ({ title: 'تنظیمات ربات', description: 'رفتار ربات برای مشتری‌ها. تغییرات همان لحظه روی ربات اعمال می‌شود؛ نیازی به اجرای دوباره نیست.' })}
      above={() => (
        <>
          <ReadFailure what="تنظیمات" failure={failure} />
          {/* The one state that matters on every section: customers get nothing but the notice. */}
          {data && !data.settings.enabled && (
            <Callout tone="warning" icon={PowerOff}>
              <span className="font-medium">ربات خاموش است.</span> مشتری‌ها به جای منو فقط پیام «ربات فعلا غیرفعال است» می‌بینند. مدیرها همچنان می‌توانند از ربات استفاده کنند.
            </Callout>
          )}
          {!data && !failure.error && <Skeleton className="h-64 w-full rounded-xl" />}
        </>
      )}
    >
      {data ? sectionsOf(data) : EMPTY}
    </SectionedPage>
  )
}

const EMPTY = {
  general: null,
  channels: null,
  prices: null,
  wallet: null,
  wallet_transfers: null,
  payments: null,
  renewal: null,
  extras: null,
  payg: null,
  reminders: null,
  expired_services: null,
  service_claims: null,
  service_transfers: null,
  client_names: null,
  referral: null,
  reports: null,
  qr: null,
  bot_admins: null,
}

function sectionsOf(data: BotSettingsResponse) {
  const { settings } = data
  return {
    general: <GeneralSection settings={settings} />,
    channels: <ChannelsSection settings={settings} />,
    prices: <PricesSection settings={settings} />,
    wallet: <WalletSection settings={settings} />,
    wallet_transfers: <WalletTransfersSection settings={settings} />,
    payments: <PaymentsSection settings={settings} />,
    renewal: <RenewalSection settings={settings} />,
    extras: <ExtrasSection settings={settings} />,
    payg: <PaygSection settings={settings} />,
    reminders: <RemindersSection settings={settings} />,
    expired_services: <ExpiredServicesSection settings={settings} />,
    service_claims: <ServiceClaimsSection settings={settings} />,
    service_transfers: <ServiceTransfersSection settings={settings} />,
    client_names: <ClientNamesSection settings={settings} defaults={data.name_defaults} variables={data.name_variables} />,
    referral: <ReferralSection settings={settings} />,
    reports: <ReportsSection settings={settings} />,
    qr: <QrSection data={data} />,
    bot_admins: <BotAdminsSection />,
  }
}
