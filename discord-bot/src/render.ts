// Turns API responses into Discord embeds and text. Pure functions, unit tested.
import { EmbedBuilder } from 'discord.js'

export const RARITY_COLOURS = [0x8a93a6, 0xb8c0cc, 0x3ddc84, 0x3b9eff, 0xa970ff, 0xff9f1c, 0xff3b5c]
const SLOT_EMOJI: Record<number, string> = { 1: '🗡️', 2: '🛡️', 3: '🥋', 4: '🐾', 5: '🧪', 6: '💍', 7: '📦', 8: '🗝️', 10: '🌿' }
const OUTCOME = { win: ['Victory', 0x3ddc84], loss: ['Defeat', 0xff4d5e], draw: ['It escaped', 0x8a93a6] } as const

export const n = (v: number | null | undefined) => (v ?? 0).toLocaleString('en-GB')

export function bar(cur: number, max: number, width = 10): string {
  const filled = max > 0 ? Math.max(0, Math.min(width, Math.round((cur / max) * width))) : 0
  return '█'.repeat(filled) + '░'.repeat(width - filled)
}

/** Discord markdown would treat player-chosen text as formatting; escape it. */
export function esc(s: string): string {
  return s.replace(/([\\*_`~|>#\-\[\]()])/g, '\\$1').replace(/@/g, '@\u200b')
}

export function itemLine(item: any, quantity?: number, extra = ''): string {
  const q = quantity && quantity > 1 ? ` ×${quantity}` : ''
  const stats = [item.atk && `+${item.atk} atk`, item.def && `+${item.def} def`, item.hp && `+${item.hp} hp`].filter(Boolean).join(', ')
  return `${SLOT_EMOJI[item.slot] ?? '•'} **${esc(item.display_name ?? item.name)}${item.plus ? ` +${item.plus}` : ''}**${q} · ${item.rarity ? item.rarity_name + ' ' : ''}${item.slot_name}${stats ? ` · ${stats}` : ''}${extra}`
}

export function characterEmbed(c: any): EmbedBuilder {
  const gear = Object.entries(c.gear as Record<string, any>)
    .map(([slot, it]) => `${slot === 'trinket2' ? 'Trinket 2' : slot[0].toUpperCase() + slot.slice(1)}: ${it ? `**${esc(it.display_name ?? it.name)}${it.plus ? ` +${it.plus}` : ''}**` : '_empty_'}`)
    .join('\n')
  return new EmbedBuilder()
    .setTitle(`${c.name} · level ${c.level}`)
    .setColor(0xff9f1c)
    .addFields(
      { name: '❤️ Health', value: `${bar(c.hp, c.max_hp)} ${n(c.hp)}/${n(c.max_hp)}`, inline: false },
      { name: '⚡ Energy', value: `${bar(c.energy, c.max_energy)} ${c.energy}/${c.max_energy}`, inline: false },
      { name: '✨ Experience', value: `${bar(c.exp, c.exp_to_next)} ${n(c.exp)}/${n(c.exp_to_next)}`, inline: false },
      { name: 'Attack', value: `${c.atk} (base ${c.base.atk})`, inline: true },
      { name: 'Defence', value: `${c.def} (base ${c.base.def})`, inline: true },
      { name: 'Rating', value: String(c.rating), inline: true },
      { name: 'Wallet', value: `🪙 ${n(c.silver)} silver · 🟡 ${n(c.gold)} gold · ✦ ${n(c.dust)} dust`, inline: false },
      { name: 'Gear', value: gear || '_none_', inline: false },
      ...(c.effect_lines.length ? [{ name: 'Bonuses', value: c.effect_lines.join('\n'), inline: false }] : []),
      ...(c.buffs?.length ? [{ name: '🧪 Elixirs', value: c.buffs.map((b: any) => `**${esc(b.name)}** · ${timeLeft(b.ends_at)}`).join('\n'), inline: false }] : []),
      ...(c.expedition_until && Date.parse(c.expedition_until) > Date.now() ? [{ name: '🧭 Expedition', value: `Away for ${timeLeft(c.expedition_until)}. No hunting, raids, attacks or training until then; nobody can attack you.`, inline: false }] : []),
    )
    .setFooter({ text: c.daily_available ? 'Your daily reward is ready: /daily' : 'Daily reward claimed' })
}

/** The last few log lines, trimmed to fit an embed description. */
export function logText(log: { type: string; message: string; data: any }[], max = 8): string {
  const lines = log.map((e) => (typeof e.data?.round === 'number' ? `\`R${e.data.round}\` ` : '') + e.message)
  const shown = lines.length > max ? [lines[0], `… ${lines.length - max} more rounds …`, ...lines.slice(-(max - 1))] : lines
  return shown.join('\n').slice(0, 3900)
}

/** What a hunt found, side by side with you, and the simulated odds. */
export function encounterEmbed(r: any): EmbedBuilder {
  const { enemy: e, odds } = r.encounter
  const c = r.character
  const mark = (a: number, b: number) => (a > b ? ' ✅' : '')
  const w = odds.win
  const verdict = w >= 90 ? 'Easy prey' : w >= 65 ? 'Good odds' : w >= 35 ? 'Risky' : 'Too strong for you alone'
  const enc = r.encounter
  const hp = enc.hp ?? e.hp
  const max = enc.max_hp ?? e.hp
  const fighters: any[] = enc.fighters ?? []
  const embed = new EmbedBuilder()
    .setTitle(`${fighters.length > 1 ? 'Fighting together' : hp < max ? 'Still facing' : 'You found'}: ${e.name}`)
    .setColor(w >= 65 ? 0x3ddc84 : w >= 35 ? 0xff9f1c : 0xff4d5e)
    .setDescription(`**${verdict}**: ${odds.win}% win · ${odds.loss}% loss · ${odds.draw}% it escapes (${odds.simulations} simulated fights at your current health)`)
    .addFields(
      { name: 'You', value: [`Level ${c.level}${mark(c.level, e.level)}`, `❤️ ${n(c.hp)}/${n(c.max_hp)}${mark(c.hp, e.hp)}`, `🗡️ ${n(c.atk)} atk${mark(c.atk, e.atk)}`, `🛡️ ${n(c.def)} def${mark(c.def, e.def)}`].join('\n'), inline: true },
      { name: `${e.name} (${e.rarity_name})`, value: [`Level ${e.level}${mark(e.level, c.level)}`, `❤️ ${n(hp)}${hp < max ? `/${n(max)}` : ''}${mark(hp, c.hp)}`, `🗡️ ${n(e.atk)} atk${mark(e.atk, c.atk)}`, `🛡️ ${n(e.def)} def${mark(e.def, c.def)}`].join('\n'), inline: true },
    )
    .setFooter({ text: r.encounter.can_fight ? `⚡ ${c.energy}/${c.max_energy} · ` + (r.encounter.energy.win === r.encounter.energy.loss ? `A fight costs ${r.encounter.energy.win}` : `Win costs ${r.encounter.energy.win}, a loss ${r.encounter.energy.loss}`) + `, fleeing ${r.encounter.energy.flee}` : r.encounter.reason })
  if (hp < max) embed.addFields({ name: 'Its health', value: `${bar(hp, max)} ${n(hp)}/${n(max)} · damage you deal stays dealt` })
  if (fighters.length > 1 || enc.is_public) {
    embed.addFields({ name: enc.is_public ? 'Fighters (open to anyone)' : 'Fighters', value: fighters.map((f) => `**${esc(f.name)}** Lv ${f.level} · ❤️ ${n(f.hp)}/${n(f.max_hp)} · ${n(f.damage)} dmg${f.is_finder ? ' · found it' : ''}`).join('\n').slice(0, 1000) || '_nobody_' })
  }
  if (c.hp < c.max_hp / 2) embed.addFields({ name: 'You are hurt', value: 'Drinking a health potion first (/use) will improve your odds.' })
  return embed
}

/** Fights you can join: your party's, and calls for help. */
export function fightsEmbed(list: any[]): EmbedBuilder {
  return new EmbedBuilder()
    .setTitle('Fights you can join')
    .setColor(0xff9f1c)
    .setDescription(list.length
      ? list.slice(0, 10).map((e) => `**${esc(e.enemy.name)}** · ${e.enemy.rarity_name} Lv ${e.enemy.level}${e.party ? ' · party' : ''}\n${bar(e.hp, e.max_hp)} ${n(e.hp)}/${n(e.max_hp)} · ${e.fighters.map(esc).join(', ')}`).join('\n\n')
      : 'Nobody needs help right now. Your party\'s fights and calls for help show up here.')
    .setFooter({ text: 'Deal at least a tenth of its health to share the spoils.' })
}

/** Your party, or how to start one, plus invites waiting for you. */
export function partyEmbed(v: any): EmbedBuilder {
  const embed = new EmbedBuilder().setColor(0x3b9eff)
  if (!v.party) {
    embed.setTitle('No party').setDescription('In a party, whenever anyone wins a hunt, members who are playing get 30% of the experience and silver, and members who are away get 10%, plus a boon of 10% of their party-mates\' stats. Start one with `/party invite`.')
  } else {
    const p = v.party
    embed.setTitle(`Party · ${p.members.length}/${p.max_size}`)
      .setDescription(p.members.map((m: any) => `${m.online ? '🟢' : '⚫'} **${esc(m.name)}**${m.is_you ? ' (you)' : ''}${m.is_leader ? ' 👑' : ''} · Lv ${m.level} · ❤️ ${n(m.hp)}/${n(m.max_hp)}${m.fighting ? ` · fighting ${esc(m.fighting.enemy)} (${m.fighting.hp_pct}%)` : ''}`).join('\n'))
      .setFooter({ text: `Hunt spoils shared: ${p.share_offline_pct}% to members who are away, ${p.share_online_pct}% to members playing.` + (p.boon && (p.boon.atk || p.boon.def || p.boon.hp) ? ` Your party boon: +${p.boon.atk} atk, +${p.boon.def} def, +${p.boon.hp} hp.` : '') })
    if (p.invited.length) embed.addFields({ name: 'Invited', value: p.invited.map(esc).join(', ') })
  }
  if (v.invites.length) embed.addFields({ name: 'Invites for you', value: v.invites.map((i: any) => `**${esc(i.from)}** · ${i.members} member${i.members === 1 ? '' : 's'}`).join('\n') })
  return embed
}

export function huntEmbed(r: any): EmbedBuilder {
  const [title, colour] = OUTCOME[r.outcome as keyof typeof OUTCOME]
  const e = r.enemy
  const left = r.encounter
  const embed = new EmbedBuilder()
    .setTitle(`${left ? (r.outcome === 'loss' ? 'Beaten back' : 'It broke off') : title}: ${e.name}`)
    .setColor(colour)
    .setDescription(logText(r.log))
    .addFields({ name: 'Enemy', value: `${e.rarity_name} · level ${e.level} · ${e.zone}`, inline: true }, { name: 'Rounds', value: String(r.rounds), inline: true })
    .setFooter({ text: `❤️ ${n(r.character.hp)}/${n(r.character.max_hp)} · ⚡ ${r.character.energy}/${r.character.max_energy} · 🪙 ${n(r.character.silver)}` })
  if (left) embed.addFields({ name: 'Still standing', value: `${bar(left.hp, left.max_hp)} ${n(left.hp)}/${n(left.max_hp)} · heal up and fight on, or call for help`, inline: false })
  if (r.outcome === 'win') embed.addFields({ name: 'Rewards', value: `🪙 ${n(r.rewards.silver)} silver · ✨ ${n(r.rewards.xp)} xp` + (r.rewards.gold ? ` · 🟡 ${n(r.rewards.gold)} gold` : '') + (Object.keys(r.rewards.items).length ? ` · ${Object.keys(r.rewards.items).length} item(s)` : ''), inline: false })
  return embed
}

export function fightEmbed(r: any, title: string): EmbedBuilder {
  const [label, colour] = OUTCOME[r.outcome as keyof typeof OUTCOME] ?? ['Result', 0x8a93a6]
  return new EmbedBuilder().setTitle(`${label}: ${title}`).setColor(colour).setDescription(logText(r.log))
}

/** Crate results: the best prize up top, then everything grouped, rarest first. */
export function crateEmbed(r: any): EmbedBuilder {
  const best = r.item
  const items: any[] = r.items ?? [best]
  const groups = new Map<number, { item: any; count: number }>()
  for (const it of items) {
    const g = groups.get(it.id)
    if (g) g.count++
    else groups.set(it.id, { item: it, count: 1 })
  }
  const list = [...groups.values()].sort((a, b) => b.item.rarity - a.item.rarity || a.item.name.localeCompare(b.item.name))
  const embed = new EmbedBuilder()
    .setTitle(items.length > 1 ? `📦 Opened ${items.length}: best was ${best.name}!` : `📦 You got ${best.name}!`)
    .setColor(RARITY_COLOURS[best.rarity] ?? 0x8a93a6)
    .setDescription(`${best.rarity_name} ${best.slot_name}${best.effect_lines.length ? '\n' + best.effect_lines.join('\n') : ''}`)
    .setFooter({ text: `Pity ${r.pity}/${r.pity_max}${r.crates_left !== undefined ? ` · ${r.crates_left} crates and ${r.keys_left} keys left` : ''}` })
  if (items.length > 1) embed.addFields({ name: 'Everything', value: list.map((g) => itemLine(g.item, g.count)).join('\n').slice(0, 1024) })
  return embed
}

/** Side-by-side comparison shown before an attack. */
export function previewEmbed(p: any): EmbedBuilder {
  const y = p.you, t = p.them
  const mark = (a: number, b: number) => (a > b ? ' ✅' : '')
  const gear = (f: any) => ['weapon', 'shield', 'armour', 'pet', 'trinket'].map((s) => `${s[0].toUpperCase() + s.slice(1)}: ${f.gear[s] ? esc(f.gear[s].name) : '—'}`).join('\n')
  const side = (f: any, other: any, def: number, otherDef: number) =>
    [`Level ${f.level}${mark(f.level, other.level)}`, `❤️ ${n(f.hp)}/${n(f.max_hp)}${mark(f.hp, other.hp)}`, `🗡️ ${n(f.atk)} atk${mark(f.atk, other.atk)}`, `🛡️ ${n(def)} def${mark(def, otherDef)}`, `⭐ ${f.rating} rating`, '', gear(f), ...(f.effect_lines.length ? ['', f.effect_lines.join('\n')] : [])].join('\n')
  const atk = p.you_fighting_atk ?? y.atk
  const w = p.odds.win
  const verdict = w >= 75 ? 'Strong favourite' : w >= 50 ? 'Slight favourite' : w >= 25 ? 'Risky' : 'Long shot'
  return new EmbedBuilder()
    .setTitle(`Attack ${t.name}?`)
    .setColor(w >= 50 ? 0x3ddc84 : w >= 25 ? 0xff9f1c : 0xff4d5e)
    .setDescription(`${p.counter ? `⚔️ **They can counter**: ${p.counter.seconds} seconds to react, and if they do they fight with +${p.counter.atk_pct}% attack and you lose your defending bonus. Odds below are for no counter.\n` : ''}**${verdict}**: ${p.odds.win}% win · ${p.odds.loss}% loss · ${p.odds.draw}% draw (${p.odds.simulations} simulated fights)`)
    .addFields(
      { name: 'You', value: side({ ...y, atk }, t, y.def, p.them_fighting_def).slice(0, 1024), inline: true },
      { name: `${esc(t.name)}${t.is_bot ? ' 🤖' : ''}`, value: side(t, { ...y, atk }, p.them_fighting_def, y.def).slice(0, 1024), inline: true },
      ...(p.combat ? [{ name: 'Combat (you / them)', value: (['hit', 'dodge', 'parry', 'block'] as const).map((k) => `${k[0].toUpperCase() + k.slice(1)}${k === 'hit' ? ' chance' : ''}: ${p.combat.you[k]}% / ${p.combat.them[k]}%`).join('\n'), inline: false }] : []),
      { name: 'Stakes', value: `Win: 🪙 +${n(p.stakes.win.silver)} · +${p.stakes.win.rating} rating\nLose: 🪙 ${n(p.stakes.loss.silver)} · ${p.stakes.loss.rating} rating`, inline: false },
    )
    .setFooter({ text: p.can_attack ? `Costs ${p.energy_cost} energy. Their defence includes the +20% defenders get.${p.your_shield_until ? ' Attacking ends your new-player shield.' : ''}` : p.reason })
}

const raidStatus = (s: string) => ({ slain: '🏆 Slain', expired: '💨 Escaped' } as Record<string, string>)[s] ?? s

export function raidEmbed(raid: any): EmbedBuilder {
  const pub = raid.my_hits === undefined
  const left = Math.max(0, Math.floor((Date.parse(raid.ends_at) - Date.now()) / 60000))
  const top = raid.leaderboard.slice(0, 5).map((b: any, i: number) => `${i + 1}. ${esc(b.name)} · ${n(b.damage)}`).join('\n')
  return new EmbedBuilder()
    .setTitle(`${raid.kind === 'world' ? '🌍' : '⚔️'} ${raid.title ?? raid.label}${raid.kind === 'world' ? `: ${raid.boss.name}` : ''}`)
    .setColor(raid.kind === 'weekly' ? 0xa970ff : raid.kind === 'daily' ? 0xff9f1c : 0xff4d5e)
    .setDescription(`${(raid.stage_count ?? 1) > 1 ? `Boss ${raid.stage} of ${raid.stage_count}: **${esc(raid.boss.name)}**\n` : ''}${bar(raid.hp, raid.max_hp, 16)}\n**${n(raid.hp)}** / ${n(raid.max_hp)} HP · level ${raid.boss.level}${raid.kind === 'world' && raid.max_level ? `\nFor heroes up to level ${raid.max_level}` : ''}`)
    .addFields(
      // Public posts (no my_hits) use a Discord timestamp, so the countdown never goes stale.
      { name: raid.status === 'active' ? (raid.kind === 'world' ? 'Ends' : 'Escapes') : 'Status', value: raid.status === 'active' ? (pub ? `<t:${Math.floor(Date.parse(raid.ends_at) / 1000)}:R>` : left >= 60 ? `in ${Math.floor(left / 60)}h ${left % 60}m` : `in ${left}m`) : raidStatus(raid.status), inline: true },
      { name: 'Raiders', value: String(raid.participants), inline: true },
      ...(pub ? [] : [{ name: 'Your damage', value: raid.my_hits ? `${n(raid.my_damage)} in ${raid.my_hits}` : '—', inline: true }]),
      ...(top ? [{ name: 'Leaderboard', value: top, inline: false }] : []),
    )
}

const side = (s: { items: { item: any; quantity: number }[]; silver: number }) =>
  [...s.items.map((l) => itemLine(l.item, l.quantity)), s.silver ? `🪙 **${n(s.silver)}** silver` : ''].filter(Boolean).join('\n') || '_Nothing_'

/** A trade offer, from the viewer's side. */
export function tradeEmbed(o: any): EmbedBuilder {
  const pending = o.status === 'pending'
  const e = new EmbedBuilder()
    .setTitle(`Trade #${o.id} · ${o.incoming ? `from ${esc(o.from)}` : `to ${esc(o.to)}`}`)
    .setColor(pending ? 0xf4c542 : o.status === 'accepted' ? 0x3ddc84 : 0x8a93a6)
    .addFields(
      { name: o.incoming ? 'You get' : 'You give', value: side(o.give).slice(0, 1024), inline: true },
      { name: o.incoming ? 'You give' : 'You get', value: side(o.want).slice(0, 1024), inline: true },
    )
    .setFooter({ text: pending ? 'Expires' : o.status[0].toUpperCase() + o.status.slice(1) })
  if (pending) e.setTimestamp(new Date(o.expires_at))
  if (o.note) e.setDescription(`“${esc(o.note)}”`)
  return e
}

/** The gold exchange: stats, the top of the book and your open orders. */
export function exchangeEmbed(b: any): EmbedBuilder {
  const lvl = (l: any) => `🪙 ${n(l.price)} · 🟡 ${n(l.gold)}`
  return new EmbedBuilder()
    .setTitle('Gold exchange')
    .setColor(0xf4c542)
    .setDescription(`Last price **${b.last_price ? n(b.last_price) : '—'}** silver per gold · 24h volume ${n(b.volume_24h)} gold${b.low_24h ? ` · range ${n(b.low_24h)}–${n(b.high_24h)}` : ''}`)
    .addFields(
      { name: 'Selling (asks)', value: b.asks.slice(0, 5).map(lvl).join('\n') || '_None_', inline: true },
      { name: 'Buying (bids)', value: b.bids.slice(0, 5).map(lvl).join('\n') || '_None_', inline: true },
      { name: 'Your open orders', value: b.my_orders.slice(0, 10).map((o: any) => `${o.side === 'buy' ? 'Buy' : 'Sell'} 🟡 ${n(o.remaining)}/${n(o.quantity)} @ 🪙 ${n(o.price)}`).join('\n') || '_None_' },
    )
    .setFooter({ text: `Trade with /gold. Sellers pay a ${Math.round(b.fee_pct * 100)}% fee.` })
}

/** Another player's profile: level, rank, stats, gear and PvP record. */
export function profileEmbed(p: any): EmbedBuilder {
  const slots = ['weapon', 'shield', 'armour', 'pet', 'trinket']
  const gear = slots.map((s) => `${s[0].toUpperCase() + s.slice(1)}: ${p.gear[s] ? `**${esc(p.gear[s].name)}** (${p.gear[s].rarity_name})` : '—'}`).join('\n')
  const fights = p.pvp.wins + p.pvp.losses + p.pvp.draws
  const seen = p.last_seen_at ? `<t:${Math.floor(new Date(p.last_seen_at).getTime() / 1000)}:R>` : 'never'
  const e = new EmbedBuilder()
    .setTitle(`${p.name}${p.is_bot ? ' 🤖' : ''}`)
    .setColor(0xb03a48)
    .setDescription(`Level **${p.level}** · Blood rank **#${p.rank}** (${p.rating} rating) · last seen ${seen}`)
    .addFields(
      { name: 'Stats', value: [`❤️ ${n(p.hp)}/${n(p.max_hp)}`, `🗡️ ${n(p.atk)} atk`, `🛡️ ${n(p.def)} def`].join('\n'), inline: true },
      { name: 'PvP', value: fights ? `${p.pvp.wins} wins\n${p.pvp.losses} losses${p.pvp.draws ? `\n${p.pvp.draws} draws` : ''}` : 'No fights yet', inline: true },
      { name: 'Equipment', value: gear.slice(0, 1024), inline: false },
    )
  if (p.effect_lines.length) e.addFields({ name: 'Bonuses', value: p.effect_lines.join('\n').slice(0, 1024) })
  if (!p.is_me) e.setFooter({ text: p.can_attack ? `You can attack ${p.name}: /attack` : (p.reason ?? '') })
  return e
}

/** A DM to a player who was just attacked. */
export function attackedEmbed(a: any): EmbedBuilder {
  const result = a.outcome === 'won' ? `You won: 🪙 +${n(a.silver)} · +${a.rating_change} rating`
    : a.outcome === 'lost' ? `They won: 🪙 -${n(a.silver)} · ${a.rating_change} rating` : 'A draw. Nothing changed hands.'
  const e = new EmbedBuilder()
    .setTitle(`⚔️ ${esc(a.attacker)} attacked you${a.countered ? ' and you countered' : ''}`)
    .setColor(a.outcome === 'won' ? 0x3ddc84 : a.outcome === 'lost' ? 0xff4d5e : 0xff9f1c)
    .setDescription(result)
  return e
}

/** The item a chat announcement links to: its card, in its rarity colour. */
export function linkedItemEmbed(item: any): EmbedBuilder {
  const stats = [item.atk ? `🗡️ +${item.atk} atk` : '', item.def ? `🛡️ +${item.def} def` : '', item.hp ? `❤️ +${item.hp} HP` : ''].filter(Boolean).join(' · ')
  const lines = [`${item.rarity_name} ${item.slot_name}`, stats, ...(item.effect_lines ?? []), item.description ? `*${esc(item.description)}*` : ''].filter(Boolean)
  return new EmbedBuilder().setTitle(item.name).setColor(RARITY_COLOURS[item.rarity] ?? 0x8a93a6).setDescription(lines.join('\n').slice(0, 4000))
}

/** Your pets and their missions. */
export function petsEmbed(v: any): EmbedBuilder {
  const left = (iso: string) => { const ms = new Date(iso).getTime() - Date.now(); if (ms <= 0) return '**back!**'; const m = Math.ceil(ms / 60000); return m >= 60 ? `${Math.floor(m / 60)}h ${m % 60}m left` : `${m}m left` }
  const away = v.missions.filter((m: any) => m.status !== 'collected')
  const pets = v.pets.map((p: any) => `${p.where === 'worn' ? '⭐' : '🐾'} **${esc(p.item.name)}**${p.plus ? ` +${p.plus}` : ''} · Lv ${p.pet_level} · ${p.pet_xp}/${p.xp_next} xp${p.too_high ? ' · above your level' : p.maxed ? ' · at your level' : ''}${p.quantity > 1 ? ` · ×${p.quantity}` : ''}`)
  return new EmbedBuilder().setTitle('Pets').setColor(0xc77dff)
    .addFields(
      { name: `Missions (${away.length}/${v.max_missions})`, value: away.length ? away.map((m: any) => `${esc(m.pet.name)} · ${left(m.ends_at)}`).join('\n') : 'No pets are out.' },
      { name: 'Your pets', value: (pets.join('\n') || 'No pets yet. They drop while hunting and come from crates.').slice(0, 1024) },
    )
    .setFooter({ text: 'Train with /pets action:Train · send spare pets with /pets action:Send' })
}

/** Who got what when a boss falls, for the public raid post. */
export function raidLootEmbed(raid: any, loot: { rank: number; name: string; damage: number; silver: number; xp: number; items: { name: string; quantity: number }[] }[]): EmbedBuilder {
  const medal = (r: number) => (['🥇', '🥈', '🥉'][r - 1] ?? `${r}.`)
  const line = (l: (typeof loot)[number]) =>
    `${medal(l.rank)} **${esc(l.name)}** · ${n(l.damage)} dmg\n   🪙 ${n(l.silver)} · ✨ ${n(l.xp)} XP${l.items.length ? ' · ' + l.items.map((i) => `${i.quantity > 1 ? `${i.quantity}× ` : ''}${esc(i.name)}`).join(', ') : ''}`
  let text = ''
  for (const l of loot) {
    const next = (text ? text + '\n' : '') + line(l)
    if (next.length > 3900) break
    text = next
  }
  const more = raid.participants - loot.length
  return new EmbedBuilder()
    .setTitle(raid.kind === 'world' ? `🏆 ${raid.label}: ${raid.boss.name} has fallen!` : `🏆 ${raid.title ?? raid.label} is cleared!`)
    .setColor(0x3ddc84)
    .setDescription((text || '_No raiders._') + (more > 0 ? `\n…and ${more} more ${more === 1 ? 'raider' : 'raiders'}, who each got a crate.` : ''))
    .setFooter({ text: `${raid.participants} ${raid.participants === 1 ? 'raider' : 'raiders'} took part` })
}

/** "3h 12m left", "45m left", "back!" */
export function timeLeft(iso: string, now = Date.now()): string {
  const ms = Date.parse(iso) - now
  if (ms <= 0) return 'done'
  const m = Math.ceil(ms / 60000)
  return m >= 60 ? `${Math.floor(m / 60)}h ${m % 60}m left` : `${m}m left`
}

export const lengthLabel = (min: number) => (min < 60 ? `${min} minutes` : min === 60 ? '1 hour' : `${min / 60} hours`)

/** What came back: silver, xp and items by name. */
export function rewardsLine(r: { silver: number; xp?: number; items: Record<string, number>; item_names?: Record<string, string> }): string {
  const items = Object.entries(r.items).map(([id, q]) => `${q > 1 ? q + '× ' : ''}${esc(r.item_names?.[id] ?? 'an item')}`)
  return [`🪙 ${n(r.silver)}`, r.xp ? `✨ ${n(r.xp)} xp` : '', ...items].filter(Boolean).join(' · ')
}

/** The expedition page: your trip, or the lengths and prices on offer. */
export function expeditionEmbed(v: any): EmbedBuilder {
  const e = new EmbedBuilder().setTitle('🧭 Expedition').setColor(0x3b9eff)
  const t = v.current
  if (t) {
    const back = Date.parse(t.ends_at) <= Date.now()
    e.setDescription(back
      ? `Your ${lengthLabel(t.minutes)} expedition is over. Collect it with \`/expedition action:Come home\`.`
      : `Away on a ${lengthLabel(t.minutes)} expedition: back in **${timeLeft(t.ends_at).replace(' left', '')}**. Nobody can attack you, and hunting, raids, attacks and training wait until you're back. Coming home early keeps ${v.recall_pct}% of what's been found, with no refund.`)
  } else {
    e.setDescription(`Go away for a while and come back with herbs for alchemy, silver, experience and sometimes a crate. Nobody can attack you while you're away, but you can't hunt, raid, attack or train. ${v.gold_per_hour} gold an hour, or silver at ${n(v.gold_price)} per gold.`)
      .addFields({
        name: 'Lengths',
        value: v.durations.map((d: any) => `**${lengthLabel(d.minutes)}** · 🟡 ${n(d.gold)} or 🪙 ${n(d.silver)}${d.discount_pct ? ` · ${d.discount_pct}% off` : ''}${d.crate_pct ? ` · ${d.crate_pct}% crate` : ''}`).join('\n'),
      })
    if (v.cannot_start) e.setFooter({ text: v.cannot_start })
  }
  if (v.recent?.length) e.addFields({ name: 'Last trips', value: v.recent.slice(0, 3).map((r: any) => `${lengthLabel(r.minutes)}${r.status === 'recalled' ? ' (home early)' : ''}: ${r.rewards ? rewardsLine(r.rewards) : ''}`).join('\n').slice(0, 1024) })
  return e
}

/** Alchemy: elixirs at work, what you can brew, and your reagents. */
export function alchemyEmbed(v: any): EmbedBuilder {
  const buffs = v.buffs.filter((b: any) => Date.parse(b.ends_at) > Date.now())
  const ready = v.recipes.filter((r: any) => !r.locked)
  const recipe = (r: any) => `${r.can_brew ? '✅' : '▫️'} **${esc(r.item?.name ?? r.key)}**${r.held ? ` ×${r.held}` : ''} · ${(r.item?.effect_lines ?? []).slice(0, -1).join(', ')} · ${lengthLabel(r.minutes)}\n   ${r.reagents.map((x: any) => `${esc(x.item?.name ?? x.key)} ${x.held}/${x.quantity}`).join(', ')}${r.silver ? `, 🪙 ${n(r.silver)}` : ''}`
  let list = ''
  for (const r of ready) {
    const next = (list ? list + '\n' : '') + recipe(r)
    if (next.length > 3500) break
    list = next
  }
  const held = v.reagents.filter((r: any) => r.held > 0).map((r: any) => `🌿 ${esc(r.item.name)} ×${r.held}`)
  return new EmbedBuilder().setTitle('🧪 Alchemy').setColor(0x3ddc84)
    .setDescription(list || 'No recipes yet.')
    .addFields(
      { name: `Elixirs at work (${buffs.length}/${v.max_active})`, value: buffs.length ? buffs.map((b: any) => `**${esc(b.item.name)}** · ${b.effect_lines.join(', ')} · ${timeLeft(b.ends_at)}`).join('\n').slice(0, 1024) : 'None.' },
      { name: 'Your reagents', value: (held.join(' · ') || 'None yet. Pets bring herbs home from missions; expeditions find the rare ones.').slice(0, 1024) },
    )
    .setFooter({ text: '/alchemy action:Brew recipe:… · /alchemy action:Drink recipe:…' })
}
