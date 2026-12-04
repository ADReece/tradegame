// The loot celebration that floats over every page, for drops whose card may
// not stay on screen (a boss that falls on your strike leaves its card).
import { ref } from 'vue'
import type { Item, LogEvent } from './api/types'

export interface LootShow { key: number; log: LogEvent[]; items: Item[]; from?: string }
export const lootShow = ref<LootShow | null>(null)
let timer: number | undefined

/** Celebrates the loot in $log, if any. */
export function showLoot(log: LogEvent[], items: Item[], from?: string) {
  if (!log.some((e) => typeof e.data.item_id === 'number')) return
  lootShow.value = { key: Date.now(), log, items, from }
  clearTimeout(timer)
  timer = window.setTimeout(hideLoot, 8000)
}
export function hideLoot() {
  lootShow.value = null
  clearTimeout(timer)
}
