import { describe, expect, it } from 'vitest'
import { copyFields, copyKey, copyName, glyph, n, parseCopyKey, rarityClass, timeUntil } from '../format'

describe('format', () => {
  it('formats numbers with thousands separators', () => expect(n(1234567)).toBe('1,234,567'))
  it('clamps rarity classes', () => {
    expect(rarityClass(9)).toBe('r6')
    expect(rarityClass(-1)).toBe('r0')
  })
  it('maps slots to glyphs', () => expect(glyph({ slot: 4 })).toBe('pet'))
  it('counts down', () => {
    const now = Date.parse('2026-12-01T12:00:00Z')
    expect(timeUntil('2026-12-01T15:12:00Z', now)).toBe('3h 12m')
    expect(timeUntil('2026-12-01T12:00:45Z', now)).toBe('45s')
    expect(timeUntil('2026-12-01T11:00:00Z', now)).toBe('now')
    expect(timeUntil('2026-12-03T13:00:00Z', now)).toBe('2d 1h')
  })
  it('keeps reforged copies apart from plain ones', () => {
    const plain = { id: 7, name: 'Iron Sword', display_name: 'Iron Sword', plus: 2, pet_level: null, pet_xp: null, suffix: null }
    const bear = { ...plain, display_name: 'Iron Sword of the Bear', suffix: { key: 'bear' } }
    expect(copyKey(plain)).not.toBe(copyKey(bear))
    expect(parseCopyKey(copyKey(bear))).toEqual({ item_id: 7, plus: 2, pet_level: 1, pet_xp: 0, suffix: 'bear' })
    expect(parseCopyKey('7:2').suffix).toBeNull()
    expect(copyFields(plain).suffix).toBeNull()
    expect(copyFields(bear).suffix).toBe('bear')
    expect(copyName(bear)).toBe('Iron Sword of the Bear +2')
  })
})
