import { CopyValue } from '@/apps/app/ui/fields'
import { Section } from '@/apps/app/ui/section'
import type { ServiceCredentials, StoreSubscription } from '@/lib/api-types'
import { handsCredentials } from '@/lib/config-links'

/*
 * A service's username and password, for a server that hands them to its customers («تحویل سرویس»: نام کاربری و رمز,
 * alone or beside the link — an SSH or OpenVPN account, an app login): each to copy, on its page and right after a
 * delivery (parts/configs' HandedOver). Shown as the shop gives them (`credentials`: none where its server hands them
 * not); due but not read yet — or not now — they are said to be unavailable, never shown as none.
 */

/** Said when the username and password are due but the shop holds none read, as the configs' word is. */
const CREDENTIALS_UNAVAILABLE = 'نام کاربری و رمز این سرویس الان در دسترس نیست؛ کمی بعد «به‌روزرسانی از سرور» را بزنید.'

/** Whether a service's username and password are due but not held: its server hands them, none read, and it is not gone. */
export const credentialsUnavailable = (service: StoreSubscription): boolean => handsCredentials(service.delivery) && service.credentials === null && service.status !== 'deleted'

/** The username and password, each a value to copy; a part the panel never gave is left out. */
export function CredentialValues({ credentials }: { credentials: ServiceCredentials }) {
  return (
    <>
      {credentials.username !== null && <CopyValue label="نام کاربری" value={credentials.username} done="نام کاربری کپی شد" />}
      {credentials.password !== null && <CopyValue label="رمز" value={credentials.password} done="رمز کپی شد" />}
    </>
  )
}

/** The username and password section of a service's page; nothing for a service the shop gives none of, nor owes any. */
export function CredentialsSection({ service }: { service: StoreSubscription }) {
  const credentials = service.credentials
  const held = credentials !== null && (credentials.username !== null || credentials.password !== null)
  if (!held && !credentialsUnavailable(service)) return null

  return (
    <Section title="نام کاربری و رمز" footer={held ? 'با این نام کاربری و رمز در برنامه اتصال وارد شوید و آن‌ها را به کسی ندهید.' : undefined}>
      {held ? (
        <div className="flex flex-col gap-3 p-4">
          <CredentialValues credentials={credentials} />
        </div>
      ) : (
        <p className="text-hint p-4 text-footnote">{CREDENTIALS_UNAVAILABLE}</p>
      )}
    </Section>
  )
}
