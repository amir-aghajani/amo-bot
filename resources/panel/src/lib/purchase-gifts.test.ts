import { describe, expect, it } from 'vitest'
import type { GiftKind, GiftMode, ManualOrderGiftOffer, PurchaseGift, PurchaseGiftItem } from '@/lib/api-types'
import {
  errorsAfter,
  errorsWithout,
  firstOnly,
  giftAmount,
  giftChances,
  giftErrors,
  giftsTakeTraffic,
  giftStarts,
  giftsWords,
  giftWords,
  newGift,
  offerDraft,
  offerPreview,
  offerRead,
  offerRequest,
  planTakes,
  reachesPlan,
  renewalOpens,
  startForPlan,
  whenWords,
  withAmount,
  type GiftDraft,
} from '@/lib/purchase-gifts'

const item = (changes: Partial<PurchaseGiftItem>): PurchaseGiftItem => ({
  id: 1,
  kind: 'days',
  amount: '5',
  percent: false,
  max_amount: null,
  plan: null,
  code_days: null,
  code_for_friend: false,
  weight: 1,
  words: '۵ روز زمان اضافه',
  ...changes,
})

const offer = (changes: Partial<PurchaseGift> = {}): PurchaseGift => ({
  id: 7,
  name: 'هدیه نوروز',
  mode: 'all',
  on_purchase: true,
  on_renewal: false,
  early_days: null,
  plans: null,
  categories: null,
  first_purchase_only: false,
  starts_at: null,
  ends_at: null,
  max_uses: null,
  per_user: null,
  enabled: true,
  state: 'active',
  uses: 0,
  items: [item({})],
  warnings: [],
  created_at: '2026-12-22T10:00:00Z',
  updated_at: '2026-12-22T10:00:00Z',
  ...changes,
})

const plan = { id: 3, category: { id: 9, name: 'اقتصادی', is_active: true, sort: 1 }, billing: 'term' as const, duration_hours: 720, traffic_gb: 50, ip_limit: 2, price: '150000.00' }
const names = (id: number) => (id === 12 ? 'هدیه یک‌هفته‌ای' : undefined)
const gift = (changes: Partial<GiftDraft>) => newGift([], changes)

describe('an offer in its form and as it is sent', () => {
  it('sends a saved offer back as it was', () => {
    const saved = offer({
      mode: 'random',
      on_renewal: true,
      early_days: 4,
      plans: [{ id: 3, name: 'یک‌ماهه' }],
      categories: [],
      max_uses: 100,
      items: [
        item({ id: 1, kind: 'traffic', amount: '2.50', weight: 3 }),
        item({ id: 2, kind: 'wallet', amount: '10.00', percent: true, max_amount: '50000.00', weight: 2 }),
        item({ id: 4, kind: 'service', amount: null, plan: { id: 12, name: 'هدیه یک‌هفته‌ای' }, weight: 1 }),
        item({ id: 5, kind: 'code', amount: '20', percent: true, code_days: 60, code_for_friend: true, weight: 1 }),
      ],
    })

    expect(offerRequest(offerDraft(saved))).toEqual({
      name: 'هدیه نوروز',
      mode: 'random',
      on_purchase: true,
      on_renewal: true,
      early_days: '4',
      plan_ids: [3],
      category_ids: [],
      first_purchase_only: false,
      starts_at: null,
      ends_at: null,
      max_uses: '100',
      per_user: '',
      enabled: true,
      items: [
        { id: 1, kind: 'traffic', amount: '2.5', percent: false, max_amount: null, plan_id: null, code_days: null, code_for_friend: false, weight: '3' },
        { id: 2, kind: 'wallet', amount: '10', percent: true, max_amount: '50000', plan_id: null, code_days: null, code_for_friend: false, weight: '2' },
        { id: 4, kind: 'service', amount: null, percent: false, max_amount: null, plan_id: 12, code_days: null, code_for_friend: false, weight: '1' },
        { id: 5, kind: 'code', amount: '20', percent: true, max_amount: '', plan_id: null, code_days: '60', code_for_friend: true, weight: '1' },
      ],
    })
  })

  it('keeps what was typed for each kind, and sends the one picked alone', () => {
    const days = withAmount(gift({}), '3')
    const traffic = withAmount({ ...days, kind: 'traffic' }, '10')
    const percent = withAmount({ ...traffic, percent: { ...traffic.percent, traffic: true } }, '25')

    expect(giftAmount({ ...percent, kind: 'days' })).toBe('3')
    expect(giftAmount({ ...percent, percent: { ...percent.percent, traffic: false } })).toBe('10')
    expect(offerRequest({ ...offerDraft(null), items: [percent] }).items).toEqual([
      { id: null, kind: 'traffic', amount: '25', percent: true, max_amount: null, plan_id: null, code_days: null, code_for_friend: false, weight: null },
    ])
  })

  it('reads the same amount written otherwise as no change', () => {
    const draft = offerDraft(offer({ items: [item({ kind: 'traffic', amount: '5.00' })], max_uses: 10 }))
    const written = { ...draft, max_uses: '۱۰', items: draft.items.map((row) => withAmount(row, ' ۵٫۰ ')) }

    expect(offerRead(written)).toEqual(offerRead(draft))
    expect(offerRead({ ...draft, items: draft.items.map((row) => withAmount(row, '6')) })).not.toEqual(offerRead(draft))
  })

  it('holds a first purchase only to purchases alone', () => {
    expect(firstOnly({ on_purchase: true, on_renewal: false, first_purchase_only: true })).toBe(true)
    expect(firstOnly({ on_purchase: true, on_renewal: true, first_purchase_only: true })).toBe(false)
  })

  it('sends an early renewal with no days for the server to refuse, and none once renewals are off', () => {
    const draft = { ...offerDraft(null), on_renewal: true, early: true }

    expect(offerRequest(draft).early_days).toBe('0')
    expect(offerRequest({ ...draft, early_days: '5' }).early_days).toBe('5')
    expect(offerRequest({ ...draft, early_days: '5', on_renewal: false }).early_days).toBeNull()
  })
})

