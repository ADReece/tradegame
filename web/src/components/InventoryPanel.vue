<script setup lang="ts">
// Your bags (with the Forge), shown on the Character page below your worn gear.
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import Icon from './Icon.vue'
import ItemArt from './ItemArt.vue'
import ItemCard from './ItemCard.vue'
import ItemTag from './ItemTag.vue'
import BattleLog from './BattleLog.vue'
import CrateOpener from './CrateOpener.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { askConfirm } from '../confirm'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n, rarityClass, timeAgo, copyFields, copyKey, copyName } from '../format'
import type { ActionResult, InventoryRow, Item, LogEvent } from '../api/types'

type Tab = 'all' | 'gear' | 'use' | 'herbs' | 'crates' | 'forge'
const route = useRoute()
const router = useRouter()
const session = useSession()
const { busy, run } = useAction()
const flash = useFlash()
const items = ref<InventoryRow[]>([])
const log = ref<LogEvent[]>([])
const tab = ref<Tab>((['all', 'gear', 'use', 'herbs', 'crates', 'forge'] as Tab[]).includes(route.query.tab as Tab) ? (route.query.tab as Tab) : 'all')
const loaded = ref(false)
const opening = ref<Item | null>(null)
const forge = ref<{ dust: number; forge: { item: Item; cost: number }[]; recent_pulls: { player: string; item: Item; from: string | null; looted: boolean; at: string }[] } | null>(null)

const shown = computed(() => items.value.filter(({ item }) =>
  tab.value === 'all' || (tab.value === 'gear' && item.use_action === 'Wear') || (tab.value === 'use' && item.use_action === 'Consume') || (tab.value === 'herbs' && item.slot === 10) || (tab.value === 'crates' && [7, 8].includes(item.slot))))

async function load() {
  items.value = (await get<{ items: InventoryRow[] }>('/inventory')).items
  loaded.value = true
}
async function loadForge() {
  forge.value = await get('/crates')
}
async function use(item: Item) {
  const r = await run(() => post<ActionResult>(`/inventory/${item.id}/use`, item.use_action === 'Wear' ? copyFields(item) : {}))
  if (r) { log.value = r.log; await load() }
}
async function salvage(item: Item, quantity = 1) {
  const yes = await askConfirm({
    title: 'Salvage item?',
    body: `Salvage ${quantity > 1 ? quantity + '× ' : ''}${copyName(item)} into ${n((item.salvage_dust ?? 0) * quantity)} dust? This cannot be undone.`,
    warning: item.rarity >= 4 ? 'This is an Epic or better item.' : undefined,
    action: 'Salvage',
    danger: true,
  })
  if (!yes) return
  const r = await run(() => post<ActionResult & { dust: number }>(`/inventory/${item.id}/salvage`, { quantity, ...copyFields(item) }))
  if (r) { flash.show('success', `Salvaged into ${r.dust} dust.`); await load() }
}
async function sellToMerchant(item: Item) {
  const r = await run(() => post<ActionResult & { sold: { silver_earned: number } }>('/merchant/sell', { item_id: item.id, quantity: 1, ...copyFields(item) }))
  if (r) { flash.show('success', `Sold ${copyName(item)} to the merchant for ${n(r.sold.silver_earned)} silver.`); await load() }
}
async function forgeItem(item: Item, cost: number) {
  if (!(await askConfirm({ title: `Forge ${item.name}?`, body: `It costs ${n(cost)} dust.`, action: 'Forge' }))) return
  if (await run(() => post<ActionResult>(`/forge/${item.id}`))) { flash.show('success', `The forge glows and yields ${item.name}.`); loadForge(); load() }
}
async function refreshAfterOpen() {
  await Promise.all([load(), session.refresh()])
}

watch(tab, (t) => {
  router.replace({ query: t === 'all' ? {} : { tab: t }, hash: '#bags' })
  if (t === 'forge' && !forge.value) loadForge()
})
onMounted(() => {
  load()
  if (tab.value === 'forge') loadForge()
})
// The Character page reloads the bags after taking gear off.
defineExpose({ load })
</script>

