import { describe, expect, it, vi } from 'vitest'
import type { GameApi } from './api.js'
import { GuildChannels } from './guilds.js'
import { postAll } from './relay.js'
import { startRaidPosts } from './raidposts.js'
import { inviteUrl, missingPermissions, setupCommand } from './setup.js'

const g = (id: string, chat = false) => ({ guild_id: id, guild_name: `Server ${id}`, channel_id: `c${id}`, world_chat: chat })

function fakeApi(rows: any[]) {
  const calls: any[] = []
  const api: GameApi = {
    call: async () => ({}),
    system: async (method: string, path: string, body?: unknown) => {
      calls.push([method, path, body])
      return (method === 'GET' ? { guilds: rows } : {}) as any
    },
  }
  return { api, calls }
}

describe('server channels', () => {
  it('loads, saves and forgets each server\'s channel through the game API', async () => {
    const { api, calls } = fakeApi([g('1', true), g('2')])
    const store = new GuildChannels(api)
    await store.load()
    expect(store.all().map((x) => x.guild_id)).toEqual(['1', '2'])
    expect(store.forChat().map((x) => x.guild_id)).toEqual(['1'])
    await store.set(g('3'), '99')
    expect(calls.at(-1)).toEqual(['PUT', '/discord/guilds/3', { channel_id: 'c3', guild_name: 'Server 3', world_chat: false, set_by: '99' }])
    await store.remove('1')
    expect(calls.at(-1)).toEqual(['DELETE', '/discord/guilds/1', undefined])
    expect(store.all().map((x) => x.guild_id)).toEqual(['2', '3'])
  })

  it('posts to every server and skips ones it cannot reach', async () => {
    const sent: string[] = []
    const client: any = {
      channels: {
        fetch: async (id: string) => (id === 'cgone' ? null : { send: async (m: any) => (id === 'cnoperm' ? Promise.reject(new Error('Missing Permissions')) : (sent.push(id), { channelId: id, m })) }),
      },
    }
    const err = vi.spyOn(console, 'error').mockImplementation(() => {})
    const out = await postAll(client, [g('a'), g('gone'), g('noperm'), g('b')].map((x) => ({ ...x, channel_id: `c${x.guild_id}` })), { content: 'hi' })
    expect(sent).toEqual(['ca', 'cb'])
    expect(out).toHaveLength(2)
    expect(err).toHaveBeenCalledTimes(2)
    err.mockRestore()
  })

  it('posts one card per server, then closes each with the loot', async () => {
    const handlers: Record<string, (e: any) => any> = {}
    const pusher = { subscribe: () => ({ bind: (ev: string, fn: any) => (handlers[ev] = fn) }) }
    const cards = ['s1', 's2'].map((id) => ({ channelId: id, edit: vi.fn(async () => {}), reply: vi.fn(async () => {}) }))
    const post = vi.fn(async () => cards as any)
    startRaidPosts(pusher, post, 'https://game.test')
    const raid = { id: 9, kind: 'world', label: 'World boss', boss: { name: 'Gorehorn', level: 30 }, hp: 100, max_hp: 100, status: 'active', ends_at: '2026-12-05T00:00:00Z', participants: 0, leaderboard: [] }
    await handlers['raid.spawned']({ raid })
    expect(post).toHaveBeenCalledTimes(1)
    await handlers['raid.slain']({ raid: { ...raid, hp: 0, status: 'slain', participants: 1 }, loot: [{ rank: 1, name: 'swoopy', damage: 100, silver: 5, xp: 6, items: [] }] })
    for (const c of cards) {
      expect(c.edit).toHaveBeenCalledWith(expect.objectContaining({ components: [] }))
      expect((c.reply.mock.calls[0] as any)[0].embeds[0].toJSON().title).toContain('has fallen')
    }
    // A boss the bot never saw spawn (e.g. after a restart) still gets its result posted.
    await handlers['raid.escaped']({ raid: { ...raid, id: 10, status: 'expired' } })
    expect(post).toHaveBeenCalledTimes(2)
    expect((post.mock.calls[1] as any)[0].content).toContain('escaped')
  })

  it('/setup is for server managers only and names missing channel permissions', () => {
    const json = setupCommand.data.toJSON() as any
    expect(json.default_member_permissions).toBe('32') // Manage Server
    expect(json.options.map((o: any) => o.name)).toEqual(['channel', 'off', 'show'])
    expect(missingPermissions((f) => f !== 'SendMessages')).toEqual(['Send Messages'])
    expect(missingPermissions(() => true)).toEqual([])
    expect(inviteUrl('123')).toBe('https://discord.com/oauth2/authorize?client_id=123&scope=bot+applications.commands&permissions=84992')
  })
})
