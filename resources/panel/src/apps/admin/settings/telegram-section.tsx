import { useQuery } from '@tanstack/react-query'
import { BotMessageSquare, CircleCheck, RefreshCw } from 'lucide-react'
import { useConfigGroup } from '@/apps/admin/settings/use-config-group'
import { Callout } from '@/components/callout'
import { Disclosure } from '@/components/disclosure'
import { Field } from '@/components/field'
import { SecretField } from '@/components/secret-field'
import { SecretInput } from '@/components/secret-input'
import { SectionCard } from '@/components/section-card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import type { BotMode, ConfigSettingsResponse, ConfigTelegramRequest, ConfigTelegramSettings } from '@/lib/api-types'
import { messageOf } from '@/lib/failure'
import { latinText } from '@/lib/format'
import { systemQuery } from '@/lib/queries'
import { randomToken } from '@/lib/random'
import { trimmed } from '@/lib/use-form'
import { useProbe } from '@/lib/use-probe'

/**
 * When a save here reaches the main bot (config.php is read once per process): on webhooks, the next request (a new bot
 * or secret needs the webhook set again); by polling (a developer's bot:poll), once it restarts — said without the
 * command's name, which is no owner's to run.
 */
const AFTER_SAVE: Record<BotMode, string> = {
  webhook: 'ربات روی Webhook است و مقادیر تازه از پیام بعدی به کار می‌روند؛ اگر توکن ربات دیگری را گذاشتید یا رمز Webhook را عوض کردید، Webhook را پایین‌تر دوباره ثبت کنید.',
  polling: 'ربات با پولینگ کار می‌کند و مقادیر تازه را وقتی دوباره راه بیفتد می‌خواند؛ روی هاست، Webhook را پایین‌تر ثبت کنید تا از پیام بعدی به کار بروند.',
  offline: 'ربات الان پیامی نمی‌گیرد: Webhook را پایین‌تر ثبت کنید.',
}

/** A kept token whose Bot API address moved elsewhere: shown before the save, with the server's message (ConfigSettings::TOKEN_MOVED). */
const TOKEN_MOVED = 'آدرس API تلگرام عوض شده است؛ توکن ربات اصلی را دوباره وارد کنید: توکن ذخیره‌شده به آدرس دیگری فرستاده نمی‌شود.'

/** The group as its form holds it: the request whole, the timeout as typed, the secrets and the owner's password blank until one is typed. */
type Draft = Required<Omit<ConfigTelegramRequest, 'opened'>> & { poll_timeout: string }

/** An address as the server saves it: Persian and Arabic digits Latin, «٫» a dot, «٬» a comma (Persian::latinDigits). */
function asSaved(address: string): string {
  return latinText(address).trim()
}

/**
 * An address's origin — what a token is bound to, and every bot's token goes to —, read as the server saves it (a port
 * typed in Persian digits is that port); null while it is no address.
 */
function originOrNull(address: string): string | null {
  try {
    return new URL(asSaved(address)).origin
  } catch {
    return null
  }
}

/**
 * Whether an address's scheme, host or port holds a character beyond ASCII: the browser folds such a host (fullwidth
 * letters) where the server compares it as typed, so it is taken as a move.
 */
