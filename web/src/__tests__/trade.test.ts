import { describe, expect, it, vi, beforeEach } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import PlayerPicker from '../components/PlayerPicker.vue'
import TradePicker from '../components/TradePicker.vue'
import type { InventoryRow, Item, Player } from '../api/types'

const get = vi.fn()
vi.mock('../api/client', () => ({ get: (...a: unknown[]) => get(...a) }))

const player = (id: number, name: string): Player => ({ id, name, level: 5, rating: 1000, is_bot: false, shielded: false, shield_until: null, last_seen_at: null }) as unknown as Player
const item = (id: number, name: string, slot: number): Item => ({ id, key: null, plus: 0, suffix: null, display_name: name, reforgeable: false, name, rarity: 1, rarity_name: 'Common', slot, slot_name: 'x', level_req: 1, requirement: 'level', atk: 0, def: 0, hp: 0, use_action: 'None', effects: {}, effect_lines: [], description: null, crate_tier: null, source: 'drop', sell_value: 1 }) as Item
const row = (i: Item, tradeable: number): InventoryRow => ({ quantity: tradeable, plus: 0, pet_level: 1, pet_xp: 0, suffix: '', bound: 0, tradeable, item: i })

describe('trades', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    get.mockReset()
    vi.useFakeTimers()
  })

  it('PlayerPicker searches as you type and picks with the keyboard', async () => {
    get.mockResolvedValue({ players: [player(1, 'Zed'), player(2, 'Zedekiah')] })
    const w = mount(PlayerPicker, { props: { modelValue: '', 'onUpdate:modelValue': (v: string) => w.setProps({ modelValue: v }) } })
    const input = w.find('input')
    await input.setValue('ze')
    vi.advanceTimersByTime(200)
    await flushPromises()
    expect(get).toHaveBeenLastCalledWith('/trades/partners', { q: 'ze' })
    expect(w.findAll('[role=option]').map((o) => o.find('.sp-name').text())).toEqual(['Zed', 'Zedekiah'])
    await input.trigger('keydown', { key: 'ArrowDown' })
    await input.trigger('keydown', { key: 'Enter' })
    expect(w.props('modelValue')).toBe('Zedekiah')
    expect(w.find('[role=listbox]').exists()).toBe(false)
  })

  it('PlayerPicker shows a name picked from outside and un-picks when edited', async () => {
    get.mockResolvedValue({ players: [] })
    const w = mount(PlayerPicker, { props: { modelValue: '', 'onUpdate:modelValue': (v: string) => w.setProps({ modelValue: v }) } })
    await w.setProps({ modelValue: 'Bob' })
    expect((w.find('input').element as HTMLInputElement).value).toBe('Bob')
    await w.find('input').setValue('Bo')
    expect(w.props('modelValue')).toBe('')
  })

  it('TradePicker filters by name and kind and clamps quantities', async () => {
    const rows = [row(item(1, 'Iron Sword', 1), 1), row(item(2, 'Lost Puppy', 4), 2), row(item(3, 'Small Potion', 5), 9), row(item(4, 'Big Potion', 5), 3), row(item(5, 'Wood Shield', 2), 1)]
    const w = mount(TradePicker, { props: { rows, picked: { '3:0:1:0:': 2 }, label: 'to give' } })
    expect(w.findAll('.tp-tile')).toHaveLength(5)
    expect(w.findAll('.tp-tile.picked')).toHaveLength(1)
    await w.find('.tp-tools input').setValue('potion')
    expect(w.findAll('.tp-tile .item-name').map((e) => e.text())).toEqual(['Small Potion', 'Big Potion'])
    await w.find('.tp-tools input').setValue('')
    await w.findAll('.tp-kind').find((b) => b.text() === 'Gear')!.trigger('click')
    expect(w.findAll('.tp-tile')).toHaveLength(2)
    await w.find('.tp-tile').trigger('click')
    expect(w.emitted('set')![0]).toEqual(['1:0:1:0:', 1])
    await w.find('.tp-step input').setValue('7')
    expect(w.emitted('set')![1]).toEqual(['1:0:1:0:', 1])
  })
})
