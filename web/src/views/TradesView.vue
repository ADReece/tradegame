<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import PlayerName from '../components/PlayerName.vue'
import Icon from '../components/Icon.vue'
import ItemTag from '../components/ItemTag.vue'
import TradeSide from '../components/TradeSide.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n, timeAgo, timeUntil } from '../format'
import type { ActionResult, InventoryRow, Player, TradeOffer } from '../api/types'

const route = useRoute()
const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const data = ref<{ incoming: TradeOffer[]; outgoing: TradeOffer[]; history: TradeOffer[] } | null>(null)

// New offer
const composing = ref(!!route.query.to)
const players = ref<Player[]>([])
const mine = ref<InventoryRow[]>([])
const theirs = ref<InventoryRow[]>([])
const form = reactive({ to: String(route.query.to ?? ''), give_silver: 0, want_silver: 0, note: '' })
// Keyed by "itemId:plus": the same item at different upgrade levels is a different line.
const give = reactive<Record<string, number>>({})
const want = reactive<Record<string, number>>({})
const rowKey = (r: InventoryRow) => `${r.item.id}:${r.plus ?? 0}`

const lines = (sel: Record<string, number>) => Object.entries(sel).filter(([, q]) => q > 0).map(([k, q]) => { const [id, plus] = k.split(':').map(Number); return { item_id: id, plus: plus || 0, quantity: q } })
const canSend = computed(() => form.to && (lines(give).length || lines(want).length || form.give_silver > 0 || form.want_silver > 0))

async function load() {
  data.value = await get('/trades')
}
async function openComposer() {
  composing.value = true
  const [p, inv] = await Promise.all([get<{ players: Player[] }>('/players'), get<{ items: InventoryRow[] }>('/inventory')])
  players.value = p.players.filter((x) => !x.is_me && !x.is_bot)
  mine.value = inv.items.filter((r) => r.tradeable > 0 && r.item.slot !== 8)
}
watch(() => form.to, async (name) => {
  Object.keys(want).forEach((k) => delete want[k])
  theirs.value = name ? (await get<{ items: InventoryRow[] }>(`/players/${encodeURIComponent(name)}/tradeable`).catch(() => ({ items: [] }))).items : []
})
async function send() {
  const r = await run(() => post<ActionResult>('/trades', { to: form.to, give: lines(give), want: lines(want), give_silver: form.give_silver || 0, want_silver: form.want_silver || 0, note: form.note || null }))
  if (!r) return
  flash.show('success', `Offer sent to ${form.to}. Your side is held until they answer (24 hours).`)
  composing.value = false
  Object.assign(form, { to: '', give_silver: 0, want_silver: 0, note: '' })
  Object.keys(give).forEach((k) => delete give[k])
  load()
}
async function act(o: TradeOffer, what: 'accept' | 'decline' | 'cancel') {
  if (what === 'accept' && !confirm(`Accept the trade with ${o.from}?`)) return
  const r = await run(() => post<ActionResult>(`/trades/${o.id}/${what}`))
  if (r) { flash.show('success', { accept: 'Trade complete.', decline: 'Declined. Their side went back to them.', cancel: 'Offer withdrawn. Your side is back in your bags.' }[what]); load() }
}
onMounted(async () => {
  await load()
  if (composing.value) openComposer()
})
</script>

