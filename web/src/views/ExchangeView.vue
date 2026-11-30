<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue'
import Icon from '../components/Icon.vue'
import { del, get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n, timeAgo } from '../format'
import type { ActionResult } from '../api/types'

// Shown as a tab of the Shop; `embedded` drops the page heading.
defineProps<{ embedded?: boolean }>()

interface Level { price: number; gold: number; orders: number }
interface Order { id: number; side: 'buy' | 'sell'; price: number; quantity: number; remaining: number; status: string; created_at: string }
interface Book { bids: Level[]; asks: Level[]; last_price: number | null; volume_24h: number; high_24h: number | null; low_24h: number | null; recent: { price: number; gold: number; at: string }[]; fee_pct: number; my_orders: Order[] }

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const book = ref<Book | null>(null)
const form = reactive({ side: 'buy' as 'buy' | 'sell', price: 0, quantity: 1 })
let timer: number | undefined

const total = computed(() => form.price * form.quantity)
const fee = computed(() => Math.ceil(total.value * (book.value?.fee_pct ?? 0.02)))
const affordable = computed(() => form.side === 'buy' ? (session.character?.silver ?? 0) >= total.value : (session.character?.gold ?? 0) >= form.quantity)
const maxAskGold = computed(() => Math.max(1, ...(book.value?.asks.map((l) => l.gold) ?? [1])))
const maxBidGold = computed(() => Math.max(1, ...(book.value?.bids.map((l) => l.gold) ?? [1])))

async function load() {
  book.value = await get<Book>('/exchange')
  if (!form.price) form.price = book.value.asks[0]?.price ?? book.value.last_price ?? book.value.bids[0]?.price ?? 100
}
function pick(side: 'buy' | 'sell', price: number) {
  form.side = side
  form.price = price
}
async function place() {
  const r = await run(() => post<ActionResult & { filled_now: number; order: Order }>('/exchange/orders', { ...form }))
  if (!r) return
  const left = r.order.remaining
  flash.show('success', r.filled_now ? `${form.side === 'buy' ? 'Bought' : 'Sold'} ${n(r.filled_now)} gold.${left ? ` ${n(left)} more is waiting in the book.` : ''}` : `Order placed: ${form.side} ${n(form.quantity)} gold at ${n(form.price)} silver each.`)
  load()
}
async function cancel(o: Order) {
  if (await run(() => del<ActionResult>(`/exchange/orders/${o.id}`))) { flash.show('success', 'Order cancelled and refunded.'); load() }
}
onMounted(() => {
  load()
  timer = window.setInterval(() => !document.hidden && load(), 15000)
})
onUnmounted(() => clearInterval(timer))
</script>

<template>
  <div v-if="!embedded" class="card-head"><h1>Gold exchange</h1><span class="row"><span class="pill"><Icon name="gold" /> {{ n(session.character?.gold) }}</span><span class="pill"><Icon name="silver" /> {{ n(session.character?.silver) }}</span></span></div>
  <p class="muted small">Buy and sell gold with other players for silver. Prices are silver per gold. Orders fill against the best prices first. Anything left waits in the book until someone matches it or you cancel. Sellers pay a {{ Math.round((book?.fee_pct ?? 0.02) * 100) }}% fee.</p>

  <div v-if="book" class="stat-grid ex-stats">
    <div class="stat"><div class="k">Last price</div><div class="v">{{ book.last_price ? n(book.last_price) : '—' }}</div></div>
    <div class="stat"><div class="k">24h volume</div><div class="v">{{ n(book.volume_24h) }} <small class="muted">gold</small></div></div>
    <div class="stat"><div class="k">24h range</div><div class="v">{{ book.low_24h ? `${n(book.low_24h)}–${n(book.high_24h)}` : '—' }}</div></div>
  </div>

  <div v-if="book" class="grid-2">
    <div class="card">
      <h2>Order book</h2>
      <table class="data ex-book">
        <tr><th>Price</th><th class="num">Gold</th><th></th></tr>
        <tr v-for="l in [...book.asks].reverse()" :key="'a' + l.price" class="ask" @click="pick('buy', l.price)" title="Buy at this price">
          <td>{{ n(l.price) }}</td><td class="num">{{ n(l.gold) }}</td><td class="depth"><span :style="{ width: (l.gold / maxAskGold) * 100 + '%' }"></span></td>
        </tr>
        <tr class="spread"><td colspan="3" class="muted small">{{ book.asks[0] && book.bids[0] ? `Spread ${n(book.asks[0].price - book.bids[0].price)}` : 'No crossing orders yet' }}</td></tr>
        <tr v-for="l in book.bids" :key="'b' + l.price" class="bid" @click="pick('sell', l.price)" title="Sell at this price">
          <td>{{ n(l.price) }}</td><td class="num">{{ n(l.gold) }}</td><td class="depth"><span :style="{ width: (l.gold / maxBidGold) * 100 + '%' }"></span></td>
        </tr>
      </table>
      <p v-if="!book.asks.length && !book.bids.length" class="muted small">The book is empty. Be the first to place an order.</p>
    </div>
    <div class="card">
      <h2>Place an order</h2>
      <div class="tabs ex-side">
        <a href="#" :class="{ active: form.side === 'buy' }" @click.prevent="form.side = 'buy'">Buy gold</a>
        <a href="#" :class="{ active: form.side === 'sell' }" @click.prevent="form.side = 'sell'">Sell gold</a>
      </div>
      <div class="field"><label>Gold</label><input v-model.number="form.quantity" type="number" min="1" /></div>
      <div class="field"><label>Price per gold (silver)</label><input v-model.number="form.price" type="number" min="1" /></div>
      <p class="small">
        <template v-if="form.side === 'buy'">Costs up to <b><Icon name="silver" /> {{ n(total) }}</b>, held until filled. You'll pay less if cheaper gold is available.</template>
        <template v-else>You receive <b><Icon name="silver" /> {{ n(total - fee) }}</b> after the {{ n(fee) }} fee (more if someone pays above your price). The gold is held until sold.</template>
      </p>
      <button class="btn btn-block" :disabled="busy || !form.price || !form.quantity || !affordable" @click="place">{{ form.side === 'buy' ? 'Buy' : 'Sell' }} {{ n(form.quantity) }} gold</button>
      <p v-if="!affordable" class="field-error">{{ form.side === 'buy' ? 'Not enough silver.' : 'Not enough gold.' }}</p>
    </div>
  </div>

  <div v-if="book?.my_orders.length" class="card table-wrap">
    <h2>Your open orders</h2>
    <table class="data">
      <tr v-for="o in book.my_orders" :key="o.id">
        <td><b :class="o.side === 'buy' ? 'win' : 'loss'">{{ o.side }}</b></td><td class="num">{{ n(o.remaining) }}<small class="muted"> / {{ n(o.quantity) }} gold</small></td>
        <td class="num">@ {{ n(o.price) }}</td><td class="muted small">{{ timeAgo(o.created_at) }}</td>
        <td><button class="btn btn-ghost btn-sm" :disabled="busy" @click="cancel(o)">Cancel</button></td>
      </tr>
    </table>
  </div>
  <div v-if="book?.recent.length" class="card table-wrap">
    <h2>Recent trades</h2>
    <table class="data"><tr v-for="(t, i) in book.recent" :key="i"><td>{{ n(t.gold) }} gold</td><td class="num">@ {{ n(t.price) }}</td><td class="muted small">{{ timeAgo(t.at) }}</td></tr></table>
  </div>
</template>
