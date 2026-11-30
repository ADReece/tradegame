// Registers the slash commands with Discord. Guild commands update instantly
// (set DISCORD_GUILD_ID); global ones can take up to an hour.
//   npm run register
import { REST, Routes } from 'discord.js'
import { commands } from './commands.js'
import { config } from './config.js'

const rest = new REST().setToken(config.discordToken())
const body = commands.map((c) => c.data.toJSON())
const route = config.guildId ? Routes.applicationGuildCommands(config.appId(), config.guildId) : Routes.applicationCommands(config.appId())
await rest.put(route, { body })
console.log(`Registered ${body.length} commands ${config.guildId ? `in guild ${config.guildId}` : 'globally'}.`)
