import { describe, expect, it } from 'vitest'
import { byName, type Ctx } from './commands.js'

const view = {
  pets: [
    { where: 'worn', quantity: 1, item: { id: 7, name: 'Lost Puppy' }, plus: 0, pet_level: 2, pet_xp: 0, maxed: false, xp_next: 90, level_cost: 15 },
    { where: 'bags', quantity: 2, item: { id: 9, name: 'Fox Kit' }, plus: 1, pet_level: 1, pet_xp: 3, maxed: false, xp_next: 60, level_cost: 10 },
  ],
  missions: [{ id: 1, pet: { name: 'Fox Kit' }, minutes: 30, ends_at: new Date(Date.now() + 600000).toISOString(), status: 'away', rewards: null }],
  durations: [30, 60, 120, 240, 480, 720, 1440], max_missions: 3, max_level: 20, gold: 100,
}

function fakeCtx() {
  const calls: [string, string, unknown][] = []
  const ctx: Ctx = {
    discordId: '1',
    api: {
      async call(_id: string, method: string, path: string, body?: unknown) {
        calls.push([method, path, body])
        if (path === '/pets') return view
        if (path === '/pets/missions/collect') return { collected: [{ pet: { name: 'Fox Kit' }, rewards: { silver: 25, gold: 0, pet_xp: 66, items: { 5: 2 }, item_names: { 5: 'Health Potion' }, levels_gained: 1, pet_level: 2 } }], pets: view, character: { gold: 100 } }
        if (path === '/pets/level') return { levelled: { item: { name: 'Lost Puppy' }, to: 3, gold: 15 }, pets: view, character: { gold: 85 } }
        return { pets: view, character: { gold: 100 } }
      },
    } as any,
  }
  return { ctx, calls }
}

describe('/pets', () => {
  const pets = byName.get('pets')!
  it('lists pets for training and only bag pets for missions', async () => {
    const { ctx } = fakeCtx()
    expect((await pets.autocomplete!(ctx, { name: 'pet', value: '' }, { action: 'train' })).map((c) => c.value)).toEqual(['worn', '9:1:1:3'])
    expect((await pets.autocomplete!(ctx, { name: 'pet', value: '' }, { action: 'send' })).map((c) => c.value)).toEqual(['9:1:1:3'])
  })
  it('trains, sends and collects', async () => {
    const { ctx, calls } = fakeCtx()
    expect((await pets.run(ctx, { action: 'train', pet: 'worn' })).content).toContain('level **3**')
    await pets.run(ctx, { action: 'send', pet: '9:1:1:3', length: 1440 })
    const back = await pets.run(ctx, { action: 'collect' })
    expect(back.content).toContain('2× Health Potion')
    expect(back.content).toContain('now **Lv 2**')
    expect(calls.filter((c) => c[0] === 'POST')).toEqual([
      ['POST', '/pets/level', { slot: 'pet' }],
      ['POST', '/pets/missions', { item_id: 9, plus: 1, pet_level: 1, pet_xp: 3, minutes: 1440 }],
      ['POST', '/pets/missions/collect', undefined],
    ])
    expect((await pets.run(ctx, {})).embeds![0].toJSON().fields![0].value).toContain('Fox Kit · 10m left')
  })
})