<template>
  <div id="bags" class="card-head bags-head"><h2>Bags</h2><span class="bags-tools"><RouterLink class="btn btn-ghost btn-sm" :to="{ path: '/workshop', query: { mode: 'salvage' } }" title="Pick several items and salvage them together">Salvage several</RouterLink> <span class="pill"><Icon name="dust" /> {{ n(session.character?.dust) }} dust</span></span></div>
  <div class="tabs">
    <a v-for="[k, l] in [['all', 'Everything'], ['gear', 'Gear'], ['use', 'Potions'], ['herbs', 'Herbs'], ['crates', 'Crates and keys'], ['forge', 'Forge']]" :key="k" href="#" :class="{ active: tab === k }" @click.prevent="tab = k as Tab">{{ l }}</a>
  </div>
  <BattleLog :events="log" />

  <template v-if="tab !== 'forge'">
    <p v-if="loaded && !shown.length" class="card muted">Nothing here. Go <RouterLink to="/hunt">hunting</RouterLink>.</p>
    <div class="grid">
      <ItemCard v-for="{ item, quantity, bound, tradeable } in shown" :key="copyKey(item)" :item="item" :quantity="quantity">
        <span v-if="bound" class="pill bound-pill" :title="item.plus ? 'Upgraded weapons, shields and armour are bound to you' : 'Starter pack: usable, but bound to you and cannot be sold'">{{ bound === quantity ? 'Bound' : bound + ' bound' }}</span>
        <button v-if="item.use_action === 'Wear'" class="btn btn-sm" :disabled="busy" @click="use(item)">Equip</button>
        <button v-else-if="item.use_action === 'Consume'" class="btn btn-sm" :disabled="busy" @click="use(item)">Use</button>
        <button v-else-if="item.use_action === 'Open'" class="btn btn-sm" @click="opening = item">Open</button>
        <RouterLink v-if="tradeable > 0 && item.slot !== 8" class="btn btn-ghost btn-sm" :to="{ path: '/auctions/sell', query: { item: item.id, plus: item.plus || 0, pet_level: item.pet_level ?? 1, pet_xp: item.pet_xp ?? 0, ...(item.suffix ? { suffix: item.suffix.key } : {}) } }" title="List on the auction house">Auction</RouterLink>
        <button v-if="tradeable > 0 && item.sell_value" class="btn btn-ghost btn-sm" :disabled="busy" :title="`Sell one to the merchant for ${item.sell_value} silver`" @click="sellToMerchant(item)">Sell <Icon name="silver" />{{ n(item.sell_value) }}</button>
        <RouterLink v-if="item.use_action === 'Wear'" class="btn btn-ghost btn-sm" to="/workshop" title="Upgrade it at the workshop">Upgrade</RouterLink>
        <RouterLink v-if="item.reforgeable" class="btn btn-ghost btn-sm" :to="{ path: '/workshop', query: { mode: 'reforge', item: copyKey(item) } }" title="Reforge it at the workshop for a random suffix">Reforge</RouterLink>
        <button v-if="[1, 2, 3, 4, 6].includes(item.slot)" class="btn btn-ghost btn-sm" :disabled="busy" @click="salvage(item)">Salvage</button>
      </ItemCard>
    </div>
  </template>

  <template v-else-if="forge">
    <div class="card">
      <h2>The Forge</h2>
      <p class="muted small">Salvage unwanted gear, pets and trinkets into dust, then forge the exact Legendary or Mythic crate item you want.</p>
      <div class="grid">
        <div v-for="f in forge.forge" :key="f.item.id" :class="['card', 'item-card', rarityClass(f.item.rarity)]">
          <div class="item-card-top"><ItemArt :item="f.item" /><div class="item-card-title"><ItemTag :item="f.item" /><div class="muted small">{{ f.item.effect_lines.join(', ') }}</div></div></div>
          <div class="item-card-actions"><button class="btn btn-sm" :disabled="busy || forge.dust < f.cost" @click="forgeItem(f.item, f.cost)"><Icon name="dust" /> {{ n(f.cost) }}</button></div>
        </div>
      </div>
    </div>
    <div class="card">
      <h2>Recent big pulls</h2>
      <p v-if="!forge.recent_pulls.length" class="muted">No Legendary crate pulls or Rare hunting loot yet. Be the first.</p>
      <div v-else class="showcase"><div v-for="(p, i) in forge.recent_pulls" :key="i" :class="['pull', rarityClass(p.item.rarity)]"><b>{{ p.player }}</b> {{ p.looted ? 'looted' : 'pulled' }} <ItemTag :item="p.item" /><div class="muted small">{{ p.looted && p.from ? `from the ${p.from} · ` : '' }}{{ timeAgo(p.at) }}</div></div></div>
    </div>
  </template>

  <CrateOpener v-if="opening" :crate="opening" @opened="refreshAfterOpen" @close="opening = null" />
</template>
