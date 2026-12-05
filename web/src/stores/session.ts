import { defineStore } from 'pinia'
import { ApiError, get, post } from '../api/client'
import type { ActionResult, Character } from '../api/types'

interface MeResponse {
  user: { id: number; name: string; email: string | null; is_admin: boolean; discord: { username: string; avatar: string | null } | null }
  character: Character
}

/** Who is signed in, and their character (refreshed after every action). */
export const useSession = defineStore('session', {
  state: () => ({
    user: null as MeResponse['user'] | null,
    character: null as Character | null,
    loaded: false,
  }),
  getters: {
    signedIn: (s) => s.user !== null,
  },
  actions: {
    async load() {
      try {
        const me = await get<MeResponse>('/me')
        this.user = me.user
        this.character = me.character
      } catch (e) {
        if (!(e instanceof ApiError) || e.status !== 401) throw e
        this.user = null
        this.character = null
      } finally {
        this.loaded = true
      }
    },
    async login(name: string, password: string) {
      await post('/auth/login', { name, password })
      await this.load()
    },
    async register(name: string, email: string, password: string) {
      await post('/auth/register', { name, email, password })
      await this.load()
    },
    async logout() {
      await post('/auth/logout')
      this.user = null
      this.character = null
      // A fresh page drops the websocket and every private channel listener, so the next player in this tab hears nothing meant for this one.
      window.location.assign('/login')
    },
    /** Every action returns the updated character; keep the header in sync. */
    apply<T extends Partial<ActionResult>>(result: T): T {
      if (result.character) this.character = result.character
      return result
    },
    async refresh() {
      const r = await get<{ character: Character }>('/character')
      this.character = r.character
    },
  },
})
