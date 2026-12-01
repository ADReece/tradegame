<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import PlayerName from '../components/PlayerName.vue'
import Icon from '../components/Icon.vue'
import ItemArt from '../components/ItemArt.vue'
import ItemTag from '../components/ItemTag.vue'
import { del, get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n, rarityClass, timeUntil } from '../format'
import type { ActionResult, Auction, InventoryRow, Paginated } from '../api/types'

const route = useRoute()
const router = useRouter()
const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const tab = ref<'browse' | 'sell' | 'mine'>(route.path.endsWith('/sell') ? 'sell' : route.path.endsWith('/mine') ? 'mine' : 'browse')
const SORTS: Record<string, string> = { ending: 'Ending soonest', newest: 'Newest', price_asc: 'Buyout: low to high', price_desc: 'Buyout: high to low', bid_asc: 'Bid: low to high', rarity: 'Rarity' }
const SLOTS: Record<string, string> = { 1: 'Weapon', 2: 'Shield', 3: 'Armour', 4: 'Pet', 5: 'Consumable', 6: 'Trinket', 7: 'Crate' }
const RARITIES = ['Consumable', 'Common', 'Uncommon', 'Rare', 'Epic', 'Legendary', 'Mythic']

// Browse
const f = reactive({ q: String(route.query.q ?? ''), slot: String(route.query.slot ?? ''), rarity: String(route.query.rarity ?? ''), max_buyout: String(route.query.max_buyout ?? ''), usable: route.query.usable === '1', sort: String(route.query.sort ?? 'ending'), page: Number(route.query.page ?? 1) })
const results = ref<Paginated<Auction> | null>(null)
const bidFor = ref<Auction | null>(null)
const bidAmount = ref(0)
let typing: number | undefined

async function search() {
  const q = { ...f, usable: f.usable ? 1 : undefined, page: f.page > 1 ? f.page : undefined }
  router.replace({ query: Object.fromEntries(Object.entries(q).filter(([, v]) => v !== '' && v !== undefined && v !== 'ending')) as Record<string, string> })
  results.value = await get<Paginated<Auction>>('/auctions', q)
}
watch(() => [f.slot, f.rarity, f.usable, f.sort], () => { f.page = 1; search() })
watch(() => [f.q, f.max_buyout], () => { clearTimeout(typing); typing = window.setTimeout(() => { f.page = 1; search() }, 500) })
function page(p: number) { f.page = p; search() }

async function buy(a: Auction) {
  if (!confirm(`Buy ${a.item.name}${a.quantity > 1 ? ' ×' + a.quantity : ''} for ${n(a.buyout)} silver?`)) return
  if (await run(() => post<ActionResult>(`/auctions/${a.id}/buyout`))) { flash.show('success', `Bought ${a.item.name}.`); search() }
}
function openBid(a: Auction) { bidFor.value = a; bidAmount.value = a.minimum_bid }
async function bid() {
  const a = bidFor.value!
  if (await run(() => post<ActionResult>(`/auctions/${a.id}/bid`, { amount: bidAmount.value }))) { flash.show('success', 'Bid placed. You are the high bidder.'); bidFor.value = null; search() }
}

// Sell
const inventory = ref<InventoryRow[]>([])
const sell = reactive({ item_id: Number(route.query.item ?? 0), plus: Number(route.query.plus ?? 0), quantity: 1, starting_bid: 0, buyout: 0, hours: 24 })
// The select picks a bag row: an item at one upgrade level.
const sellRow = computed({
  get: () => (sell.item_id ? `${sell.item_id}:${sell.plus}` : ''),
  set: (k: string) => { const [id, plus] = k.split(':').map(Number); sell.item_id = id; sell.plus = plus || 0 },
})
// Only what can actually be sold: no keys, no bound starter-pack copies.
async function loadInventory() { inventory.value = (await get<{ items: InventoryRow[] }>('/inventory')).items.filter((i) => i.item.slot !== 8 && i.tradeable > 0) }
async function post_() {
  const r = await run(() => post<ActionResult>('/auctions', sell))
  if (r) { flash.show('success', 'Listed. The auctioneer took a 5% fee.'); tab.value = 'mine'; loadMine() }
}

// Mine
const mine = ref<{ open: Auction[]; history: Auction[]; bids: Auction[] } | null>(null)
async function loadMine() { mine.value = await get('/auctions/mine') }
async function cancel(a: Auction) { if (await run(() => del<ActionResult>(`/auctions/${a.id}`))) loadMine() }

