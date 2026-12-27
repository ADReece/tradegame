import { describe, expect, it } from 'vitest'
import { byName, type Ctx } from './commands.js'

const soon = new Date(Date.now() + 3 * 3600000).toISOString()
const expeditions = {
  durations: [{ minutes: 480, gold: 360, silver: 54000, discount_pct: 10, crate_pct: 20 }],
  gold_per_hour: 50, gold_price: 150, current: null, recent: [], cannot_start: null, recall_pct: 50, reagent_tier: 1,
}
const might = { id: 40, name: 'Elixir of Might', effect_lines: ['+8% attack', 'For 1 hour after drinking'] }
const alchemy = {
  recipes: [
    { key: 'elixir_might', item: might, level: 1, silver: 40, minutes: 60, locked: false, can_brew: 2, held: 1, reagents: [{ key: 'silverleaf', item: { name: 'Silverleaf' }, quantity: 3, held: 6 }] },
    { key: 'elixir_warding', item: { id: 41, name: 'Warding Draught', effect_lines: [] }, level: 65, silver: 1200, minutes: 180, locked: true, can_brew: 0, held: 0, reagents: [] },
  ],
  reagents: [{ item: { name: 'Silverleaf' }, held: 6, tier: 1, expedition_only: false, min_minutes: null }],
  buffs: [{ item: might, effect_lines: ['+8% attack'], ends_at: soon }], max_active: 3, tier: 1, tier_levels: { 1: 1, 2: 30, 3: 65 },
}

function fakeCtx() {
  const calls: [string, string, unknown][] = []
  const ctx: Ctx = {
    discordId: '1',
    api: {
      async call(_id: string, method: string, path: string, body?: unknown) {
        calls.push([method, path, body])
        if (path === '/expedition' && method === 'GET') return expeditions
        if (path === '/expedition/home') return { rewards: { silver: 1774, xp: 4004, items: { 5: 15 }, item_names: { 5: 'Silverleaf' }, recalled: false }, expeditions }
        if (path === '/alchemy') return alchemy
        if (path === '/alchemy/brew') return { alchemy, log: [{ message: 'You brew 2× Elixir of Might for 80 silver.' }] }
        return { log: [{ message: 'You drink Elixir of Might: +8% attack for 1 hour.' }], character: {} }
      },
    } as any,
  }
  return { ctx, calls }
}

describe('/expedition', () => {
  const cmd = byName.get('expedition')!
  it('sets off, paying in silver, and comes home', async () => {
    const { ctx, calls } = fakeCtx()
    expect((await cmd.run(ctx, {})).embeds![0].toJSON().fields![0].value).toContain('**8 hours** · 🟡 360 or 🪙 54,000 · 10% off')
    expect((await cmd.run(ctx, { action: 'start', length: 480, pay: 'silver' })).content).toContain('8 hours expedition')
    expect((await cmd.run(ctx, { action: 'home' })).content).toContain('15× Silverleaf')
    await cmd.run(ctx, { action: 'early' })
    expect(calls.filter((c) => c[0] === 'POST')).toEqual([
      ['POST', '/expedition', { minutes: 480, currency: 'silver' }],
      ['POST', '/expedition/home', { early: false }],
      ['POST', '/expedition/home', { early: true }],
    ])
  })
})

describe('/alchemy', () => {
  const cmd = byName.get('alchemy')!
  it('offers only unlocked recipes, and only held ones to drink', async () => {
    const { ctx } = fakeCtx()
    expect((await cmd.autocomplete!(ctx, { name: 'recipe', value: '' }, { action: 'brew' })).map((c) => c.value)).toEqual(['elixir_might'])
    expect((await cmd.autocomplete!(ctx, { name: 'recipe', value: '' }, { action: 'drink' }))[0].name).toBe('Elixir of Might ×1')
  })
  it('brews and drinks', async () => {
    const { ctx, calls } = fakeCtx()
    expect((await cmd.run(ctx, { action: 'brew', recipe: 'elixir_might', quantity: 2 })).content).toContain('You brew 2×')
    expect((await cmd.run(ctx, { action: 'drink', recipe: 'elixir_might' })).content).toContain('+8% attack')
    expect(calls.filter((c) => c[0] === 'POST')).toEqual([
      ['POST', '/alchemy/brew', { recipe: 'elixir_might', quantity: 2 }],
      ['POST', '/inventory/40/use', undefined],
    ])
    const embed = (await cmd.run(ctx, {})).embeds![0].toJSON()
    expect(embed.description).toContain('Elixir of Might')
    expect(embed.description).not.toContain('Warding')
    expect(embed.fields![0].value).toContain('+8% attack')
  })
})
