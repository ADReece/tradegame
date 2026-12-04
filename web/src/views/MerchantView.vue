<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import Icon from '../components/Icon.vue'
import ItemCard from '../components/ItemCard.vue'
import BatchBar from '../components/BatchBar.vue'
import { batchQty, useBatch } from '../batch'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { askConfirm } from '../confirm'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { copyFields, copyKey, copyName, n } from '../format'
import type { ActionResult, InventoryRow, Item } from '../api/types'

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const tab = ref<'buy' | 'sell'>('buy')
interface Stock { item: Item; price: number; base_price: number; daily_limited: boolean }
interface Daily { items: string[]; bought_today: number; tiers: { from: number; to: number | null; multiplier: number }[]; resets_at: string }
const stock = ref<Stock[]>([])
const daily = ref<Daily | null>(null)
const max = ref(50)
const qty = reactive<Record<string, number>>({})
// Keyed by copy, so two levels of the same pet keep their own quantity.
const sellQty = reactive<Record<string, number>>({})
const bag = ref<InventoryRow[]>([])

// Only what the merchant will buy: sellable, not bound, not keys.
const sellable = computed(() => bag.value.filter((r) => r.item.sell_value && r.tradeable > 0).sort((a, b) => (b.item.sell_value ?? 0) - (a.item.sell_value ?? 0)))

// Picked rows sell their whole stack, or the number in their quantity box.
const sellCount = (row: InventoryRow) => batchQty(sellQty[copyKey(row.item)], row.tradeable)
const batch = useBatch(sellable, sellCount, (r) => r.item.sell_value ?? 0)
function pickRarity(rarity: number | null) {
  batch.pick((r) => r.item.use_action === 'Wear' && (rarity === null || r.item.rarity === rarity))
}
async function sellPicked() {
  const yes = await askConfirm({
    title: 'Sell items?',
    body: `Sell ${batch.count.value} item${batch.count.value === 1 ? '' : 's'} to the merchant for ${n(batch.total.value)} silver?`,
    warning: batch.rarest.value >= 4 ? 'This includes Epic or better items.' : undefined,
    action: `Sell ${batch.count.value} item${batch.count.value === 1 ? '' : 's'}`,
  })
  if (!yes) return
  const r = await run(() => post<ActionResult & { sold: { quantity: number; silver_earned: number } }>('/merchant/sell-many', { items: batch.payload() }))
  if (r) { flash.show('success', `Sold ${r.sold.quantity} items for ${n(r.sold.silver_earned)} silver.`); batch.clear(); for (const k of Object.keys(sellQty)) delete sellQty[k]; loadBag() }
}

// Health potions share a daily count; past each tier every potion costs its price times the tier's multiplier.
const multFor = (nth: number) => daily.value?.tiers.reduce((m, t) => (nth >= t.from ? t.multiplier : m), 1) ?? 1
function cost(m: Stock, q: number) {
  if (!m.daily_limited || !daily.value) return m.price * q
  let total = 0
  for (let i = 1; i <= q; i++) total += m.base_price * multFor(daily.value.bought_today + i)
  return total
}
const steep = computed(() => daily.value?.tiers.filter((t) => t.multiplier > 1) ?? [])
const resetsIn = computed(() => {
  if (!daily.value) return ''
  const mins = Math.max(0, Math.round((new Date(daily.value.resets_at).getTime() - Date.now()) / 60000))
  return mins >= 60 ? `${Math.floor(mins / 60)}h ${mins % 60}m` : `${mins}m`
})

