import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import StatBar from '../components/StatBar.vue'
import BattleLog from '../components/BattleLog.vue'
import ItemTag from '../components/ItemTag.vue'
import type { Item } from '../api/types'
import { useSession } from '../stores/session'
import { comparing, statChanges, toggleCompare } from '../compare'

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
  it('ItemTag shows base stats beside the upgrade bonus', () => {
    setActivePinia(createPinia())
    const w = mount(ItemTag, { props: { item: { ...sword, plus: 3, atk: 9, base: { atk: 6, def: 1, hp: 4 }, def: 2, hp: 6 } } })
    expect(w.find('.tip-stats').text()).toContain('+9 Atk (6 base + 3 from +3)')
    expect(w.find('.tip-stats').text()).toContain('+6 HP (4 base + 2 from +3)')
  })
  it('ItemTag compares with the gear worn in its slot when toggled', async () => {
    setActivePinia(createPinia())
    const session = useSession()
    const worn = { ...sword, id: 2, name: 'Old Club', display_name: 'Old Club', atk: 4, def: 3, hp: 4 }
    session.character = { level: 10, base: { atk: 10, def: 10 }, gear: { weapon: worn, shield: null, armour: null, pet: null, trinket: null, trinket2: null } } as never
    const w = mount(ItemTag, { props: { item: sword } })
    expect(w.find('.tip-diff').exists()).toBe(false)
    if (!comparing.value) await w.find('.tip-compare-toggle').trigger('click')
    expect(w.find('.tip-compare-vs').text()).toContain('Old Club')
    expect(w.findAll('.tip-diff').map((d) => d.text())).toEqual(['▲ +2 Atk', '▼ -2 Def', '= HP'])
    toggleCompare()
  })
  it('statChanges against an empty slot is all gain', () => {
    expect(statChanges({ atk: 5, def: 0, hp: 2 }, null)).toEqual([{ stat: 'atk', diff: 5 }, { stat: 'hp', diff: 2 }])
  })
})