<template>
  <div class="card-head"><h1>Trades</h1><button v-if="!composing" class="btn" @click="openComposer"><Icon name="bag" /> New offer</button></div>
  <p class="muted small">Offer items and silver to another player for items and silver of theirs. Your side is held in escrow until they accept or decline (24 hours), and everything swaps at once. Bound starter items, upgraded weapons, shields and armour, and Cache Keys can't be traded. Upgraded pets and trinkets can.</p>

  <div v-if="composing" class="card trade-compose">
    <div class="card-head"><h2>New offer</h2><button class="chat-close" aria-label="Close" @click="composing = false">×</button></div>
    <div class="field"><label>Trade with</label>
      <select v-model="form.to"><option value="">Choose a player…</option><option v-for="p in players" :key="p.id" :value="p.name">{{ p.name }} (Lv {{ p.level }})</option></select>
    </div>
    <div class="grid-2">
      <div>
        <h3>You give</h3>
        <p v-if="!mine.length" class="muted small">Nothing tradeable in your bags.</p>
        <div v-for="r in mine" :key="rowKey(r)" class="pick-row"><ItemTag :item="r.item" /> <span class="muted small">×{{ r.tradeable }}</span>
          <input v-model.number="give[rowKey(r)]" type="number" min="0" :max="r.tradeable" placeholder="0" aria-label="Quantity to give" /></div>
        <div class="pick-row"><span><Icon name="silver" /> Silver</span><span class="muted small">of {{ n(session.character?.silver) }}</span><input v-model.number="form.give_silver" type="number" min="0" :max="session.character?.silver" aria-label="Silver to give" /></div>
      </div>
      <div>
        <h3>You want</h3>
        <p v-if="!form.to" class="muted small">Choose a player to see what they have.</p>
        <p v-else-if="!theirs.length" class="muted small">{{ form.to }} has nothing tradeable. You can still ask for silver.</p>
        <div v-for="r in theirs" :key="rowKey(r)" class="pick-row"><ItemTag :item="r.item" /> <span class="muted small">×{{ r.tradeable }}</span>
          <input v-model.number="want[rowKey(r)]" type="number" min="0" :max="r.tradeable" placeholder="0" aria-label="Quantity to ask for" /></div>
        <div v-if="form.to" class="pick-row"><span><Icon name="silver" /> Silver</span><span></span><input v-model.number="form.want_silver" type="number" min="0" aria-label="Silver to ask for" /></div>
      </div>
    </div>
    <div class="field"><label>Note (optional)</label><input v-model="form.note" type="text" maxlength="200" placeholder="e.g. for the fox, as discussed" /></div>
    <button class="btn" :disabled="busy || !canSend" @click="send">Send offer</button>
  </div>

  <template v-if="data">
    <h2>Waiting for you <span v-if="data.incoming.length" class="tab-count">{{ data.incoming.length }}</span></h2>
    <p v-if="!data.incoming.length" class="card muted">No offers waiting for you.</p>
    <div v-for="o in data.incoming" :key="o.id" class="card trade-card">
      <div class="trade-head"><PlayerName :name="o.from" /> offers <span class="muted small">· expires in {{ timeUntil(o.expires_at) }}</span></div>
      <div class="trade-swap"><div><div class="k">You get</div><TradeSide v-bind="o.give" /></div><div class="arrow">⇄</div><div><div class="k">You give</div><TradeSide v-bind="o.want" /></div></div>
      <p v-if="o.note" class="small">“{{ o.note }}”</p>
      <div class="row"><button class="btn" :disabled="busy" @click="act(o, 'accept')">Accept</button><button class="btn btn-ghost" :disabled="busy" @click="act(o, 'decline')">Decline</button></div>
    </div>

    <h2>You've offered</h2>
    <p v-if="!data.outgoing.length" class="card muted">No offers waiting on other players.</p>
    <div v-for="o in data.outgoing" :key="o.id" class="card trade-card">
      <div class="trade-head">To <PlayerName :name="o.to" /> <span class="muted small">· expires in {{ timeUntil(o.expires_at) }}</span></div>
      <div class="trade-swap"><div><div class="k">You give (held)</div><TradeSide v-bind="o.give" /></div><div class="arrow">⇄</div><div><div class="k">You get</div><TradeSide v-bind="o.want" /></div></div>
      <button class="btn btn-ghost btn-sm" :disabled="busy" @click="act(o, 'cancel')">Withdraw</button>
    </div>

    <template v-if="data.history.length">
      <h2>History</h2>
      <div class="card table-wrap"><table class="data">
        <tr v-for="o in data.history" :key="o.id">
          <td>{{ o.incoming ? 'From' : 'To' }} <PlayerName :name="o.incoming ? o.from : o.to" /></td>
          <td><span :class="['pill', 'st-' + o.status]">{{ o.status }}</span></td>
          <td class="small"><TradeSide v-bind="o.give" /></td><td class="muted">⇄</td><td class="small"><TradeSide v-bind="o.want" /></td>
          <td class="muted small">{{ timeAgo(o.resolved_at) }}</td>
        </tr>
      </table></div>
    </template>
  </template>
</template>
