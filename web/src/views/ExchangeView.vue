<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import PriceChart, { type Candle } from '../components/PriceChart.vue'
import ChangePops from '../components/ChangePops.vue'
import { del, get, post } from '../api/client'
import { useAction } from '../action'
import { useChange } from '../change'
import { realtime } from '../realtime'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n, timeAgo } from '../format'
import type { ActionResult } from '../api/types'

// The gold exchange as a live market: ticker, price chart, order book, trade
// feed and an order ticket. Shown as a tab of the Shop; `embedded` drops the heading.
defineProps<{ embedded?: boolean }>()

type Side = 'buy' | 'sell'
interface Level { price: number; gold: number; orders: number }
interface Order { id: number; side: Side; price: number; quantity: number; remaining: number; status: string; created_at: string }
interface Trade { id: number; price: number; gold: number; side: Side; at: string; fee?: number }
interface Market {
  bids: Level[]; asks: Level[]
  last_price: number | null; last_side: Side | null; open_24h: number | null; change_24h: number | null; change_pct_24h: number | null
  volume_24h: number; turnover_24h: number; trades_24h: number; high_24h: number | null; low_24h: number | null
  recent: Trade[]; fee_pct: number; max_open_orders: number; my_orders: Order[]; my_trades: Trade[]
  supply?: { bot_gold: number; float: number; pct: number | null }
  gold_supply?: number; market_cap?: number | null
}
const INTERVALS = ['5m', '15m', '1h', '4h', '1d'] as const
type Interval = (typeof INTERVALS)[number]

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const market = ref<Market | null>(null)
const candles = ref<Candle[]>([])
const seconds = ref(900)
const interval = ref<Interval>(readInterval())
const form = reactive({ side: 'buy' as Side, price: 0, quantity: 1 })
const mine = ref<'orders' | 'trades'>('orders')
const live = ref(false)
const fresh = ref(new Set<number>())

function readInterval(): Interval {
  try { const v = localStorage.getItem('exchange.interval'); if (INTERVALS.includes(v as Interval)) return v as Interval } catch { /* storage blocked */ }
  return '15m'
}
watch(interval, (v) => {
  try { localStorage.setItem('exchange.interval', v) } catch { /* storage blocked */ }
  loadCandles()
})

const bestAsk = computed(() => market.value?.asks[0]?.price ?? null)
const bestBid = computed(() => market.value?.bids[0]?.price ?? null)
const spread = computed(() => (bestAsk.value && bestBid.value ? bestAsk.value - bestBid.value : null))
const mid = computed(() => (bestAsk.value && bestBid.value ? (bestAsk.value + bestBid.value) / 2 : null))
// The bots' gold float: low means players have bought it up and the price is inflated.
const SUPPLY_HINT = 'Gold the merchants hold, out of their usual stock. When players buy it up, gold gets dear; new gold keeps arriving to refill it, and a gold strike can bring a lot at once, pulling the price back down.'
const supplyClass = computed(() => {
  const p = market.value?.supply?.pct ?? 100
  return p < 35 ? 'down' : p < 70 ? 'warn' : ''
})
const direction = computed(() => {
  const c = market.value?.change_24h ?? 0
  return c > 0 ? 'up' : c < 0 ? 'down' : 'flat'
})

// Order book with running totals, so you can see how deep the market is.
const asks = computed(() => cumulative(market.value?.asks ?? []).reverse())
const bids = computed(() => cumulative(market.value?.bids ?? []))
const depthMax = computed(() => Math.max(1, asks.value[0]?.total ?? 0, bids.value[bids.value.length - 1]?.total ?? 0))
function cumulative(levels: Level[]) {
  let total = 0
  return levels.map((l) => ({ ...l, total: (total += l.gold) }))
}