describe('the refusals of the gifts', () => {
  const rows = [gift({ key: 4 }), gift({ key: 9, kind: 'code' })]

  it('tells each by its row, a field it does not draw as the row’s own', () => {
    expect(giftErrors({ name: ['نام'], 'items.0.amount': ['عدد'], 'items.1.code_days': ['روز'], 'items.1.id': ['تازه کنید'], 'items.5.amount': ['؟'] }, rows)).toEqual({
      4: { amount: 'عدد' },
      9: { code_days: 'روز', '': 'تازه کنید' },
    })
  })

  it('lets a field’s go as it changes, and all of a row’s with another kind', () => {
    const [first, second] = rows as [GiftDraft, GiftDraft]
    const errors = { 4: { amount: 'عدد' }, 9: { amount: 'درصد', code_days: 'روز' } }

    expect(errorsAfter(errors, second, { ...second, code_days: '10' })).toEqual({ 4: { amount: 'عدد' }, 9: { amount: 'درصد' } })
    expect(errorsAfter(errors, first, { ...first, kind: 'traffic' })).toEqual({ 4: {}, 9: errors[9] })
    expect(errorsAfter(errors, second, { ...second, code_for_friend: true })).toEqual(errors)
  })
})

describe('a removed gift', () => {
  it('takes its refusals with it: the next new row may have its key', () => {
    const rows = [gift({ key: 0 }), gift({ key: 1 })]
    const errors = { 0: { amount: 'عدد' }, 1: { amount: 'روز' } }
    const left = rows.slice(0, 1)

    expect(newGift(left).key).toBe(1)
    expect(errorsWithout(errors, 1)).toEqual({ 0: { amount: 'عدد' } })
    expect(errorsWithout(errors, 7)).toEqual(errors)
  })
})

describe('a lucky box', () => {
  it('gives each gift its weight’s share, and none to one with no weight', () => {
    expect(giftChances([{ weight: '3' }, { weight: '۱' }, { weight: '' }])).toEqual([75, 25, null])
    expect(giftChances([{ weight: '0' }])).toEqual([null])
  })
})

