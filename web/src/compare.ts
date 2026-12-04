// Item tooltips can compare an item with what you're wearing in its slot.
// On while the toggle is set (remembered), or while Shift is held.
import { computed, ref } from 'vue'
import type { GearSlot, Item } from './api/types'

const STORE = 'tip.compare'
function stored(): boolean {
  try { return localStorage.getItem(STORE) === '1' } catch { return false }
}
const pinned = ref(stored())
const shift = ref(false)
if (typeof window !== 'undefined') {
  window.addEventListener('keydown', (e) => { if (e.key === 'Shift') shift.value = true })
  window.addEventListener('keyup', (e) => { if (e.key === 'Shift') shift.value = false })
  window.addEventListener('blur', () => (shift.value = false))
}

export const comparePinned = computed(() => pinned.value)
export const comparing = computed(() => pinned.value || shift.value)
export function toggleCompare() {
  pinned.value = !pinned.value
  try { localStorage.setItem(STORE, pinned.value ? '1' : '0') } catch { /* private mode */ }
}

const SLOTS: Record<number, GearSlot[]> = { 1: ['weapon'], 2: ['shield'], 3: ['armour'], 4: ['pet'], 6: ['trinket', 'trinket2'] }

/** Gear slots an item of this slot is worn in (empty for anything that can't be worn). */
export const gearSlotsFor = (item: Pick<Item, 'slot' | 'use_action'>): GearSlot[] => (item.use_action === 'Wear' ? SLOTS[item.slot] ?? [] : [])

export const sameCopy = (a: Item, b: Item) => a.id === b.id && (a.plus ?? 0) === (b.plus ?? 0) && (a.suffix?.key ?? '') === (b.suffix?.key ?? '') && (a.pet_level ?? 1) === (b.pet_level ?? 1)

export type Stat = 'atk' | 'def' | 'hp'
export interface StatChange { stat: Stat; diff: number }

/** What wearing $item instead of $worn changes, stat by stat (only ones either has). */
export function statChanges(item: Pick<Item, Stat>, worn: Pick<Item, Stat> | null): StatChange[] {
  return (['atk', 'def', 'hp'] as const)
    .filter((s) => item[s] || worn?.[s])
    .map((s) => ({ stat: s, diff: (item[s] ?? 0) - (worn?.[s] ?? 0) }))
}
