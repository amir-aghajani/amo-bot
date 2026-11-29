/*
 * Single settings of the sections the server draws — their fields come with the section's read, so the sections' source
 * (settings.generated) has no words of theirs —, written here by hand for the settings search to open them: each by its
 * section's address, its control's DOM id as that section gives it, its label as the server words it and the framed
 * part it sits in. Panel-only: the bot's settings search has its own places for them (SettingsIndex). PHPUnit's
 * PanelServerSettingsTest holds each to what the server draws, so a label renamed there fails until it is renamed here.
 */

/** A setting a server-drawn section shows, as the generated index keeps the others. */
interface ServerSetting {
  /** Unique in its section: what its entry's id ends with — the control's DOM id. */
  key: string
  title: string
  anchor: string
  /** The framed part it sits in (a schedule task). */
  card?: string
}

/** Each server-drawn section's settings, by its address in the shop. */
export const SERVER_SETTINGS: Partial<Record<string, ServerSetting[]>> = {
  // «زمان‌بندی کارها» (apps/admin/settings/schedule-section): a field is `schedule_<its name>`, under its task's title.
  '/settings/schedule': [
    {
      key: 'schedule_expire_orders_after_minutes',
      title: 'مهلت سفارش پرداخت‌نشده',
      anchor: 'schedule_expire_orders_after_minutes',
      card: 'کنار گذاشتن سفارش‌های رهاشده',
    },
  ],
}
