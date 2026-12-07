<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import PlayerName from '../components/PlayerName.vue'
import Icon from '../components/Icon.vue'
import ItemArt from '../components/ItemArt.vue'
import ItemTag from '../components/ItemTag.vue'
import { del, get, post } from '../api/client'
import { useAction } from '../action'
import { askConfirm } from '../confirm'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n, rarityClass, timeUntil, copyKey, copyName, parseCopyKey } from '../format'
import type { ActionResult, Auction, AuctionGroup, InventoryRow, Item, Paginated } from '../api/types'

const route = useRoute()
const router = useRouter()
const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const tab = ref<'browse' | 'sell' | 'mine'>(route.path.endsWith('/sell') ? 'sell' : route.path.endsWith('/mine') ? 'mine' : 'browse')
const SORTS: Record<string, string> = { price_asc: 'Price each: low to high', price_desc: 'Price each: high to low', available: 'Most available', ending: 'Ending soonest', newest: 'Newly listed', rarity: 'Rarity', name: 'Name' }
const SLOTS: Record<string, string> = { 1: 'Weapon', 2: 'Shield', 3: 'Armour', 4: 'Pet', 5: 'Consumable', 6: 'Trinket', 7: 'Crate' }
const RARITIES = ['Consumable', 'Common', 'Uncommon', 'Rare', 'Epic', 'Legendary', 'Mythic']

// Browse: one row per item; opening an item shows all of its sell orders.
const f = reactive({ q: String(route.query.q ?? ''), slot: String(route.query.slot ?? ''), rarity: String(route.query.rarity ?? ''), max_buyout: String(route.query.max_buyout ?? ''), usable: route.query.usable === '1', sort: String(route.query.sort ?? 'price_asc'), page: Number(route.query.page ?? 1) })
if (!(f.sort in SORTS)) f.sort = 'price_asc'
const results = ref<Paginated<AuctionGroup> | null>(null)
const showing = ref<number>(Number(route.query.show ?? 0))
const detail = ref<{ item: Item; listings: Auction[] } | null>(null)
const bidFor = ref<Auction | null>(null)
const bidAmount = ref(0)
let typing: number | undefined

function syncUrl() {
  const q = { ...f, usable: f.usable ? 1 : undefined, page: f.page > 1 ? f.page : undefined, show: showing.value || undefined }
  router.replace({ query: Object.fromEntries(Object.entries(q).filter(([, v]) => v !== '' && v !== undefined && v !== 'price_asc')) as Record<string, string> })
}
async function search() {
  syncUrl()
  results.value = await get<Paginated<AuctionGroup>>('/auctions/items', { ...f, usable: f.usable ? 1 : undefined, page: f.page > 1 ? f.page : undefined })
}
watch(() => [f.slot, f.rarity, f.usable, f.sort], () => { f.page = 1; search() })
watch(() => [f.q, f.max_buyout], () => { clearTimeout(typing); typing = window.setTimeout(() => { f.page = 1; search() }, 500) })
function page(p: number) { f.page = p; search() }

async function loadDetail() {
  if (!showing.value) { detail.value = null; return }
  detail.value = await get<{ item: Item; listings: Auction[] }>(`/auctions/items/${showing.value}`)
}
function open(g: AuctionGroup) { showing.value = g.item.id; detail.value = null; syncUrl(); loadDetail(); window.scrollTo({ top: 0 }) }
function back() { showing.value = 0; detail.value = null; syncUrl(); search() }
const cheapest = computed(() => detail.value?.listings.find((a) => !a.is_mine) ?? null)
// "+0 to +3", "2 reforged", "Lv 2–9": what range of copies an item row covers.
function variants(g: AuctionGroup): string {
  const parts: string[] = []
  if (g.plus.max > 0) parts.push(g.plus.min === g.plus.max ? `+${g.plus.max}` : `+${g.plus.min} to +${g.plus.max}`)
  if (g.reforged) parts.push(`${g.reforged} reforged`)
  if (g.item.slot === 4 && g.pet_level.max > 1) parts.push(g.pet_level.min === g.pet_level.max ? `Lv ${g.pet_level.max}` : `Lv ${g.pet_level.min}–${g.pet_level.max}`)
  return parts.join(' · ')
}
const refresh = () => (showing.value ? loadDetail() : search())

