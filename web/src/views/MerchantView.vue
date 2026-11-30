<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import Icon from '../components/Icon.vue'
import ItemCard from '../components/ItemCard.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n } from '../format'
import type { ActionResult, Item } from '../api/types'

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const stock = ref<{ item: Item; price: number }[]>([])
const max = ref(50)
const qty = reactive<Record<string, number>>({})

onMounted(async () => {
  const s = await get<{ merchant: { item: Item; price: number }[]; merchant_max_quantity: number }>('/shop')
  stock.value = s.merchant
  max.value = s.merchant_max_quantity
})
async function buy(key: string) {
  const r = await run(() => post<ActionResult & { bought: { item: Item; quantity: number } }>('/shop/silver', { key, quantity: qty[key] || 1 }))
  if (r) flash.show('success', `Bought ${r.bought.item.name} ×${r.bought.quantity}.`)
}
</script>

<template>
  <div class="card-head"><h1>Merchant</h1><span class="pill"><Icon name="silver" /> {{ n(session.character?.silver) }}</span></div>
  <p class="muted">The merchant sells health potions for silver. Energy potions are sold for gold in the Shop. Both are also found while hunting.</p>
  <div class="grid">
    <ItemCard v-for="m in stock" :key="m.item.id" :item="m.item">
      <input v-model.number="qty[m.item.key!]" type="number" min="1" :max="max" placeholder="1" style="width: 70px" aria-label="Quantity" />
      <button class="btn btn-sm" :disabled="busy || (session.character?.silver ?? 0) < m.price * (qty[m.item.key!] || 1)" @click="buy(m.item.key!)"><Icon name="silver" /> {{ n(m.price) }} each</button>
    </ItemCard>
  </div>
</template>
