import { describe, expect, it } from 'vitest'
import { applyUpdate, isRaidChatLine, raidPostMessage } from './raidposts.js'
import { raidLootEmbed } from './render.js'
import { formatChat } from './relay.js'

const raid = (over: any = {}) => ({
  id: 7, kind: 'daily', label: 'Daily raid', title: 'Daily raid: Barrowdeep (levels 1–20)', stage: 2, stage_count: 3, boss: { name: 'Gorehorn', level: 30 }, hp: 4000, max_hp: 10000, status: 'active',
  starts_at: '2026-12-02T12:00:00Z', ends_at: '2026-12-02T13:00:00Z', participants: 3, leaderboard: [{ name: 'swoopy', damage: 6000, hits: 4 }], ...over,
})

describe('raid posts', () => {
  it('posts a live raid with its health, a Strike button and a link to the game', () => {
    const m = raidPostMessage(raid(), 'https://game.test')
    const e = m.embeds[0].toJSON()
    expect(m.content).toContain('Daily raid: Barrowdeep (levels 1–20) has begun!** 3 bosses')
    expect(e.title).toBe('⚔️ Daily raid: Barrowdeep (levels 1–20)')
    expect(e.description).toContain('Boss 2 of 3: **Gorehorn**')
    expect(e.description).toContain('**4,000** / 10,000 HP')
    expect(e.fields?.map((f) => f.name)).not.toContain('Your damage')
    expect(e.fields?.find((f) => f.name === 'Escapes')?.value).toBe(`<t:${Date.parse('2026-12-02T13:00:00Z') / 1000}:R>`)
    const buttons = m.components[0].toJSON().components as any[]
    expect(buttons[0].custom_id).toBe('strike:7')
    expect(buttons[1].url).toBe('https://game.test/raids')
  })
  it('sends the world boss link to the Hunt page and drops the buttons once it is over', () => {
    const live = raidPostMessage(raid({ kind: 'world', label: 'World boss' }), 'https://game.test')
    expect((live.components[0].toJSON().components as any[])[1].url).toBe('https://game.test/hunt#world-boss')
    const dead = raidPostMessage(raid({ kind: 'world', label: 'World boss', status: 'slain', hp: 0 }), 'https://game.test')
    expect(dead.components).toEqual([])
    expect(dead.embeds[0].toJSON().fields?.find((f) => f.name === 'Status')?.value).toBe('🏆 Slain')
  })
  it('folds health pings into the card', () => {
    expect(applyUpdate(raid(), { hp: 1200, maxHp: 10000, status: 'active', participants: 5 })).toMatchObject({ hp: 1200, participants: 5, boss: { name: 'Gorehorn' } })
  })
  it('moves the card on to the next boss when one falls', () => {
    const next = applyUpdate(raid(), { hp: 9000, maxHp: 9000, status: 'active', participants: 5, stage: 3, stageCount: 3, boss: { name: 'The Barrow King', level: 17 } })
    expect(next).toMatchObject({ stage: 3, stage_count: 3, hp: 9000, boss: { name: 'The Barrow King', level: 17 } })
    expect(raidPostMessage(next, '').embeds[0].toJSON().description).toContain('Boss 3 of 3: **The Barrow King**')
  })
  it('lists who got what when the boss falls', () => {
    const e = raidLootEmbed(raid({ status: 'slain', hp: 0, participants: 4 }), [
      { rank: 1, name: 'swoopy', damage: 6000, silver: 25000, xp: 900, items: [{ name: 'Gilded Chest', quantity: 1 }, { name: 'Cache Key', quantity: 2 }] },
      { rank: 2, name: 'thefisk', damage: 4000, silver: 18000, xp: 600, items: [{ name: 'Void Coffer', quantity: 1 }] },
    ]).toJSON()
    expect(e.title).toBe('🏆 Daily raid: Barrowdeep (levels 1–20) is cleared!')
    expect(e.description).toContain('🥇 **swoopy** · 6,000 dmg')
    expect(e.description).toContain('Gilded Chest, 2× Cache Key')
    expect(e.description).toContain('🥈 **thefisk**')
    expect(e.description).toContain('…and 2 more raiders')
  })
  it('keeps raid chat lines out of the chat relay, since the posts cover them', () => {
    expect(isRaidChatLine('🌍 A world boss has appeared: Gorehorn (Lv 30).')).toBe(true)
    expect(isRaidChatLine('⚔ Daily raid has begun: Gorehorn (Lv 30) has appeared!')).toBe(true)
    expect(formatChat({ from: null, system: true, whisper: false, text: '🏆 Daily raid: Gorehorn has been slain by 3 raiders.' })).toBeNull()
    expect(isRaidChatLine('🏆 Daily raid: Barrowdeep (levels 1–20) is cleared: all 3 bosses slain by 4 raiders.')).toBe(true)
    expect(formatChat({ from: null, system: true, whisper: false, text: '✨ swoopy pulled a Legendary Sunfire Fox!' })).not.toBeNull()
  })
})
