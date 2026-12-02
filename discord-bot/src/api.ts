// The tradeGame API, called as a Discord user. The bot's token has the
// 'discord:act' ability; X-Discord-User-Id says which linked player to act as.

export class GameError extends Error {
  status: number
  linkUrl: string | null
  constructor(status: number, message: string, linkUrl: string | null = null) {
    super(message)
    this.status = status
    this.linkUrl = linkUrl
  }
  get notLinked(): boolean {
    return this.linkUrl !== null
  }
}

export interface GameApi {
  call<T = any>(discordId: string, method: string, path: string, body?: unknown, query?: Record<string, string | number | boolean | undefined>): Promise<T>
  /** As the bot itself, not acting for a player (e.g. per-server settings). */
  system<T = any>(method: string, path: string, body?: unknown): Promise<T>
}

export function createApi(baseUrl: string, token: string, fetchImpl: typeof fetch = fetch): GameApi {
  const api: GameApi = {
    async call(discordId, method, path, body, query) {
      let url = `${baseUrl}/api/v1${path}`
      if (query) {
        const qs = new URLSearchParams()
        for (const [k, v] of Object.entries(query)) if (v !== undefined && v !== '' && v !== false) qs.set(k, String(v))
        if ([...qs].length) url += '?' + qs
      }
      const res = await fetchImpl(url, {
        method,
        headers: {
          Accept: 'application/json',
          Authorization: `Bearer ${token}`,
          ...(discordId ? { 'X-Discord-User-Id': discordId } : {}),
          ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
        },
        body: body !== undefined ? JSON.stringify(body) : undefined,
      })
      const text = await res.text()
      let data: any = {}
      try {
        data = text ? JSON.parse(text) : {}
      } catch {
        data = { message: `The game server returned an unexpected response (${res.status}).` }
      }
      if (!res.ok) {
        const firstValidation = data.errors ? (Object.values(data.errors)[0] as string[] | undefined)?.[0] : undefined
        const message = res.status === 429 ? 'Slow down a little and try again in a moment.' : firstValidation ?? data.message ?? `Request failed (${res.status}).`
        throw new GameError(res.status, message, data.error === 'not_linked' ? data.link_url ?? null : null)
      }
      return data
    },
    system(method, path, body) {
      return api.call('', method, path, body)
    },
  }
  return api
}
