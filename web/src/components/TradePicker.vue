<script setup lang="ts">
// One side of a new trade offer: filterable tiles of tradeable items, each with a quantity stepper.
import { computed, ref, watch } from 'vue'
import ItemArt from './ItemArt.vue'
import ItemTag from './ItemTag.vue'
import { copyKey, rarityClass } from '../format'
import type { InventoryRow } from '../api/types'

const props = defineProps<{ rows: InventoryRow[]; picked: Record<string, number>; label: string }>()
const emit = defineEmits<{ set: [key: string, quantity: number] }>()

const KINDS = [['all', 'All', []], ['gear', 'Gear', [1, 2, 3]], ['pet', 'Pets', [4]], ['trinket', 'Trinkets', [6]], ['potion', 'Potions', [5]], ['crate', 'Crates', [7]]] as const
const kind = ref<(typeof KINDS)[number][0]>('all')
const q = ref('')
// A new partner (or reloaded bags) starts unfiltered: their controls may be hidden.
watch(() => props.rows, () => { kind.value = 'all'; q.value = '' })
const kinds = computed(() => KINDS.filter(([k, , slots]) => k === 'all' || props.rows.some((r) => (slots as readonly number[]).includes(r.item.slot))))
const shown = computed(() => {
  const slots = KINDS.find(([k]) => k === kind.value)![2] as readonly number[]
  const term = q.value.trim().toLowerCase()
  return props.rows.filter((r) => (!slots.length || slots.includes(r.item.slot)) && (!term || (r.item.display_name ?? r.item.name).toLowerCase().includes(term)))
})
const key = (r: InventoryRow) => copyKey(r.item)
const qty = (r: InventoryRow) => props.picked[key(r)] || 0
const clamp = (r: InventoryRow, v: number) => Math.max(0, Math.min(r.tradeable, Math.floor(v) || 0))
const set = (r: InventoryRow, v: number) => emit('set', key(r), clamp(r, v))
// Typing past the limit leaves the stored quantity unchanged, so Vue won't redraw the field: correct it here.
function typed(r: InventoryRow, e: Event) {
  const el = e.target as HTMLInputElement
  const v = clamp(r, Number(el.value))
  set(r, v)
  if (el.value !== '' && el.value !== String(v)) el.value = String(v)
}
// Clicking anywhere on an unpicked tile (its name too, which also shows the tooltip) adds one.
function onTile(r: InventoryRow, e: MouseEvent) {
  if (!qty(r) && !(e.target as HTMLElement).closest('.tp-step')) set(r, 1)
}
</script>

<template>
  <div class="tp">
    <div v-if="rows.length > 4" class="tp-tools">
      <input v-model="q" type="text" placeholder="Filter items…" :aria-label="`Filter items ${label}`" />
      <div v-if="kinds.length > 2" class="tp-kinds">
        <button v-for="[k, l] in kinds" :key="k" type="button" :class="['tp-kind', { active: kind === k }]" @click="kind = k">{{ l }}</button>
      </div>
    </div>
    <p v-if="rows.length && !shown.length" class="muted small">No items match.</p>
    <div class="tp-grid">
      <div v-for="r in shown" :key="key(r)" :class="['tp-tile', rarityClass(r.item.rarity), { picked: qty(r) > 0 }]" @click.capture="onTile(r, $event)">
        <ItemArt :item="r.item" size="sm" />
        <div class="tp-body">
          <ItemTag :item="r.item" />
          <div class="muted small">{{ r.tradeable }} available</div>
        </div>
        <div class="tp-step">
          <button type="button" class="btn btn-ghost btn-sm" :disabled="!qty(r)" :aria-label="`One fewer ${r.item.name}`" @click="set(r, qty(r) - 1)">−</button>
          <input :value="qty(r)" type="number" min="0" :max="r.tradeable" :aria-label="`Quantity ${label}: ${r.item.name}`" @input="typed(r, $event)" />
          <button type="button" class="btn btn-ghost btn-sm" :disabled="qty(r) >= r.tradeable" :aria-label="`One more ${r.item.name}`" @click="set(r, qty(r) + 1)">+</button>
        </div>
      </div>
    </div>
  </div>
</template>
