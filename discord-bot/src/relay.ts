// Optional: mirror world chat and raid news into a Discord channel, using the
// game's public websocket channels (no login needed for public channels).
import * as PusherModule from 'pusher-js'
import type { Client, TextChannel } from 'discord.js'
import { config } from './config.js'
import { esc } from './render.js'

export function formatChat(m: { from: string | null; system: boolean; whisper: boolean; text: string }): string | null {
  if (m.whisper) return null // never relay private messages
  return m.system ? `📣 ${esc(m.text)}` : `**${esc(m.from ?? '?')}**: ${esc(m.text)}`
}

export function startRelay(client: Client) {
  if (!config.relayChannelId || !config.reverb.key) return
  // pusher-js is CommonJS; under Node ESM its class is the default export.
  const Pusher = ((PusherModule as any).default ?? PusherModule) as any
  const pusher = new Pusher(config.reverb.key, {
    wsHost: config.reverb.host,
    wsPort: config.reverb.port,
    wssPort: config.reverb.port,
    forceTLS: config.reverb.tls,
    enabledTransports: ['ws', 'wss'],
    cluster: '',
  })
  const send = async (text: string) => {
    const channel = (await client.channels.fetch(config.relayChannelId!).catch(() => null)) as TextChannel | null
    await channel?.send({ content: text.slice(0, 1900), allowedMentions: { parse: [] } }).catch((e) => console.error('relay:', e.message))
  }
  pusher.subscribe('chat.world').bind('chat.message', (m: any) => {
    const line = formatChat(m)
    if (line) void send(line)
  })
  console.log(`Relaying world chat to channel ${config.relayChannelId}`)
}
