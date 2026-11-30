<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import Icon from '../components/Icon.vue'
import ItemCard from '../components/ItemCard.vue'
import ExchangeView from './ExchangeView.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n } from '../format'
import type { ActionResult, Item } from '../api/types'

interface Shop { gold: { item: Item; quantity: number; price: number; saving_pct: number }[]; packages: { key: string; gold: number; price: number; label: string; bonus?: string; currency: string }[]; payments_enabled: boolean }
const route = useRoute()
const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const shop = ref<Shop | null>(null)
type Tab = 'gold' | 'exchange' | 'buy'
const tabFrom = (q: unknown): Tab => (q === 'buy' || q === 'exchange' ? q : 'gold')
const tab = ref<Tab>(tabFrom(route.query.tab))
watch(() => route.query.tab, (q) => (tab.value = tabFrom(q)))

onMounted(async () => {
  shop.value = await get<Shop>('/shop')
  if (route.query.paid) flash.show('success', 'Thank you! Your gold will appear within a minute, once the payment is confirmed.')
  if (route.query.cancelled) flash.show('info', 'Payment cancelled. Nothing was charged.')
})
async function buyGold(key: string, quantity: number) {
  const r = await run(() => post<ActionResult & { bought: { item: Item; quantity: number } }>('/shop/gold', { key, quantity }))
  if (r) flash.show('success', `Bought ${r.bought.item.name} ×${r.bought.quantity}.`)
}
async function checkout(pkg: string) {
  const r = await run(() => post<{ url: string }>('/shop/checkout', { package: pkg }))
  if (r) location.href = r.url
}
const money = (minor: number, cur: string) => (minor / 100).toLocaleString('en-GB', { style: 'currency', currency: cur.toUpperCase() })
</script>

<template>
  <div class="card-head"><h1>Shop</h1><span class="row"><span class="pill"><Icon name="gold" /> {{ n(session.character?.gold) }}</span><span v-if="tab === 'exchange'" class="pill"><Icon name="silver" /> {{ n(session.character?.silver) }}</span></span></div>
  <div class="tabs">
    <a href="#" :class="{ active: tab === 'gold' }" @click.prevent="tab = 'gold'"><Icon name="key" /> Gold shop</a>
    <a href="#" :class="{ active: tab === 'exchange' }" @click.prevent="tab = 'exchange'"><Icon name="silver" /> Gold exchange</a>
    <a href="#" :class="{ active: tab === 'buy' }" @click.prevent="tab = 'buy'"><Icon name="gold" /> Buy gold</a>
  </div>
  <ExchangeView v-if="tab === 'exchange'" embedded />
  <template v-else-if="shop && tab === 'gold'">
    <p class="muted">Spend gold on Cache Keys and energy potions. Gold comes from the daily reward, raids, other players on the Gold exchange, or the Buy gold tab. Crates aren't sold: they drop while hunting and from raids. Health potions are sold for silver by the <RouterLink to="/merchant">Merchant</RouterLink>.</p>
    <div class="grid">
      <ItemCard v-for="g in shop.gold" :key="g.item.id + '-' + g.quantity" :item="g.item" :quantity="g.quantity">
        <button class="btn btn-sm" :disabled="busy || (session.character?.gold ?? 0) < g.price" @click="buyGold(g.item.key!, g.quantity)"><Icon name="gold" /> {{ n(g.price) }}</button>
        <span v-if="g.saving_pct" class="small muted" style="align-self: center">save {{ g.saving_pct }}%</span>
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
