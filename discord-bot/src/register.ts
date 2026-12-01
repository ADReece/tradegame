// Registers the slash commands with Discord. Guild commands update instantly
// (set DISCORD_GUILD_ID, comma-separated for several servers); global ones
// can take up to an hour.
//   npm run register
import { REST, Routes } from 'discord.js'
import { commands } from './commands.js'
import { config } from './config.js'

const rest = new REST().setToken(config.discordToken())
const body = commands.map((c) => c.data.toJSON())
const guilds = (config.guildId ?? '').split(',').map((g) => g.trim()).filter(Boolean)
if (!guilds.length) {
  await rest.put(Routes.applicationCommands(config.appId()), { body })
  console.log(`Registered ${body.length} commands globally.`)
}
for (const guild of guilds) {
  await rest.put(Routes.applicationGuildCommands(config.appId(), guild), { body })
  console.log(`Registered ${body.length} commands in guild ${guild}.`)
}
