import { describe, expect, it } from 'vitest'
import { bar, crateEmbed, encounterEmbed, esc, fightsEmbed, huntEmbed, logText, itemLine, linkedItemEmbed, partyEmbed } from './render.js'
import { formatChat } from './relay.js'
import { attackedMessage, incomingMessage, inviteMessage } from './alerts.js'
import { settleAttack } from './commands.js'
import { safely } from './respond.js'
import { GameError } from './api.js'

describe('render', () => {
  it('draws bars', () => {
    expect(bar(5, 10)).toBe('█████░░░░░')
    expect(bar(50, 10)).toBe('██████████')
    expect(bar(0, 0)).toBe('░░░░░░░░░░')
  })
  it('escapes markdown and mentions in player text', () => {
    expect(esc('**bold** @everyone')).toBe('\\*\\*bold\\*\\* @​everyone')
  })
  it('shortens long fight logs', () => {
    const log = Array.from({ length: 20 }, (_, i) => ({ type: 'round', message: `hit ${i}`, data: { round: i + 1 } }))
    const text = logText(log, 8)
    expect(text.split('\n')).toHaveLength(9)
    expect(text).toContain('… 12 more rounds …')
    expect(text).toContain('`R20` hit 19')
  })
  it('describes items', () => {
    expect(itemLine({ name: 'Iron Sword', slot: 1, rarity: 1, rarity_name: 'Common', slot_name: 'Weapon', atk: 6, def: 1, hp: 0 }, 2)).toBe('🗡️ **Iron Sword** ×2 · Common Weapon · +6 atk, +1 def')
  })
})

describe('crates', () => {
  const pet = { id: 1, name: 'Sunfire Fox', rarity: 5, rarity_name: 'Legendary', slot: 4, slot_name: 'Pet', atk: 5, def: 5, hp: 40, effect_lines: ['+15% silver from hunts'] }
  const pin = { id: 2, name: 'Cracked Mirror', rarity: 2, rarity_name: 'Uncommon', slot: 6, slot_name: 'Trinket', atk: 0, def: 0, hp: 0, effect_lines: [] }
  it('lists every prize, grouped and rarest first', () => {
    const e = crateEmbed({ item: pet, items: [pin, pet, pin], pity: 0, pity_max: 40, crates_left: 2, keys_left: 1 }).toJSON()
    expect(e.title).toBe('📦 Opened 3: best was Sunfire Fox!')
    expect(e.fields?.[0].value.split('\n')).toEqual(['🐾 **Sunfire Fox** · Legendary Pet · +5 atk, +5 def, +40 hp', '💍 **Cracked Mirror** ×2 · Uncommon Trinket'])
    expect(e.footer?.text).toBe('Pity 0/40 · 2 crates and 1 keys left')
  })
  it('a single crate has no list', () => {
    expect(crateEmbed({ item: pin, items: [pin], pity: 3, pity_max: 40 }).toJSON().fields).toBeUndefined()
  })
})

describe('relay', () => {
  it('never relays whispers and escapes chat', () => {
    expect(formatChat({ from: 'Bob', system: false, whisper: true, text: 'secret' })).toBeNull()
    expect(formatChat({ from: 'Bob', system: false, whisper: false, text: 'hi @here' })).toBe('**Bob**: hi @​here')
    expect(formatChat({ from: null, system: true, whisper: false, text: 'Raid!' })).toBe('📣 Raid!')
    expect(formatChat({ from: null, system: true, whisper: false, text: '🔨 smith upgraded their Iron Sword +11!', links: [{ text: 'smith' }, { text: 'Iron Sword +11' }] })).toBe('📣 🔨 **smith** upgraded their **Iron Sword +11**!')
  })
})

describe('errors', () => {
  it('turns game rule errors into a private warning', async () => {
    const r = await safely(async () => { throw new GameError(422, 'You are too tired to fight.') })
    expect(r).toMatchObject({ content: '⚠️ You are too tired to fight.', ephemeral: true })
  })
  it('offers a link button when the Discord account is not linked', async () => {
    const r = await safely(async () => { throw new GameError(403, 'not linked', 'https://game.example/login?discord=1') })
    expect(r.components?.[0].toJSON().components[0]).toMatchObject({ url: 'https://game.example/login?discord=1' })
  })
})

describe('attack alerts', () => {
  it('DMs a Counter button while an attack is coming in', () => {
    const m = incomingMessage({ id: 7, attacker: 'Bully', attacker_level: 10, resolves_at: '2026-12-03T12:00:10Z', counter_atk_pct: 10 })
    expect(m.content).toContain('**Bully** (level 10) is attacking you')
    expect(m.content).toContain(`<t:${Date.parse('2026-12-03T12:00:10Z') / 1000}:R>`)
    expect(m.components[0].toJSON().components.map((b: any) => b.custom_id)).toEqual(['counter:7'])
  })
  it('then shows how it went, without buttons', () => {
    const a = { id: 1, attacker: 'Bully', attacker_level: 10, outcome: 'lost', silver: 150, rating_change: -12, countered: false, pending_id: 7 }
    const m = attackedMessage(a)
    expect(m.embeds[0].toJSON().title).toBe('⚔️ Bully attacked you')
    expect(m.embeds[0].toJSON().description).toContain('-150')
    expect(m.components).toEqual([])
    const won = attackedMessage({ ...a, countered: true, outcome: 'won', rating_change: 12 }).embeds[0].toJSON()
    expect(won.title).toBe('⚔️ Bully attacked you and you countered')
    expect(won.description).toContain('You won')
  })
})

