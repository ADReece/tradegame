<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import PlayerName from '../components/PlayerName.vue'
import PlayerPicker from '../components/PlayerPicker.vue'
import Icon from '../components/Icon.vue'
import TradePicker from '../components/TradePicker.vue'
import TradeSide from '../components/TradeSide.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { askConfirm } from '../confirm'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n, timeAgo, timeUntil, copyKey, parseCopyKey } from '../format'
import type { ActionResult, InventoryRow, TradeLine, TradeOffer } from '../api/types'

type Tab = 'incoming' | 'outgoing' | 'history' | 'new'
const TABS: Tab[] = ['incoming', 'outgoing', 'history', 'new']

const route = useRoute()
const router = useRouter()
const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const data = ref<{ incoming: TradeOffer[]; outgoing: TradeOffer[]; history: TradeOffer[] } | null>(null)
const tab = ref<Tab>(route.query.to ? 'new' : TABS.includes(route.query.tab as Tab) ? (route.query.tab as Tab) : 'incoming')

// Watchers can still fire while navigating away; only touch the URL while it's this page's.
const page = route.matched[route.matched.length - 1]
const onThisPage = () => route.matched.includes(page)

// New offer
const mine = ref<InventoryRow[]>([])
const minesLoaded = ref(false)
const theirs = ref<InventoryRow[]>([])
const theirsLoading = ref(false)
const form = reactive({ to: String(route.query.to ?? ''), give_silver: 0, want_silver: 0, note: '' })
// Keyed by copy (item, +, pet level, pet xp): the same item at different levels is a different line.
const give = reactive<Record<string, number>>({})
const want = reactive<Record<string, number>>({})
function setLine(sel: Record<string, number>, k: string, q: number) {
  if (q > 0) sel[k] = q
  else delete sel[k]
}

const lines = (sel: Record<string, number>) => Object.entries(sel).filter(([, q]) => q > 0).map(([k, q]) => ({ ...parseCopyKey(k), quantity: q }))
const preview = (sel: Record<string, number>, rows: InventoryRow[]): TradeLine[] =>
  Object.entries(sel).filter(([, q]) => q > 0).flatMap(([k, quantity]) => rows.filter((r) => copyKey(r.item) === k).map((r) => ({ item: r.item, quantity })))
const giving = computed(() => preview(give, mine.value))
const wanting = computed(() => preview(want, theirs.value))
const canSend = computed(() => form.to && (giving.value.length || wanting.value.length || form.give_silver > 0 || form.want_silver > 0))

async function load() {
  data.value = await get('/trades')
}
async function loadMine() {
  const inv = await get<{ items: InventoryRow[] }>('/inventory')
  mine.value = inv.items.filter((r) => r.tradeable > 0 && r.item.slot !== 8)
  minesLoaded.value = true
}
watch(() => form.to, async (name) => {
  Object.keys(want).forEach((k) => delete want[k])
  form.want_silver = 0
  theirs.value = []
  if (!name) return
  theirsLoading.value = true
  const r = await get<{ items: InventoryRow[] }>(`/players/${encodeURIComponent(name)}/tradeable`).catch(() => ({ items: [] }))
  if (form.to !== name) return
  theirs.value = r.items
  theirsLoading.value = false
}, { immediate: true })
watch(tab, (t) => {
  if (!onThisPage()) return
  const query = t === 'incoming' ? {} : { tab: t }
  // Tab clicks are history entries; swapping ?to= for the tab is not.
  if (route.query.to) router.replace({ query })
  else if ((route.query.tab ?? 'incoming') !== t) router.push({ query })
  if (t === 'new' && !minesLoaded.value) loadMine()
})
// Back/forward between tabs.
watch(() => route.query.tab, (t) => {
  if (!onThisPage() || route.query.to) return
  const next = TABS.includes(t as Tab) ? (t as Tab) : 'incoming'
  if (tab.value !== next) tab.value = next
})
// Trade from a profile while already on this page.
watch(() => route.query.to, (to) => {
  if (!to) return
  form.to = String(to)
  tab.value = 'new'
  router.replace({ query: { tab: 'new' } })
})
function reset() {
  Object.assign(form, { to: '', give_silver: 0, want_silver: 0, note: '' })
  Object.keys(give).forEach((k) => delete give[k])
}
async function send() {
  const r = await run(() => post<ActionResult>('/trades', { to: form.to, give: lines(give), want: lines(want), give_silver: form.give_silver || 0, want_silver: form.want_silver || 0, note: form.note || null }))
  if (!r) return
  flash.show('success', `Offer sent to ${form.to}. Your side is held until they answer (24 hours).`)
  reset()
  minesLoaded.value = false
  tab.value = 'outgoing'
  load()
}
async function act(o: TradeOffer, what: 'accept' | 'decline' | 'cancel') {
  if (what === 'accept' && !(await askConfirm({ title: `Accept the trade with ${o.from}?`, body: 'Both sides swap straight away. This cannot be undone.', action: 'Accept trade' }))) return
  const r = await run(() => post<ActionResult>(`/trades/${o.id}/${what}`))
  if (!r) return
  flash.show('success', { accept: 'Trade complete.', decline: 'Declined. Their side went back to them.', cancel: 'Offer withdrawn. Your side is back in your bags.' }[what])
  if (what !== 'decline') minesLoaded.value = false
  load()
}
onMounted(async () => {
  if (tab.value === 'new') loadMine()
  if (route.query.to) router.replace({ query: { tab: 'new' } })
  await load()
})
</script>

