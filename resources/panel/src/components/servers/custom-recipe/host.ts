import type { ApiError } from '@/lib/api'
import type { CustomPanelStep, CustomPanelTrialResponse, CustomPanelTryRequest } from '@/lib/api-types'
import type { Delivery } from '@/lib/config-links'

/** A read-only request a try sends. */
export type TryAction = CustomPanelTryRequest['request']

/**
 * What a package panel's test run is told (CustomPanelTrialRequest): the package it buys and renews once, and that the
 * owner agreed to that cost on the shop's credit on the panel.
 */
export interface TrialChoice {
  package: string
  confirm_cost: true
}

/**
 * What the server form gives the recipe editor drawn among its fields: the rest of the draft the editor reads, and the
 * two requests that send the whole draft — the test run and a try — which only the form can make.
 */
export interface RecipeHost {
  /** What the customers get (the draft's «تحویل سرویس»): what the recipe must read. */
  delivery: Delivery
  /** The panel's address as typed: a relative link is read after its origin. */
  address: string
  /** The draft's «آدرس اشتراک»: a link read is put after it, as the shop gives it (blank: the link as read). */
  subscriptionUrl: string
  /** The server's name as typed: the recipe file's name. */
  serverName: string
  trial: {
    busy: boolean
    /** The run cannot start now: a connection test, a save or a try of the form is under way. */
    held: boolean
    result: CustomPanelTrialResponse | null
    /** Why the run could not be made at all (refused, rate-limited, no answer). */
    failure: ApiError | null
    /** A passing run's token, sent with the save: `kept` while the draft is as it ran on, `stale` once it moved. */
    pass: 'kept' | 'stale' | null
    /** Starts the run — a package panel's with `choice`, which the form sends with it (none for a terms panel's). */
    run: (choice?: TrialChoice) => void
  }
  /** One read-only request on the draft (`action`, with a username for get and configs): the step it made. */
  tryRequest: (action: TryAction, username: string) => Promise<CustomPanelStep>
  /** A try cannot start now: a test run or a save of the form is under way. */
  tryHeld: boolean
}