describe('what a gift is in words', () => {
  it('says each kind as the API does', () => {
    expect(giftWords(gift({ kind: 'days', amounts: { days: '5' } }), names)).toBe('۵ روز زمان اضافه')
    expect(giftWords(gift({ kind: 'devices', amounts: { devices: '1' } }), names)).toBe('۱ کاربر اضافه')
    expect(giftWords(gift({ kind: 'traffic', percent: { traffic: true, wallet: false, code: true }, amounts: { traffic_percent: '10' } }), names)).toBe('۱۰٪ حجم اضافه')
    expect(giftWords(gift({ kind: 'service', plan_id: '12' }), names)).toBe('سرویس رایگان «هدیه یک‌هفته‌ای»')
    expect(giftWords(gift({ kind: 'code', amounts: { code_percent: '20' }, code_for_friend: true }), names)).toBe('کد ۲۰٪ تخفیف برای خرید اول یک دوست')
    expect(giftWords(gift({ kind: 'code', percent: { traffic: false, wallet: false, code: false }, amounts: { code: '30000' } }), names)).toBe('کد ۳۰٬۰۰۰ تومان تخفیف برای خرید یا تمدید بعدی')
  })

  it('names a percent’s ceiling, and nothing not written yet', () => {
    const wallet = gift({ kind: 'wallet', percent: { traffic: false, wallet: true, code: true }, amounts: { wallet_percent: '10' }, ceilings: { wallet: '50000', code: '' } })

    expect(giftWords(wallet, names)).toMatch(/^شارژ کیف پول به اندازه ۱۰٪ مبلغ پرداختی، تا .+ تومان$/)
    expect(giftWords(gift({ kind: 'code', amounts: { code_percent: '20' }, ceilings: { wallet: '', code: '50000' } }), names)).toBe('کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید یا تمدید بعدی')
    expect(giftWords(gift({ kind: 'days' }), names)).toBeNull()
    expect(giftWords(gift({ kind: 'service', plan_id: '99' }), names)).toBeNull()
  })

  it('puts them together as the mode gives them', () => {
    expect(giftsWords('choice', ['الف', 'ب'])).toBe('یکی به انتخاب مشتری: الف یا ب')
    expect(giftsWords('random', ['الف', 'ب'])).toBe('جعبه شانس، یکی از: الف یا ب')
    expect(giftsWords('choice', ['الف'])).toBe('الف')
  })

  it('previews the offer with the gifts written so far', () => {
    const draft = { ...offerDraft(null), name: 'نوروز', items: [gift({ amounts: { days: '3' } }), gift({ kind: 'wallet' })] }

    expect(offerPreview(draft, names)).toBe('نوروز: ۳ روز زمان اضافه')
    // One gift alone of a choice or a box is what the order gets, as the bot says it.
    expect(offerPreview({ ...draft, mode: 'random' }, names)).toBe('نوروز: ۳ روز زمان اضافه')
    const two = [gift({ amounts: { days: '3' } }), gift({ kind: 'devices', amounts: { devices: '1' } })]
    expect(offerPreview({ ...draft, mode: 'random', items: two }, names)).toBe('نوروز، یکی از این‌ها به قید قرعه: ۳ روز زمان اضافه یا ۱ کاربر اضافه')
    expect(offerPreview({ ...draft, mode: 'choice', items: two }, names)).toBe('نوروز، یکی به انتخاب شما: ۳ روز زمان اضافه یا ۱ کاربر اضافه')
    expect(offerPreview({ ...draft, name: ' ', mode: 'random', items: two }, names)).toBe('جعبه شانس، یکی از این‌ها به قید قرعه: ۳ روز زمان اضافه یا ۱ کاربر اضافه')
    expect(offerPreview({ ...draft, items: [gift({ kind: 'code', amounts: { code_percent: '20' }, code_days: '14' })] }, names)).toBe('نوروز: کد ۲۰٪ تخفیف برای خرید یا تمدید بعدی با ۱۴ روز مهلت')
    expect(offerPreview({ ...draft, items: [gift({})] }, names)).toBeNull()
  })

  it('says when the offer holds', () => {
    expect(whenWords(offer({ first_purchase_only: true }))).toBe('فقط خرید اول')
    expect(whenWords(offer({ on_renewal: true }))).toBe('خرید و تمدید')
    expect(whenWords(offer({ on_purchase: false, on_renewal: true, early_days: 5 }))).toBe('تمدید زودهنگام، با دست‌کم ۵ روز مانده')
    expect(whenWords(offer({ on_purchase: false, on_renewal: true, early_days: 0 }))).toBe('تمدید زودهنگام')
  })
})

