import { createContext, useCallback, useContext, useEffect, useMemo, useReducer, useRef, type ReactNode } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { Navigate, Outlet, useLocation } from 'react-router'
import { AppLoading, MissingShop } from '@/components/app-status'
import { ErrorState } from '@/components/error-state'
import { api, ApiError, onSessionEnd, sessionReplaced, shopMissing, showShop } from '@/lib/api'
import type { Session, SessionResponse } from '@/lib/api-types'
import { useAppName } from '@/lib/app-info'
import { MAIN_SHOP } from '@/lib/config'
import { queryKeys } from '@/lib/query-keys'

/*
 * A panel's session, shared by both panels: who is signed in, in the shop the tab's requests name (`GET /auth/me`).
 * How one signs in is each panel's own (the owner's password, an agent's link); both go through `enter()`.
 */

interface SessionState {
  /** Who is signed in, in the shop the panel shows; null while nobody is. */
  session: Session | null
  /** True while `/auth/me` is asked: until it first answers, and again after a failure (`retry`). */
  loading: boolean
  /** Why `/auth/me` got no usable answer (the network, the server down) — not "signed out" —, kept while it is asked again; else null. */
  failure: unknown
  /** The session ended while the panel was open (a 401 mid-work): the login page says so. */
  expired: boolean
  /** Another agent signed in in this browser while the panel was open (sessionReplaced): the login page says so. */
  replaced: boolean
}

type SessionEvent =
  | { type: 'asking' }
  | { type: 'answered'; session: Session | null }
  | { type: 'unreachable'; failure: unknown }
  /**
   * The session is gone: any 401 — expired, when one was open (the refusals of a screen's other requests follow the
   * first) —, or another agent's in its place (`replaced`).
   */
  | { type: 'refused'; replaced: boolean }
  | { type: 'entered'; session: Session }
  | { type: 'left' }

// Every event but `asking` and `unreachable` is an answer of the server's, so it clears an earlier failure; asking again
// keeps it on screen until the answer (its «تلاش دوباره» turning, the focus on it).
function next(state: SessionState, event: SessionEvent): SessionState {
  switch (event.type) {
    case 'asking':
      return { ...state, loading: true }
    case 'answered':
      return { ...state, loading: false, failure: null, session: event.session }
    case 'unreachable':
      return { ...state, loading: false, failure: event.failure }
    case 'refused': {
      const open = state.session !== null
      return { loading: false, failure: null, session: null, expired: state.expired || (open && !event.replaced), replaced: state.replaced || (open && event.replaced) }
    }
    case 'entered':
      return { loading: false, failure: null, session: event.session, expired: false, replaced: false }
    case 'left':
      return { loading: false, failure: null, session: null, expired: false, replaced: false }
  }
}

/** Whether a refusal says the tab's session is no more: a 401, or another agent's in its place. */
const endsSession = (error: unknown) => sessionReplaced(error) || (error instanceof ApiError && error.status === 401)

/** The session the server answered, the shop it is in named by the tab's requests from now on (lib/api). */
function shown({ session }: SessionResponse): Session {
  showShop(session.shop.id)
  return session
}

interface AuthState extends SessionState {
  /** Ask `/auth/me` again (after a `failure`). */
  retry: () => void
  /** Open a session (a sign-in): everything cached under the last one is dropped. */
  enter: (open: () => Promise<SessionResponse>) => Promise<Session>
  /** Take the renewed session the server answered (the owner's login changed); the cache stays. */
  renew: (change: () => Promise<SessionResponse>) => Promise<Session>
  /** Sign out; when the server cannot be reached the session stays open and the failure is thrown. */
  logout: () => Promise<void>
}

const AuthContext = createContext<AuthState | null>(null)

