<script setup lang="ts">
// Money supply, the gold exchange, auctions and PvP flows.
import { computed, onMounted, ref } from 'vue'
import AdminNav from '../components/AdminNav.vue'
import TrendChart from '../components/TrendChart.vue'
import { get } from '../api/client'
import { n } from '../format'

interface Side { players: number; silver: number; gold: number; dust: number; avg_level: number }
interface Data {
  now: { humans: Side; bots: Side }
  human_silver: { median: number; top_share_pct: number }
  richest: { name: string; level: number; silver: number; gold: number; dust: number }[]
  history: { at: string; silver_humans: number; silver_bots: number; gold_humans: number; gold_bots: number; gold_price: number | null }[]
  exchange: { last_price: number | null; fills_24h: number; gold_24h: number; avg_price_24h: number; fees_24h: number; best_bid: number | null; best_ask: number | null; daily: { day: string; fills: number; gold: number; price: number }[] }
  auctions: { open: number; sold_24h: number; silver_24h: number; expired_24h: number }
  pvp_24h: { fights: number; silver_moved: number }
  gold_bought_30d: { orders: number; gold: number; amount: number }
}
const data = ref<Data | null>(null)
onMounted(async () => (data.value = await get<Data>('/admin/insights/economy')))
const HUMANS = '#ff9f1c'
const BOTS = '#6aa9ff'
const hour = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit' })
const h = computed(() => data.value?.history ?? [])
</script>

<template>
  <AdminNav />
  <template v-if="data">
    <div class="stat-grid">
      <div class="stat"><div class="k">Player silver</div><div class="v">{{ n(data.now.humans.silver) }}</div><div class="small muted">{{ data.now.humans.players }} players · median {{ n(data.human_silver.median) }}</div></div>
      <div class="stat"><div class="k">Player gold</div><div class="v">{{ n(data.now.humans.gold) }}</div><div class="small muted">top 10% hold {{ data.human_silver.top_share_pct }}% of silver</div></div>
      <div class="stat"><div class="k">Bot silver</div><div class="v">{{ n(data.now.bots.silver) }}</div><div class="small muted">{{ data.now.bots.players }} bots</div></div>
      <div class="stat"><div class="k">Bot gold</div><div class="v">{{ n(data.now.bots.gold) }}</div><div class="small muted">dust: players {{ n(data.now.humans.dust) }} · bots {{ n(data.now.bots.dust) }}</div></div>
    </div>

    <div class="card">
      <h2>Money supply</h2>
      <p v-if="h.length < 2" class="small muted">Snapshots are taken hourly from this update on; the trend fills in over the next few hours.</p>
      <TrendChart :labels="h.map((x) => hour(x.at))" :series="[{ name: 'Player silver', values: h.map((x) => x.silver_humans), color: HUMANS }, { name: 'Bot silver', values: h.map((x) => x.silver_bots), color: BOTS }]" />
      <TrendChart :labels="h.map((x) => hour(x.at))" :series="[{ name: 'Player gold', values: h.map((x) => x.gold_humans), color: HUMANS }, { name: 'Bot gold', values: h.map((x) => x.gold_bots), color: BOTS }]" :height="130" />
    </div>

    <div class="card">
      <h2>Gold exchange</h2>
      <div class="stat-grid">
        <div class="stat"><div class="k">Last price</div><div class="v">{{ data.exchange.last_price ? n(data.exchange.last_price) : '—' }}</div><div class="small muted">silver per gold</div></div>
        <div class="stat"><div class="k">Spread</div><div class="v">{{ data.exchange.best_bid ? n(data.exchange.best_bid) : '—' }} / {{ data.exchange.best_ask ? n(data.exchange.best_ask) : '—' }}</div><div class="small muted">best bid / ask</div></div>
        <div class="stat"><div class="k">24h volume</div><div class="v">{{ n(data.exchange.gold_24h) }} gold</div><div class="small muted">{{ data.exchange.fills_24h }} trades · avg {{ n(data.exchange.avg_price_24h) }}</div></div>
        <div class="stat"><div class="k">24h fees</div><div class="v">{{ n(data.exchange.fees_24h) }}</div><div class="small muted">silver removed</div></div>
      </div>
      <TrendChart v-if="data.exchange.daily.length" :labels="data.exchange.daily.map((d) => d.day.slice(5))" :series="[{ name: 'Average gold price', values: data.exchange.daily.map((d) => d.price), color: HUMANS }]" :height="130" />
    </div>

    <div class="card">
      <h2>Last 24 hours</h2>
      <table class="data">
        <tbody>
          <tr><td>Auctions sold</td><td class="num">{{ n(data.auctions.sold_24h) }}</td><td class="muted">{{ n(data.auctions.silver_24h) }} silver changed hands · {{ data.auctions.expired_24h }} expired · {{ data.auctions.open }} open now</td></tr>
          <tr><td>PvP fights</td><td class="num">{{ n(data.pvp_24h.fights) }}</td><td class="muted">{{ n(data.pvp_24h.silver_moved) }} silver taken</td></tr>
          <tr><td>Gold bought (30 days)</td><td class="num">{{ n(data.gold_bought_30d.gold) }}</td><td class="muted">{{ data.gold_bought_30d.orders }} orders</td></tr>
        </tbody>
      </table>
    </div>

    <div class="card">
      <h2>Richest players</h2>
      <table class="data">
        <thead><tr><th>Player</th><th class="num">Level</th><th class="num">Silver</th><th class="num">Gold</th><th class="num">Dust</th></tr></thead>
        <tbody><tr v-for="r in data.richest" :key="r.name"><td>{{ r.name }}</td><td class="num">{{ r.level }}</td><td class="num">{{ n(r.silver) }}</td><td class="num">{{ n(r.gold) }}</td><td class="num">{{ n(r.dust) }}</td></tr></tbody>
      </table>
    </div>
  </template>
</template>