describe('which offers reach a plan', () => {
  const panel = { connector_missing: false, sells_packages: false, limits_devices: true }

  it('names it by itself, by its category, or as every plan', () => {
    expect(reachesPlan(offer(), 3, null)).toBe(true)
    expect(reachesPlan(offer({ plans: [{ id: 3, name: '' }], categories: [] }), 3, null)).toBe(true)
    expect(reachesPlan(offer({ plans: [], categories: [{ id: 9, name: '' }] }), 3, 9)).toBe(true)
    expect(reachesPlan(offer({ plans: [], categories: [{ id: 9, name: '' }] }), 3, null)).toBe(false)
    // Its plans all gone: nothing, not every plan.
    expect(reachesPlan(offer({ plans: [], categories: [] }), 3, 9)).toBe(false)
  })

  it('gives a plan only what it has a limit to add to, and one paid as it is used nothing', () => {
    expect(planTakes({ ...plan, duration_hours: 0 }, 'days', [panel])).toBe(false)
    expect(planTakes({ ...plan, traffic_gb: 0 }, 'traffic', [panel])).toBe(false)
    expect(planTakes({ ...plan, ip_limit: 0 }, 'devices', [panel])).toBe(false)
    expect(planTakes({ ...plan, price: '0.00' }, 'wallet', [panel])).toBe(false)
    expect(planTakes(plan, 'code', [panel])).toBe(true)
    expect(planTakes({ ...plan, billing: 'usage' }, 'wallet', [panel])).toBe(false)
  })

  it('adds to a service only what the panel of some server of the plan takes', () => {
    const packages = { ...panel, sells_packages: true }
    const open = { ...panel, limits_devices: false }
    expect(planTakes(plan, 'devices', [open, packages])).toBe(false)
    expect(planTakes(plan, 'devices', [open, panel])).toBe(true)
    expect(planTakes(plan, 'days', [open])).toBe(true)
    expect(planTakes(plan, 'days', [packages])).toBe(false)
    expect(planTakes(plan, 'traffic', [])).toBe(false)
    expect(planTakes(plan, 'wallet', [packages])).toBe(true)
  })

  it('counts no server whose connector this install lacks, as GiftWarnings::panelOf() does', () => {
    const unknown = { ...panel, connector_missing: true }
    expect((['days', 'traffic', 'devices'] as const).map((kind) => planTakes(plan, kind, [unknown]))).toEqual([false, false, false])
    expect((['days', 'traffic', 'devices'] as const).map((kind) => planTakes(plan, kind, [unknown, panel]))).toEqual([true, true, true])
    // What the shop gives itself asks nothing of a panel.
    expect((['wallet', 'service', 'code'] as const).map((kind) => planTakes(plan, kind, [unknown]))).toEqual([true, true, true])
  })
})

describe('the ready starts', () => {
  it('fill a form the server takes: named, a gift or more each written, a moment picked', () => {
    expect(giftStarts(0).map((start) => start.id)).toEqual(['traffic', 'first-purchase', 'early-renewal', 'lucky-box'])
    for (const start of giftStarts(0)) {
      const request = offerRequest(start.draft())
      expect(request.name).not.toBe('')
      expect(request.on_purchase || request.on_renewal).toBe(true)
      expect(request.items.length).toBeGreaterThanOrEqual(request.mode === 'all' ? 1 : 2)
      for (const row of start.draft().items) expect(giftWords(row, names)).not.toBeNull()
      expect(new Set(start.draft().items.map((row) => row.key)).size).toBe(request.items.length)
    }
  })

  it('ask an early renewal for days the shop’s window has room for, and none where it opens on the last day', () => {
    const early = (opens: number) => giftStarts(opens).find((start) => start.id === 'early-renewal')

    expect([0, 30, 4, 3, 2].map((opens) => early(opens)?.draft().early_days)).toEqual(['3', '3', '3', '2', '1'])
    expect(early(3)?.about).toBe('هر که دست‌کم ۲ روز پیش از پایان سرویسش تمدید کند، ۳ روز زمان اضافه می‌گیرد.')
    expect(early(1)).toBeUndefined()
    expect(renewalOpens({ renew_window_days: 3, renew_window_percent: 0 })).toBe(3)
    expect(renewalOpens({ renew_window_days: 3, renew_window_percent: 20 })).toBe(0)
    expect(renewalOpens(undefined)).toBe(0)
  })

  it('start an offer for one plan', () => {
    expect(offerRequest(startForPlan(3))).toMatchObject({ plan_ids: [3], category_ids: [], on_purchase: true })
  })
})

describe('the traffic of an order’s gifts', () => {
  const shown = (mode: GiftMode, kinds: GiftKind[]): ManualOrderGiftOffer => ({
    offer_id: 1,
    name: 'هدیه',
    mode,
    gifts: kinds.map((kind, place) => ({ id: place + 1, kind, words: kind, picked: mode === 'choice' && place === 0 })),
  })

  it('comes with extra traffic and with a free service, and may with a lucky box', () => {
    expect(giftsTakeTraffic([shown('all', ['days', 'wallet', 'code'])], {})).toBe(false)
    expect(giftsTakeTraffic([shown('all', ['days']), shown('all', ['days', 'traffic'])], {})).toBe(true)
    expect(giftsTakeTraffic([shown('all', ['service'])], {})).toBe(true)
    expect(giftsTakeTraffic([shown('random', ['days', 'traffic'])], {})).toBe(true)
  })

  it('is of a choice’s given gift alone', () => {
    expect(giftsTakeTraffic([shown('choice', ['days', 'traffic'])], {})).toBe(false)
    expect(giftsTakeTraffic([shown('choice', ['days', 'traffic'])], { 1: 2 })).toBe(true)
  })
})
