import { GameError } from './api.js'
// Slash commands, autocomplete and buttons. Every handler is a plain function
// of (context, options) so it can be tested without a Discord connection.
import { ActionRowBuilder, ButtonBuilder, ButtonStyle, EmbedBuilder, SlashCommandBuilder } from 'discord.js'
import type { GameApi } from './api.js'
import { alchemyEmbed, characterEmbed, crateEmbed, expeditionEmbed, lengthLabel, petsEmbed, rewardsLine, encounterEmbed, esc, exchangeEmbed, fightEmbed, fightsEmbed, huntEmbed, itemLine, n, partyEmbed, previewEmbed, profileEmbed, raidEmbed, tradeEmbed } from './render.js'

export interface Reply {
  content?: string
  embeds?: EmbedBuilder[]
  components?: ActionRowBuilder<ButtonBuilder>[]
  /** Only the person who ran the command sees it. */
  ephemeral?: boolean
}

export interface Ctx {
  discordId: string
  api: GameApi
}

export type Options = Record<string, string | number | boolean | undefined>
type Handler = (ctx: Ctx, o: Options) => Promise<Reply>
type Autocomplete = (ctx: Ctx, focused: { name: string; value: string }, o: Options) => Promise<{ name: string; value: string }[]>

interface Command {
  data: { name: string; toJSON(): unknown }
  run: Handler
  autocomplete?: Autocomplete
}

const row = (...buttons: ButtonBuilder[]) => new ActionRowBuilder<ButtonBuilder>().addComponents(...buttons)
const button = (id: string, label: string, style = ButtonStyle.Primary) => new ButtonBuilder().setCustomId(id).setLabel(label).setStyle(style)
const ok = (content: string, embeds: EmbedBuilder[] = []): Reply => ({ content, embeds, ephemeral: true })
const choice = (name: string, value: string) => ({ name: name.slice(0, 100), value: value.slice(0, 100) })
const SLOTS = ['weapon', 'shield', 'armour', 'pet', 'trinket', 'trinket2'] as const

async function inventory(ctx: Ctx) {
  return (await ctx.api.call<{ items: { quantity: number; bound: number; tradeable: number; item: any }[] }>(ctx.discordId, 'GET', '/inventory')).items
}

const filterItems = <T extends { item: any }>(items: T[], typed: string, pred: (i: any) => boolean): T[] =>
  items.filter(({ item }) => pred(item) && item.name.toLowerCase().includes(typed.toLowerCase())).slice(0, 25)

// ---------------------------------------------------------------------------

/** Fight / Call for help / Flee for the encounter you are in. */
function encounterButtons(e: any) {
  const together = (e.fighters?.length ?? 1) > 1
  const wounded = e.hp !== undefined && e.hp < e.max_hp
  return row(
    button('hunt:fight', `${wounded ? 'Fight on' : 'Fight'} (${e.energy.win === e.energy.loss ? e.energy.win : `${e.energy.win}–${e.energy.loss}`} energy)`, e.odds.win < 35 ? ButtonStyle.Danger : ButtonStyle.Primary).setDisabled(!e.can_fight),
    ...(e.can_call_help ? [button('hunt:help', 'Call for help', ButtonStyle.Secondary)] : []),
    button('hunt:flee', `${together ? 'Leave' : 'Flee'} (${e.energy.flee} energy)`, ButtonStyle.Secondary),
  )
}

/** Search the wilds: shows what you found (or the fight you are in) and your odds. */
const hunt: Handler = async (ctx) => {
  const r = await ctx.api.call(ctx.discordId, 'POST', '/hunt/search')
  return { embeds: [encounterEmbed(r)], components: [encounterButtons(r.encounter)], ephemeral: true }
}

const huntFight = async (ctx: Ctx): Promise<Reply> => {
  const r = await ctx.api.call(ctx.discordId, 'POST', '/hunt/fight')
  // A wounded enemy waits for you: offer to fight on or call for help.
  return { embeds: [huntEmbed(r)], components: [r.encounter ? encounterButtons(r.encounter) : row(button('hunt', 'Search again'), button('fights', 'Fights to join', ButtonStyle.Secondary))], ephemeral: true }
}

const huntFlee = async (ctx: Ctx): Promise<Reply> => {
  const r = await ctx.api.call(ctx.discordId, 'POST', '/hunt/flee')
  return { content: `You slip away from the ${esc(r.fled.name)}. ⚡ ${r.character.energy}/${r.character.max_energy}`, embeds: [], components: [row(button('hunt', 'Search again'))], ephemeral: true }
}

const huntHelp = async (ctx: Ctx): Promise<Reply> => {
  const r = await ctx.api.call(ctx.discordId, 'POST', '/hunt/help')
  return { content: '📯 Your call for help rings out in world chat. Anyone can join now.', embeds: [encounterEmbed(r)], components: [encounterButtons(r.encounter)], ephemeral: true }
}

/** Fights you can join, each with a Join button. */
const fights = async (ctx: Ctx): Promise<Reply> => {
  const list = (await ctx.api.call(ctx.discordId, 'GET', '/encounters')).encounters
  const top = list.slice(0, 5)
  return {
    embeds: [fightsEmbed(list)],
    components: top.length ? [row(...top.map((e: any) => button(`join:${e.id}`, `Join: ${e.enemy.name}`.slice(0, 80), ButtonStyle.Danger)))] : [],
    ephemeral: true,
  }
}

const joinFight = async (ctx: Ctx, id: number): Promise<Reply> => {
  const r = await ctx.api.call(ctx.discordId, 'POST', `/encounters/${id}/join`)
  return { embeds: [encounterEmbed(r)], components: [encounterButtons(r.encounter)], ephemeral: true }
}

/** Your party with Accept/Decline for invites waiting for you. */
const partyReply = (v: any, content?: string): Reply => ({
  content,
  embeds: [partyEmbed(v)],
  components: v.invites.slice(0, 2).map((i: any) => row(button(`party:accept:${i.id}`, `Join ${i.from}'s party`.slice(0, 80)), button(`party:decline:${i.id}`, 'Decline', ButtonStyle.Secondary))),
  ephemeral: true,
})