// How many to buy from each consumable listing (defaults to the whole lot).
const buyQty = reactive<Record<number, number>>({})
const qtyOf = (a: Auction) => (a.splittable ? Math.min(Math.max(1, Math.floor(buyQty[a.id] ?? a.quantity)), a.quantity) : a.quantity)
// Mirrors the server: a part lot costs its share of the buyout, rounded up.
const costOf = (a: Auction) => { const q = qtyOf(a); return q === a.quantity ? a.buyout : Math.ceil((a.buyout * q) / a.quantity) }
async function buy(a: Auction) {
  const q = qtyOf(a), cost = costOf(a)
  if (!(await askConfirm({ title: `Buy ${copyName(a.item)}${q > 1 ? ' ×' + q : ''}?`, body: `It costs ${n(cost)} silver.`, action: `Buy for ${n(cost)} silver` }))) return
  if (await run(() => post<ActionResult>(`/auctions/${a.id}/buyout`, a.splittable ? { quantity: q } : {}))) {
    flash.show('success', `Bought ${copyName(a.item)}${q > 1 ? ' ×' + q : ''}. Collect it from your notifications.`)
    delete buyQty[a.id]
    refresh()
  }
}
function openBid(a: Auction) { bidFor.value = a; bidAmount.value = a.minimum_bid }
async function bid() {
  const a = bidFor.value!
  if (await run(() => post<ActionResult>(`/auctions/${a.id}/bid`, { amount: bidAmount.value, quantity: a.quantity }))) { flash.show('success', 'Bid placed. You are the high bidder.'); bidFor.value = null; refresh() }
}

// Sell
const inventory = ref<InventoryRow[]>([])
const sell = reactive({ item_id: Number(route.query.item ?? 0), plus: Number(route.query.plus ?? 0), pet_level: Number(route.query.pet_level ?? 1), pet_xp: Number(route.query.pet_xp ?? 0), suffix: (route.query.suffix as string | undefined) || null, quantity: 1, hours: 24 })
// The select picks a bag row: an item at one upgrade level.
const sellRow = computed({
  get: () => (sell.item_id ? copyKey({ id: sell.item_id, plus: sell.plus, pet_level: sell.pet_level, pet_xp: sell.pet_xp, suffix: sell.suffix }) : ''),
  set: (k: string) => { Object.assign(sell, parseCopyKey(k)) },
})
// Only what can actually be sold: no keys, no bound starter-pack copies.
async function loadInventory() {
  inventory.value = (await get<{ items: InventoryRow[] }>('/inventory')).items.filter((i) => i.item.slot !== 8 && i.tradeable > 0)
  if (chosen.value) query.value = label(chosen.value) // arrived from the Inventory "Auction" link
}

// Item typeahead: type to filter your sellable items, pick with the mouse or arrow keys + Enter.
const query = ref('')
const listOpen = ref(false)
const hi = ref(0)
const rowKey = (i: InventoryRow) => copyKey(i.item)
const label = (i: InventoryRow) => copyName(i.item)
const chosen = computed(() => inventory.value.find((i) => rowKey(i) === sellRow.value) ?? null)
const matches = computed(() => {
  const words = query.value.trim().toLowerCase().split(/\s+/).filter(Boolean)
  const hay = (i: InventoryRow) => `${label(i)} ${i.item.rarity_name ?? ''} ${i.item.slot_name ?? ''}`.toLowerCase()
  return inventory.value.filter((i) => words.every((w) => hay(i).includes(w))).slice(0, 12)
})
function choose(i: InventoryRow) {
  sellRow.value = rowKey(i)
  query.value = label(i)
  listOpen.value = false
  sell.quantity = Math.min(Math.max(1, sell.quantity), i.tradeable)
}
function typed() {
  listOpen.value = true
  hi.value = 0
  if (chosen.value && query.value !== label(chosen.value)) sell.item_id = 0 // editing the text clears the pick
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()
    listOpen.value = true
    const len = matches.value.length
    if (len) hi.value = (hi.value + (e.key === 'ArrowDown' ? 1 : len - 1)) % len
  } else if (e.key === 'Enter' && listOpen.value && matches.value[hi.value]) {
    e.preventDefault()
    choose(matches.value[hi.value])
  } else if (e.key === 'Escape') {
    listOpen.value = false
  }
}
const closeSoon = () => setTimeout(() => (listOpen.value = false), 150) // let a click on a suggestion land first

