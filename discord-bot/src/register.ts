// Registers the slash commands with Discord, globally, so they work in every
// server that adds the bot. Servers listed in DISCORD_GUILD_ID (comma-separated)
// get their old server-only copies cleared, so commands don't show twice.
//   npm run register
import { REST, Routes } from 'discord.js'
import { commands } from './commands.js'
import { config } from './config.js'
import { setupCommand } from './setup.js'

const rest = new REST().setToken(config.discordToken())
const body = [...commands.map((c) => c.data.toJSON()), setupCommand.data.toJSON()]
await rest.put(Routes.applicationCommands(config.appId()), { body })
console.log(`Registered ${body.length} commands globally.`)
for (const guild of (config.guildId ?? '').split(',').map((g) => g.trim()).filter(Boolean)) {
  await rest.put(Routes.applicationGuildCommands(config.appId(), guild), { body: [] })
  console.log(`Cleared server-only commands in guild ${guild}.`)
}
