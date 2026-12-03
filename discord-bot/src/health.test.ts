import { describe, expect, it, vi } from 'vitest'
import { ChannelWatch, checkChannel, describeProblem, problemFromError } from './health.js'
import { postAll } from './relay.js'

const g = (id: string, setBy: string | null = 'u1') => ({ guild_id: id, guild_name: `Server ${id}`, channel_id: `c${id}`, world_chat: false, set_by: setBy })
const discordError = (code: number) => Object.assign(new Error(`code ${code}`), { code })

function fakeClient(channels: Record<string, any>, owners: Record<string, string> = {}) {
  return {
    user: { id: 'bot' },
    channels: { fetch: async (id: string) => { const c = channels[id]; if (c instanceof Error) throw c; return c ?? null } },
    guilds: { cache: { get: (id: string) => (owners[id] ? { fetchOwner: async () => ({ id: owners[id] }) } : undefined) } },
  } as any
}
const channel = (lacking: string[] = [], sent: string[] = []) => ({
  permissionsFor: () => ({ has: (f: string) => !lacking.includes(f) }),
  send: async (m: any) => (sent.push(m.content), { m }),
})

describe('broken server channels', () => {
  it('tells deleted channels and missing permissions apart', async () => {
    const client = fakeClient({ cok: channel(), cperm: channel(['SendMessages', 'EmbedLinks']), cerr: discordError(10003), cflaky: new Error('socket hang up') })
    expect(await checkChannel(client, g('ok'))).toBeNull()
    expect(await checkChannel(client, g('gone'))).toEqual({ kind: 'deleted' })
    expect(await checkChannel(client, g('err'))).toEqual({ kind: 'deleted' })
    expect(await checkChannel(client, g('perm'))).toEqual({ kind: 'permissions', missing: ['Send Messages', 'Embed Links'] })
    await expect(checkChannel(client, g('flaky'))).rejects.toThrow('socket hang up')
    expect(problemFromError(discordError(50001))).toEqual({ kind: 'permissions', missing: ['View Channel'] })
    expect(problemFromError(new Error('nope'))).toBeNull()
    expect(describeProblem(g('x'), { kind: 'deleted' })).toContain('deleted')
    expect(describeProblem(g('x'), { kind: 'permissions', missing: ['Send Messages'] })).toContain('**Send Messages** in <#cx>')
  })

  it('DMs whoever set the channel (or the owner) once a day, and again after it is fixed and breaks', async () => {
    const err = vi.spyOn(console, 'error').mockImplementation(() => {})
    const dms: [string, string][] = []
    let now = 0
    const client = fakeClient({ cperm: channel(['SendMessages']) }, { owned: 'owner9' })
    const watch = new ChannelWatch(client, async (to, text) => void dms.push([to, text]), () => now)
    await watch.checkAll([g('gone'), g('perm', 'u2'), g('owned', null)])
    expect(dms.map(([to]) => to)).toEqual(['u1', 'u2', 'owner9'])
    expect(dms[0][1]).toContain('**Server gone**')
    expect(watch.problem('gone')).toEqual({ kind: 'deleted' })

    now += 60 * 60_000 // an hour later: still broken, no repeat
    await watch.checkAll([g('gone')])
    expect(dms).toHaveLength(3)
    now += 24 * 60 * 60_000 // a day later: reminded
    await watch.checkAll([g('gone')])
    expect(dms).toHaveLength(4)

    watch.ok('gone') // fixed via /setup, then broken again: told straight away
    await watch.checkAll([g('gone')])
    expect(dms).toHaveLength(5)
    err.mockRestore()
  })

  it('a flaky lookup neither clears nor reports a problem', async () => {
    const dms: string[] = []
    const watch = new ChannelWatch(fakeClient({ cflaky: new Error('timeout') }), async (to) => void dms.push(to))
    await watch.checkAll([g('flaky')])
    expect(dms).toEqual([])
    expect(watch.problem('flaky')).toBeUndefined()
  })

  it('posting reports a channel that went away and skips it after', async () => {
    const err = vi.spyOn(console, 'error').mockImplementation(() => {})
    const sent: string[] = []
    const dms: string[] = []
    const client = fakeClient({ cok: channel([], sent), cnoperm: { send: async () => { throw discordError(50013) } } })
    const watch = new ChannelWatch(client, async (to) => void dms.push(to))
    await postAll(client, [g('ok'), g('gone'), g('noperm', 'u3')], { content: 'hi' }, watch)
    await new Promise((r) => setTimeout(r, 0))
    expect(sent).toEqual(['hi'])
    expect(dms.sort()).toEqual(['u1', 'u3'])
    expect(watch.problem('noperm')).toEqual({ kind: 'permissions', missing: [] })
    const fetch = vi.spyOn(client.channels, 'fetch')
    await postAll(client, [g('gone')], { content: 'again' }, watch)
    expect(fetch).not.toHaveBeenCalled()
    err.mockRestore()
  })
})