// Prices can be entered per unit (multiplied by the quantity) or for the whole lot.
const perUnit = ref(true)
const price = reactive({ start: 0, buyout: 0 })
const totals = computed(() => {
  const q = Math.max(1, sell.quantity || 1)
  return perUnit.value ? { start: price.start * q, buyout: price.buyout * q } : { start: price.start, buyout: price.buyout }
})
const each = (total: number) => n(Math.floor(total / Math.max(1, sell.quantity || 1)))
watch(perUnit, (unit) => {
  // Keep the same overall price when switching modes.
  const q = Math.max(1, sell.quantity || 1)
  price.start = unit ? Math.max(1, Math.round(price.start / q)) : price.start * q
  price.buyout = unit ? Math.max(1, Math.round(price.buyout / q)) : price.buyout * q
})
async function post_() {
  const r = await run(() => post<ActionResult>('/auctions', { ...sell, starting_bid: totals.value.start, buyout: totals.value.buyout }))
  if (r) {
    flash.show('success', 'Listed. The auctioneer took a 5% fee.')
    Object.assign(price, { start: 0, buyout: 0 })
    sell.item_id = 0
    query.value = ''
    tab.value = 'mine'
    loadMine()
  }
}

// Mine
const mine = ref<{ open: Auction[]; history: Auction[]; bids: Auction[] } | null>(null)
async function loadMine() { mine.value = await get('/auctions/mine') }
async function cancel(a: Auction) { if (await run(() => del<ActionResult>(`/auctions/${a.id}`))) loadMine() }

watch(tab, (t) => {
  router.replace({ path: t === 'browse' ? '/auctions' : `/auctions/${t}`, query: t === 'sell' ? route.query : {} })
  if (t === 'browse') { showing.value = 0; search() }
  if (t === 'sell') loadInventory()
  if (t === 'mine') loadMine()
})
onMounted(() => (tab.value === 'browse' ? (showing.value ? loadDetail() : search()) : tab.value === 'sell' ? loadInventory() : loadMine()))
</script>