const strike = async (ctx: Ctx, raidId: number): Promise<Reply> => {
  const r = await ctx.api.call(ctx.discordId, 'POST', `/raids/${raidId}/strike`)
  const done = r.raid.status !== 'active'
  return {
    embeds: [fightEmbed({ outcome: done ? 'win' : 'draw', log: r.log }, `${n(r.damage)} damage to ${r.raid.boss.name}`), raidEmbed(r.raid)],
    components: done ? [] : [row(button(`strike:${raidId}`, 'Strike again', ButtonStyle.Danger))],
    ephemeral: true,
  }
}

const exchange = async (ctx: Ctx): Promise<Reply> => {
  const b = await ctx.api.call(ctx.discordId, 'GET', '/exchange')
  const mine = b.my_orders.slice(0, 5)
  return {
    embeds: [exchangeEmbed(b)],
    components: mine.map((o: any) => row(button(`order:cancel:${o.id}`, `Cancel ${o.side} ${o.remaining} @ ${o.price}`.slice(0, 80), ButtonStyle.Secondary))),
    ephemeral: true,
  }
}

/** The attack preview, with a button to attack. */
const sizeUp = async (ctx: Ctx, name: string): Promise<Reply> => {
  const p = await ctx.api.call(ctx.discordId, 'GET', `/players/${encodeURIComponent(name)}/preview`)
  return {
    embeds: [previewEmbed(p)],
    components: p.can_attack ? [row(button(`attack:${name}`, `Attack ${name}`.slice(0, 80), ButtonStyle.Danger))] : [],
    ephemeral: true,
  }
}

