import { computed, reactive, type Ref } from 'vue'
import { copyFields, copyKey } from './format'
import type { InventoryRow } from './api/types'

/**
 * Picking several bag rows for one batch action (sell, salvage). qty: how many
 * of a picked row to include; value: what one is worth.
 */
export function useBatch(rows: Ref<InventoryRow[]>, qty: (r: InventoryRow) => number, value: (r: InventoryRow) => number) {
  const picked = reactive<Record<string, true>>({})
  const isPicked = (r: InventoryRow) => !!picked[copyKey(r.item)]
  const chosen = computed(() => rows.value.filter(isPicked).map((row) => ({ row, qty: qty(row) })).filter((c) => c.qty > 0))
  const count = computed(() => chosen.value.reduce((s, c) => s + c.qty, 0))
  const total = computed(() => chosen.value.reduce((s, c) => s + c.qty * value(c.row), 0))
  const rarest = computed(() => chosen.value.reduce((m, c) => Math.max(m, c.row.item.rarity), 0))
  function toggle(r: InventoryRow) {
    const k = copyKey(r.item)
    if (picked[k]) delete picked[k]
    else picked[k] = true
  }
  function pick(test: (r: InventoryRow) => boolean) {
    for (const r of rows.value) if (test(r)) picked[copyKey(r.item)] = true
  }
  function clear() {
    for (const k of Object.keys(picked)) delete picked[k]
  }
  const payload = () => chosen.value.map(({ row, qty }) => ({ item_id: row.item.id, quantity: qty, ...copyFields(row.item) }))
  return { isPicked, chosen, count, total, rarest, toggle, pick, clear, payload }
}
