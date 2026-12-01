import { describe, expect, it } from 'vitest'
import { byName, type Ctx } from './commands.js'

function fakeCtx() {
  const calls: [string, string, unknown][] = []
  const ctx: Ctx = {
    discordId: '1',
    api: {
      async call(_id: string, method: string, path: string, body?: unknown) {
        calls.push([method, path, body])
        if (path === '/admin') return { players: [{ name: 'swoopy', level: 9, hp: 10, max_hp: 429 }, { name: 'thefisk', level: 3, hp: 1, max_hp: 80 }], giftables: [{ key: 'gold', name: 'Gold' }, { key: 'key_cache', name: 'Cache Key' }, { key: 'crate_void', name: 'Voidbound Cache' }] }
        return { message: `done ${path}` }
      },
    } as any,
  }
  return { ctx, calls }
}

describe('/admin', () => {
  const admin = byName.get('admin')!
  it('heals and gives through the admin API', async () => {
    const { ctx, calls } = fakeCtx()
    expect((await admin.run(ctx, { action: 'heal', player: 'swoopy' })).content).toBe('✅ done /admin/heal')
    await admin.run(ctx, { action: 'give', player: 'swoopy', what: 'key_cache', amount: 3 })
    await admin.run(ctx, { action: 'give', player: 'swoopy', what: 'gold' })
    expect(calls).toEqual([
      ['POST', '/admin/heal', { player: 'swoopy' }],
      ['POST', '/admin/give', { player: 'swoopy', what: 'key_cache', amount: 3 }],
      ['POST', '/admin/give', { player: 'swoopy', what: 'gold', amount: 1 }],
    ])
  })
  it('asks what to give', async () => {
    const { ctx, calls } = fakeCtx()
    expect((await admin.run(ctx, { action: 'give', player: 'swoopy' })).content).toContain('what')
    expect(calls).toHaveLength(0)
  })
  it('autocompletes players and gifts', async () => {
    const { ctx } = fakeCtx()
    expect((await admin.autocomplete!(ctx, { name: 'player', value: 'swo' }, {})).map((c) => c.value)).toEqual(['swoopy'])
    expect(await admin.autocomplete!(ctx, { name: 'what', value: 'cache' }, {})).toEqual([{ name: 'Cache Key', value: 'key_cache' }, { name: 'Voidbound Cache', value: 'crate_void' }])
  })
})