export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient()
  const [state, dispatch] = useReducer(next, { session: null, loading: true, failure: null, expired: false, replaced: false })

  /** The last question of `/auth/me`: settled once it is answered, or failed. */
  const asked = useRef<Promise<void>>(Promise.resolve())

  /**
   * Ask who is signed in. Only a 401 means nobody — and another agent's session, nobody of this tab's (onSessionEnd()
   * says which); any other failure is the network's or the server's.
   */
  const ask = useCallback((cancelled: () => boolean = () => false) => {
    dispatch({ type: 'asking' })
    asked.current = api.get<SessionResponse>('/auth/me').then(
      (data) => {
        if (!cancelled()) dispatch({ type: 'answered', session: shown(data) })
      },
      (error: unknown) => {
        if (!cancelled()) dispatch(endsSession(error) ? { type: 'answered', session: null } : { type: 'unreachable', failure: error })
      },
    )
  }, [])

  useEffect(() => {
    let cancelled = false
    ask(() => cancelled)
    return () => {
      cancelled = true
    }
  }, [ask])

  // Either refusal ends the session: the login screen comes (saying which it was, when one was open).
  useEffect(() => onSessionEnd((error) => dispatch({ type: 'refused', replaced: sessionReplaced(error) })), [])

  // Everything read belongs to the session, except /api/app (the shop's name). The screens that showed it are behind
  // RequireAuth and go with the session, so nothing on screen keeps what is dropped here.
  const forget = useCallback(() => queryClient.removeQueries({ predicate: (query) => query.queryKey[0] !== queryKeys.app[0] }), [queryClient])

  const enter = useCallback(
    async (open: () => Promise<SessionResponse>) => {
      // A question still out was asked without the new session: answered after it, its 401 would end it, its cookie replace it.
      await asked.current
      const session = shown(await open())
      forget()
      dispatch({ type: 'entered', session })
      return session
    },
    [forget],
  )

  const renew = useCallback(async (change: () => Promise<SessionResponse>) => {
    const session = shown(await change())
    dispatch({ type: 'answered', session })
    return session
  }, [])

  const logout = useCallback(async () => {
    try {
      await api.post('/auth/logout')
    } catch (error) {
      // Already gone is signed out all the same; another agent's session in its place stays theirs.
      if (!endsSession(error)) throw error
    }
    forget()
    dispatch({ type: 'left' })
  }, [forget])

  const value = useMemo(() => ({ ...state, retry: () => ask(), enter, renew, logout }), [state, ask, enter, renew, logout])

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}

export function useAuth(): AuthState {
  const context = useContext(AuthContext)
  if (!context) throw new Error('useAuth must be used inside <AuthProvider>')
  return context
}

/** The session of a screen behind `RequireAuth`, where there always is one. */
export function useSession(): Session {
  const { session } = useAuth()
  if (!session) throw new Error('useSession must be used behind <RequireAuth>')
  return session
}

/** Whether the shop the panel shows is the main bot's (behind `RequireAuth`). */
export function useMainShop(): boolean {
  return useSession().shop.id === MAIN_SHOP
}

/**
 * The name the panel goes by — the brand and the tab's title: an agent's shop by its own name, the main shop (and the
 * panel before anyone signs in) by the shop's name from /api/app.
 */
export function useShopName(): string {
  const { session } = useAuth()
  const appName = useAppName()
  return session && session.shop.id !== MAIN_SHOP ? session.shop.name : appName
}

/** What `RequireAuth` leaves in the history entry when it sends a visitor to /login. */
export interface LoginArrival {
  /** The address they were on, its query too. */
  from?: string
  /** Their session ended while the panel was open. */
  expired?: boolean
  /** Another agent signed in in this browser while the panel was open. */
  replaced?: boolean
}

/** Where a sign-in leads: back to the page the visitor came from, never to the login page itself. */
export function afterSignIn(from: string | undefined): string {
  return from && from !== '/login' ? from : '/'
}

/** Route guard: the child routes for a signed-in panel, else a redirect to /login (or the failure, with a retry). */
export function RequireAuth() {
  const { session, loading, failure, retry, expired, replaced } = useAuth()
  const location = useLocation()

  // Asked again after a failure, the failure stays until the answer: the loading screen would take the button pressed,
  // and the focus with it.
  if (failure !== null) {
    return shopMissing(failure) ? <MissingShop failure={failure} /> : <ErrorState variant="screen" error={failure} onRetry={retry} retrying={loading} />
  }

  if (loading) {
    return <AppLoading />
  }

  if (!session) {
    const arrival: LoginArrival = { from: location.pathname + location.search, expired, replaced }
    return <Navigate to="/login" replace state={arrival} />
  }

  return <Outlet />
}
