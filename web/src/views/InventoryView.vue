<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import ItemCard from '../components/ItemCard.vue'
import BattleLog from '../components/BattleLog.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import type { ActionResult, InventoryRow, Item, LogEvent } from '../api/types'

const { busy, run } = useAction()
const flash = useFlash()
const items = ref<InventoryRow[]>([])
const log = ref<LogEvent[]>([])
const tab = ref<'all' | 'gear' | 'use' | 'crates'>('all')
const loaded = ref(false)

const shown = computed(() => items.value.filter(({ item }) =>
  tab.value === 'all' || (tab.value === 'gear' && item.use_action === 'Wear') || (tab.value === 'use' && item.use_action === 'Consume') || (tab.value === 'crates' && [7, 8].includes(item.slot))))

async function load() {
  items.value = (await get<{ items: InventoryRow[] }>('/inventory')).items
  loaded.value = true
}
async function use(item: Item) {
  const r = await run(() => post<ActionResult>(`/inventory/${item.id}/use`))
  if (r) { log.value = r.log; await load() }
}
async function salvage(item: Item, quantity = 1) {
  if (!confirm(`Salvage ${quantity > 1 ? quantity + '× ' : ''}${item.name} into dust? This cannot be undone.`)) return
  const r = await run(() => post<ActionResult & { dust: number }>(`/inventory/${item.id}/salvage`, { quantity }))
  if (r) { flash.show('success', `Salvaged into ${r.dust} dust.`); await load() }
}
onMounted(load)
</script>

<template>
  <div class="card-head"><h1>Inventory</h1></div>
  <div class="tabs">
    <a v-for="[k, l] in [['all', 'Everything'], ['gear', 'Gear'], ['use', 'Potions'], ['crates', 'Crates and keys']]" :key="k" href="#" :class="{ active: tab === k }" @click.prevent="tab = k as typeof tab">{{ l }}</a>
  </div>
  <BattleLog :events="log" />
  <p v-if="loaded && !shown.length" class="card muted">Nothing here. Go <RouterLink to="/hunt">hunting</RouterLink>.</p>
  <div class="grid">
    <ItemCard v-for="{ item, quantity, bound, tradeable } in shown" :key="item.id" :item="item" :quantity="quantity">
      <span v-if="bound" class="pill bound-pill" title="Starter pack: usable, but bound to you and cannot be sold">{{ bound === quantity ? 'Bound' : bound + ' bound' }}</span>
      <button v-if="item.use_action === 'Wear'" class="btn btn-sm" :disabled="busy" @click="use(item)">Equip</button>
      <button v-else-if="item.use_action === 'Consume'" class="btn btn-sm" :disabled="busy" @click="use(item)">Use</button>
      <RouterLink v-else-if="item.use_action === 'Open'" class="btn btn-sm" to="/crates">Open</RouterLink>
      <RouterLink v-if="tradeable > 0 && item.slot !== 8" class="btn btn-ghost btn-sm" :to="{ path: '/auctions/sell', query: { item: item.id } }">Sell</RouterLink>
      <button v-if="[1, 2, 3, 4, 6].includes(item.slot)" class="btn btn-ghost btn-sm" :disabled="busy" @click="salvage(item)">Salvage</button>
    </ItemCard>
  </div>
</template>
