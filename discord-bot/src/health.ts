// Notices when a server's chosen channel stops working (deleted, or the bot
// lost its permissions there) and tells whoever set it up, so posts don't
// silently stop. Checked after each reload of the settings and whenever a
// post fails.
import type { Client, GuildTextBasedChannel } from 'discord.js'
import type { GuildChannel } from './guilds.js'
import { missingPermissions } from './setup.js'

export type ChannelProblem = { kind: 'deleted' } | { kind: 'permissions'; missing: string[] }

const UNKNOWN_CHANNEL = 10003
const MISSING_ACCESS = 50001
const MISSING_PERMISSIONS = 50013

/** What a failed fetch or send says about the channel, if anything. */
export function problemFromError(e: any): ChannelProblem | null {
  if (e?.code === UNKNOWN_CHANNEL) return { kind: 'deleted' }
  if (e?.code === MISSING_ACCESS) return { kind: 'permissions', missing: ['View Channel'] }
  if (e?.code === MISSING_PERMISSIONS) return { kind: 'permissions', missing: [] }
  return null
}

/** Looks the channel up and checks the bot can still post there. Null when all is well; throws if Discord couldn't say. */
export async function checkChannel(client: Client, g: GuildChannel): Promise<ChannelProblem | null> {
  let channel: GuildTextBasedChannel | null
  try {
    channel = (await client.channels.fetch(g.channel_id)) as GuildTextBasedChannel | null
  } catch (e) {
    const p = problemFromError(e)
    if (p) return p
    throw e
  }
  if (!channel) return { kind: 'deleted' }
  const me = client.user && 'permissionsFor' in channel ? channel.permissionsFor(client.user) : null
  if (!me) return null
  const missing = missingPermissions((f) => me.has(f))
  return missing.length ? { kind: 'permissions', missing } : null
}

/** The line shown in /setup show and in the DM. */
export function describeProblem(g: GuildChannel, p: ChannelProblem): string {
  if (p.kind === 'deleted') return 'The channel the bot posted raids and world bosses in has been deleted, so nothing is being posted. Use `/setup channel` to pick a new one.'
  const what = p.missing.length ? `is missing **${p.missing.join(', ')}**` : 'no longer has permission to post'
  return `The bot ${what} in <#${g.channel_id}>, so raids and world bosses aren't being posted there. Fix the channel's permissions, or use \`/setup channel\` to pick another.`
}

const DAY = 24 * 60 * 60_000

export class ChannelWatch {
  private problems = new Map<string, ChannelProblem>()
  private told = new Map<string, number>()

  constructor(
    private client: Client,
    private notify: (userId: string, text: string) => Promise<void> = async (userId, text) => {
      const user = await client.users.fetch(userId)
      await user.send({ content: text, allowedMentions: { parse: [] } })
    },
    private now: () => number = Date.now,
  ) {}

  problem(guildId: string): ChannelProblem | undefined {
    return this.problems.get(guildId)
  }

  ok(guildId: string): void {
    this.problems.delete(guildId)
    this.told.delete(guildId)
  }

  /** Records a problem and tells the person who set the channel (or the server owner), at most once a day per server. */
  async report(g: GuildChannel, p: ChannelProblem): Promise<void> {
    this.problems.set(g.guild_id, p)
    const where = g.guild_name ?? g.guild_id
    console.error(`channel ${g.channel_id} in ${where}: ${p.kind === 'deleted' ? 'deleted' : `missing ${p.missing.join(', ') || 'permissions'}`}`)
    const last = this.told.get(g.guild_id)
    if (last !== undefined && this.now() - last < DAY) return
    this.told.set(g.guild_id, this.now())
    const to = g.set_by ?? (await this.client.guilds.cache.get(g.guild_id)?.fetchOwner().then((m) => m.id).catch(() => null)) ?? null
    if (!to) return
    await this.notify(to, `Heads up from tradeGame about **${where}**: ${describeProblem(g, p)}`).catch((e) => console.error(`tell ${where} about its channel:`, e.message))
  }

  /** Checks every server's channel; run after the settings load. */
  async checkAll(targets: GuildChannel[]): Promise<void> {
    for (const g of targets) {
      const p = await checkChannel(this.client, g).catch(() => undefined) // a Discord hiccup: try again next time
      if (p) await this.report(g, p)
      else if (p === null) this.ok(g.guild_id)
    }
  }
}
