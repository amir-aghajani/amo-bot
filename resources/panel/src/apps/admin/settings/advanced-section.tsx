import { useMutation } from '@tanstack/react-query'
import { Copy, RefreshCw } from 'lucide-react'
import { toast } from 'sonner'
import { useConfigGroup } from '@/apps/admin/settings/use-config-group'
import { Field } from '@/components/field'
import { IconButton } from '@/components/icon-button'
import { SecretField } from '@/components/secret-field'
import { SectionCard } from '@/components/section-card'
import { SwitchRow } from '@/components/switch-row'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { api } from '@/lib/api'
import type { ConfigAdvancedRequest, ConfigAdvancedSettings, ConfigSettingsResponse, CronUrlResponse } from '@/lib/api-types'
import { copyText } from '@/lib/clipboard'
import { randomToken } from '@/lib/random'

/** The group as its form holds it: the request whole, the numbers as typed, the token blank until one is typed. */
type Draft = Required<Omit<ConfigAdvancedRequest, 'opened'>> & { session_lifetime: string; http_timeout: string }

/**
 * The cron job that calls the cron address every minute, as cPanel's «Cron Jobs» form takes it in its Command field —
 * docs/Installation.md's line for a host whose cron does not run PHP's command line.
 */
function cronLine(url: string): string {
  return `curl -fsS ${url} > /dev/null`
}

/**
 * A line to copy as it is (an address, a command for a form), written left to right, with its copy button. It wraps
 * anywhere: cut to one line, a long address would still push the card wider than a phone's screen.
 */
function CopyLine({ text, label, busy, onCopy }: { text: string; label: string; busy: boolean; onCopy: () => void }) {
  return (
    <div className="flex items-center gap-2 rounded-lg border border-border bg-fill px-3 py-2">
      <code dir="ltr" className="min-w-0 flex-1 text-start text-footnote break-all">
        {text}
      </code>
      <IconButton icon={Copy} busy={busy} onClick={onCopy} aria-label={label} className="-me-1 size-7" />
    </div>
  )
}

/**
 * The log, the admin's session, the timeout of outgoing requests, and the cron: the address that runs it from the web,
 * its line for cPanel, and the line that runs it as a PHP script where a host's cron takes nothing else.
 */
