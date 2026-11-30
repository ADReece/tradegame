// Thin fetch wrapper for the tradeGame API. Uses Sanctum's cookie auth: the
// browser holds a session cookie, and state-changing requests send the
// XSRF-TOKEN cookie back as a header.

export class ApiError extends Error {
  status: number
  errors: Record<string, string[]>
  body: Record<string, unknown>

  constructor(status: number, message: string, errors: Record<string, string[]> = {}, body: Record<string, unknown> = {}) {
    super(message)
    this.status = status
    this.errors = errors
    this.body = body
  }

  /** First validation message for a field, if any. */
  field(name: string): string | undefined {
    return this.errors[name]?.[0]
  }
}

let csrfReady: Promise<void> | null = null

function cookie(name: string): string | null {
  const m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'))
  return m ? decodeURIComponent(m[1]) : null
}

function ensureCsrf(): Promise<void> {
  if (cookie('XSRF-TOKEN')) return Promise.resolve()
  csrfReady ??= fetch('/sanctum/csrf-cookie', { credentials: 'include' }).then(() => undefined)
  return csrfReady
}

type Query = Record<string, string | number | boolean | null | undefined>

export async function api<T = unknown>(method: string, path: string, body?: unknown, query?: Query): Promise<T> {
  const upper = method.toUpperCase()
  if (upper !== 'GET') await ensureCsrf()
  let url = '/api/v1' + path
  if (query) {
    const qs = new URLSearchParams()
    for (const [k, v] of Object.entries(query)) if (v !== '' && v !== null && v !== undefined && v !== false) qs.set(k, String(v))
    const s = qs.toString()
    if (s) url += '?' + s
  }
  const headers: Record<string, string> = { Accept: 'application/json' }
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  const xsrf = cookie('XSRF-TOKEN')
  if (xsrf && upper !== 'GET') headers['X-XSRF-TOKEN'] = xsrf

  const res = await fetch(url, { method: upper, credentials: 'include', headers, body: body === undefined ? undefined : JSON.stringify(body) })
  const text = await res.text()
  const data = text ? JSON.parse(text) : {}
  if (!res.ok) {
    if (res.status === 419) csrfReady = null // expired CSRF: fetch a fresh cookie next time
    throw new ApiError(res.status, data.message ?? `Request failed (${res.status})`, data.errors ?? {}, data)
  }
  return data as T
}

export const get = <T>(path: string, query?: Query) => api<T>('GET', path, undefined, query)
export const post = <T>(path: string, body: unknown = {}) => api<T>('POST', path, body)
export const del = <T>(path: string) => api<T>('DELETE', path)
