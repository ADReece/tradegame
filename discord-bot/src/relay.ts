// Public posts into every server that ran /setup: raid and world boss cards
// for all of them, world chat for those that asked for it. Fed by the game's
// public websocket channels (no login needed for public channels).
import * as PusherModule from 'pusher-js'
import type { Client, Message, TextChannel } from 'discord.js'
import { config } from './config.js'
import type { GuildChannel, GuildChannels } from './guilds.js'
import { problemFromError, type ChannelWatch } from './health.js'
import { esc, linkedItemEmbed } from './render.js'
import { isRaidChatLine, startRaidPosts } from './raidposts.js'

export function formatChat(m: { from: string | null; system: boolean; whisper: boolean; text: string; item?: { name: string } | null; links?: { text: string }[] }): string | null {
  if (m.whisper) return null // never relay private messages
  if (!m.system) return `**${esc(m.from ?? '?')}**: ${esc(m.text)}`
  if (isRaidChatLine(m.text)) return null // the raid posts cover these
  // Items, creatures and players the line names are bolded; an item's card follows as an embed.
  let text = esc(m.text)
  const names = (m.links?.length ? m.links.map((l) => l.text) : m.item ? [m.item.name] : []).sort((a, b) => b.length - a.length)
  for (const name of new Set(names)) {
    const e = esc(name)
    const i = text.indexOf(e)
    if (i >= 0 && !text.slice(0, i).endsWith('**')) text = text.slice(0, i) + `**${e}**` + text.slice(i + e.length)
  }
  return `📣 ${text}`
}

/** Sends one message to each server's channel; returns the ones that went out. */
export async function postAll(client: Client, targets: GuildChannel[], message: any, watch?: ChannelWatch): Promise<Message[]> {
  const sent = await Promise.all(targets.map(async (g) => {
    // A channel already known to be broken is skipped until it is fixed or changed.
    if (watch?.problem(g.guild_id)) return null
    let reported = false
    const failed = (e: any) => {
      const p = problemFromError(e)
      reported = true
      if (p && watch) void watch.report(g, p)
      else console.error(`post to ${g.guild_name ?? g.guild_id}:`, e?.message ?? e)
      return null
    }
    const channel = (await client.channels.fetch(g.channel_id).catch(failed)) as TextChannel | null
    if (reported) return null
    if (!channel) {
      if (watch) void watch.report(g, { kind: 'deleted' })
      else console.error(`post: cannot see channel ${g.channel_id} in ${g.guild_name ?? g.guild_id}`)
      return null
    }
    return channel.send(message).catch(failed)
  }))
  return sent.filter((m): m is Message<true> => m !== null)
}

export function startRelay(client: Client, guilds: GuildChannels, watch?: ChannelWatch) {
  if (!config.reverb.key) return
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
  pusher.subscribe('chat.world').bind('chat.message', (m: any) => {
    const line = formatChat(m)
    const targets = guilds.forChat()
    if (line && targets.length) void postAll(client, targets, { content: line.slice(0, 1900), embeds: m.item ? [linkedItemEmbed(m.item)] : [], allowedMentions: { parse: [] } }, watch)
  })
  startRaidPosts(pusher, (message) => postAll(client, guilds.all(), message, watch), config.webUrl)
  console.log(`Posting to ${guilds.all().length} servers (${guilds.forChat().length} with world chat)`)
}
