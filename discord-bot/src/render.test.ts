import { describe, expect, it } from 'vitest'
import { bar, esc, logText, itemLine } from './render.js'
import { formatChat } from './relay.js'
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

describe('relay', () => {
  it('never relays whispers and escapes chat', () => {
    expect(formatChat({ from: 'Bob', system: false, whisper: true, text: 'secret' })).toBeNull()
    expect(formatChat({ from: 'Bob', system: false, whisper: false, text: 'hi @here' })).toBe('**Bob**: hi @​here')
    expect(formatChat({ from: null, system: true, whisper: false, text: 'Raid!' })).toBe('📣 Raid!')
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