<template>
  <div class="card-head"><h1>Trades</h1><button v-if="tab !== 'new'" class="btn" @click="tab = 'new'"><Icon name="bag" /> New offer</button></div>
  <p class="muted small">Offer items and silver to another player for items and silver of theirs. Your side is held in escrow until they accept or decline (24 hours), and everything swaps at once. Bound starter items, upgraded weapons, shields and armour, and Cache Keys can't be traded. Upgraded pets and trinkets can.</p>

  <div class="tabs">
    <a href="#" :class="{ active: tab === 'incoming' }" @click.prevent="tab = 'incoming'">Waiting for you <span v-if="data?.incoming.length" class="tab-count">{{ data.incoming.length }}</span></a>
    <a href="#" :class="{ active: tab === 'outgoing' }" @click.prevent="tab = 'outgoing'">You've offered <span v-if="data?.outgoing.length" class="tab-count">{{ data.outgoing.length }}</span></a>
    <a href="#" :class="{ active: tab === 'history' }" @click.prevent="tab = 'history'">History</a>
    <a href="#" :class="{ active: tab === 'new' }" @click.prevent="tab = 'new'"><Icon name="bag" /> New offer</a>
  </div>

  <div v-if="tab === 'new'" class="trade-compose">
    <div class="card trade-with">
      <div class="k">Trade with</div>
      <PlayerPicker v-model="form.to" />
    </div>

    <div class="grid-2">
      <section class="card trade-pane">
        <div class="card-head"><h3>You give</h3><span v-if="giving.length" class="pill">{{ giving.length }} picked</span></div>
        <p v-if="minesLoaded && !mine.length" class="muted small">Nothing tradeable in your bags.</p>
        <TradePicker :rows="mine" :picked="give" label="to give" @set="(k, q) => setLine(give, k, q)" />
        <label class="trade-silver"><span><Icon name="silver" /> Silver</span><input v-model.number="form.give_silver" type="number" min="0" :max="session.character?.silver" aria-label="Silver to give" /><span class="muted small">of {{ n(session.character?.silver) }}</span></label>
      </section>
      <section class="card trade-pane">
        <div class="card-head"><h3>You want<template v-if="form.to"> from {{ form.to }}</template></h3><span v-if="wanting.length" class="pill">{{ wanting.length }} picked</span></div>
        <p v-if="!form.to" class="muted small">Pick a player above to see what they can trade.</p>
        <template v-else>
          <p v-if="theirsLoading" class="muted small">Looking in {{ form.to }}'s bags…</p>
          <p v-else-if="!theirs.length" class="muted small">{{ form.to }} has nothing tradeable. You can still ask for silver.</p>
          <TradePicker :rows="theirs" :picked="want" label="to ask for" @set="(k, q) => setLine(want, k, q)" />
          <label class="trade-silver"><span><Icon name="silver" /> Silver</span><input v-model.number="form.want_silver" type="number" min="0" aria-label="Silver to ask for" /><span></span></label>
        </template>
      </section>
    </div>

    <div class="card trade-summary">
      <h3>Your offer<template v-if="form.to"> to {{ form.to }}</template></h3>
      <div class="trade-swap"><div><div class="k">You give</div><TradeSide :items="giving" :silver="form.give_silver || 0" /></div><div class="arrow">⇄</div><div><div class="k">You get</div><TradeSide :items="wanting" :silver="form.want_silver || 0" /></div></div>
      <div class="field"><label for="trade-note">Note (optional)</label><input id="trade-note" v-model="form.note" type="text" maxlength="200" placeholder="e.g. for the fox, as discussed" /></div>
      <div class="row">
        <button class="btn" :disabled="busy || !canSend" @click="send">Send offer</button>
        <button class="btn btn-ghost" :disabled="busy" @click="reset">Start over</button>
        <span v-if="!form.to" class="muted small">Pick who to trade with.</span>
        <span v-else-if="!canSend" class="muted small">Add something to give or ask for.</span>
      </div>
    </div>
  </div>

  <template v-else-if="data">
    <template v-if="tab === 'incoming'">
      <p v-if="!data.incoming.length" class="card muted">No offers waiting for you.</p>
      <div v-for="o in data.incoming" :key="o.id" class="card trade-card">
        <div class="trade-head"><PlayerName :name="o.from" /> offers <span class="muted small">· expires in {{ timeUntil(o.expires_at) }}</span></div>
        <div class="trade-swap"><div><div class="k">You get</div><TradeSide v-bind="o.give" /></div><div class="arrow">⇄</div><div><div class="k">You give</div><TradeSide v-bind="o.want" /></div></div>
        <p v-if="o.note" class="small">“{{ o.note }}”</p>
        <div class="row"><button class="btn" :disabled="busy" @click="act(o, 'accept')">Accept</button><button class="btn btn-ghost" :disabled="busy" @click="act(o, 'decline')">Decline</button></div>
      </div>
    </template>

    <template v-else-if="tab === 'outgoing'">
      <p v-if="!data.outgoing.length" class="card muted">No offers waiting on other players.</p>
      <div v-for="o in data.outgoing" :key="o.id" class="card trade-card">
        <div class="trade-head">To <PlayerName :name="o.to" /> <span class="muted small">· expires in {{ timeUntil(o.expires_at) }}</span></div>
        <div class="trade-swap"><div><div class="k">You give (held)</div><TradeSide v-bind="o.give" /></div><div class="arrow">⇄</div><div><div class="k">You get</div><TradeSide v-bind="o.want" /></div></div>
        <p v-if="o.note" class="small">“{{ o.note }}”</p>
        <button class="btn btn-ghost btn-sm" :disabled="busy" @click="act(o, 'cancel')">Withdraw</button>
      </div>
    </template>

    <template v-else>
      <p v-if="!data.history.length" class="card muted">No finished trades yet.</p>
      <div v-for="o in data.history" :key="o.id" class="card trade-card compact">
        <div class="trade-head">{{ o.incoming ? 'From' : 'To' }} <PlayerName :name="o.incoming ? o.from : o.to" /> <span :class="['pill', 'st-' + o.status]">{{ o.status }}</span> <span class="muted small">· {{ timeAgo(o.resolved_at) }}</span></div>
        <div class="trade-swap"><div><div class="k">{{ o.incoming ? 'They gave' : 'You gave' }}</div><TradeSide v-bind="o.give" /></div><div class="arrow">⇄</div><div><div class="k">{{ o.incoming ? 'You gave' : 'They gave' }}</div><TradeSide v-bind="o.want" /></div></div>
      </div>
    </template>
  </template>
</template>