describe('attacking someone who can counter', () => {
  it('waits out their window, then asks for the result', async () => {
    const calls: string[] = []
    const replies = [{ pending: { id: 3, resolves_at: new Date(Date.now() + 10_000).toISOString() } }, { outcome: 'win', countered: false, log: [] }]
    const ctx: any = { discordId: 'u', api: { call: async (_d: string, method: string, path: string) => (calls.push(`${method} ${path}`), replies.shift()) } }
    const waits: number[] = []
    const r = await settleAttack(ctx, { pending: { id: 3, resolves_at: new Date(Date.now() + 10_000).toISOString() } }, async (ms) => void waits.push(ms))
    expect(r.outcome).toBe('win')
    expect(calls).toEqual(['POST /attacks/3/resolve', 'POST /attacks/3/resolve'])
    expect(waits[0]).toBeGreaterThan(9_000)
    // A fight with no window comes straight back.
    expect(await settleAttack(ctx, { outcome: 'loss' }, async () => { throw new Error('no wait') })).toEqual({ outcome: 'loss' })
  })
})

describe('loot announcements', () => {
  const item = { name: 'Ember Drake', rarity: 5, rarity_name: 'Legendary', slot_name: 'Pet', atk: 12, def: 0, hp: 40, effect_lines: ['+5% crit'], description: null }
  it('bolds the linked item in the relayed line', () => {
    expect(formatChat({ from: null, system: true, whisper: false, text: '✨ Bob pulled a Legendary Ember Drake from a Hunter\'s Cache!', item })).toBe('📣 ✨ Bob pulled a Legendary **Ember Drake** from a Hunter\'s Cache!')
  })
  it('shows the item card in its rarity colour', () => {
    const e = linkedItemEmbed(item).toJSON()
    expect(e.title).toBe('Ember Drake')
    expect(e.color).toBe(0xff9f1c)
    expect(e.description).toContain('🗡️ +12 atk · ❤️ +40 HP')
    expect(e.description).toContain('+5% crit')
  })
})

describe('encounters and parties', () => {
  const enemy = { name: 'Old Treant', level: 8, rarity: 5, rarity_name: 'Legendary', zone: 'Fringe', hp: 240, atk: 19, def: 10 }
  const character = { level: 2, hp: 50, max_hp: 106, atk: 2, def: 3, energy: 90, max_energy: 100, silver: 5 }
  const encounter = { enemy, hp: 96, max_hp: 240, is_public: false, can_call_help: true, can_fight: true, reason: null, odds: { win: 10, loss: 90, draw: 0, simulations: 200 }, energy: { win: 5, loss: 8, flee: 2 },
    fighters: [{ name: 'rival', level: 1, hp: 14, max_hp: 106, damage: 144, is_finder: true }, { name: 'hero', level: 2, hp: 50, max_hp: 106, damage: 0, is_finder: false }] }
  it('shows a shared, wounded enemy with who is fighting it', () => {
    const e = encounterEmbed({ encounter, character }).toJSON()
    expect(e.title).toBe('Fighting together: Old Treant')
    expect(e.fields?.find((f) => f.name === 'Its health')?.value).toContain('96/240')
    expect(e.fields?.find((f) => f.name === 'Fighters')?.value).toContain('**rival** Lv 1 · ❤️ 14/106 · 144 dmg · found it')
  })
  it('says the enemy is still standing after a loss', () => {
    const e = huntEmbed({ outcome: 'loss', enemy, rounds: 5, log: [{ type: 'loss', message: 'Defeat.', data: {} }], rewards: {}, character, encounter: { hp: 91, max_hp: 240 } }).toJSON()
    expect(e.title).toBe('Beaten back: Old Treant')
    expect(e.fields?.find((f) => f.name === 'Still standing')?.value).toContain('91/240')
  })
  it('lists fights to join', () => {
    expect(fightsEmbed([]).toJSON().description).toContain('Nobody needs help')
    expect(fightsEmbed([{ id: 1, enemy, hp: 10, max_hp: 20, fighters: ['rival'], party: true }]).toJSON().description).toContain('**Old Treant** · Legendary Lv 8 · party')
  })
  it('shows the party and invites', () => {
    expect(partyEmbed({ party: null, invites: [] }).toJSON().title).toBe('No party')
    const e = partyEmbed({ party: { members: [{ name: 'rival', level: 1, hp: 1, max_hp: 2, is_leader: true, online: true, fighting: { enemy: 'Old Treant', hp_pct: 40 } }], max_size: 5, share_offline_pct: 60, share_online_pct: 10, boon_pct: 10, boon: { atk: 3, def: 2, hp: 40 }, invited: ['hero'] }, invites: [] }).toJSON()
    expect(e.title).toBe('Party · 1/5')
    expect(e.description).toContain('🟢 **rival** 👑 · Lv 1 · ❤️ 1/2 · fighting Old Treant (40%)')
    expect(inviteMessage({ id: 7, from: 'rival' }).components[0].toJSON().components.map((b: any) => b.custom_id)).toEqual(['party:accept:7', 'party:decline:7'])
  })
})
