// Optional: mirror world chat and raid posts into a Discord channel, using the
// game's public websocket channels (no login needed for public channels).
import * as PusherModule from 'pusher-js'
import type { Client, EmbedBuilder, TextChannel } from 'discord.js'
import { config } from './config.js'
import { esc, linkedItemEmbed } from './render.js'
import { isRaidChatLine, startRaidPosts } from './raidposts.js'

export function formatChat(m: { from: string | null; system: boolean; whisper: boolean; text: string; item?: { name: string } | null }): string | null {
  if (m.whisper) return null // never relay private messages
  if (!m.system) return `**${esc(m.from ?? '?')}**: ${esc(m.text)}`
  if (isRaidChatLine(m.text)) return null // the raid posts cover these
  // A linked item is bolded in the line; its card follows as an embed.
  const text = esc(m.text)
  return `📣 ${m.item ? text.replace(esc(m.item.name), `**${esc(m.item.name)}**`) : text}`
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
  const send = async (text: string, embeds: EmbedBuilder[] = []) => {
    const channel = (await client.channels.fetch(config.relayChannelId!).catch(() => null)) as TextChannel | null
    if (!channel) console.error(`relay: cannot see channel ${config.relayChannelId}`)
    await channel?.send({ content: text.slice(0, 1900), embeds, allowedMentions: { parse: [] } }).catch((e) => console.error('relay:', e.message))
  }
  pusher.subscribe('chat.world').bind('chat.message', (m: any) => {
    const line = formatChat(m)
    if (line) void send(line, m.item ? [linkedItemEmbed(m.item)] : [])
  })
  console.log(`Relaying world chat to channel ${config.relayChannelId}`)
  startRaidPosts(client, pusher, config.relayChannelId, config.webUrl)
}