export const commands: Command[] = [
  {
    data: new SlashCommandBuilder().setName('link').setDescription('Link your Discord account to a tradeGame character'),
    run: async (ctx) => {
      try {
        const me = await ctx.api.call(ctx.discordId, 'GET', '/character')
        return ok(`You are playing as **${esc(me.character.name)}**. Try /hunt or /profile.`)
      } catch (e: any) {
        if (e.linkUrl) return { content: 'Log in with Discord on the website once to link (or create) your character:', components: [row(new ButtonBuilder().setLabel('Link my account').setStyle(ButtonStyle.Link).setURL(e.linkUrl))], ephemeral: true }
        throw e
      }
    },
  },
  {
    data: new SlashCommandBuilder().setName('profile').setDescription('Your character: health, energy, stats and gear'),
    run: async (ctx) => ({ embeds: [characterEmbed((await ctx.api.call(ctx.discordId, 'GET', '/character')).character)], ephemeral: true }),
  },
  {
    data: new SlashCommandBuilder().setName('hunt').setDescription('Search the wilds: see what you find and your odds, then fight or flee'),
    run: hunt,
  },
  {
    data: new SlashCommandBuilder().setName('fights').setDescription("Fights you can join: your party's, and anyone who called for help"),
    run: async (ctx) => fights(ctx),
  },
  {
    data: new SlashCommandBuilder().setName('party').setDescription('Your party: members share the experience and silver from each other\'s hunts')
      .addStringOption((o) => o.setName('action').setDescription('What to do (default: show your party)').addChoices({ name: 'Show', value: 'show' }, { name: 'Invite a player', value: 'invite' }, { name: 'Leave', value: 'leave' }, { name: 'Remove a player (leader)', value: 'kick' }))
      .addStringOption((o) => o.setName('player').setDescription('Who to invite or remove').setAutocomplete(true)),
    autocomplete: async (ctx, f) => {
      const r = await ctx.api.call(ctx.discordId, 'GET', '/players')
      return r.players.filter((p: any) => !p.is_bot && !p.is_me && p.name.toLowerCase().includes(f.value.toLowerCase())).slice(0, 25).map((p: any) => choice(`${p.name} · Lv ${p.level}`, p.name))
    },
    run: async (ctx, o) => {
      const action = String(o.action ?? 'show')
      if ((action === 'invite' || action === 'kick') && !o.player) return ok('Pick a player too.')
      if (action === 'invite') return partyReply(await ctx.api.call(ctx.discordId, 'POST', '/party/invite', { name: o.player }), `Invite sent to **${esc(String(o.player))}**.`)
      if (action === 'kick') return partyReply(await ctx.api.call(ctx.discordId, 'POST', '/party/kick', { name: o.player }), `**${esc(String(o.player))}** was removed.`)
      if (action === 'leave') return partyReply(await ctx.api.call(ctx.discordId, 'POST', '/party/leave'), 'You left the party.')
      return partyReply(await ctx.api.call(ctx.discordId, 'GET', '/party'))
    },
  },
  {
    data: new SlashCommandBuilder().setName('daily').setDescription('Claim your daily gold and silver'),
    run: async (ctx) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', '/character/daily')
      return ok(`Daily reward: 🟡 **${r.reward.gold}** gold and 🪙 **${n(r.reward.silver)}** silver.`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('inventory').setDescription('What is in your bags')
      .addStringOption((o) => o.setName('filter').setDescription('Show only…').addChoices({ name: 'Gear', value: 'gear' }, { name: 'Potions', value: 'potions' }, { name: 'Crates and keys', value: 'crates' })),
    run: async (ctx, o) => {
      const items = (await inventory(ctx)).filter(({ item }) =>
        !o.filter || (o.filter === 'gear' && item.use_action === 'Wear') || (o.filter === 'potions' && item.use_action === 'Consume') || (o.filter === 'crates' && [7, 8].includes(item.slot)))
      if (!items.length) return ok('Nothing here. Go /hunt.')
      const lines = items.slice(0, 30).map(({ item, quantity, bound }) => itemLine(item, quantity, bound ? ` · 🔒 ${bound === quantity ? 'bound' : bound + ' bound'}` : ''))
      return { embeds: [new EmbedBuilder().setTitle('Inventory').setColor(0xff9f1c).setDescription(lines.join('\n').slice(0, 4000)).setFooter({ text: items.length > 30 ? `${items.length - 30} more not shown` : 'Use /use to equip or drink, /open for crates' })], ephemeral: true }
    },
  },
  {
    data: new SlashCommandBuilder().setName('use').setDescription('Equip gear or drink a potion')
      .addStringOption((o) => o.setName('item').setDescription('Item from your bags').setRequired(true).setAutocomplete(true)),
    autocomplete: async (ctx, f) => filterItems(await inventory(ctx), f.value, (i) => ['Wear', 'Consume'].includes(i.use_action)).map(({ item }) => choice(`${item.name} (${item.slot_name})`, String(item.id))),
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', `/inventory/${Number(o.item)}/use`)
      return ok(r.log.map((e: any) => e.message).join('\n') + `\n❤️ ${n(r.character.hp)}/${n(r.character.max_hp)} · ⚡ ${r.character.energy}/${r.character.max_energy}`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('unequip').setDescription('Take off a piece of gear')
      .addStringOption((o) => o.setName('slot').setDescription('Gear slot').setRequired(true).addChoices(...SLOTS.map((s) => ({ name: s, value: s })))),
    run: async (ctx, o) => {
      await ctx.api.call(ctx.discordId, 'POST', '/gear/unequip', { slot: o.slot })
      return ok(`Unequipped your ${o.slot}. It is back in your bags.`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('salvage').setDescription('Break gear, pets or trinkets into dust')
      .addStringOption((o) => o.setName('item').setDescription('Item to salvage').setRequired(true).setAutocomplete(true))
      .addIntegerOption((o) => o.setName('quantity').setDescription('How many (default 1)').setMinValue(1)),
    autocomplete: async (ctx, f) => filterItems(await inventory(ctx), f.value, (i) => [1, 2, 3, 4, 6].includes(i.slot)).map(({ item, quantity }) => choice(`${item.name} ×${quantity}`, String(item.id))),
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', `/inventory/${Number(o.item)}/salvage`, { quantity: o.quantity ?? 1 })
      return ok(`Salvaged into ✦ **${r.dust}** dust (you have ${n(r.character.dust)}).`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('train').setDescription('Train a stat with the Sensei for silver (every fifth level costs gold)')
      .addStringOption((o) => o.setName('stat').setDescription('Stat').setRequired(true).addChoices({ name: 'Attack', value: 'atk' }, { name: 'Defence', value: 'def' }, { name: 'Max HP', value: 'max_hp' }, { name: 'Max Energy', value: 'max_energy' })),
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', '/training', { stat: o.stat })
      const next = r.options.find((x: any) => x.stat === o.stat)
      const price = (cost: number, currency: string) => currency === 'gold' ? `🟡 ${n(cost)} gold` : `🪙 ${n(cost)}`
      return ok(`Trained to **${n(r.trained.value)}** for ${price(r.trained.cost, r.trained.currency)}.` + (next.maxed ? ' That stat is at its cap for your level.' : ` Next: ${price(next.cost, next.currency)}.`))
    },
  },
  {
    data: new SlashCommandBuilder().setName('upgrade').setDescription('Upgrade worn gear at the workshop (costs gold, more for higher levels and rarer items)')
      .addStringOption((o) => o.setName('slot').setDescription('Which piece of worn gear').setRequired(true).addChoices(...SLOTS.map((s) => ({ name: s === 'trinket2' ? 'trinket 2' : s, value: s })))),
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', '/workshop/upgrade', { slot: o.slot })
      const u = r.upgrade
      const line = { great: `💥 A dramatic success! **${esc(u.item.name)}** leaps to **+${u.to}**.`, success: `🔨 Success: **${esc(u.item.name)}** is now **+${u.to}**.`, fail: `The hammer slips. **${esc(u.item.name)}** stays +${u.to}.`, broke: `💔 It cracks! **${esc(u.item.name)}** drops to +${u.to}.` }[u.outcome as 'great' | 'success' | 'fail' | 'broke']
      const next = r.workshop.items.find((i: any) => i.where === 'worn' && i.slot === o.slot)
      const more = next && !next.maxed ? `\nNext: +${next.next.plus} for ${next.cost} gold · ${next.odds.great + next.odds.success}% to succeed${next.odds.fail_drops ? ', a failure drops a level' : ''}.` : ''
      return {
        content: `${line} (${u.gold} gold, 🟡 ${n(r.character.gold)} left)${more}`,
        components: next && !next.maxed ? [row(button(`upgrade:${o.slot}`, `Again (${next.cost} gold)`))] : [],
        ephemeral: true,
      }
    },
  },
  {
    data: new SlashCommandBuilder().setName('shop').setDescription('What the shop and merchant sell'),
    run: async (ctx) => {
      const s = await ctx.api.call(ctx.discordId, 'GET', '/shop')
      const gold = s.gold.map((g: any) => `${itemLine(g.item, g.quantity)} · 🟡 **${n(g.price)}**${g.saving_pct ? ` (save ${g.saving_pct}%)` : ''}`)
      const silver = s.merchant.map((m: any) => `${itemLine(m.item)} · 🪙 **${n(m.price)}** each` + (m.daily_limited && m.price > m.base_price ? ` (×${m.price / m.base_price} today)` : ''))
      const d = s.merchant_daily
      if (d) silver.push(`-# Health potions bought today: ${d.bought_today}. ` + d.tiers.filter((t: any) => t.multiplier > 1).map((t: any) => `×${t.multiplier} ${t.to ? `for ${t.from}–${t.to}` : `from ${t.from}`}`).join(', ') + '. Resets at midnight UTC.')
      return { embeds: [new EmbedBuilder().setTitle('Shop').setColor(0xf4c542).addFields({ name: 'Gold shop', value: gold.join('\n').slice(0, 1024) }, { name: 'Merchant (silver)', value: silver.join('\n').slice(0, 1024) }).setFooter({ text: 'Buy with /buy' })], ephemeral: true }
    },
  },
  {
    data: new SlashCommandBuilder().setName('buy').setDescription('Buy from the gold shop or the merchant')
      .addStringOption((o) => o.setName('item').setDescription('What to buy').setRequired(true).setAutocomplete(true))
      .addIntegerOption((o) => o.setName('quantity').setDescription('Merchant items only (default 1)').setMinValue(1).setMaxValue(50)),
    autocomplete: async (ctx, f) => {
      const s = await ctx.api.call(ctx.discordId, 'GET', '/shop')
      const all = [
        ...s.gold.map((g: any) => choice(`${g.item.name} ×${g.quantity} · ${g.price} gold`, `gold:${g.item.key}:${g.quantity}`)),
        ...s.merchant.map((m: any) => choice(`${m.item.name} · ${m.price} silver each`, `silver:${m.item.key}`)),
      ]
      return all.filter((c) => c.name.toLowerCase().includes(f.value.toLowerCase())).slice(0, 25)
    },
    run: async (ctx, o) => {
      const [currency, key, bundle] = String(o.item).split(':')
      const r = currency === 'gold'
        ? await ctx.api.call(ctx.discordId, 'POST', '/shop/gold', { key, quantity: Number(bundle) })
        : await ctx.api.call(ctx.discordId, 'POST', '/shop/silver', { key, quantity: o.quantity ?? 1 })
      return ok(`Bought **${esc(r.bought.item.name)}** ×${r.bought.quantity}${r.bought.silver_spent ? ` for 🪙 ${n(r.bought.silver_spent)}` : ''}. You have 🟡 ${n(r.character.gold)} gold and 🪙 ${n(r.character.silver)} silver.`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('open').setDescription('Open crates with Cache Keys (one key each)')
      .addStringOption((o) => o.setName('crate').setDescription('Crate').setRequired(true).setAutocomplete(true))
      .addIntegerOption((o) => o.setName('quantity').setDescription('How many to open (default 1, up to 50)').setMinValue(1).setMaxValue(50)),
    autocomplete: async (ctx, f) => filterItems(await inventory(ctx), f.value, (i) => i.slot === 7).map(({ item, quantity }) => choice(`${item.name} ×${quantity}`, String(item.id))),
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', `/crates/${Number(o.crate)}/open`, { quantity: o.quantity ?? 1 })
      return { embeds: [crateEmbed(r)], ephemeral: true }
    },
  },
  {
    data: new SlashCommandBuilder().setName('ranks').setDescription('The Blood Ranks: top players by rating'),
    run: async (ctx) => {
      const r = await ctx.api.call(ctx.discordId, 'GET', '/players')
      const lines = r.players.slice(0, 15).map((p: any, i: number) => `${i + 1}. ${p.is_me ? '**' : ''}${esc(p.name)}${p.is_me ? '**' : ''} · Lv ${p.level} · ${p.rating}${p.is_bot ? ' 🤖' : ''}${p.shielded ? ' 🛡️' : ''}${p.can_attack ? ' ⚔️' : ''}`)
      return { embeds: [new EmbedBuilder().setTitle('Blood Ranks').setColor(0xff4d5e).setDescription(lines.join('\n')).setFooter({ text: '⚔️ = you can attack them now: /attack' })], ephemeral: true }
    },
  },
  {
    data: new SlashCommandBuilder().setName('inspect').setDescription("See a player's profile: stats, gear and PvP record")
      .addStringOption((o) => o.setName('player').setDescription('Player name').setRequired(true).setAutocomplete(true)),
    autocomplete: async (ctx, f) => {
      const r = await ctx.api.call(ctx.discordId, 'GET', '/players')
      return r.players.filter((p: any) => p.name.toLowerCase().includes(f.value.toLowerCase())).slice(0, 25).map((p: any) => choice(`${p.name} · Lv ${p.level} · ${p.rating}`, p.name))
    },
    run: async (ctx, o) => {
      const p = (await ctx.api.call(ctx.discordId, 'GET', `/players/${encodeURIComponent(String(o.player))}`)).player
      return { embeds: [profileEmbed(p)], ephemeral: true }
    },
  },
  {
    data: new SlashCommandBuilder().setName('attack').setDescription('Size up another player, then attack (30 energy)')
      .addStringOption((o) => o.setName('player').setDescription('Player within 5 levels of you').setRequired(true).setAutocomplete(true)),
    autocomplete: async (ctx, f) => {
      const r = await ctx.api.call(ctx.discordId, 'GET', '/players')
      return r.players.filter((p: any) => p.can_attack && p.name.toLowerCase().includes(f.value.toLowerCase())).slice(0, 25).map((p: any) => choice(`${p.name} · Lv ${p.level} · ${p.rating}`, p.name))
    },
    // Shows the comparison first; the Attack button does the real attack.
    run: async (ctx, o) => sizeUp(ctx, String(o.player)),
  },
  {
    data: new SlashCommandBuilder().setName('raid').setDescription('Raid bosses: the world boss and live events'),
    run: async (ctx) => {
      const r = await ctx.api.call(ctx.discordId, 'GET', '/raids')
      const raids = [...r.events, ...(r.world ? [r.world] : [])]
      const next = r.next ? `Next: **${r.next.label}** <t:${Math.floor(Date.parse(r.next.starts_at) / 1000)}:R>` : ''
      if (!raids.length) return ok(`No boss is around right now. ${next}`)
      return {
        content: next,
        embeds: raids.map(raidEmbed),
        components: [row(...raids.slice(0, 5).map((x: any) => button(`strike:${x.id}`, `Strike ${x.kind === 'world' ? 'world boss' : x.label.toLowerCase()}`, ButtonStyle.Danger)))],
        ephemeral: true,
      }
    },
  },
  {
    data: new SlashCommandBuilder().setName('auctions').setDescription('Search the auction house')
      .addStringOption((o) => o.setName('search').setDescription('Item name contains…'))
      .addStringOption((o) => o.setName('sort').setDescription('Order').addChoices({ name: 'Ending soonest', value: 'ending' }, { name: 'Cheapest buyout', value: 'price_asc' }, { name: 'Newest', value: 'newest' }, { name: 'Rarity', value: 'rarity' })),
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'GET', '/auctions', undefined, { q: o.search as string | undefined, sort: (o.sort as string) ?? 'ending', per_page: 10 })
      if (!r.data.length) return ok('Nothing matches.')
      const lines = r.data.map((a: any) => `\`#${a.id}\` ${itemLine(a.item, a.quantity)}\n  bid 🪙 ${n(a.current_bid ?? a.starting_bid)} · buyout 🪙 **${n(a.buyout)}** · ends <t:${Math.floor(Date.parse(a.ends_at) / 1000)}:R>${a.is_mine ? ' · yours' : ''}`)
      return { embeds: [new EmbedBuilder().setTitle(`Auction House · ${r.meta.total} listings`).setColor(0x3b9eff).setDescription(lines.join('\n').slice(0, 4000)).setFooter({ text: '/buyout id or /bid id amount' })], ephemeral: true }
    },
  },
  {
    data: new SlashCommandBuilder().setName('buyout').setDescription('Buy an auction outright')
      .addIntegerOption((o) => o.setName('id').setDescription('Auction number from /auctions').setRequired(true))
      .addIntegerOption((o) => o.setName('quantity').setDescription('Consumables only: buy just some of the stack').setMinValue(1)),
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', `/auctions/${Number(o.id)}/buyout`, o.quantity ? { quantity: Number(o.quantity) } : undefined)
      const a = r.auction
      return ok(`Bought **${esc(a.item.name)}**${a.quantity > 1 ? ` ×${a.quantity}` : ''} for 🪙 ${n(a.buyout)}. It is waiting in your notifications — \`/collect\` to take it.`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('collect').setDescription('Collect silver and items waiting in your notifications'),
    run: async (ctx) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', '/notifications/collect')
      return ok(r.collected ? `Collected ${r.collected} ${r.collected === 1 ? 'parcel' : 'parcels'}. 🪙 ${n(r.character.silver)} on hand.` : 'Nothing is waiting to be collected.')
    },
  },
  {
    data: new SlashCommandBuilder().setName('bid').setDescription('Bid on an auction')
      .addIntegerOption((o) => o.setName('id').setDescription('Auction number from /auctions').setRequired(true))
      .addIntegerOption((o) => o.setName('amount').setDescription('Silver').setRequired(true).setMinValue(1)),
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', `/auctions/${Number(o.id)}/bid`, { amount: o.amount })
      return ok(`You are the high bidder on **${esc(r.auction.item.name)}** at 🪙 ${n(r.auction.current_bid)}. If you are outbid, your silver comes back.`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('sell').setDescription('Sell items to the merchant for silver')
      .addStringOption((o) => o.setName('item').setDescription('Item from your bags').setRequired(true).setAutocomplete(true))
      .addIntegerOption((o) => o.setName('quantity').setDescription('How many (default 1)').setMinValue(1).setMaxValue(999)),
    autocomplete: async (ctx, f) => filterItems(await inventory(ctx), f.value, (i) => i.sell_value != null)
      .filter((r) => r.tradeable > 0)
      .map(({ item, tradeable }) => choice(`${item.name} ×${tradeable} · ${item.sell_value} silver each`, String(item.id))),
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', '/merchant/sell', { item_id: Number(o.item), quantity: o.quantity ?? 1 })
      return ok(`Sold **${esc(r.sold.item.name)}** ×${r.sold.quantity} for 🪙 ${n(r.sold.silver_earned)}. You have 🪙 ${n(r.character.silver)} silver.`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('trade').setDescription('Offer another player a direct trade (they have 24 hours to accept)')
      .addStringOption((o) => o.setName('player').setDescription('Who to trade with').setRequired(true).setAutocomplete(true))
      .addStringOption((o) => o.setName('give').setDescription('An item you give').setAutocomplete(true))
      .addIntegerOption((o) => o.setName('give_quantity').setDescription('How many you give (default 1)').setMinValue(1))
      .addIntegerOption((o) => o.setName('give_silver').setDescription('Silver you give').setMinValue(0))
      .addStringOption((o) => o.setName('want').setDescription('An item of theirs you want').setAutocomplete(true))
      .addIntegerOption((o) => o.setName('want_quantity').setDescription('How many you want (default 1)').setMinValue(1))
      .addIntegerOption((o) => o.setName('want_silver').setDescription('Silver you want').setMinValue(0))
      .addStringOption((o) => o.setName('note').setDescription('A message with the offer').setMaxLength(200)),
    autocomplete: async (ctx, f, o) => {
      const typed = f.value.toLowerCase()
      if (f.name === 'player') {
        const r = await ctx.api.call(ctx.discordId, 'GET', '/players')
        return r.players.filter((p: any) => !p.is_me && !p.is_bot && p.name.toLowerCase().includes(typed)).slice(0, 25).map((p: any) => choice(`${p.name} · Lv ${p.level}`, p.name))
      }
      const rows: any[] = f.name === 'give'
        ? await inventory(ctx)
        : o.player ? (await ctx.api.call(ctx.discordId, 'GET', `/players/${encodeURIComponent(String(o.player))}/tradeable`)).items : []
      return filterItems(rows, typed, (i) => i.slot !== 8)
        .filter((r: any) => r.tradeable > 0)
        .map(({ item, tradeable, plus, pet_level, pet_xp, suffix }: any) => choice(`${item.display_name ?? item.name}${plus ? ` +${plus}` : ''}${(pet_level ?? 1) > 1 ? ` Lv ${pet_level}` : ''} ×${tradeable}`, `${item.id}:${plus ?? 0}:${pet_level ?? 1}:${pet_xp ?? 0}:${suffix ?? ''}`))
    },
    run: async (ctx, o) => {
      // Values are "itemId:plus:petLevel:petXp:suffix" (older ones may send fewer parts).
      const line = (v: unknown, q: unknown) => {
        if (!v) return []
        const parts = String(v).split(':')
        const [id, plus, lvl, xp] = parts.slice(0, 4).map(Number)
        return [{ item_id: id, plus: plus || 0, pet_level: lvl || 1, pet_xp: xp || 0, ...(parts[4] ? { suffix: parts[4] } : {}), quantity: Number(q ?? 1) }]
      }
      const r = await ctx.api.call(ctx.discordId, 'POST', '/trades', {
        to: o.player, give: line(o.give, o.give_quantity), want: line(o.want, o.want_quantity),
        give_silver: o.give_silver ?? 0, want_silver: o.want_silver ?? 0, note: o.note ?? null,
      })
      return { content: `Offer sent to **${esc(r.offer.to)}**. Your side is held until they answer (24 hours).`, embeds: [tradeEmbed(r.offer)], components: [row(button(`trade:cancel:${r.offer.id}`, 'Withdraw', ButtonStyle.Secondary))], ephemeral: true }
    },
  },
  {
    data: new SlashCommandBuilder().setName('trades').setDescription('Trade offers waiting for you and ones you have sent'),
    run: async (ctx) => {
      const t = await ctx.api.call(ctx.discordId, 'GET', '/trades')
      if (!t.incoming.length && !t.outgoing.length) return ok('No open trade offers. Make one with /trade.')
      const shown = [...t.incoming, ...t.outgoing].slice(0, 5) // Discord allows 5 rows of buttons
      return {
        embeds: shown.map(tradeEmbed),
        components: shown.map((o: any) => o.incoming
          ? row(button(`trade:accept:${o.id}`, `Accept #${o.id}`, ButtonStyle.Success), button(`trade:decline:${o.id}`, `Decline #${o.id}`, ButtonStyle.Secondary))
          : row(button(`trade:cancel:${o.id}`, `Withdraw #${o.id}`, ButtonStyle.Secondary))),
        ephemeral: true,
      }
    },
  },
  {
    data: new SlashCommandBuilder().setName('exchange').setDescription('The gold exchange: prices, the order book and your orders'),
    run: async (ctx) => exchange(ctx),
  },
  {
    data: new SlashCommandBuilder().setName('gold').setDescription('Buy or sell gold for silver on the exchange')
      .addStringOption((o) => o.setName('side').setDescription('Buy or sell gold').setRequired(true).addChoices({ name: 'Buy gold', value: 'buy' }, { name: 'Sell gold', value: 'sell' }))
      .addIntegerOption((o) => o.setName('quantity').setDescription('How much gold').setRequired(true).setMinValue(1))
      .addIntegerOption((o) => o.setName('price').setDescription('Silver per gold').setRequired(true).setMinValue(1)),
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', '/exchange/orders', { side: o.side, quantity: o.quantity, price: o.price })
      const verb = o.side === 'buy' ? 'Bought' : 'Sold'
      const msg = r.filled_now
        ? `${verb} 🟡 ${n(r.filled_now)} gold.${r.order.remaining ? ` ${n(r.order.remaining)} more is waiting in the book at ${n(r.order.price)}.` : ''}`
        : `Order placed: ${o.side} 🟡 ${n(r.order.quantity)} gold at 🪙 ${n(r.order.price)} each. It waits in the book until matched; cancel it from /exchange.`
      return ok(`${msg} You have 🟡 ${n(r.character.gold)} gold and 🪙 ${n(r.character.silver)} silver.`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('chat').setDescription('Say something in world chat')
      .addStringOption((o) => o.setName('message').setDescription('Your message').setRequired(true).setMaxLength(300)),
    run: async (ctx, o) => {
      await ctx.api.call(ctx.discordId, 'POST', '/chat', { text: o.message })
      return ok('Sent to world chat.')
    },
  },
  {
    data: new SlashCommandBuilder().setName('whisper').setDescription('Send a private message to a player')
      .addStringOption((o) => o.setName('player').setDescription('Player name').setRequired(true).setAutocomplete(true))
      .addStringOption((o) => o.setName('message').setDescription('Your message').setRequired(true).setMaxLength(300)),
    autocomplete: async (ctx, f) => {
      const r = await ctx.api.call(ctx.discordId, 'GET', '/players')
      return r.players.filter((p: any) => !p.is_me && !p.is_bot && p.name.toLowerCase().includes(f.value.toLowerCase())).slice(0, 25).map((p: any) => choice(p.name, p.name))
    },
    run: async (ctx, o) => {
      const r = await ctx.api.call(ctx.discordId, 'POST', '/chat', { text: o.message, to: o.player })
      return ok(`Whispered **${esc(r.message.to)}**: ${esc(r.message.text)}`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('admin').setDescription('Admin only: heal, kill or give to a player')
      .addStringOption((o) => o.setName('action').setDescription('What to do').setRequired(true).addChoices({ name: 'Full heal', value: 'heal' }, { name: 'Kill', value: 'kill' }, { name: 'Give', value: 'give' }))
      .addStringOption((o) => o.setName('player').setDescription('Player name').setRequired(true).setAutocomplete(true))
      .addStringOption((o) => o.setName('what').setDescription('For give: silver, gold, a key, crate or potion').setAutocomplete(true))
      .addIntegerOption((o) => o.setName('amount').setDescription('For give: how many (default 1)').setMinValue(1)),
    autocomplete: async (ctx, f) => {
      const r = await ctx.api.call(ctx.discordId, 'GET', '/admin')
      const typed = f.value.toLowerCase()
      if (f.name === 'what') return r.giftables.filter((g: any) => g.name.toLowerCase().includes(typed)).slice(0, 25).map((g: any) => choice(g.name, g.key))
      return r.players.filter((p: any) => p.name.toLowerCase().includes(typed)).slice(0, 25).map((p: any) => choice(`${p.name} · Lv ${p.level} · ${p.hp}/${p.max_hp} hp${p.is_bot ? ' (bot)' : ''}`, p.name))
    },
    run: async (ctx, o) => {
      if (o.action === 'give' && !o.what) return ok('Say what to give with the `what` option.')
      const body = o.action === 'give' ? { player: o.player, what: o.what, amount: o.amount ?? 1 } : { player: o.player }
      const r = await ctx.api.call(ctx.discordId, 'POST', `/admin/${o.action}`, body)
      return ok(`✅ ${esc(r.message)}`)
    },
  },
  {
    data: new SlashCommandBuilder().setName('pets').setDescription('Your pets: send them on missions and collect what they bring back')
      .addStringOption((o) => o.setName('action').setDescription('What to do (default: show your pets)').addChoices(
        { name: 'Show my pets and missions', value: 'view' }, { name: 'Collect pets that are back', value: 'collect' },
        { name: 'Send a pet on a mission', value: 'send' }))
      .addStringOption((o) => o.setName('pet').setDescription('Which pet (for send)').setAutocomplete(true))
      .addIntegerOption((o) => o.setName('length').setDescription('Mission length (for send)').addChoices(
        { name: '30 minutes', value: 30 }, { name: '1 hour', value: 60 }, { name: '2 hours', value: 120 }, { name: '4 hours', value: 240 },
        { name: '8 hours', value: 480 }, { name: '12 hours', value: 720 }, { name: '24 hours', value: 1440 })),
    autocomplete: async (ctx, f, o) => {
      const v = await ctx.api.call(ctx.discordId, 'GET', '/pets')
      return v.pets.filter((p: any) => (o.action !== 'send' || p.where === 'bags') && p.item.name.toLowerCase().includes(f.value.toLowerCase())).slice(0, 25)
        .map((p: any) => choice(`${p.item.name}${p.plus ? ` +${p.plus}` : ''} · Lv ${p.pet_level}${p.where === 'worn' ? ' (worn)' : p.quantity > 1 ? ` ×${p.quantity}` : ''}`,
          p.where === 'worn' ? 'worn' : `${p.item.id}:${p.plus}:${p.pet_level}:${p.pet_xp}`))
    },
    run: async (ctx, o) => {
      const copy = (v: unknown) => { const [item_id, plus, pet_level, pet_xp] = String(v).split(':').map(Number); return { item_id, plus: plus || 0, pet_level: pet_level || 1, pet_xp: pet_xp || 0 } }
      if (o.action === 'collect') {
        const r = await ctx.api.call(ctx.discordId, 'POST', '/pets/missions/collect')
        if (!r.collected.length) return ok('Nobody is back yet.', [petsEmbed(r.pets)])
        const lines = r.collected.map((c: any) => {
          const items = Object.entries(c.rewards.items).map(([id, q]: any) => `${q > 1 ? q + '× ' : ''}${esc(c.rewards.item_names?.[id] ?? 'an item')}`)
          return `🐾 **${esc(c.pet.name)}** brought back 🪙 ${n(c.rewards.silver)}${c.rewards.gold ? ` · 🟡 ${c.rewards.gold}` : ''}${items.length ? ` · ${items.join(', ')}` : ''} · ✨ ${c.rewards.pet_xp} pet xp${c.rewards.levels_gained ? ` · now **Lv ${c.rewards.pet_level}**!` : ''}`
        })
        return ok(lines.join('\n'), [petsEmbed(r.pets)])
      }
      if (o.action === 'send') {
        if (!o.pet || o.pet === 'worn') return ok('Choose a pet from your bags with the `pet` option (take off your worn pet to send it).')
        const minutes = Number(o.length ?? 240)
        const r = await ctx.api.call(ctx.discordId, 'POST', '/pets/missions', { ...copy(o.pet), minutes })
        return ok(`🐾 Off it goes on a ${minutes < 60 ? `${minutes}-minute` : `${minutes / 60}-hour`} adventure. Collect it with \`/pets action:Collect\` when it's back.`, [petsEmbed(r.pets)])
      }
      return ok('', [petsEmbed(await ctx.api.call(ctx.discordId, 'GET', '/pets'))])
    },
  },
  {
    data: new SlashCommandBuilder().setName('expedition').setDescription('Go away for a while, safe from attack, and come back with herbs and more')
      .addStringOption((o) => o.setName('action').setDescription('What to do (default: show your expedition)').addChoices(
        { name: 'Show my expedition', value: 'view' }, { name: 'Set off', value: 'start' },
        { name: 'Come home (collect)', value: 'home' }, { name: 'Come home early (keep part, no refund)', value: 'early' }))
      .addIntegerOption((o) => o.setName('length').setDescription('How long (for set off)').addChoices(
        { name: '30 minutes', value: 30 }, { name: '1 hour', value: 60 }, { name: '2 hours', value: 120 }, { name: '4 hours', value: 240 },
        { name: '8 hours (10% off)', value: 480 }, { name: '12 hours (20% off)', value: 720 }, { name: '24 hours (25% off)', value: 1440 }))
      .addStringOption((o) => o.setName('pay').setDescription('Pay in gold (default) or silver at the exchange price').addChoices(
        { name: 'Gold', value: 'gold' }, { name: 'Silver', value: 'silver' })),
    run: async (ctx, o) => {
      if (o.action === 'start') {
        const minutes = Number(o.length ?? 480)
        const currency = o.pay === 'silver' ? 'silver' : 'gold'
        await ctx.api.call(ctx.discordId, 'POST', '/expedition', { minutes, currency })
        return ok(`🧭 You set off on a ${lengthLabel(minutes)} expedition. Nobody can attack you until you're back. Collect it with \`/expedition action:Come home\`.`, [expeditionEmbed(await ctx.api.call(ctx.discordId, 'GET', '/expedition'))])
      }
      if (o.action === 'home' || o.action === 'early') {
        const r = await ctx.api.call(ctx.discordId, 'POST', '/expedition/home', { early: o.action === 'early' })
        return ok(`🏠 ${r.rewards.recalled ? 'Home early' : 'Home'} with ${rewardsLine(r.rewards)}.`, [expeditionEmbed(r.expeditions)])
      }
      return ok('', [expeditionEmbed(await ctx.api.call(ctx.discordId, 'GET', '/expedition'))])
    },
  },
  {
    data: new SlashCommandBuilder().setName('alchemy').setDescription('Brew herbs into elixirs and drink them for timed buffs')
      .addStringOption((o) => o.setName('action').setDescription('What to do (default: show recipes and reagents)').addChoices(
        { name: 'Show recipes and reagents', value: 'view' }, { name: 'Brew an elixir', value: 'brew' }, { name: 'Drink an elixir', value: 'drink' }))
      .addStringOption((o) => o.setName('recipe').setDescription('Which elixir (for brew and drink)').setAutocomplete(true))
      .addIntegerOption((o) => o.setName('quantity').setDescription('How many to brew (default 1)').setMinValue(1).setMaxValue(50)),
    autocomplete: async (ctx, f, o) => {
      const v = await ctx.api.call(ctx.discordId, 'GET', '/alchemy')
      return v.recipes.filter((r: any) => !r.locked && (o.action !== 'drink' || r.held > 0) && (r.item?.name ?? r.key).toLowerCase().includes(f.value.toLowerCase())).slice(0, 25)
        .map((r: any) => choice(`${r.item?.name ?? r.key}${o.action === 'drink' ? ` ×${r.held}` : ` · can brew ${r.can_brew}`}`, r.key))
    },
    run: async (ctx, o) => {
      if (o.action === 'brew' || o.action === 'drink') {
        if (!o.recipe) return ok('Choose an elixir with the `recipe` option.')
        if (o.action === 'brew') {
          const r = await ctx.api.call(ctx.discordId, 'POST', '/alchemy/brew', { recipe: o.recipe, quantity: Number(o.quantity ?? 1) })
          return ok(`🧪 ${r.log.map((e: any) => e.message).join(' ')}`, [alchemyEmbed(r.alchemy)])
        }
        const v = await ctx.api.call(ctx.discordId, 'GET', '/alchemy')
        const item = v.recipes.find((r: any) => r.key === o.recipe)?.item
        if (!item) return ok('Unknown elixir.')
        const r = await ctx.api.call(ctx.discordId, 'POST', `/inventory/${item.id}/use`)
        return ok(`🧪 ${r.log.map((e: any) => e.message).join(' ')}`, [alchemyEmbed(await ctx.api.call(ctx.discordId, 'GET', '/alchemy'))])
      }
      return ok('', [alchemyEmbed(await ctx.api.call(ctx.discordId, 'GET', '/alchemy'))])
    },
  },
]

export const byName = new Map(commands.map((c) => [c.data.name, c]))

/** Buttons: "hunt" (search), "hunt:fight", "hunt:flee", "hunt:help", "fights", "join:<encounter id>", "party:<accept|decline>:<id>", "strike:<raid id>", "preview:<player name>", "attack:<player name>", "counter:<attack id>", "trade:<accept|decline|cancel>:<id>" and "order:cancel:<id>". */
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms))

/** An attack whose target can counter waits out their window, then asks how it went. */
export async function settleAttack(ctx: Ctx, r: any, wait: (ms: number) => Promise<unknown> = sleep): Promise<any> {
  for (let tries = 0; r.pending && tries < 5; tries++) {
    await wait(Math.max(0, Date.parse(r.pending.resolves_at) - Date.now()) + 500)
    r = await ctx.api.call(ctx.discordId, 'POST', `/attacks/${r.pending.id}/resolve`)
  }
  if (r.pending) throw new GameError(504, 'The fight is taking longer than expected. Check /ranks in a moment.', null)
  return r
}

export async function runButton(ctx: Ctx, customId: string): Promise<Reply> {
  if (customId === 'hunt') return hunt(ctx, {})
  if (customId === 'hunt:fight') return huntFight(ctx)
  if (customId === 'hunt:flee') return huntFlee(ctx)
  if (customId === 'hunt:help') return huntHelp(ctx)
  const up = customId.match(/^upgrade:(weapon|shield|armour|pet|trinket2?)$/)
  if (up) return byName.get('upgrade')!.run(ctx, { slot: up[1] })
  if (customId === 'fights') return fights(ctx)
  const j = customId.match(/^join:(\d+)$/)
  if (j) return joinFight(ctx, Number(j[1]))
  const pi = customId.match(/^party:(accept|decline):(\d+)$/)
  if (pi) return partyReply(await ctx.api.call(ctx.discordId, 'POST', `/party/invites/${pi[2]}/${pi[1]}`), pi[1] === 'accept' ? 'You joined the party.' : 'Invite declined.')
  const m = customId.match(/^strike:(\d+)$/)
  if (m) return strike(ctx, Number(m[1]))
  const s = customId.match(/^preview:([A-Za-z0-9_]{3,16})$/)
  if (s) return sizeUp(ctx, s[1])
  const a = customId.match(/^attack:([A-Za-z0-9_]{3,16})$/)
  if (a) {
    const r = await settleAttack(ctx, await ctx.api.call(ctx.discordId, 'POST', `/players/${encodeURIComponent(a[1])}/attack`))
    return { embeds: [fightEmbed(r, r.countered ? `${a[1]} countered!` : a[1])], ephemeral: false } // PvP results are public
  }
  const ct = customId.match(/^counter:(\d+)$/)
  if (ct) {
    const r = await ctx.api.call(ctx.discordId, 'POST', `/attacks/${ct[1]}/counter`)
    return { embeds: [fightEmbed(r, `your counter on ${r.defender.name}`)], components: [], ephemeral: true }
  }
  const t = customId.match(/^trade:(accept|decline|cancel):(\d+)$/)
  if (t) {
    const r = await ctx.api.call(ctx.discordId, 'POST', `/trades/${t[2]}/${t[1]}`)
    const done = { accept: 'Trade complete. Everything has swapped.', decline: 'Declined. Their side went back to them.', cancel: 'Offer withdrawn. Your side is back in your bags.' }[t[1] as 'accept' | 'decline' | 'cancel']
    return { content: done, embeds: [tradeEmbed(r.offer)], components: [], ephemeral: true }
  }
  const c = customId.match(/^order:cancel:(\d+)$/)
  if (c) {
    await ctx.api.call(ctx.discordId, 'DELETE', `/exchange/orders/${c[1]}`)
    return { ...(await exchange(ctx)), content: 'Order cancelled and refunded.' }
  }
  return ok('That button has expired.')
}
