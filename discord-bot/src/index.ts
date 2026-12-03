// tradeGame Discord bot: slash commands that play as the linked character.
import { Client, Events, GatewayIntentBits, MessageFlags, type Interaction } from 'discord.js'
import { createApi } from './api.js'
import { byName, runButton, type Options, type Reply } from './commands.js'
import { config } from './config.js'
import { safely } from './respond.js'
import { startRelay } from './relay.js'
import { startAlerts } from './alerts.js'
import { GuildChannels } from './guilds.js'
import { ChannelWatch } from './health.js'
import { handleSetup, inviteUrl, setupCommand } from './setup.js'

const api = createApi(config.apiUrl, config.apiToken())
const client = new Client({ intents: [GatewayIntentBits.Guilds] })
const guilds = new GuildChannels(api)
const watch = new ChannelWatch(client)

function toDiscord(r: Reply) {
  return { content: r.content, embeds: r.embeds, components: r.components, ...(r.ephemeral === false ? {} : { flags: MessageFlags.Ephemeral as const }) }
}

client.on(Events.InteractionCreate, async (i: Interaction) => {
  const ctx = { discordId: i.user.id, api }
  if (i.isAutocomplete()) {
    const cmd = byName.get(i.commandName)
    const choices = cmd?.autocomplete ? await cmd.autocomplete(ctx, i.options.getFocused(true), Object.fromEntries(i.options.data.map((o) => [o.name, o.value as Options[string]]))).catch(() => []) : []
    await i.respond(choices).catch(() => {})
    return
  }
  if (i.isChatInputCommand() && i.commandName === setupCommand.data.name) {
    await i.deferReply({ flags: MessageFlags.Ephemeral })
    const text = await handleSetup(i, guilds, watch).catch((e) => {
      console.error('setup:', e)
      return 'Something went wrong saving that. Try again in a moment.'
    })
    await i.editReply({ content: text })
    return
  }
  if (i.isChatInputCommand()) {
    const cmd = byName.get(i.commandName)
    if (!cmd) return
    const opts: Options = Object.fromEntries(i.options.data.map((o) => [o.name, o.value as Options[string]]))
    await i.deferReply({ flags: MessageFlags.Ephemeral })
    const reply = await safely(() => cmd.run(ctx, opts))
    // Public results (PvP) are posted as a follow-up so everyone sees them.
    if (reply.ephemeral === false) {
      await i.deleteReply().catch(() => {})
      await i.followUp(toDiscord(reply))
    } else {
      await i.editReply({ content: reply.content ?? '', embeds: reply.embeds ?? [], components: reply.components ?? [] })
    }
    return
  }
  if (i.isButton()) {
    await i.deferUpdate()
    const reply = await safely(() => runButton(ctx, i.customId))
    // Buttons on someone else's message would edit their message; reply privately instead.
    if (i.message.interactionMetadata?.user.id === i.user.id) await i.editReply({ content: reply.content ?? '', embeds: reply.embeds ?? [], components: reply.components ?? [] })
    else await i.followUp(toDiscord({ ...reply, ephemeral: true }))
  }
})

// A server that removes the bot stops getting posts.
client.on(Events.GuildDelete, (g) => {
  watch.ok(g.id)
  if (guilds.get(g.id)) guilds.remove(g.id).catch((e) => console.error('forget server:', e.message))
})

client.once(Events.ClientReady, async (c) => {
  console.log(`tradeGame bot ready as ${c.user.tag} in ${c.guilds.cache.size} servers. Invite: ${inviteUrl(c.application.id)}`)
  await guilds.load().catch((e) => console.error('load server channels:', e.message))
  // The old single relay channel becomes that server's setting (with world chat, as before).
  if (config.relayChannelId) {
    const ch = await c.channels.fetch(config.relayChannelId).catch(() => null)
    if (ch && 'guild' in ch && !guilds.get(ch.guild.id)) {
      await guilds.set({ guild_id: ch.guild.id, guild_name: ch.guild.name, channel_id: ch.id, world_chat: true }, null).catch((e) => console.error('save relay channel:', e.message))
    }
  }
  // Each load also checks every channel still works, and tells the server if not.
  const check = () => watch.checkAll(guilds.all()).catch((e) => console.error('check server channels:', e.message))
  await check()
  setInterval(() => guilds.load().then(check).catch((e) => console.error('reload server channels:', e.message)), 5 * 60_000)
  startRelay(client, guilds, watch)
  startAlerts(client)
})

client.login(config.discordToken())
