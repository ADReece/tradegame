import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import StatBar from '../components/StatBar.vue'
import BattleLog from '../components/BattleLog.vue'
import ItemTag from '../components/ItemTag.vue'
import type { Item } from '../api/types'

const sword: Item = { id: 1, key: 'iron_sword', plus: 0, suffix: null, display_name: '<b>Iron</b> Sword', reforgeable: true, name: '<b>Iron</b> Sword', rarity: 1, rarity_name: 'Common', slot: 1, slot_name: 'Weapon', level_req: 5, requirement: 'atk', atk: 6, def: 1, hp: 4, use_action: 'Wear', effects: {}, effect_lines: [], description: null, crate_tier: null, source: 'drop', sell_value: 23 }

describe('components', () => {
  it('StatBar fills proportionally and never overflows', () => {
    const w = mount(StatBar, { props: { cur: 150, max: 100, kind: 'hp' } })
    expect(w.find('.bar-fill').attributes('style')).toContain('width: 100%')
  })
  it('BattleLog maps event types to log styles and shows rounds', () => {
    const w = mount(BattleLog, { props: { events: [{ type: 'round', message: 'You hit for 3.', data: { round: 2 } }, { type: 'win', message: 'Victory!', data: {} }] } })
    expect(w.findAll('.log-line')[0].classes()).toContain('log-enemy-hit')
    expect(w.text()).toContain('R2 You hit for 3.')
  })
  it('ItemTag renders names as text and flags unmet requirements', () => {
    setActivePinia(createPinia())
    const w = mount(ItemTag, { props: { item: sword } })
    expect(w.html()).not.toContain('<b>Iron</b>')
    expect(w.find('.item-name').text()).toBe('<b>Iron</b> Sword')
    expect(w.find('.tip-req').text()).toBe('Requires 5 attack')
  })
  it('ItemTag keeps a reforged suffix in the item colour but still names its rarity and bonuses', () => {
    setActivePinia(createPinia())
    const suffix = { key: 'bear', name: 'of the Bear', rarity: 3, rarity_name: 'Rare', stats: { hp: 3 }, effects: {}, lines: ['+3 HP'] }
    const w = mount(ItemTag, { props: { item: { ...sword, name: 'Iron Sword', display_name: 'Iron Sword of the Bear', suffix } } })
    expect(w.find('.item-name').text()).toBe('Iron Sword of the Bear')
    expect(w.find('.item-name .sfx').classes()).not.toContain('r3')
    expect(w.find('.tip-sfx').classes()).not.toContain('r3')
    expect(w.find('.tip-sfx').text()).toContain('Rare suffix: of the Bear')
    expect(w.find('.tip-sfx').text()).toContain('+3 HP')
  })
})
