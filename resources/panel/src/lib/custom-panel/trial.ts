import type { CustomPanelStep } from '@/lib/api-types'

/*
 * «آزمایش کامل» and «دریافت جواب نمونه» as the editor shows them: the steps a run on the real panel took (secrets masked
 * by the server), and what makes a passing run's token stand for the draft it ran on.
 */

/** Each step in the owner's words. */
const STEP_LABELS: Record<CustomPanelStep['step'], string> = {
  login: 'ورود به پنل',
  create: 'ساخت کاربر آزمایشی',
  get: 'خواندن کاربر',
  configs: 'خواندن کانفیگ‌ها',
  update: 'ویرایش کاربر',
  get_updated: 'خواندن بعد از ویرایش',
  disable: 'خاموش کردن',
  get_disabled: 'خواندن بعد از خاموش کردن',
  enable: 'روشن کردن',
  get_enabled: 'خواندن بعد از روشن کردن',
  reset: 'صفر کردن مصرف',
  rotate: 'تغییر لینک',
  get_rotated: 'خواندن بعد از تغییر لینک',
  list: 'لیست کاربرها',
  delete: 'حذف کاربر آزمایشی',
  get_deleted: 'خواندن بعد از حذف (نباید پیدا شود)',
  test: 'تست اتصال',
}

/** A step's name; one the API adds later is named by its key. */
export function stepLabel(step: string): string {
  return STEP_LABELS[step as CustomPanelStep['step']] ?? step
}

/** An answer's text as JSON when it is (pretty, two spaces deep), with the value; else as it came (a page, plain text). */
export function answerShown(answer: string): { json: unknown; text: string } {
  try {
    const json: unknown = JSON.parse(answer)
    return { json, text: JSON.stringify(json, null, 2) }
  } catch {
    return { json: undefined, text: answer }
  }
}

/**
 * What a passing run stands for: the recipe, the panel's address and what the customers get, as the form sends them
 * (`payload`) — the server's fingerprint covers these three. A pass is sent with a save only while they are as it ran.
 */
export function trialSubject(payload: Record<string, unknown>, recipeField: string): string {
  const address = trimmed(payload.base_url)
  // The address as the server's fingerprint reads it: without a trailing slash.
  return JSON.stringify(canonical([payload[recipeField] ?? null, typeof address === 'string' ? address.replace(/\/+$/, '') : address, trimmed(payload.delivery)]))
}

/** A JSON value with every object's keys in one order: the same recipe edited in another order says the same. */
function canonical(value: unknown): unknown {
  if (Array.isArray(value)) return value.map(canonical)
  if (typeof value !== 'object' || value === null) return value
  const keys = Object.keys(value)
  keys.sort()
  return Object.fromEntries(keys.map((key) => [key, canonical((value as Record<string, unknown>)[key])]))
}

/** A typed value as the server reads it: text trimmed, nothing as null. */
function trimmed(value: unknown): unknown {
  return typeof value === 'string' ? value.trim() : (value ?? null)
}
