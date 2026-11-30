<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import Icon from '../components/Icon.vue'
import ItemCard from '../components/ItemCard.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n } from '../format'
import type { ActionResult, Item } from '../api/types'

interface Shop { gold: { item: Item; quantity: number; price: number; saving_pct: number }[]; merchant: { item: Item; price: number }[]; packages: { key: string; gold: number; price: number; label: string; bonus?: string; currency: string }[]; payments_enabled: boolean; merchant_max_quantity: number }
const route = useRoute()
const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const shop = ref<Shop | null>(null)
const tab = ref<'gold' | 'merchant' | 'buy'>('gold')
const qty = reactive<Record<string, number>>({})

onMounted(async () => {
  shop.value = await get<Shop>('/shop')
  if (route.query.paid) flash.show('success', 'Thank you! Your gold will appear within a minute, once the payment is confirmed.')
  if (route.query.cancelled) flash.show('info', 'Payment cancelled. Nothing was charged.')
})
async function buyGold(key: string, quantity: number) {
  const r = await run(() => post<ActionResult & { bought: { item: Item; quantity: number } }>('/shop/gold', { key, quantity }))
  if (r) flash.show('success', `Bought ${r.bought.item.name} ×${r.bought.quantity}.`)
}
async function buySilver(key: string) {
  const r = await run(() => post<ActionResult & { bought: { item: Item; quantity: number } }>('/shop/silver', { key, quantity: qty[key] ?? 1 }))
  if (r) flash.show('success', `Bought ${r.bought.item.name} ×${r.bought.quantity}.`)
}
async function checkout(pkg: string) {
  const r = await run(() => post<{ url: string }>('/shop/checkout', { package: pkg }))
  if (r) location.href = r.url
}
const money = (minor: number, cur: string) => (minor / 100).toLocaleString('en-GB', { style: 'currency', currency: cur.toUpperCase() })
</script>

<template>
  <div class="card-head"><h1>Shop</h1><span class="row"><span class="pill"><Icon name="gold" /> {{ n(session.character?.gold) }}</span><span class="pill"><Icon name="silver" /> {{ n(session.character?.silver) }}</span></span></div>
  <div class="tabs">
    <a href="#" :class="{ active: tab === 'gold' }" @click.prevent="tab = 'gold'"><Icon name="key" /> Gold shop</a>
    <a href="#" :class="{ active: tab === 'merchant' }" @click.prevent="tab = 'merchant'"><Icon name="potion" /> Merchant</a>
    <a href="#" :class="{ active: tab === 'buy' }" @click.prevent="tab = 'buy'"><Icon name="gold" /> Buy gold</a>
  </div>
  <template v-if="shop && tab === 'gold'">
    <p class="muted">Spend gold on Cache Keys, the shop-only Gilded Cache (the best odds of any crate) and energy potions. Gold comes from the daily reward, raids, or the Buy gold tab.</p>
    <div class="grid">
      <ItemCard v-for="g in shop.gold" :key="g.item.id + '-' + g.quantity" :item="g.item" :quantity="g.quantity">
        <button class="btn btn-sm" :disabled="busy || (session.character?.gold ?? 0) < g.price" @click="buyGold(g.item.key!, g.quantity)"><Icon name="gold" /> {{ n(g.price) }}</button>
        <span v-if="g.saving_pct" class="small muted" style="align-self: center">save {{ g.saving_pct }}%</span>
      </ItemCard>
    </div>
  </template>
  <template v-else-if="shop && tab === 'merchant'">
    <p class="muted">The merchant sells health potions for silver. Energy potions are sold for gold in the Gold shop. Both are also found while hunting.</p>
    <div class="grid">
      <ItemCard v-for="m in shop.merchant" :key="m.item.id" :item="m.item">
        <input v-model.number="qty[m.item.key!]" type="number" min="1" :max="shop.merchant_max_quantity" placeholder="1" style="width: 70px" aria-label="Quantity" />
        <button class="btn btn-sm" :disabled="busy" @click="buySilver(m.item.key!)"><Icon name="silver" /> {{ n(m.price) }} each</button>
      </ItemCard>
    </div>
  </template>
  <template v-else-if="shop">
    <p class="muted">Gold is optional. Everything in crates can also be found by hunting and raiding, or forged from dust. Purchases are one-off.</p>
    <div v-if="!shop.payments_enabled" class="flash flash-warning">Card payments are not configured on this server.</div>
    <div class="grid">
      <div v-for="p in shop.packages" :key="p.key" class="card pack">
        <div class="muted small">{{ p.label }}</div>
        <div class="gold-amt"><Icon name="gold" /> {{ n(p.gold) }}</div>
        <div v-if="p.bonus" class="bonus">{{ p.bonus }} bonus</div>
        <button class="btn btn-block" style="margin-top: 10px" :disabled="busy || !shop.payments_enabled" @click="checkout(p.key)">{{ money(p.price, p.currency) }}</button>
      </div>
    </div>
  </template>
</template>