watch(tab, (t) => {
  router.replace({ path: t === 'browse' ? '/auctions' : `/auctions/${t}`, query: t === 'sell' ? route.query : {} })
  if (t === 'browse') search()
  if (t === 'sell') loadInventory()
  if (t === 'mine') loadMine()
})
onMounted(() => (tab.value === 'browse' ? search() : tab.value === 'sell' ? loadInventory() : loadMine()))
</script>

<template>
  <div class="card-head"><h1>Auction House</h1><span class="pill"><Icon name="silver" /> {{ n(session.character?.silver) }}</span></div>
  <div class="tabs">
    <a href="#" :class="{ active: tab === 'browse' }" @click.prevent="tab = 'browse'"><Icon name="gavel" /> Browse</a>
    <a href="#" :class="{ active: tab === 'sell' }" @click.prevent="tab = 'sell'"><Icon name="bag" /> Sell an item</a>
    <a href="#" :class="{ active: tab === 'mine' }" @click.prevent="tab = 'mine'"><Icon name="user" /> My listings <span v-if="mine?.open.length" class="tab-count">{{ mine.open.length }}</span></a>
  </div>

  <template v-if="tab === 'browse'">
    <form class="card ah-filters" role="search" @submit.prevent="search">
      <div class="ah-search"><input v-model="f.q" type="search" placeholder="Search items…" aria-label="Search items" maxlength="60" /><button class="btn">Search</button></div>
      <div class="ah-filter-row">
        <label>Type <select v-model="f.slot"><option value="">Any</option><option v-for="(l, k) in SLOTS" :key="k" :value="k">{{ l }}</option></select></label>
        <label>Rarity <select v-model="f.rarity"><option value="">Any</option><option v-for="(l, i) in RARITIES" :key="i" :value="String(i)">{{ l }}</option></select></label>
        <label>Max buyout <input v-model="f.max_buyout" type="number" min="1" placeholder="any" inputmode="numeric" /></label>
        <label>Sort <select v-model="f.sort"><option v-for="(l, k) in SORTS" :key="k" :value="k">{{ l }}</option></select></label>
        <label class="ah-check"><input v-model="f.usable" type="checkbox" /> Usable at my level</label>
      </div>
    </form>
    <div v-if="results" class="ah-summary muted small">{{ n(results.meta.total) }} {{ results.meta.total === 1 ? 'listing' : 'listings' }}<template v-if="f.q"> matching “{{ f.q }}”</template></div>
    <div v-if="results && !results.data.length" class="card muted ah-empty">Nothing matches. Try a shorter search, or <a href="#" @click.prevent="tab = 'sell'">list something</a>.</div>
    <div class="ah-grid">
      <article v-for="a in results?.data" :key="a.id" :class="['card', 'ah-card', rarityClass(a.item.rarity), { 'is-mine': a.is_mine, 'is-winning': a.is_winning }]">
        <div class="ah-card-top">
          <ItemArt :item="a.item" />
          <div class="ah-card-title"><ItemTag :item="a.item" /><span v-if="a.quantity > 1" class="qty"> ×{{ a.quantity }}</span>
            <div class="muted small">{{ a.item.rarity ? a.item.rarity_name + ' ' : '' }}{{ a.item.slot_name }}<template v-if="a.item.use_action === 'Wear'"> · req {{ a.item.level_req }}</template></div></div>
          <span v-if="a.is_mine" class="pill ah-flag">Yours</span><span v-else-if="a.is_winning" class="pill ah-flag ah-flag-win">Winning</span>
        </div>
        <div class="ah-prices">
          <div><div class="k">{{ a.has_bids ? 'Current bid' : 'Starting bid' }}</div><div class="v"><Icon name="silver" /> {{ n(a.current_bid ?? a.starting_bid) }}</div></div>
          <div><div class="k">Buyout</div><div class="v"><Icon name="silver" /> {{ n(a.buyout) }}</div></div>
        </div>
        <div class="ah-meta small"><span class="muted">by <PlayerName :name="a.seller" /></span><span :class="new Date(a.ends_at).getTime() - Date.now() < 3600e3 ? 'ah-ending' : 'muted'">{{ timeUntil(a.ends_at) }} left</span></div>
        <div class="ah-actions">
          <button v-if="a.is_mine" class="btn btn-ghost btn-sm" @click="tab = 'mine'">Manage</button>
          <template v-else>
            <button class="btn btn-sm" :disabled="busy || (session.character?.silver ?? 0) < a.buyout" @click="buy(a)">Buy now</button>
            <button class="btn btn-ghost btn-sm" @click="openBid(a)">{{ a.is_winning ? 'Raise bid' : 'Bid' }}</button>
          </template>
        </div>
      </article>
    </div>
    <nav v-if="results && results.meta.last_page > 1" class="pager">
      <button v-if="f.page > 1" class="btn btn-ghost btn-sm" @click="page(f.page - 1)">Previous</button>
      <span class="muted small">Page {{ f.page }} of {{ results.meta.last_page }}</span>
      <button v-if="f.page < results.meta.last_page" class="btn btn-ghost btn-sm" @click="page(f.page + 1)">Next</button>
    </nav>
    <div v-if="bidFor" class="modal-scrim" @click.self="bidFor = null">
      <form class="card modal" @submit.prevent="bid">
        <h2>Bid on {{ bidFor.item.name }}</h2>
        <p class="muted small">Minimum {{ n(bidFor.minimum_bid) }} silver. If someone outbids you, your silver comes straight back.</p>
        <div class="row"><input v-model.number="bidAmount" type="number" :min="bidFor.minimum_bid" :max="bidFor.buyout - 1" style="width: 160px" /><button class="btn" :disabled="busy">Place bid</button><button type="button" class="btn btn-ghost" @click="bidFor = null">Cancel</button></div>
      </form>
    </div>
  </template>

  <div v-else-if="tab === 'sell'" class="card form-narrow">
    <h2>Sell an item</h2>
    <p v-if="!inventory.length" class="muted">You have nothing to sell. Starter pack items and upgraded weapons, shields and armour are bound to you.</p>
    <form v-else @submit.prevent="post_">
      <div class="field"><label>Item</label><select v-model="sellRow" required><option value="" disabled>Choose…</option><option v-for="i in inventory" :key="`${i.item.id}:${i.plus ?? 0}`" :value="`${i.item.id}:${i.plus ?? 0}`">{{ i.item.name }}{{ i.plus ? ` +${i.plus}` : '' }} ({{ i.tradeable }})</option></select></div>
      <div class="field"><label>Quantity</label><input v-model.number="sell.quantity" type="number" min="1" required /></div>
      <div class="field"><label>Starting bid (silver)</label><input v-model.number="sell.starting_bid" type="number" min="1" required /></div>
      <div class="field"><label>Buyout (silver)</label><input v-model.number="sell.buyout" type="number" min="2" required /></div>
      <div class="field"><label>Duration</label><select v-model.number="sell.hours"><option :value="6">6 hours</option><option :value="12">12 hours</option><option :value="24">24 hours</option><option :value="48">48 hours</option></select></div>
      <p class="muted small">The auctioneer charges 5% of the buyout up front<template v-if="sell.buyout"> ({{ n(Math.ceil(sell.buyout * 0.05)) }} silver)</template>.</p>
      <button class="btn btn-block" :disabled="busy || !sell.item_id">Post listing</button>
    </form>
  </div>

  <template v-else-if="mine">
    <div class="card table-wrap">
      <h2>Open listings</h2>
      <p v-if="!mine.open.length" class="muted">You have no open listings. <a href="#" @click.prevent="tab = 'sell'">Sell something</a>.</p>
      <table v-else class="data">
        <tr><th>Item</th><th class="num">Qty</th><th>Ends</th><th class="num">Bid</th><th class="num">Buyout</th><th></th></tr>
        <tr v-for="a in mine.open" :key="a.id"><td><ItemTag :item="a.item" /></td><td class="num">{{ a.quantity }}</td><td class="muted">{{ timeUntil(a.ends_at) }}</td>
          <td class="num">{{ n(a.current_bid ?? a.starting_bid) }} <span v-if="a.has_bids" class="badge r2">bid</span></td><td class="num">{{ n(a.buyout) }}</td>
          <td><button v-if="!a.has_bids" class="btn btn-ghost btn-sm" :disabled="busy" @click="cancel(a)">Cancel</button></td></tr>
      </table>
    </div>
    <div v-if="mine.bids.length" class="card table-wrap">
      <h2>Your winning bids</h2>
      <table class="data"><tr v-for="a in mine.bids" :key="a.id"><td><ItemTag :item="a.item" /></td><td class="num">{{ n(a.current_bid) }}</td><td class="muted">{{ timeUntil(a.ends_at) }}</td></tr></table>
    </div>
    <div v-if="mine.history.length" class="card table-wrap">
      <h2>Recent history</h2>
      <table class="data"><tr v-for="a in mine.history" :key="a.id"><td><ItemTag :item="a.item" /></td><td class="num">{{ a.quantity }}</td>
        <td><span v-if="a.status === 'sold'" class="badge r2">Sold</span><span v-else class="pill">{{ a.status }}</span></td><td class="num">{{ a.status === 'sold' ? n(a.current_bid) : '—' }}</td></tr></table>
    </div>
  </template>
  <p class="muted small"><RouterLink to="/inventory">Back to inventory</RouterLink></p>
</template>
