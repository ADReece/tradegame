// DMs players who are being attacked, with a Counter button while they still
// can, then edits it into how the fight went. Listens on the game's private 'discord.alerts'
// channel, which only the bot's API token is allowed to join.
import * as PusherModule from 'pusher-js'
import { ActionRowBuilder, ButtonBuilder, ButtonStyle, type Client, type Message } from 'discord.js'
import { config } from './config.js'
import { attackedEmbed, esc } from './render.js'

/** The DM while an attack is coming in: who, and a Counter button until the window closes. */
export function incomingMessage(p: any) {
  return {
    content: `⚔️ **${esc(p.attacker)}** (level ${p.attacker_level}) is attacking you! Counter <t:${Math.floor(Date.parse(p.resolves_at) / 1000)}:R> to fight it as your counterattack: +${p.counter_atk_pct}% attack, and no defending bonus for them.`,
    components: [new ActionRowBuilder<ButtonBuilder>().addComponents(
      new ButtonBuilder().setCustomId(`counter:${p.id}`).setLabel('Counter').setStyle(ButtonStyle.Danger),
    )],
    allowedMentions: { parse: [] },
  }
}

/** The DM once the attack is fought: how it went, no buttons. */
export function attackedMessage(a: any) {
  return { content: '', embeds: [attackedEmbed(a)], components: [] }
}

/** The DM for a party invite, with Accept and Decline. */
export function inviteMessage(d: { id: number; from: string }) {
  return {
    content: `🛡️ **${d.from}** invited you to their party. Party members share experience and silver from each other's hunts.`,
    components: [new ActionRowBuilder<ButtonBuilder>().addComponents(
      new ButtonBuilder().setCustomId(`party:accept:${d.id}`).setLabel('Join party').setStyle(ButtonStyle.Primary),
      new ButtonBuilder().setCustomId(`party:decline:${d.id}`).setLabel('Decline').setStyle(ButtonStyle.Secondary),
    )],
  }
}

export function startAlerts(client: Client) {
  if (!config.reverb.key) return
  const Pusher = ((PusherModule as any).default ?? PusherModule) as any
  const pusher = new Pusher(config.reverb.key, {
    wsHost: config.reverb.host,
    wsPort: config.reverb.port,
    wssPort: config.reverb.port,
    forceTLS: config.reverb.tls,
    enabledTransports: ['ws', 'wss'],
    cluster: '',
    // Private channels are authorised by the API with the bot's own token.
    channelAuthorization: {
      customHandler: ({ socketId, channelName }: { socketId: string; channelName: string }, cb: (e: Error | null, d: any) => void) => {
        fetch(`${config.apiUrl}/api/broadcasting/auth`, {
          method: 'POST',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${config.apiToken()}` },
          body: JSON.stringify({ socket_id: socketId, channel_name: channelName }),
        })
          .then(async (r) => (r.ok ? cb(null, await r.json()) : cb(new Error(`auth ${r.status}`), null)))
          .catch((e) => cb(e, null))
      },
    },
  })
  const dm = async (discordId: string | null | undefined, message: any): Promise<Message | null> => {
    if (!discordId) return null
    try {
      const user = await client.users.fetch(discordId)
      return await user.send(message)
    } catch (e: any) {
      console.error('alert DM:', e.message) // DMs closed, or not in a shared server
      return null
    }
  }
  // Incoming-attack DMs by attack id, so the result can replace the Counter button.
  const incoming = new Map<number, Promise<Message | null>>()
  const channel = pusher.subscribe('private-discord.alerts')
  channel.bind('pvp.incoming', (p: any) => {
    incoming.set(p.id, dm(p?.discord_id, incomingMessage(p)))
    setTimeout(() => incoming.delete(p.id), 5 * 60_000)
  })
  channel.bind('pvp.attacked', async (a: any) => {
    const sent = a?.pending_id ? await incoming.get(a.pending_id) : null
    incoming.delete(a?.pending_id)
    const edited = sent ? await sent.edit(attackedMessage(a)).then(() => true, () => false) : false
    if (!edited) await dm(a?.discord_id, attackedMessage(a))
  })
  channel.bind('notice', (n: any) => n?.type === 'party.invite' && dm(n.discord_id, inviteMessage(n.data)))
  console.log('Sending attack alerts by DM')
}
