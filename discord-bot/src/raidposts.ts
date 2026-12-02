// Public raid posts: when a raid or world boss spawns, post its card with
// strike buttons to the relay channel and keep the health bar current; when
// it dies, close the card and post who got what. Fed by the game's public
// 'raids' websocket channel.
import { ActionRowBuilder, ButtonBuilder, ButtonStyle, type Client, type Message, type TextChannel } from 'discord.js'
import { raidEmbed, raidLootEmbed } from './render.js'

/** The card for a raid: embed, plus Strike and Open buttons while it is alive. */
export function raidPostMessage(raid: any, webUrl: string) {
  const buttons = [new ButtonBuilder().setCustomId(`strike:${raid.id}`).setLabel(`Strike ${raid.kind === 'world' ? 'the world boss' : raid.boss.name}`.slice(0, 80)).setStyle(ButtonStyle.Danger)]
  if (webUrl) buttons.push(new ButtonBuilder().setLabel('Open in game').setStyle(ButtonStyle.Link).setURL(`${webUrl}${raid.kind === 'world' ? '/hunt#world-boss' : '/raids'}`))
  const intro = raid.kind === 'world' ? `🌍 **A world boss has appeared: ${raid.boss.name}!**` : `⚔️ **${raid.label} has begun: ${raid.boss.name}!**`
  return {
    content: raid.status === 'active' ? `${intro} Strike it from here or in the game.` : intro,
    embeds: [raidEmbed(raid)],
    components: raid.status === 'active' ? [new ActionRowBuilder<ButtonBuilder>().addComponents(...buttons)] : [],
    allowedMentions: { parse: [] as never[] },
  }
}

/** Raid chat lines the posts replace, so the chat relay can skip them. */
export const isRaidChatLine = (text: string) => /^(🌍 A world boss has appeared|⚔ .+ has begun|🏆 .+ has been slain|💨 .+ escaped)/u.test(text)

/** Folds a 'raid.updated' ping (hp, status, raiders) into the last full raid we saw. */
export function applyUpdate(raid: any, u: { hp: number; maxHp: number; status: string; participants: number }) {
  return { ...raid, hp: u.hp, max_hp: u.maxHp, status: u.status, participants: u.participants }
}

export function startRaidPosts(client: Client, pusher: any, channelId: string, webUrl: string) {
  const posts = new Map<number, { message: Message; raid: any; timer: NodeJS.Timeout | null; dirty: boolean }>()
  const channel = async () => (await client.channels.fetch(channelId).catch(() => null)) as TextChannel | null
  const edit = (id: number) => {
    const p = posts.get(id)
    if (!p) return
    p.dirty = false
    p.message.edit(raidPostMessage(p.raid, webUrl)).catch((e) => console.error('raid post edit:', e.message))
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
  const close = (id: number, raid: any) => {
    const p = posts.get(id)
    if (!p) return null
    if (p.timer) clearTimeout(p.timer)
    p.raid = raid
    edit(id)
    posts.delete(id)
    return p.message
  }

  const raids = pusher.subscribe('raids')
  raids.bind('raid.spawned', async (e: any) => {
    const c = await channel()
    const message = await c?.send(raidPostMessage(e.raid, webUrl)).catch((err) => console.error('raid post:', err.message))
    if (message) posts.set(e.raid.id, { message, raid: e.raid, timer: null, dirty: false })
  })
  raids.bind('raid.updated', (u: any) => {
    const p = posts.get(u?.raidId)
    if (!p || u.status !== 'active') return // the slain/escaped event closes the card
    p.raid = applyUpdate(p.raid, u)
    later(u.raidId)
  })
  raids.bind('raid.slain', async (e: any) => {
    const card = close(e.raid.id, e.raid)
    const loot = { embeds: [raidLootEmbed(e.raid, e.loot ?? [])], allowedMentions: { parse: [] as never[] } }
    const sent = card ? card.reply(loot) : (await channel())?.send(loot)
    await Promise.resolve(sent).catch((err: any) => console.error('raid loot post:', err.message))
  })
  raids.bind('raid.escaped', async (e: any) => {
    const card = close(e.raid.id, e.raid)
    const text = { content: `💨 **${e.raid.label}: ${e.raid.boss.name}** escaped before it could be killed.`, allowedMentions: { parse: [] as never[] } }
    await Promise.resolve(card ? card.reply(text) : (await channel())?.send(text)).catch((err: any) => console.error('raid escape post:', err.message))
  })
  console.log(`Posting raids to channel ${channelId}`)
}