function foldedOrigin(address: string): boolean {
  return /[^ -~]/.test(asSaved(address).replace(/^([^:/?#]*:\/\/[^/?#]*).*$/s, '$1'))
}

/**
 * The main bot's Telegram settings: its token (checked with Telegram before saving), its @username and the advanced rest.
 * Moving the Bot API address to another origin sends every bot's token there, so the token must be typed again and the
 * save asks for the owner's password.
 */
export function TelegramSection({ settings, meta, disabled }: { settings: ConfigTelegramSettings; meta: ConfigSettingsResponse['meta']; disabled: boolean }) {
  const mode = useQuery(systemQuery).data?.system.main_bot.mode
  const group = useConfigGroup<Draft, ConfigTelegramRequest>(
    {
      token: '',
      clear_token: false,
      username: settings.username,
      api_url: settings.api_url,
      current_password: '',
      poll_timeout: String(settings.poll_timeout),
      webhook_secret: '',
      clear_webhook_secret: false,
    },
    {
      save: (body) => api.put('/settings/config/telegram', body),
      // A secret goes only when typed: left blank, the stored one stays. The owner's password, only with a move.
      request: (values) => ({
        ...values,
        token: values.token || undefined,
        webhook_secret: values.webhook_secret || undefined,
        current_password: movesBotApi(values.api_url) ? values.current_password : undefined,
      }),
      saved: 'تنظیمات ربات ذخیره شد',
      // The owner's password only proves it is them — one a password manager filled in is nothing unsaved.
      reads: (values) => trimmed({ ...values, current_password: '' }),
    },
  )
  const { values, set, error, setFormError, busy } = group
  // The token typed, else the stored one.
  const test = useProbe(() => api.post('/settings/config/telegram/test', { token: values.token || undefined }))
  // Every bot's token goes to the Bot API's address: moved to another origin, the owner's password is asked with the save.
  function movesBotApi(address: string): boolean {
    const to = originOrNull(address)
    return to !== null && (to !== originOrNull(settings.api_url) || foldedOrigin(address))
  }
  const moving = movesBotApi(values.api_url)
  // A kept token goes only to the Bot API address it was saved for: one moved to another origin is typed again or cleared.
  const tokenLeftBehind = moving && settings.token.set && values.token === '' && !values.clear_token

  const check = async () => {
    setFormError(null)
    const data = await test.run()
    if (data && data.bot.username !== values.username) set('username', data.bot.username)
  }

  // What the check said was about the token typed: thrown away with it.
  const revert = () => {
    group.revert()
    test.clear()
  }

  return (
    <SectionCard
      form={{ ...group, revert }}
      title="ربات اصلی"
      description={mode ? `توکن BotFather و نام کاربری ربات اصلی فروشگاه. ${AFTER_SAVE[mode]}` : 'توکن BotFather و نام کاربری ربات اصلی فروشگاه.'}
      disabled={disabled}
      actions={
        // Held, not disabled, while a save runs or there is no token to check: the button keeps the focus.
        <Button variant="secondary" size="sm" icon={BotMessageSquare} busy={test.busy} aria-disabled={busy || (!values.token && !settings.token.set)} onClick={() => void check()}>
          بررسی توکن
        </Button>
      }
    >
      <div className="grid gap-4 sm:grid-cols-[1.4fr_1fr]">
        <SecretField
          id="telegram_token"
          label="توکن ربات اصلی"
          stored={settings.token}
          value={values.token}
          onChange={(value) => {
            set('token', value)
            test.clear()
          }}
          clear={values.clear_token}
          onClear={(clear) => set('clear_token', clear)}
          // Moved with the address, the kept one cannot stay: asked again as a moved server secret is (DriverFields).
          stays={!tokenLeftBehind}
          error={test.failure ? messageOf(test.failure, 'token') : error('token')}
          hint={
            tokenLeftBehind ? (
              TOKEN_MOVED
            ) : (
              <>
                از BotFather با دستور <bdi dir="ltr">/newbot</bdi> یا <bdi dir="ltr">/token</bdi> بگیرید.
              </>
            )
          }
        />
        <Field id="telegram_username" label="نام کاربری ربات اصلی" optional error={error('username')} hint="بدون @؛ با «بررسی توکن» به‌طور خودکار پر می‌شود.">
          <Input dir="ltr" autoComplete="off" spellCheck={false} value={values.username} onChange={(e) => set('username', e.target.value.replace(/^@/, ''))} placeholder="my_shop_bot" />
        </Field>
      </div>

      {test.result && (
        <Callout tone="success" icon={CircleCheck}>
          <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
            <span className="font-medium">ربات شناسایی شد:</span>
            <span>{test.result.bot.name}</span>
            <bdi dir="ltr" className="text-footnote text-muted-foreground">
              @{test.result.bot.username}
            </bdi>
            <bdi dir="ltr" className="text-footnote text-muted-foreground">
              id {test.result.bot.id}
            </bdi>
          </span>
        </Callout>
      )}

      <Disclosure label="تنظیمات پیشرفته">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field
            id="telegram_api_url"
            label="آدرس API تلگرام"
            error={error('api_url')}
            hint="برای سرور Bot API محلی یا آینه تغییر دهید؛ توکن همه ربات‌ها، ربات‌های نماینده‌ها هم، به همین آدرس فرستاده می‌شود."
          >
            <Input dir="ltr" inputMode="url" value={values.api_url} onChange={(e) => set('api_url', e.target.value)} />
          </Field>
          <Field id="telegram_poll_timeout" label="تایم‌اوت long polling (ثانیه)" error={error('poll_timeout')} hint="فقط در حالت polling استفاده می‌شود.">
            <Input dir="ltr" inputMode="numeric" value={values.poll_timeout} onChange={(e) => set('poll_timeout', e.target.value)} />
          </Field>
        </div>
        {moving && (
          <Field
            id="telegram_current_password"
            label="رمز عبور فعلی پنل"
            error={error('current_password')}
            hint="آدرس API تلگرام به جای دیگری می‌رود و از این به بعد توکن همه ربات‌ها، ربات‌های نماینده‌ها هم، به آن فرستاده می‌شود؛ برای همین رمز عبور ورود به پنل خواسته می‌شود."
          >
            <SecretInput value={values.current_password} onChange={(e) => set('current_password', e.target.value)} autoComplete="current-password" />
          </Field>
        )}
        <SecretField
          id="telegram_webhook_secret"
          label="رمز Webhook"
          optional
          stored={settings.webhook_secret}
          value={values.webhook_secret}
          onChange={(value) => set('webhook_secret', value)}
          clear={values.clear_webhook_secret}
          onClear={(clear) => set('clear_webhook_secret', clear)}
          error={error('webhook_secret')}
          hint={
            <>
              بخشی از آدرس Webhook است:{' '}
              <bdi dir="ltr" className="break-all">
                {meta.webhook_url}
              </bdi>
              . بعد از تغییر، Webhook را در کارت «دریافت پیام‌ها» دوباره ثبت کنید.
            </>
          }
          action={
            <Button
              variant="secondary"
              size="icon"
              icon={RefreshCw}
              aria-label="تولید رمز تازه"
              title="تولید رمز تازه"
              onClick={() => set('webhook_secret', randomToken(24))}
              className="max-md:size-11"
            />
          }
        />
      </Disclosure>
    </SectionCard>
  )
}