async function loadShop() {
  const s = await get<{ merchant: Stock[]; merchant_max_quantity: number; merchant_daily: Daily }>('/shop')
  stock.value = s.merchant
  daily.value = s.merchant_daily
  max.value = s.merchant_max_quantity
}
async function loadBag() {
  bag.value = (await get<{ items: InventoryRow[] }>('/inventory')).items
}
onMounted(async () => {
  await loadShop()
  loadBag()
})
async function buy(key: string) {
  const r = await run(() => post<ActionResult & { bought: { item: Item; quantity: number; silver_spent: number } }>('/shop/silver', { key, quantity: qty[key] || 1 }))
  if (r) { flash.show('success', `Bought ${r.bought.item.name} ×${r.bought.quantity} for ${n(r.bought.silver_spent)} silver.`); loadBag(); loadShop() }
}
async function sell(row: InventoryRow) {
  const k = copyKey(row.item)
  const q = Math.min(sellQty[k] || 1, row.tradeable)
  const r = await run(() => post<ActionResult & { sold: { silver_earned: number } }>('/merchant/sell', { item_id: row.item.id, quantity: q, ...copyFields(row.item) }))
  if (r) { flash.show('success', `Sold ${q > 1 ? q + '× ' : ''}${copyName(row.item)} for ${n(r.sold.silver_earned)} silver.`); sellQty[k] = 1; loadBag() }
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
    <div v-if="daily" :class="['card', 'daily-potions', { 'daily-steep': daily.bought_today >= (steep[0]?.from ?? Infinity) - 1 }]">
      <b>Health potions today: {{ n(daily.bought_today) }}</b>
      <span class="muted small"> · resets in {{ resetsIn }}</span>
      <div class="small muted">Normal price for the first {{ (steep[0]?.from ?? 1) - 1 }} each day<template v-for="t in steep" :key="t.from">, then ×{{ t.multiplier }} {{ t.to ? `for ${t.from}–${t.to}` : `from ${t.from}` }}</template>.</div>
    </div>
    <div class="grid">
      <ItemCard v-for="m in stock" :key="m.item.id" :item="m.item">
        <input v-model.number="qty[m.item.key!]" type="number" min="1" :max="max" placeholder="1" style="width: 70px" aria-label="Quantity" />
        <button class="btn btn-sm" :disabled="busy || (session.character?.silver ?? 0) < cost(m, qty[m.item.key!] || 1)" @click="buy(m.item.key!)">
          <Icon name="silver" /> <template v-if="(qty[m.item.key!] || 1) > 1">{{ n(cost(m, qty[m.item.key!] || 1)) }} total</template><template v-else>{{ n(m.price) }} each</template>
        </button>
        <div v-if="m.daily_limited && m.price > m.base_price" class="small daily-warn">×{{ m.price / m.base_price }} today (normally {{ n(m.base_price) }})</div>
      </ItemCard>
    </div>
  </template>
  <template v-else>
    <p class="muted">The merchant buys almost anything for silver, though other players usually pay more on the auction house. Cache Keys and bound starter items can't be sold.</p>
    <p v-if="!sellable.length" class="card muted">You have nothing the merchant will buy.</p>
    <BatchBar v-else :rows="sellable" :count="batch.count.value" :total="batch.total.value" :too-many="batch.tooMany.value" icon="silver" unit="silver" verb="Sell" :busy="busy" @pick="pickRarity" @clear="batch.clear()" @go="sellPicked" />
    <div class="grid">
      <ItemCard v-for="row in sellable" :key="copyKey(row.item)" :item="row.item" :quantity="row.tradeable" :class="{ picked: batch.isPicked(row) }">
        <label class="batch-check" title="Sell together with the other picked items: the whole stack, or the number in the box"><input type="checkbox" :checked="batch.isPicked(row)" @change="batch.toggle(row)" /> Pick</label>
        <input v-if="row.tradeable > 1" v-model.number="sellQty[copyKey(row.item)]" type="number" min="1" :max="row.tradeable" placeholder="1" style="width: 70px" aria-label="Quantity" />
        <button class="btn btn-sm" :disabled="busy" @click="sell(row)"><Icon name="silver" /> {{ n((row.item.sell_value ?? 0) * Math.min(sellQty[copyKey(row.item)] || 1, row.tradeable)) }}</button>
      </ItemCard>
    </div>
  </template>
</template>
