<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import Icon from '../components/Icon.vue'
import ItemCard from '../components/ItemCard.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n } from '../format'
import type { ActionResult, InventoryRow, Item } from '../api/types'

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const tab = ref<'buy' | 'sell'>('buy')
const stock = ref<{ item: Item; price: number }[]>([])
const max = ref(50)
const qty = reactive<Record<string, number>>({})
const sellQty = reactive<Record<number, number>>({})
const bag = ref<InventoryRow[]>([])

// Only what the merchant will buy: sellable, not bound, not keys.
const sellable = computed(() => bag.value.filter((r) => r.item.sell_value && r.tradeable > 0).sort((a, b) => (b.item.sell_value ?? 0) - (a.item.sell_value ?? 0)))

async function loadBag() {
  bag.value = (await get<{ items: InventoryRow[] }>('/inventory')).items
}
onMounted(async () => {
  const s = await get<{ merchant: { item: Item; price: number }[]; merchant_max_quantity: number }>('/shop')
  stock.value = s.merchant
  max.value = s.merchant_max_quantity
  loadBag()
})
async function buy(key: string) {
  const r = await run(() => post<ActionResult & { bought: { item: Item; quantity: number } }>('/shop/silver', { key, quantity: qty[key] || 1 }))
  if (r) { flash.show('success', `Bought ${r.bought.item.name} ×${r.bought.quantity}.`); loadBag() }
}
async function sell(row: InventoryRow) {
  const q = Math.min(sellQty[row.item.id] || 1, row.tradeable)
  const r = await run(() => post<ActionResult & { sold: { silver_earned: number } }>('/merchant/sell', { item_id: row.item.id, quantity: q }))
  if (r) { flash.show('success', `Sold ${q > 1 ? q + '× ' : ''}${row.item.name} for ${n(r.sold.silver_earned)} silver.`); sellQty[row.item.id] = 1; loadBag() }
}
</script>

<template>
  <div class="card-head"><h1>Merchant</h1><span class="pill"><Icon name="silver" /> {{ n(session.character?.silver) }}</span></div>
  <div class="tabs">
    <a href="#" :class="{ active: tab === 'buy' }" @click.prevent="tab = 'buy'"><Icon name="potion" /> Buy</a>
    <a href="#" :class="{ active: tab === 'sell' }" @click.prevent="tab = 'sell'"><Icon name="silver" /> Sell</a>
  </div>
  <template v-if="tab === 'buy'">
    <p class="muted">The merchant sells health potions for silver. Energy potions are sold for gold in the Shop. Both are also found while hunting.</p>
    <div class="grid">
      <ItemCard v-for="m in stock" :key="m.item.id" :item="m.item">
        <input v-model.number="qty[m.item.key!]" type="number" min="1" :max="max" placeholder="1" style="width: 70px" aria-label="Quantity" />
        <button class="btn btn-sm" :disabled="busy || (session.character?.silver ?? 0) < m.price * (qty[m.item.key!] || 1)" @click="buy(m.item.key!)"><Icon name="silver" /> {{ n(m.price) }} each</button>
      </ItemCard>
    </div>
  </template>
  <template v-else>
    <p class="muted">The merchant buys almost anything for silver, though other players usually pay more on the auction house. Cache Keys and bound starter items can't be sold.</p>
    <p v-if="!sellable.length" class="card muted">You have nothing the merchant will buy.</p>
    <div class="grid">
      <ItemCard v-for="row in sellable" :key="row.item.id + '+' + row.item.plus" :item="row.item" :quantity="row.tradeable">
        <input v-if="row.tradeable > 1" v-model.number="sellQty[row.item.id]" type="number" min="1" :max="row.tradeable" placeholder="1" style="width: 70px" aria-label="Quantity" />
        <button class="btn btn-sm" :disabled="busy" @click="sell(row)"><Icon name="silver" /> {{ n((row.item.sell_value ?? 0) * Math.min(sellQty[row.item.id] || 1, row.tradeable)) }}</button>
      </ItemCard>
    </div>
  </template>
</template>
