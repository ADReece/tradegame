// DMs players who were attacked, with a Counter-attack button while their
// revenge window is open. Listens on the game's private 'discord.alerts'
// channel, which only the bot's API token is allowed to join.
import * as PusherModule from 'pusher-js'
import { ActionRowBuilder, ButtonBuilder, ButtonStyle, type Client } from 'discord.js'
import { config } from './config.js'
import { attackedEmbed } from './render.js'

/** The DM for one attack: the embed and, if revenge is still open, the buttons. */
export function attackedMessage(a: any) {
  const buttons = a.revenge_until
    ? [new ActionRowBuilder<ButtonBuilder>().addComponents(
        new ButtonBuilder().setCustomId(`attack:${a.attacker}`).setLabel('Counter-attack').setStyle(ButtonStyle.Danger),
        new ButtonBuilder().setCustomId(`preview:${a.attacker}`).setLabel('Size them up').setStyle(ButtonStyle.Secondary),
      )]
    : []
  return { embeds: [attackedEmbed(a)], components: buttons }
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
  pusher.subscribe('private-discord.alerts').bind('pvp.attacked', async (a: any) => {
    if (!a?.discord_id) return
    try {
      const user = await client.users.fetch(a.discord_id)
      await user.send(attackedMessage(a))
    } catch (e: any) {
      console.error('alert DM:', e.message) // DMs closed, or not in a shared server
    }
  })
  console.log('Sending attack alerts by DM')
}