export function AdvancedSection({ settings, meta, disabled }: { settings: ConfigAdvancedSettings; meta: ConfigSettingsResponse['meta']; disabled: boolean }) {
  const group = useConfigGroup<Draft, ConfigAdvancedRequest>(
    {
      log_level: settings.log_level,
      session_lifetime: String(settings.session_lifetime),
      session_secure_cookie: settings.session_secure_cookie,
      http_timeout: String(settings.http_timeout),
      cron_token: '',
      clear_cron_token: false,
    },
    {
      save: (body) => api.put('/settings/config/advanced', body),
      // The token goes only when typed: left blank, the stored one stays.
      request: (values) => ({ ...values, cron_token: values.cron_token || undefined }),
      saved: 'تنظیمات پیشرفته ذخیره شد',
    },
  )
  const { values, set, error } = group

  // The screen shows the address with its token masked; the whole one is asked for when it — or its line — is copied.
  const copyCron = useMutation({
    mutationFn: (_what: 'url' | 'line') => api.get<CronUrlResponse>('/settings/config/cron-url'),
    onSuccess: ({ url }, what) => {
      // The token was cleared elsewhere since the page was read: there is no address any more.
      if (url === null) toast.error('توکن Cron پاک شده است؛ توکن تازه بسازید و ذخیره کنید.')
      else void (what === 'line' ? copyText(cronLine(url), 'خط Cron کپی شد') : copyText(url, 'آدرس Cron کپی شد'))
    },
  })
  const copying = (what: 'url' | 'line') => copyCron.isPending && copyCron.variables === what

  return (
    <SectionCard form={group} title="پیشرفته" description="لاگ، Session پنل‌ها، تایم‌اوت درخواست‌های خروجی و اجرای Cron از وب." disabled={disabled}>
      <div className="grid gap-4 sm:grid-cols-3">
        <Field id="adv_log_level" label="سطح لاگ" error={error('log_level')}>
          {(control) => (
            <Select value={values.log_level} onValueChange={(value) => set('log_level', value)}>
              <SelectTrigger {...control} className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {meta.log_levels.map((level) => (
                  <SelectItem key={level} value={level}>
                    <span dir="ltr">{level}</span>
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
        </Field>
        <Field id="adv_session_lifetime" label="طول Session پنل‌ها (دقیقه)" error={error('session_lifetime')} hint="بعد از این مدت بی‌کاری باید دوباره وارد شد؛ در پنل شما و پنل نماینده‌ها.">
          <Input dir="ltr" inputMode="numeric" value={values.session_lifetime} onChange={(e) => set('session_lifetime', e.target.value)} />
        </Field>
        <Field id="adv_http_timeout" label="تایم‌اوت درخواست‌های خروجی (ثانیه)" error={error('http_timeout')}>
          <Input dir="ltr" inputMode="numeric" value={values.http_timeout} onChange={(e) => set('http_timeout', e.target.value)} />
        </Field>
      </div>

      <SwitchRow
        label="کوکی Session همیشه امن"
        hint="روی https کوکی خودکار امن می‌شود. فقط وقتی روشن کنید که سایت پشت پروکسی (مثلا Cloudflare) است و PHP درخواست را http می‌بیند؛ روی http واقعی ورود به پنل غیرممکن می‌شود."
        checked={values.session_secure_cookie}
        onCheckedChange={(checked) => set('session_secure_cookie', checked)}
        error={error('session_secure_cookie')}
      />

      <div className="grid gap-3">
        <SecretField
          id="adv_cron_token"
          label="توکن Cron"
          optional
          stored={settings.cron_token}
          value={values.cron_token}
          onChange={(value) => set('cron_token', value)}
          clear={values.clear_cron_token}
          onClear={(clear) => set('clear_cron_token', clear)}
          error={error('cron_token')}
          hint="کارهای زمان‌بندی‌شده (تمدید خودکار، یادآوری‌ها، همگام‌سازی سرویس‌ها) با صدا زدن آدرس Cron اجرا می‌شوند: توکن بسازید و ذخیره کنید، بعد خط Cron را که اینجا آماده می‌شود در فرم Cron Jobs در cPanel بگذارید، یا آدرس را به یک سرویس Cron بیرونی بدهید که هر دقیقه صدایش بزند."
          action={
            <Button
              variant="secondary"
              size="icon"
              icon={RefreshCw}
              aria-label="تولید توکن تازه"
              title="تولید توکن تازه"
              onClick={() => set('cron_token', randomToken(20))}
              className="max-md:size-11"
            />
          }
        />
        {meta.cron_url && (
          <>
            <CopyLine text={meta.cron_url} label="کپی آدرس Cron" busy={copying('url')} onCopy={() => copyCron.mutate('url')} />
            <div className="grid gap-1.5">
              <CopyLine text={cronLine(meta.cron_url)} label="کپی خط Cron" busy={copying('line')} onCopy={() => copyCron.mutate('line')} />
              <p className="text-footnote text-muted-foreground">این خط برای فرم «Cron Jobs» در cPanel است: زمان‌بندی را هر دقیقه بگذارید (Once Per Minute) و خط را در فیلد Command بچسبانید.</p>
            </div>
          </>
        )}
        {/* The scheduler as a PHP script: no token in it, so it is there without one and is copied as it is shown; none
            where a cron job's files would not be the web's. */}
        {meta.cron_command && <PhpLine command={meta.cron_command} />}
      </div>
    </SectionCard>
  )
}

/** The cron job of a host that takes PHP scripts alone, to copy, and when it is the one to use. */
function PhpLine({ command }: { command: string }) {
  return (
    <div className="grid gap-1.5">
      <CopyLine text={command} label="کپی خط PHP" busy={false} onCopy={() => void copyText(command, 'خط PHP کپی شد')} />
      <p className="text-footnote text-muted-foreground">
        این خط برای هاستی است که در «Cron Jobs» فقط اسکریپت PHP قبول می‌کند (خطای <span dir="ltr">Only PHP scripts are allowed in cron jobs</span>): آن را با زمان‌بندی هر دقیقه در فیلد Command
        بگذارید. توکن Cron نمی‌خواهد. اگر هاست مسیر دیگری برای PHP داده است، آن را جای بخش اول خط بگذارید.
      </p>
    </div>
  )
}
