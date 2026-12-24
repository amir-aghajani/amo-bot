import { useEffect, useMemo, useRef, useState } from 'react'
import { Info, PlugZap } from 'lucide-react'
import { toast } from 'sonner'
import { Callout } from '@/components/callout'
import { driverDraft, driverPayload, isRecipeField, recipeOfDraft, type DriverDraft } from '@/components/driver-form/draft'
import { DriverFields } from '@/components/driver-form/driver-fields'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { useHoldOpen } from '@/components/modal'
import type { RecipeHost, TrialChoice, TryAction } from '@/components/servers/custom-recipe/host'
import { ProbeResult } from '@/components/servers/probe-result'
import { Button } from '@/components/ui/button'
import { api } from '@/lib/api'
import type { CustomPanelTrialRequest, CustomPanelTryRequest, DriverDescription, Probe, ServerCustomRequest, ServerRequest, ServerRow } from '@/lib/api-types'
import { DELIVERY_LABELS, deliveryChoices, type Delivery } from '@/lib/config-links'
import { WAY_THERE } from '@/lib/custom-panel/detect'
import { readsCredentials } from '@/lib/custom-panel/recipe'
import { trialSubject } from '@/lib/custom-panel/trial'
import { messageOf } from '@/lib/failure'
import { queryKeys } from '@/lib/query-keys'
import { secretsBlank, trimmed } from '@/lib/use-form'
import { useProbe } from '@/lib/use-probe'
import { useRowForm } from '@/lib/use-row-form'

/**
 * How long the form waits for a test run of «پنل سفارشی»: the server ends one within about 85 seconds (60 for its steps,
 * 25 for removing the test user) to fit under a front proxy's cut, and never lets it run past 145 (CustomTrial's
 * TIME_LIMIT) — past the panel's usual wait for an answer.
 */
const TRIAL_MS = 150_000

/** The draft's «تحویل سرویس» (a field under «تنظیمات پیشرفته»): the subscription link while it says nothing else. */
function deliveryOf(draft: DriverDraft): Delivery {
  return (Object.keys(DELIVERY_LABELS) as Delivery[]).find((delivery) => delivery === draft.delivery) ?? 'subscription'
}

/** How a payload reaches the panel (WAY_THERE), in a line to compare: a secret typed or cleared is a change. */
function wayThere(payload: Record<string, unknown>): string {
  return JSON.stringify(WAY_THERE.map((name) => trimmed(payload[name]) ?? null))
}

interface ServerFormProps {
  /** The connector, as GET /servers/drivers describes it: a server's form on it. */
  driver: DriverDescription
  /** Present when editing: secrets stay blank and mean "keep". */
  server?: ServerRow
  /** Saved — and, for a new server, what its panel answered as it was added (null for an edit, which asks nothing). */
  onSaved: (server: ServerRow, probe: Probe | null) => void
  /** Absent on the server's page, where the form is a card rather than a dialog. */
  onCancel?: () => void
}

/**
 * Add or edit a server: its form is drawn from the connector's description (components/driver-form), with
 * «تست اتصال» beside it. A test of a saved server sends its id, so secrets left blank stand for the stored ones. An edit
 * follows the server's copy (useRowForm): one saved elsewhere meanwhile (another tab, the bot) is never saved over unsaid
 * — it is said over a draft, which a save then puts in its place, or the newer copy is taken (ChangedElsewhere).
 *
 * On «پنل سفارشی» (a connector whose form has a recipe field) the form also runs the full test run on the draft and the
 * recipe editor's tries, and keeps a passing run's token for the recipe, address and delivery it ran on: the save
 * sends it (`recipe_pass`) while they are as they were — making the server sellable —, or, without one, the box
 * «بدون آزمایش کامل بفروش» (`sell_untried`: the save checks the panel read-only first), and says after saving what
 * still keeps the server from selling (`unsellable_reason`).
 */
