// The channel each Discord server picked for the bot's public posts (raid and
// world boss cards, and world chat if they asked for it). Stored by the game
// API so it survives restarts; cached here and refreshed every few minutes.
import type { GameApi } from './api.js'

export interface GuildChannel {
  guild_id: string
  guild_name: string | null
  channel_id: string
  world_chat: boolean
  /** Discord user who picked the channel; told if it stops working. */
  set_by?: string | null
}

export class GuildChannels {
  private byGuild = new Map<string, GuildChannel>()

  constructor(private api: GameApi) {}

  async load(): Promise<void> {
    const r = await this.api.system<{ guilds: GuildChannel[] }>('GET', '/discord/guilds')
    this.byGuild = new Map(r.guilds.map((g) => [g.guild_id, g]))
  }

  all(): GuildChannel[] {
    return [...this.byGuild.values()]
  }

  /** Servers that also want world chat mirrored. */
  forChat(): GuildChannel[] {
    return this.all().filter((g) => g.world_chat)
  }

  get(guildId: string): GuildChannel | undefined {
    return this.byGuild.get(guildId)
  }

  async set(g: GuildChannel, setBy: string | null): Promise<void> {
    await this.api.system('PUT', `/discord/guilds/${g.guild_id}`, { channel_id: g.channel_id, guild_name: g.guild_name?.slice(0, 100) ?? null, world_chat: g.world_chat, set_by: setBy })
    this.byGuild.set(g.guild_id, { ...g, set_by: setBy })
  }

  async remove(guildId: string): Promise<void> {
    await this.api.system('DELETE', `/discord/guilds/${guildId}`)
    this.byGuild.delete(guildId)
  }
}
