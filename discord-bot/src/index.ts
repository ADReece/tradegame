// tradeGame Discord bot: slash commands that play as the linked character.
import { Client, Events, GatewayIntentBits, MessageFlags, type Interaction } from 'discord.js'
import { createApi } from './api.js'
import { byName, runButton, type Options, type Reply } from './commands.js'
import { config } from './config.js'
import { safely } from './respond.js'
import { startRelay } from './relay.js'
import { startAlerts } from './alerts.js'

const api = createApi(config.apiUrl, config.apiToken())
const client = new Client({ intents: [GatewayIntentBits.Guilds] })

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

client.once(Events.ClientReady, (c) => {
  console.log(`tradeGame bot ready as ${c.user.tag}`)
  startRelay(client)
  startAlerts(client)
})

client.login(config.discordToken())
