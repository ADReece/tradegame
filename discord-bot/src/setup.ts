// /setup: a server's managers pick the channel the bot posts raid and world
// boss cards to (and, if they like, world chat). Hidden from members without
// Manage Server, and checked again here in case a server overrides that.
import { ChannelType, InteractionContextType, PermissionFlagsBits, SlashCommandBuilder, type ChatInputCommandInteraction, type GuildTextBasedChannel } from 'discord.js'
import type { GuildChannels } from './guilds.js'
import { checkChannel, describeProblem, type ChannelWatch } from './health.js'

export const setupCommand = {
  data: new SlashCommandBuilder()
    .setName('setup')
    .setDescription('Choose where tradeGame posts raids and world bosses in this server')
    .setDefaultMemberPermissions(PermissionFlagsBits.ManageGuild)
    .setContexts(InteractionContextType.Guild)
    .addSubcommand((s) =>
      s.setName('channel').setDescription('Post raids and world bosses in a channel')
        .addChannelOption((o) => o.setName('channel').setDescription('Where to post').addChannelTypes(ChannelType.GuildText, ChannelType.GuildAnnouncement).setRequired(true))
        .addBooleanOption((o) => o.setName('world_chat').setDescription('Also mirror the game\'s world chat there (default: no)')))
    .addSubcommand((s) => s.setName('off').setDescription('Stop posting in this server'))
    .addSubcommand((s) => s.setName('show').setDescription('Show where the bot posts in this server')),
}

/** The permissions the bot needs in a channel to post cards with buttons. */
export const NEEDED = [
  ['ViewChannel', 'View Channel'],
  ['SendMessages', 'Send Messages'],
  ['EmbedLinks', 'Embed Links'],
  ['ReadMessageHistory', 'Read Message History'],
] as const

export function missingPermissions(has: (flag: (typeof NEEDED)[number][0]) => boolean): string[] {
  return NEEDED.filter(([flag]) => !has(flag)).map(([, label]) => label)
}

/** Invite link with exactly the permissions the bot needs. */
export function inviteUrl(appId: string): string {
  const perms = PermissionFlagsBits.ViewChannel | PermissionFlagsBits.SendMessages | PermissionFlagsBits.EmbedLinks | PermissionFlagsBits.ReadMessageHistory
  return `https://discord.com/oauth2/authorize?client_id=${appId}&scope=bot+applications.commands&permissions=${perms}`
}

export async function handleSetup(i: ChatInputCommandInteraction, store: GuildChannels, watch?: ChannelWatch): Promise<string> {
  if (!i.inCachedGuild()) return 'Run this in a server, not in DMs.'
  if (!i.memberPermissions.has(PermissionFlagsBits.ManageGuild)) return 'Only people who can manage this server can choose where the bot posts.'
  const sub = i.options.getSubcommand()
  const current = store.get(i.guildId)
  if (sub === 'show') {
    if (!current) return 'The bot does not post in this server yet. Use `/setup channel` to pick a channel.'
    const problem = await checkChannel(i.client, current).catch(() => null)
    if (problem) {
      void watch?.report(current, problem)
      return `⚠️ ${describeProblem(current, problem)}`
    }
    watch?.ok(i.guildId)
    return `The bot posts raids and world bosses in <#${current.channel_id}>${current.world_chat ? ', with world chat' : ''}.`
  }
  if (sub === 'off') {
    if (!current) return 'The bot was not posting in this server.'
    await store.remove(i.guildId)
    watch?.ok(i.guildId)
    return `Done: the bot no longer posts in <#${current.channel_id}>.`
  }
  const channel = i.options.getChannel('channel', true) as GuildTextBasedChannel
  const me = i.guild.members.me ?? (await i.guild.members.fetchMe())
  const perms = channel.permissionsFor(me)
  const missing = missingPermissions((f) => perms.has(f))
  if (missing.length) return `I can't post in <#${channel.id}> yet. Give the bot **${missing.join(', ')}** there (channel settings → Permissions), then run this again.`
  const worldChat = i.options.getBoolean('world_chat') ?? false
  await store.set({ guild_id: i.guildId, guild_name: i.guild.name, channel_id: channel.id, world_chat: worldChat }, i.user.id)
  watch?.ok(i.guildId)
  await channel.send({ content: `⚔️ tradeGame will post raids and world bosses here${worldChat ? ', and mirror world chat' : ''}. Strike them straight from the posts.`, allowedMentions: { parse: [] } }).catch(() => {})
  return `Done: raids and world bosses will be posted in <#${channel.id}>${worldChat ? ', with world chat' : ''}.`
}
