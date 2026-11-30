// Turns API responses into Discord embeds and text. Pure functions, unit tested.
import { EmbedBuilder } from 'discord.js'

export const RARITY_COLOURS = [0x8a93a6, 0xb8c0cc, 0x3ddc84, 0x3b9eff, 0xa970ff, 0xff9f1c, 0xff3b5c]
const SLOT_EMOJI: Record<number, string> = { 1: '🗡️', 2: '🛡️', 3: '🥋', 4: '🐾', 5: '🧪', 6: '💍', 7: '📦', 8: '🗝️' }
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
  return `${SLOT_EMOJI[item.slot] ?? '•'} **${esc(item.name)}**${q} · ${item.rarity ? item.rarity_name + ' ' : ''}${item.slot_name}${stats ? ` · ${stats}` : ''}${extra}`
}

export function characterEmbed(c: any): EmbedBuilder {
  const gear = Object.entries(c.gear as Record<string, any>)
    .map(([slot, it]) => `${slot[0].toUpperCase() + slot.slice(1)}: ${it ? `**${esc(it.name)}**` : '_empty_'}`)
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
    )
    .setFooter({ text: c.daily_available ? 'Your daily reward is ready: /daily' : 'Daily reward claimed' })
}

/** The last few log lines, trimmed to fit an embed description. */
export function logText(log: { type: string; message: string; data: any }[], max = 8): string {
  const lines = log.map((e) => (typeof e.data?.round === 'number' ? `\`R${e.data.round}\` ` : '') + e.message)
  const shown = lines.length > max ? [lines[0], `… ${lines.length - max} more rounds …`, ...lines.slice(-(max - 1))] : lines
  return shown.join('\n').slice(0, 3900)
}

export function huntEmbed(r: any): EmbedBuilder {
  const [title, colour] = OUTCOME[r.outcome as keyof typeof OUTCOME]
  const e = r.enemy
  const embed = new EmbedBuilder()
    .setTitle(`${title}: ${e.name}`)
    .setColor(colour)
    .setDescription(logText(r.log))
    .addFields({ name: 'Enemy', value: `${e.rarity_name} · level ${e.level} · ${e.zone}`, inline: true }, { name: 'Rounds', value: String(r.rounds), inline: true })
    .setFooter({ text: `❤️ ${n(r.character.hp)}/${n(r.character.max_hp)} · ⚡ ${r.character.energy}/${r.character.max_energy} · 🪙 ${n(r.character.silver)}` })
  if (r.outcome === 'win') embed.addFields({ name: 'Rewards', value: `🪙 ${n(r.rewards.silver)} silver · ✨ ${n(r.rewards.xp)} xp` + (Object.keys(r.rewards.items).length ? ` · ${Object.keys(r.rewards.items).length} item(s)` : ''), inline: false })
  return embed
}

export function fightEmbed(r: any, title: string): EmbedBuilder {
  const [label, colour] = OUTCOME[r.outcome as keyof typeof OUTCOME] ?? ['Result', 0x8a93a6]
  return new EmbedBuilder().setTitle(`${label}: ${title}`).setColor(colour).setDescription(logText(r.log))
}

export function raidEmbed(raid: any): EmbedBuilder {
  const left = Math.max(0, Math.floor((Date.parse(raid.ends_at) - Date.now()) / 60000))
  const top = raid.leaderboard.slice(0, 5).map((b: any, i: number) => `${i + 1}. ${esc(b.name)} · ${n(b.damage)}`).join('\n')
  return new EmbedBuilder()
    .setTitle(`${raid.kind === 'world' ? '🌍' : '⚔️'} ${raid.label}: ${raid.boss.name}`)
    .setColor(raid.kind === 'weekly' ? 0xa970ff : raid.kind === 'daily' ? 0xff9f1c : 0xff4d5e)
    .setDescription(`${bar(raid.hp, raid.max_hp, 16)}\n**${n(raid.hp)}** / ${n(raid.max_hp)} HP · level ${raid.boss.level}`)
    .addFields(
      { name: raid.status === 'active' ? (raid.kind === 'world' ? 'Ends in' : 'Escapes in') : 'Status', value: raid.status === 'active' ? (left >= 60 ? `${Math.floor(left / 60)}h ${left % 60}m` : `${left}m`) : raid.status, inline: true },
      { name: 'Raiders', value: String(raid.participants), inline: true },
      { name: 'Your damage', value: raid.my_hits ? `${n(raid.my_damage)} in ${raid.my_hits}` : '—', inline: true },
      ...(top ? [{ name: 'Leaderboard', value: top, inline: false }] : []),
    )
}