// The ticket: what it costs, and how much fills straight away at what average price.
const total = computed(() => form.price * form.quantity)
const fee = computed(() => Math.ceil(total.value * (market.value?.fee_pct ?? 0.02)))
const silver = computed(() => session.character?.silver ?? 0)
const gold = computed(() => session.character?.gold ?? 0)
const affordable = computed(() => (form.side === 'buy' ? silver.value >= total.value : gold.value >= form.quantity))
const preview = computed(() => {
  const m = market.value
  if (!m || form.quantity < 1 || form.price < 1) return null
  const levels = form.side === 'buy' ? m.asks.filter((l) => l.price <= form.price) : m.bids.filter((l) => l.price >= form.price)
  let left = form.quantity
  let cost = 0
  for (const l of levels) {
    const q = Math.min(left, l.gold)
    cost += q * l.price
    left -= q
    if (!left) break
  }
  const filled = form.quantity - left
  return { filled, avg: filled ? cost / filled : 0, resting: left }
})
const tooMany = computed(() => (market.value ? market.value.my_orders.length >= market.value.max_open_orders : false))

function setSize(pct: number) {
  const max = form.side === 'buy' ? Math.floor(silver.value / Math.max(1, form.price)) : gold.value
  form.quantity = Math.max(1, Math.floor((max * pct) / 100))
}
function atMarket() {
  // Priced to fill now: the furthest level needed for the amount, from what the book shows.
  const m = market.value
  if (!m) return
  const levels = form.side === 'buy' ? m.asks : m.bids
  let left = form.quantity
  let price = levels[0]?.price ?? m.last_price ?? form.price
  for (const l of levels) { price = l.price; left -= l.gold; if (left <= 0) break }
  form.price = price
}
function pick(side: Side, price: number) {
  form.side = side
  form.price = price
}

const lastPrice = computed(() => market.value?.last_price ?? null)
const { pops, flash: tick, flashId } = useChange(() => lastPrice.value, (a, b) => (a !== null && b !== null ? b - a : null))

async function load() {
  const before = new Set(market.value?.recent.map((t) => t.id) ?? [])
  const myTop = market.value?.my_trades[0]?.id
  const m = await get<Market>('/exchange')
  if (market.value) fresh.value = new Set(m.recent.filter((t) => !before.has(t.id)).map((t) => t.id))
  market.value = m
  if (!form.price) form.price = m.asks[0]?.price ?? m.last_price ?? m.bids[0]?.price ?? 100
  // One of your orders filled while you watched: your purse changed.
  if (myTop !== undefined && m.my_trades[0]?.id !== myTop) session.refresh()
}
async function loadCandles() {
  const r = await get<{ seconds: number; candles: Candle[] }>(`/exchange/candles?interval=${interval.value}`)
  seconds.value = r.seconds
  candles.value = r.candles
}
const refresh = () => Promise.all([load(), loadCandles()])

async function place() {
  const r = await run(() => post<ActionResult & { filled_now: number; order: Order }>('/exchange/orders', { ...form }))
  if (!r) return
  const left = r.order.remaining
  flash.show('success', r.filled_now ? `${form.side === 'buy' ? 'Bought' : 'Sold'} ${n(r.filled_now)} gold.${left ? ` ${n(left)} more is waiting in the book.` : ''}` : `Order placed: ${form.side} ${n(form.quantity)} gold at ${n(form.price)} silver each.`)
  refresh()
}
async function cancel(o: Order) {
  if (await run(() => del<ActionResult>(`/exchange/orders/${o.id}`))) { flash.show('success', 'Order cancelled and refunded.'); load() }
}

// Live: websockets tell us when the market moves (a burst of changes refreshes once).
let debounce: number | undefined
let poller: number | undefined
const onUpdate = () => {
  clearTimeout(debounce)
  debounce = window.setTimeout(() => !document.hidden && refresh(), 600)
}
onMounted(() => {
  refresh()
  const echo = realtime()
  if (echo) {
    echo.channel('exchange').listen('.exchange.updated', onUpdate)
    live.value = true
  }
  // A slow safety net with websockets; the only refresh without them.
  poller = window.setInterval(() => !document.hidden && refresh(), echo ? 60000 : 10000)
})
onUnmounted(() => {
  clearTimeout(debounce)
  clearInterval(poller)
  realtime()?.channel('exchange').stopListening('.exchange.updated', onUpdate)
})

