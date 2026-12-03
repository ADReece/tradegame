// Public raid posts: when a raid or world boss spawns, post its card with
// strike buttons in every server's chosen channel and keep the health bar
// current; when it dies, close the cards and post who got what. Fed by the
// game's public 'raids' websocket channel.
import { ActionRowBuilder, ButtonBuilder, ButtonStyle, type Message } from 'discord.js'
import { raidEmbed, raidLootEmbed } from './render.js'

/** The card for a raid: embed, plus Strike and Open buttons while it is alive. */
export function raidPostMessage(raid: any, webUrl: string) {
  const buttons = [new ButtonBuilder().setCustomId(`strike:${raid.id}`).setLabel(raid.kind === 'world' ? 'Strike the world boss' : 'Strike the raid').setStyle(ButtonStyle.Danger)]
  if (webUrl) buttons.push(new ButtonBuilder().setLabel('Open in game').setStyle(ButtonStyle.Link).setURL(`${webUrl}${raid.kind === 'world' ? '/hunt#world-boss' : '/raids'}`))
  const intro = raid.kind === 'world' ? `🌍 **A world boss has appeared: ${raid.boss.name}!**`
    : `⚔️ **${raid.title ?? raid.label} has begun!** ${raid.stage_count ?? 1} bosses to bring down, one after another.`
  return {
    content: raid.status === 'active' ? `${intro} Strike it from here or in the game.` : intro,
    embeds: [raidEmbed(raid)],
    components: raid.status === 'active' ? [new ActionRowBuilder<ButtonBuilder>().addComponents(...buttons)] : [],
    allowedMentions: { parse: [] as never[] },
  }
}

/** Raid chat lines the posts replace, so the chat relay can skip them. */
export const isRaidChatLine = (text: string) => /^(🌍 A world boss has appeared|⚔ .+ has begun|🏆 .+ (has been slain|is cleared)|💨 .+ escaped)/u.test(text)

/** Folds a 'raid.updated' ping (hp, status, raiders, and which boss is up) into the last full raid we saw. */
export function applyUpdate(raid: any, u: { hp: number; maxHp: number; status: string; participants: number; stage?: number; stageCount?: number; boss?: { name: string; level: number } | null }) {
  const next = { ...raid, hp: u.hp, max_hp: u.maxHp, status: u.status, participants: u.participants }
  if (u.stage) Object.assign(next, { stage: u.stage, stage_count: u.stageCount ?? raid.stage_count })
  if (u.boss) next.boss = { ...raid.boss, ...u.boss }
  return next
}

export function startRaidPosts(pusher: any, post: (message: any) => Promise<Message[]>, webUrl: string) {
  // One card per server for each live raid; all of them are edited together.
  const posts = new Map<number, { messages: Message[]; raid: any; timer: NodeJS.Timeout | null; dirty: boolean }>()
  const edit = (id: number) => {
    const p = posts.get(id)
    if (!p) return
    p.dirty = false
    const message = raidPostMessage(p.raid, webUrl)
    for (const m of p.messages) m.edit(message).catch((e) => console.error('raid post edit:', e.message))
  }
  // Health edits are batched: at most one every 15 seconds per raid.
  const later = (id: number) => {
    const p = posts.get(id)
    if (!p) return
    p.dirty = true
    if (p.timer) return
    p.timer = setTimeout(() => {
      p.timer = null
      if (p.dirty) edit(id)
    }, 15_000)
  }
  /** Closes the cards and answers each one; servers without a card get a fresh post. */
  const close = async (id: number, raid: any, follow: any) => {
    const p = posts.get(id)
    if (p?.timer) clearTimeout(p.timer)
    if (p) {
      p.raid = raid
      edit(id)
      posts.delete(id)
    }
    await Promise.all((p?.messages ?? []).map((m) => m.reply(follow).catch((e) => console.error('raid reply:', e.message))))
    if (!p) await post(follow)
  }

  const raids = pusher.subscribe('raids')
  raids.bind('raid.spawned', async (e: any) => {
    const messages = await post(raidPostMessage(e.raid, webUrl))
    if (messages.length) posts.set(e.raid.id, { messages, raid: e.raid, timer: null, dirty: false })
  })
  raids.bind('raid.updated', (u: any) => {
    const p = posts.get(u?.raidId)
    if (!p || u.status !== 'active') return // the slain/escaped event closes the card
    p.raid = applyUpdate(p.raid, u)
    later(u.raidId)
  })
  raids.bind('raid.slain', (e: any) =>
    close(e.raid.id, e.raid, { embeds: [raidLootEmbed(e.raid, e.loot ?? [])], allowedMentions: { parse: [] as never[] } }))
  raids.bind('raid.escaped', (e: any) =>
    close(e.raid.id, e.raid, { content: (e.raid.stage_count ?? 1) > 1
      ? `💨 **${e.raid.title ?? e.raid.label}**: ${e.raid.boss.name} escaped. The raiders brought down ${e.raid.stage - 1} of ${e.raid.stage_count} bosses.`
      : `💨 **${e.raid.label}: ${e.raid.boss.name}** escaped before it could be killed.`, allowedMentions: { parse: [] as never[] } }))
}