export function ServerForm({ driver, server, onSaved, onCancel }: ServerFormProps) {
  const editing = server !== undefined
  const stored = server?.form ?? undefined
  // What is unsaved is what a save would send: a field out of sight is not sent, a secret left blank keeps the one kept,
  // text is read trimmed — but for a recipe, whose every space goes to the panel and into what a test run passed.
  const recipeField = driver.fields.find(isRecipeField)
  const reads = (draft: DriverDraft) => Object.fromEntries(Object.entries(driverPayload(driver, draft)).map(([name, value]) => [name, name === recipeField?.name ? value : trimmed(value)]))
  const form = useRowForm<DriverDraft>(server ?? null, driverDraft(driver, stored), { list: server ? queryKeys.server(server.id) : queryKeys.servers, reads })
  const { values, error, formError, busy, dirty, submit, handleSubmit } = form
  // The fields are the connector's form — the API's closed request of that connector (DriverFormsTest holds them together).
  const draftRequest = () => ({ ...driverPayload(driver, values), driver: driver.key }) as ServerRequest
  // A refused probe is about the inputs: its field messages land where a refused save's would.
  const probe = useProbe(() => api.post('/servers/test', server ? { ...draftRequest(), id: server.id } : draftRequest()), {
    onFailure: (failure) => {
      form.setErrors(failure.errors)
      form.setFormError(failure.status === 422 ? null : messageOf(failure))
    },
  })

  // «پنل سفارشی»: the test run on the draft, and a passing run's token for what it ran on (its recipe, address and
  // delivery) — sent with the save while the draft still says the same; and the token the last save sent.
  const subject = recipeField ? trialSubject(driverPayload(driver, values), recipeField.name) : null
  const [pass, setPass] = useState<{ token: string; subject: string } | null>(null)
  const [savedPass, setSavedPass] = useState<string | null>(null)
  // Saved with the server and nothing changed since, it stays the server's though the copy the form now follows reads
  // its recipe or address in the server's own spelling.
  const passToken = pass !== null && (pass.subject === subject || (pass.token === savedPass && !dirty)) ? pass.token : null
  // The form of «پنل سفارشی», the one connector with a recipe field: the run's and the tries' request.
  const customRequest = () => draftRequest() as ServerCustomRequest
  // A package recipe's run says the package it buys and that the owner agreed to the cost: the choice of the run asked.
  const trialChoice = useRef<TrialChoice | null>(null)
  const trialRequest = (): CustomPanelTrialRequest => ({ ...customRequest(), ...(server ? { id: server.id } : {}), ...trialChoice.current })
  const trial = useProbe(() => api.post('/servers/custom/trial', trialRequest(), { timeoutMs: TRIAL_MS }), {
    // A refused run is about the inputs, as a refused probe is: the recipe's problems land on the editor.
    onFailure: (failure) => {
      if (failure.status === 422) form.setErrors(failure.errors)
    },
  })
  useHoldOpen(trial.busy)
  const runTrial = async (choice?: TrialChoice) => {
    form.setErrors({})
    form.setFormError(null)
    trialChoice.current = choice ?? null
    const ranOn = subject ?? ''
    const data = await trial.run()
    if (data !== undefined) setPass(data.pass === null ? null : { token: data.pass, subject: ranOn })
  }
  // A try sends the draft as a run does, with the request tried; the API reads its recipe only as far as it is written.
  // The run waits while one is under way, as a try waits for a run.
  const [trying, setTrying] = useState(false)
  const tryRequest = (action: TryAction, username: string) => {
    setTrying(true)
    // The form is the custom connector's; its recipe goes as the try takes one — always, a record read as far as it is
    // written (an empty one while none is).
    const { recipe, ...fields } = customRequest()
    const body: CustomPanelTryRequest = {
      ...fields,
      recipe: { ...recipe },
      ...(server ? { id: server.id } : {}),
      request: action,
      ...(username === '' ? {} : { user: username }),
    }
    return api
      .post('/servers/custom/try', body)
      .then(({ step }) => step)
      .finally(() => setTrying(false))
  }
  // «بدون آزمایش کامل بفروش» (sent with the save): ticked while the server as saved sells so and the draft's recipe,
  // address and delivery are as it was opened with — changed, the owner ticks it again knowingly, as a pass needs a new
  // run —; not offered while a pass of the draft as it is sells the server. It checks the panel first unless the choice
  // kept is of the draft and the panel is reached as before (CustomWaiver::sameWay()).
  const opened = useMemo(() => {
    if (!recipeField) return null
    const payload = driverPayload(driver, driverDraft(driver, stored))
    return { subject: trialSubject(payload, recipeField.name), way: wayThere(payload) }
  }, [driver, stored, recipeField])
  const untriedSaved = server?.sold_untried != null
  const asOpened = opened !== null && subject === opened.subject
  const passed = passToken !== null || (server?.recipe_passed === true && asOpened)
  const [untriedChoice, setUntriedChoice] = useState<boolean | null>(null)
  const untried = !passed && (untriedChoice ?? (untriedSaved && asOpened))
  const untriedChanged = recipeField !== undefined && untried !== untriedSaved
  const untriedChecks = untried && !(untriedSaved && asOpened && opened.way === wayThere(driverPayload(driver, values)))
  // Changed, the box's refusal (a check that failed) goes — beside it and at the foot of the form, where it shows too.
  const setUntried = (checked: boolean) => {
    setUntriedChoice(checked)
    const refusal = error('sell_untried')
    if (refusal === undefined) return
    form.setErrors(Object.fromEntries(Object.entries(form.errors).filter(([name]) => name !== 'sell_untried')))
    if (formError === refusal) form.setFormError(null)
  }
  const recipeHost: RecipeHost | undefined = recipeField && {
    delivery: deliveryOf(values),
    address: String(values.base_url ?? ''),
    subscriptionUrl: String(values.subscription_url ?? ''),
    serverName: String(values.name ?? ''),
    trial: {
      busy: trial.busy,
      held: probe.busy || busy || trying,
      result: trial.result,
      failure: trial.failure,
      pass: trial.result?.pass ? (passToken === null ? 'stale' : 'kept') : null,
      run: (choice) => void runTrial(choice),
    },
    untried: { checked: untried, set: setUntried, error: error('sell_untried'), checking: busy && untriedChecks, passed },
    // «ساخت خودکار»: the draft as a try sends it (its credentials go along for the read-only checks), and the address it suggests.
    draft: () => ({ ...customRequest(), ...(server ? { id: server.id } : {}) }),
    takeAddress: (address) => set('base_url', address),
    tryRequest,
    tryHeld: trial.busy || busy,
  }
  // «تحویل سرویس» offers the username and password where the server's panel gives them: a custom panel by its draft's
  // recipe (as CustomDriver::capabilitiesOf() judges it), any other by the form's last test, else the server as saved,
  // else its connector — a flag the panel does not have is left out of each, never false.
  const capabilities = probe.result?.probe.capabilities ?? server?.capabilities ?? driver.traits
  const givesCredentials = recipeField ? readsCredentials(recipeOfDraft(String(values[recipeField.name] ?? ''))) : capabilities.credentials === true
  const offered: DriverDescription = {
    ...driver,
    fields: driver.fields.map((field) => (field.name === 'delivery' ? { ...field, options: deliveryChoices(field.options, givesCredentials, String(values.delivery ?? '')) } : field)),
  }

  // A pass not saved yet is a change to save, though the draft is as it was; so is the box «بدون آزمایش کامل بفروش».
  const passToSave = passToken !== null && passToken !== savedPass
  const request = (): ServerRequest => {
    const draft = draftRequest()
    if (!recipeField) return draft
    return { ...draft, ...(passToken === null ? {} : { recipe_pass: passToken }), sell_untried: untried } as ServerRequest
  }

  // Opened in the picker, the form takes the focus at its first field: the card that opened it went with the picker.
  const formRef = useRef<HTMLFormElement>(null)
  useEffect(() => {
    if (!editing) formRef.current?.querySelector<HTMLElement>('input, textarea')?.focus()
  }, [editing])

  // Any edit invalidates the last probe result: it described other input.
  const set = (name: string, value: string | boolean) => {
    form.set(name, value)
    probe.clear()
  }
  const revert = () => {
    form.revert()
    probe.clear()
    setUntriedChoice(null)
  }

  const test = () => {
    form.setErrors({})
    form.setFormError(null)
    void probe.run()
  }

  // A new server's panel is asked as it is added — the answer comes back with it; an edit asks nothing. Saved, a secret
  // typed — or its «پاک کردن» — is the server's: its field is blank again, never kept to be revealed or sent again.
  const save = handleSubmit(async () => {
    const sentPass = passToken
    // Checking the panel first (up to a minute), the save waits as long as a test run may — a new server, its first check
    // too (the server ends both within 85 seconds, ServersController): never given up on while it may still be added.
    const options = recipeField && untriedChecks ? { timeoutMs: server ? TRIAL_MS : TRIAL_MS + 30_000 } : {}
    const data = await submit(
      (): Promise<{ server: ServerRow; probe: Probe | null }> =>
        server ? api.put(`/servers/${server.id}`, { ...request(), ...form.opened }, options).then(({ server: saved }) => ({ server: saved, probe: null })) : api.post('/servers', request(), options),
      // The servers list shows it — new, or with its new name and state.
      { invalidates: [queryKeys.servers], saved: secretsBlank },
    )
    if (data) {
      if (sentPass !== null) setSavedPass(sentPass)
      // The box follows the server as saved from now on (a pass that sells it unticks it).
      setUntriedChoice(null)
      // A custom panel's server sells once a run passed for what is saved, or by the box: what still keeps it from
      // selling is said — or that it sells without a full test run.
      const unsellable = recipeField ? data.server.unsellable_reason : null
      if (unsellable) toast.warning(server ? 'تنظیمات سرور ذخیره شد، ولی هنوز قابل فروش نیست' : 'سرور اضافه شد، ولی هنوز قابل فروش نیست', { description: unsellable })
      else toast.success(server ? 'تنظیمات سرور ذخیره شد' : 'سرور اضافه شد', recipeField && data.server.sold_untried ? { description: 'بدون آزمایش کامل فروخته می‌شود.' } : undefined)
      onSaved(data.server, data.probe)
    }
  })

  return (
    <form ref={formRef} onSubmit={save} noValidate className="grid gap-5">
      {!editing && driver.notes.length > 0 && (
        <Callout tone="info" icon={Info} className="text-footnote leading-relaxed">
          <ul className="grid gap-1">
            {driver.notes.map((note) => (
              <li key={note}>{note}</li>
            ))}
          </ul>
        </Callout>
      )}

      <ChangedElsewhere shown={form.elsewhere} onTake={revert} />

      <DriverFields driver={offered} stored={stored} draft={values} set={set} error={error} idPrefix="server" recipeHost={recipeHost} />

      {/* Read with the draft's «تحویل سرویس»; whether the draft's panel gives configs, or a username and password, is the probe's own word. */}
      {probe.result && <ProbeResult probe={probe.result.probe} driver={driver} delivery={deliveryOf(values)} />}

      <FormActions
        error={formError}
        failure={form.failure}
        onCancel={onCancel}
        submitLabel={editing ? 'ذخیره تغییرات' : 'افزودن سرور'}
        busy={busy}
        disabled={probe.busy || trial.busy}
        dirty={dirty || passToSave || untriedChanged}
        onRevert={revert}
        start={
          // Held, not disabled, while the test or a save runs: the button pressed keeps the focus.
          <Button variant="secondary" icon={PlugZap} busy={probe.busy} aria-disabled={busy || trial.busy} onClick={test}>
            تست اتصال
          </Button>
        }
      />
    </form>
  )
}