const signed = (v: number | null, digits = 0) => (v === null ? '—' : `${v > 0 ? '+' : v < 0 ? '−' : ''}${Math.abs(v).toLocaleString('en-GB', { maximumFractionDigits: digits, minimumFractionDigits: digits })}`)
const clockTime = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit' })
</script>

<template>
  <div v-if="!embedded" class="card-head"><h1>Gold exchange</h1><span class="row"><span class="pill"><Icon name="gold" /> {{ n(gold) }}</span><span class="pill"><Icon name="silver" /> {{ n(silver) }}</span></span></div>

  <div v-if="market" class="card ex-ticker">
    <div class="ex-pair">
      <span class="ex-sym"><Icon name="gold" /> GOLD <span class="muted">/ SILVER</span></span>
      <span class="ex-live small" :class="{ on: live }" :title="live ? 'Updates as trades happen' : 'Refreshes every 10 seconds'"><span class="dot"></span>{{ live ? 'Live' : 'Auto-refresh' }}</span>
    </div>
    <div class="ex-last">
      <span :class="['ex-price', market.last_side === 'sell' ? 'down' : 'up']">{{ market.last_price ? n(market.last_price) : '—' }}<ChangePops :pops="pops" :flash="tick" :flash-id="flashId" /></span>
      <span :class="['ex-change', direction]">{{ signed(market.change_24h) }} ({{ signed(market.change_pct_24h, 2) }}%)</span>
    </div>
    <dl class="ex-figs">
      <div><dt>24h high</dt><dd>{{ market.high_24h ? n(market.high_24h) : '—' }}</dd></div>
      <div><dt>24h low</dt><dd>{{ market.low_24h ? n(market.low_24h) : '—' }}</dd></div>
      <div><dt>24h volume</dt><dd>{{ n(market.volume_24h) }} <small class="muted">gold</small></dd></div>
      <div><dt>24h turnover</dt><dd>{{ n(market.turnover_24h) }} <small class="muted">silver</small></dd></div>
      <div><dt>Bid / ask</dt><dd><span class="up">{{ bestBid ? n(bestBid) : '—' }}</span> / <span class="down">{{ bestAsk ? n(bestAsk) : '—' }}</span></dd></div>
      <div><dt>Spread</dt><dd>{{ spread !== null ? n(spread) : '—' }}<small v-if="spread !== null && mid" class="muted"> ({{ ((spread / mid) * 100).toFixed(1) }}%)</small></dd></div>
      <div v-if="market.market_cap != null" title="All the gold in the game (held by everyone, plus what's on sale) at the last traded price">
        <dt>Market cap</dt>
        <dd>{{ n(market.market_cap) }} <small class="muted">silver</small><br><small class="muted">{{ n(market.gold_supply) }} gold</small></dd>
      </div>
      <div v-if="market.supply?.pct != null" :title="SUPPLY_HINT">
        <dt>Merchant gold</dt>
        <dd :class="supplyClass">{{ market.supply.pct }}%<small class="muted"> of {{ n(market.supply.float) }}</small></dd>
      </div>
    </dl>
    <p v-if="market.supply?.pct != null && market.supply.pct < 60" class="small ex-scarce">
      <Icon name="gold" /> Merchants are short of gold, so it's dear. New gold is on its way, and a gold strike can bring a lot at once: prices bought now may not last.
    </p>
  </div>

  <div v-if="market" class="ex-grid">
    <div class="card ex-chart">
      <div class="card-head">
        <h2>Price</h2>
        <div class="ex-seg" role="tablist" aria-label="Candle size">
          <button v-for="iv in INTERVALS" :key="iv" type="button" role="tab" :aria-selected="interval === iv" :class="{ active: interval === iv }" @click="interval = iv">{{ iv }}</button>
        </div>
      </div>
      <PriceChart :candles="candles" :seconds="seconds" :last="market.last_price" />
    </div>

    <div class="card ex-book-card">
      <div class="card-head"><h2>Order book</h2><span class="muted small">Tap a price to use it</span></div>
      <div class="ex-book2" role="table">
        <div class="ex-row ex-head" role="row"><span>Price</span><span>Gold</span><span>Total</span></div>
        <button v-for="l in asks" :key="'a' + l.price" type="button" class="ex-row ask" role="row" title="Buy at this price" @click="pick('buy', l.price)">
          <span class="depth" :style="{ width: (l.total / depthMax) * 100 + '%' }"></span>
          <span>{{ n(l.price) }}</span><span>{{ n(l.gold) }}</span><span>{{ n(l.total) }}</span>
        </button>
        <div class="ex-row ex-mid" role="row">
          <span :class="market.last_side === 'sell' ? 'down' : 'up'">{{ market.last_price ? n(market.last_price) : '—' }}</span>
          <span class="muted small">{{ spread !== null ? `spread ${n(spread)}` : 'no spread yet' }}</span>
        </div>
        <button v-for="l in bids" :key="'b' + l.price" type="button" class="ex-row bid" role="row" title="Sell at this price" @click="pick('sell', l.price)">
          <span class="depth" :style="{ width: (l.total / depthMax) * 100 + '%' }"></span>
          <span>{{ n(l.price) }}</span><span>{{ n(l.gold) }}</span><span>{{ n(l.total) }}</span>
        </button>
        <p v-if="!asks.length && !bids.length" class="muted small">The book is empty. Be the first to place an order.</p>
      </div>
    </div>

    <div class="card ex-ticket">
      <div class="ex-side2" role="tablist">
        <button type="button" role="tab" :aria-selected="form.side === 'buy'" :class="['buy', { active: form.side === 'buy' }]" @click="form.side = 'buy'">Buy gold</button>
        <button type="button" role="tab" :aria-selected="form.side === 'sell'" :class="['sell', { active: form.side === 'sell' }]" @click="form.side = 'sell'">Sell gold</button>
      </div>
      <p class="small muted ex-avail">Available: <b v-if="form.side === 'buy'"><Icon name="silver" /> {{ n(silver) }}</b><b v-else><Icon name="gold" /> {{ n(gold) }}</b></p>
      <div class="field">
        <label for="ex-price">Price per gold (silver)</label>
        <div class="ex-input"><input id="ex-price" v-model.number="form.price" type="number" min="1" inputmode="numeric" />
          <button type="button" class="btn btn-ghost btn-sm" :title="form.side === 'buy' ? 'Cheapest seller' : 'Best buyer'" @click="form.price = (form.side === 'buy' ? bestAsk : bestBid) ?? form.price">{{ form.side === 'buy' ? 'Ask' : 'Bid' }}</button>
          <button type="button" class="btn btn-ghost btn-sm" title="Price it to fill now" @click="atMarket">Market</button>
        </div>
      </div>
      <div class="field">
        <label for="ex-qty">Gold</label>
        <input id="ex-qty" v-model.number="form.quantity" type="number" min="1" inputmode="numeric" />
        <div class="ex-sizes"><button v-for="p in [25, 50, 75, 100]" :key="p" type="button" class="btn btn-ghost btn-sm" @click="setSize(p)">{{ p }}%</button></div>
      </div>
      <dl class="ex-summary small">
        <div><dt>{{ form.side === 'buy' ? 'Cost up to' : 'Value' }}</dt><dd><Icon name="silver" /> {{ n(total) }}</dd></div>
        <div v-if="form.side === 'sell'"><dt>Fee ({{ Math.round((market.fee_pct ?? 0.02) * 100) }}%)</dt><dd>−{{ n(fee) }}</dd></div>
        <div v-if="form.side === 'sell'"><dt>You receive</dt><dd><b>{{ n(total - fee) }}</b></dd></div>
        <div v-if="preview"><dt>Fills now</dt><dd>{{ preview.filled ? `${n(preview.filled)} gold @ ${n(Math.round(preview.avg))} avg` : 'nothing' }}</dd></div>
        <div v-if="preview && preview.resting"><dt>Waits in book</dt><dd>{{ n(preview.resting) }} gold</dd></div>
      </dl>
      <button :class="['btn', 'btn-block', form.side === 'sell' ? 'btn-sell' : 'btn-buy']" :disabled="busy || !form.price || !form.quantity || !affordable || tooMany" @click="place">{{ form.side === 'buy' ? 'Buy' : 'Sell' }} {{ n(form.quantity) }} gold</button>
      <p v-if="!affordable" class="field-error">{{ form.side === 'buy' ? 'Not enough silver.' : 'Not enough gold.' }}</p>
      <p v-else-if="tooMany" class="field-error">You have {{ market.max_open_orders }} open orders. Cancel one first.</p>
      <p class="muted small">Orders fill against the best prices first; anything left waits in the book until matched or cancelled. Sellers pay the fee.</p>
    </div>

    <div class="card ex-tape">
      <div class="card-head"><h2>Trades</h2><span class="muted small">{{ n(market.trades_24h) }} today</span></div>
      <div class="ex-tape-list">
        <div class="ex-row ex-head"><span>Price</span><span>Gold</span><span>Time</span></div>
        <div v-for="t in market.recent" :key="t.id" :class="['ex-row', t.side, { new: fresh.has(t.id) }]" :title="t.side === 'buy' ? 'A buyer took a sell order' : 'A seller took a buy order'">
          <span>{{ n(t.price) }}</span><span>{{ n(t.gold) }}</span><span class="muted">{{ clockTime(t.at) }}</span>
        </div>
        <p v-if="!market.recent.length" class="muted small">No trades yet.</p>
      </div>
    </div>
  </div>

  <div v-if="market" class="card table-wrap ex-mine">
    <div class="tabs">
      <a href="#" :class="{ active: mine === 'orders' }" @click.prevent="mine = 'orders'">Open orders ({{ market.my_orders.length }})</a>
      <a href="#" :class="{ active: mine === 'trades' }" @click.prevent="mine = 'trades'">My trades</a>
    </div>
    <table v-if="mine === 'orders' && market.my_orders.length" class="data">
      <tr><th>Side</th><th class="num">Price</th><th class="num">Filled</th><th>Placed</th><th></th></tr>
      <tr v-for="o in market.my_orders" :key="o.id">
        <td><b :class="o.side === 'buy' ? 'win' : 'loss'">{{ o.side === 'buy' ? 'Buy' : 'Sell' }}</b></td>
        <td class="num">{{ n(o.price) }}</td>
        <td class="num">{{ n(o.quantity - o.remaining) }}<small class="muted"> / {{ n(o.quantity) }}</small></td>
        <td class="muted small">{{ timeAgo(o.created_at) }}</td>
        <td><button class="btn btn-ghost btn-sm" :disabled="busy" @click="cancel(o)">Cancel</button></td>
      </tr>
    </table>
    <p v-else-if="mine === 'orders'" class="muted small">No open orders.</p>
    <table v-if="mine === 'trades' && market.my_trades.length" class="data">
      <tr><th>Side</th><th class="num">Price</th><th class="num">Gold</th><th class="num">Silver</th><th>When</th></tr>
      <tr v-for="t in market.my_trades" :key="t.id">
        <td><b :class="t.side === 'buy' ? 'win' : 'loss'">{{ t.side === 'buy' ? 'Bought' : 'Sold' }}</b></td>
        <td class="num">{{ n(t.price) }}</td><td class="num">{{ n(t.gold) }}</td>
        <td class="num">{{ t.side === 'buy' ? '−' : '+' }}{{ n(t.side === 'buy' ? t.price * t.gold : t.price * t.gold - (t.fee ?? 0)) }}</td>
        <td class="muted small">{{ timeAgo(t.at) }}</td>
      </tr>
    </table>
    <p v-else-if="mine === 'trades'" class="muted small">You haven't traded yet.</p>
  </div>
</template>