<template>
  <div class="card-head"><h1>Auction House</h1><span class="pill"><Icon name="silver" /> {{ n(session.character?.silver) }}</span></div>
  <div class="tabs">
    <a href="#" :class="{ active: tab === 'browse' }" @click.prevent="tab = 'browse'"><Icon name="gavel" /> Browse</a>
    <a href="#" :class="{ active: tab === 'sell' }" @click.prevent="tab = 'sell'"><Icon name="bag" /> Sell an item</a>
    <a href="#" :class="{ active: tab === 'mine' }" @click.prevent="tab = 'mine'"><Icon name="user" /> My listings <span v-if="mine?.open.length" class="tab-count">{{ mine.open.length }}</span></a>
  </div>

  <template v-if="tab === 'browse' && showing">
    <button class="btn btn-ghost btn-sm ah-back" @click="back">‹ All results</button>
    <div v-if="detail" class="card ah-detail">
      <div class="ah-detail-head">
        <ItemArt :item="detail.item" />
        <div class="ah-card-title"><ItemTag :item="detail.item" />
          <div class="muted small">{{ detail.item.rarity ? detail.item.rarity_name + ' ' : '' }}{{ detail.item.slot_name }}<template v-if="detail.item.use_action === 'Wear'"> · req {{ detail.item.level_req }}</template></div></div>
        <div v-if="detail.listings.length" class="ah-detail-sum"><div class="k">For sale</div><div class="v">{{ n(detail.listings.reduce((t, a) => t + a.quantity, 0)) }} <small class="muted">in {{ detail.listings.length }} {{ detail.listings.length === 1 ? 'listing' : 'listings' }}</small></div></div>
        <div v-if="cheapest" class="ah-detail-sum"><div class="k">Cheapest</div><div class="v"><Icon name="silver" /> {{ n(Math.ceil(cheapest.unit_buyout)) }} <small class="muted">each</small></div></div>
      </div>
      <p v-if="!detail.listings.length" class="muted ah-empty">None left for sale. <a href="#" @click.prevent="back">Back to results</a>.</p>
      <div v-else class="ah-orders" role="table" aria-label="Sell orders">
        <div class="ah-order ah-order-head" role="row"><span role="columnheader">Copy</span><span role="columnheader" class="num">Qty</span><span role="columnheader" class="num">Each</span><span role="columnheader" class="num">Buyout</span><span role="columnheader" class="num">Bid</span><span role="columnheader">Seller</span><span role="columnheader">Ends</span><span></span></div>
        <div v-for="(a, i) in detail.listings" :key="a.id" :class="['ah-order', { 'is-mine': a.is_mine, 'is-winning': a.is_winning, 'is-best': i === 0 && !a.is_mine }]" role="row">
          <span class="ah-o-copy" role="cell"><ItemTag :item="a.item" /><span v-if="a.is_mine" class="pill ah-flag">Yours</span><span v-else-if="a.is_winning" class="pill ah-flag ah-flag-win">Winning</span></span>
          <span class="num" role="cell" data-k="Qty">{{ a.quantity }}</span>
          <span class="num ah-o-each" role="cell" data-k="Each"><Icon name="silver" /> {{ n(Math.ceil(a.unit_buyout)) }}</span>
          <span class="num" role="cell" data-k="Buyout">{{ n(a.buyout) }}</span>
          <span class="num" role="cell" data-k="Bid">{{ n(a.current_bid ?? a.starting_bid) }}<small v-if="a.has_bids" class="muted"> bid</small></span>
          <span class="ah-o-seller" role="cell" data-k="Seller"><PlayerName :name="a.seller" /></span>
          <span role="cell" data-k="Ends" :class="new Date(a.ends_at).getTime() - Date.now() < 3600e3 ? 'ah-ending' : 'muted'">{{ timeUntil(a.ends_at) }}</span>
          <span class="ah-o-actions" role="cell">
            <button v-if="a.is_mine" class="btn btn-ghost btn-sm" @click="tab = 'mine'">Manage</button>
            <template v-else>
              <input v-if="a.splittable && a.quantity > 1" v-model.number="buyQty[a.id]" class="ah-buy-qty" type="number" min="1" :max="a.quantity" :placeholder="String(a.quantity)" :aria-label="`How many of ${a.quantity} to buy`" />
              <button class="btn btn-sm" :disabled="busy || (session.character?.silver ?? 0) < costOf(a)" :title="`${n(costOf(a))} silver`" @click="buy(a)">Buy<template v-if="a.splittable && qtyOf(a) < a.quantity"> {{ qtyOf(a) }}</template></button>
              <button class="btn btn-ghost btn-sm" @click="openBid(a)">{{ a.is_winning ? 'Raise' : 'Bid' }}</button>
            </template>
          </span>
        </div>
      </div>
    </div>
  </template>

  <template v-else-if="tab === 'browse'">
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
    <div v-if="results" class="ah-summary muted small">{{ n(results.meta.total) }} {{ results.meta.total === 1 ? 'item' : 'items' }} for sale<template v-if="f.q"> matching “{{ f.q }}”</template></div>
    <div v-if="results && !results.data.length" class="card muted ah-empty">Nothing matches. Try a shorter search, or <a href="#" @click.prevent="tab = 'sell'">list something</a>.</div>
    <div v-else-if="results" class="card ah-groups">
      <div class="ah-group ah-group-head"><span>Item</span><span class="num">Available</span><span class="num">From (each)</span><span></span></div>
      <button v-for="g in results.data" :key="g.item.id" type="button" :class="['ah-group', rarityClass(g.item.rarity)]" @click="open(g)">
        <span class="ah-g-item"><ItemArt :item="g.item" /><span class="ah-card-title"><span :class="['ah-g-name', rarityClass(g.item.rarity)]">{{ g.item.name }}</span>
          <span class="muted small">{{ g.item.rarity ? g.item.rarity_name + ' ' : '' }}{{ g.item.slot_name }}<template v-if="g.item.use_action === 'Wear'"> · req {{ g.item.level_req }}</template><template v-if="variants(g)"> · {{ variants(g) }}</template></span></span></span>
        <span class="num ah-g-qty">{{ n(g.quantity) }}<small class="muted">{{ g.listings > 1 ? ` in ${g.listings} listings` : '' }}</small></span>
        <span class="num ah-g-price"><Icon name="silver" /> {{ n(g.lowest_unit_buyout) }}</span>
        <span class="ah-g-go" aria-hidden="true">›</span>
      </button>
    </div>
    <nav v-if="results && results.meta.last_page > 1" class="pager">
      <button v-if="f.page > 1" class="btn btn-ghost btn-sm" @click="page(f.page - 1)">Previous</button>
      <span class="muted small">Page {{ f.page }} of {{ results.meta.last_page }}</span>
      <button v-if="f.page < results.meta.last_page" class="btn btn-ghost btn-sm" @click="page(f.page + 1)">Next</button>
    </nav>
  </template>

  <div v-if="bidFor" class="modal-scrim" @click.self="bidFor = null">
    <form class="card modal" @submit.prevent="bid">
      <h2>Bid on {{ copyName(bidFor.item) }}<template v-if="bidFor.quantity > 1"> ×{{ bidFor.quantity }}</template></h2>
      <p class="muted small">Minimum {{ n(bidFor.minimum_bid) }} silver for the lot. If someone outbids you, your silver comes straight back.</p>
      <div class="row"><input v-model.number="bidAmount" type="number" :min="bidFor.minimum_bid" :max="bidFor.buyout - 1" style="width: 160px" /><button class="btn" :disabled="busy">Place bid</button><button type="button" class="btn btn-ghost" @click="bidFor = null">Cancel</button></div>
    </form>
  </div>

  <div v-if="tab === 'sell'" class="card form-narrow">
    <h2>Sell an item</h2>
    <p v-if="!inventory.length" class="muted">You have nothing to sell. Starter pack items and upgraded weapons, shields and armour are bound to you.</p>
    <form v-else @submit.prevent="post_">
      <div class="field typeahead">
        <label for="ah-item">Item</label>
        <div class="typeahead-box">
        <input id="ah-item" v-model="query" type="text" autocomplete="off" placeholder="Start typing an item name…" role="combobox" :aria-expanded="listOpen" aria-controls="ah-item-list"
          @input="typed" @focus="listOpen = true" @blur="closeSoon" @keydown="onKey" />
        <ul v-if="listOpen && matches.length" id="ah-item-list" class="typeahead-list" role="listbox">
          <li v-for="(i, k) in matches" :key="rowKey(i)" role="option" :aria-selected="k === hi" :class="{ hi: k === hi }" @mousedown.prevent="choose(i)" @mouseenter="hi = k">
            <ItemTag :item="i.item" /><span class="muted small ta-meta">{{ i.item.rarity ? i.item.rarity_name + ' ' : '' }}{{ i.item.slot_name }} · {{ i.tradeable }} to sell</span>
          </li>
        </ul>
        <div v-else-if="listOpen && query && !chosen" class="typeahead-list typeahead-empty muted small">Nothing you can sell matches “{{ query }}”.</div>
        </div>
        <div v-if="chosen" class="small muted">Selected: <b>{{ label(chosen) }}</b> · you can sell up to {{ chosen.tradeable }}</div>
      </div>
      <div class="field"><label>Quantity</label><input v-model.number="sell.quantity" type="number" min="1" :max="chosen?.tradeable" required /></div>
      <div class="field">
        <label>Price</label>
        <div class="seg">
          <button type="button" :class="['btn', 'btn-sm', perUnit ? '' : 'btn-ghost']" @click="perUnit = true">Per unit</button>
          <button type="button" :class="['btn', 'btn-sm', perUnit ? 'btn-ghost' : '']" @click="perUnit = false">For the lot</button>
        </div>
      </div>
      <div class="field"><label>Starting bid {{ perUnit ? 'each' : 'for the lot' }} (silver)</label><input v-model.number="price.start" type="number" min="1" required />
        <div v-if="sell.quantity > 1 && price.start" class="small muted">{{ perUnit ? `= ${n(totals.start)} for ${sell.quantity}` : `= ${each(totals.start)} each` }}</div></div>
      <div class="field"><label>Buyout {{ perUnit ? 'each' : 'for the lot' }} (silver)</label><input v-model.number="price.buyout" type="number" min="1" required />
        <div v-if="sell.quantity > 1 && price.buyout" class="small muted">{{ perUnit ? `= ${n(totals.buyout)} for ${sell.quantity}` : `= ${each(totals.buyout)} each` }}</div></div>
      <p v-if="price.start && price.buyout && totals.buyout <= totals.start" class="field-error">The buyout must be higher than the starting bid.</p>
      <div class="field"><label>Duration</label><select v-model.number="sell.hours"><option :value="6">6 hours</option><option :value="12">12 hours</option><option :value="24">24 hours</option><option :value="48">48 hours</option></select></div>
      <p class="muted small">The auctioneer charges 5% of the buyout up front<template v-if="totals.buyout"> ({{ n(Math.ceil(totals.buyout * 0.05)) }} silver)</template>.</p>
      <button class="btn btn-block" :disabled="busy || !sell.item_id || !totals.start || totals.buyout <= totals.start">Post listing</button>
    </form>
  </div>

  <template v-else-if="tab === 'mine' && mine">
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
  <p class="muted small"><RouterLink to="/character#bags">Back to your bags</RouterLink></p>
</template>
