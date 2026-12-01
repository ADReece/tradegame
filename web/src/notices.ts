// Live updates for the signed-in player (fights, party changes, shared
// experience), from the server's PlayerNotice event on their private channel.
import { realtime } from './realtime'
import type { Notice } from './api/types'

type Listener = (n: Notice) => void
const listeners = new Set<Listener>()
let boundTo: number | null = null

/** Starts listening on the player's channel (once per user). */
export function startNotices(userId: number) {
  if (boundTo === userId) return
  const echo = realtime()
  if (!echo) return
  boundTo = userId
  echo.private(`users.${userId}`).listen('.notice', (n: Notice) => listeners.forEach((l) => l(n)))
}

/** Calls cb for each notice (optionally only of one type). Returns an unsubscribe function. */
export function onNotice(cb: Listener, type?: string): () => void {
  const l: Listener = (n) => (!type || n.type === type || n.type.startsWith(type + '.')) && cb(n)
  listeners.add(l)
  return () => listeners.delete(l)
}

export const liveNotices = () => boundTo !== null
