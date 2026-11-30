// Live updates over Laravel Reverb (Pusher protocol). If no key is configured
// the game still works: chat and raids fall back to polling.
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

let echo: Echo<'reverb'> | null = null

export function realtime(): Echo<'reverb'> | null {
  const key = import.meta.env.VITE_REVERB_APP_KEY
  if (!key) return null
  if (echo) return echo
  ;(window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher
  echo = new Echo({
    broadcaster: 'reverb',
    key,
    wsHost: import.meta.env.VITE_REVERB_HOST || location.hostname,
    // By default websockets go to the same host and port as the page (nginx proxies /app to Reverb).
    wsPort: Number(import.meta.env.VITE_REVERB_PORT || location.port || 80),
    wssPort: Number(import.meta.env.VITE_REVERB_PORT || location.port || 443),
    forceTLS: (import.meta.env.VITE_REVERB_SCHEME || location.protocol.replace(':', '')) === 'https',
    enabledTransports: ['ws', 'wss'],
    // Private channels are authorised by the API using the same session cookie.
    authorizer: (channel: { name: string }) => ({
      authorize: (socketId: string, cb: (error: Error | null, data: { auth: string } | null) => void) => {
        fetch('/api/broadcasting/auth', {
          method: 'POST',
          credentials: 'include',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]*)/)?.[1] ?? '') },
          body: JSON.stringify({ socket_id: socketId, channel_name: channel.name }),
        })
          .then((r) => r.json())
          .then((d: { auth: string }) => cb(null, d))
          .catch((e) => cb(e, null))
      },
    }),
  })
  return echo
}

export function disconnectRealtime() {
  echo?.disconnect()
  echo = null
}
