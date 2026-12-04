<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import ItemTag from '../components/ItemTag.vue'
import ItemCard from '../components/ItemCard.vue'
import BatchBar from '../components/BatchBar.vue'
import { batchQty, useBatch } from '../batch'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { askConfirm } from '../confirm'
import { useSession } from '../stores/session'
import { useFlash } from '../stores/flash'
import { copyKey, n, rarityClass, slotLabel } from '../format'
import type { ActionResult, InventoryRow, Item } from '../api/types'

interface Odds { great: number; success: number; fail: number; fail_drops: boolean }
interface Option { where: 'worn' | 'bags'; slot: string | null; quantity: number; item: Item; plus: number; suffix: string; reforge_cost: { gold: number } | null; pet_level: number | null; pet_xp: number | null; maxed: boolean; cost: number | null; odds: Odds | null; next: { plus: number; atk: number; def: number; hp: number; effect_lines: string[] } }
interface SuffixDef { key: string; name: string; rarity: number; rarity_name: string; chance: number; stats: ('atk' | 'def' | 'hp')[]; effect_lines: string[] }
interface Workshop { gold: number; silver: number; dust: number; max_plus: number; items: Option[]; reforge: { odds: Record<string, number>; suffixes: SuffixDef[] } }
interface Reforge { from: string | null; to: string; gold: number; item: Item }
interface Attempt { outcome: 'great' | 'success' | 'fail' | 'broke'; from: number; to: number; gold: number; gold_spent: number; item: Item }

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const route = useRoute()
const router = useRouter()
const w = ref<Workshop | null>(null)
const showBags = ref(false)

// Upgrade (+1..+15 for gold), Reforge (a random suffix for gold) or Salvage (gear into dust), kept in the URL.
type Mode = 'upgrade' | 'reforge' | 'salvage'
const mode = ref<Mode>(route.query.mode === 'reforge' || route.query.mode === 'salvage' ? route.query.mode : 'upgrade')
// Arriving from an item's Reforge button: that copy is highlighted.
const picked = ref(typeof route.query.item === 'string' ? route.query.item : '')
watch(mode, (m) => {
  router.replace({ query: m === 'reforge' ? { mode: m, ...(picked.value ? { item: picked.value } : {}) } : m === 'salvage' ? { mode: m } : {} })
  if (m === 'salvage') loadSalvage()
})

// Salvage: gear, pets and trinkets in your bags (worn gear is safe), picked and salvaged together.
const salvageRows = ref<InventoryRow[]>([])
const salvageQty = reactive<Record<string, number>>({})
const salvageCount = (r: InventoryRow) => batchQty(salvageQty[copyKey(r.item)], r.quantity)
const salvage = useBatch(salvageRows, salvageCount, (r) => r.item.salvage_dust ?? 0)
async function loadSalvage() {
  salvageRows.value = (await get<{ items: InventoryRow[] }>('/inventory')).items.filter((r) => r.item.salvage_dust)
}
function pickSalvage(rarity: number | null) {
  salvage.pick((r) => r.item.use_action === 'Wear' && (rarity === null || r.item.rarity === rarity))
}
async function salvagePicked() {
  const yes = await askConfirm({
    title: 'Salvage items?',
    body: `Salvage ${salvage.count.value} item${salvage.count.value === 1 ? '' : 's'} into ${n(salvage.total.value)} dust? This cannot be undone.`,
    warning: salvage.rarest.value >= 4 ? 'This includes Epic or better items.' : undefined,
    action: `Salvage ${salvage.count.value} item${salvage.count.value === 1 ? '' : 's'}`,
    danger: true,
  })
  if (!yes) return
  const r = await run(() => post<ActionResult & { dust: number; salvaged: number }>('/inventory/salvage', { items: salvage.payload() }))
  if (r) {
    flash.show('success', `Salvaged ${r.salvaged} items into ${n(r.dust)} dust.`)
    salvage.clear()
    for (const k of Object.keys(salvageQty)) delete salvageQty[k]
    await loadSalvage()
    w.value = await get<Workshop>('/workshop')
  }
}
const isPicked = (o: Option) => !!picked.value && o.where === 'bags' && copyKey(o.item) === picked.value

const worn = computed(() => w.value?.items.filter((o) => o.where === 'worn') ?? [])
const bags = computed(() => w.value?.items.filter((o) => o.where === 'bags') ?? [])
const gold = computed(() => session.character?.gold ?? w.value?.gold ?? 0)
const reforgeWorn = computed(() => worn.value.filter((o) => o.reforge_cost))
const reforgeBags = computed(() => bags.value.filter((o) => o.reforge_cost))
const affordable = (o: Option) => !!o.reforge_cost && gold.value >= o.reforge_cost.gold
const statName: Record<string, string> = { atk: 'attack', def: 'defence', hp: 'HP' }
// The suffix table by rarity, rarest last, with each rarity's chance.
const suffixTiers = computed(() => {
  const tiers: { rarity: number; name: string; chance: number; suffixes: SuffixDef[] }[] = []
  for (const s of w.value?.reforge.suffixes ?? []) {
    let t = tiers.find((x) => x.rarity === s.rarity)
    if (!t) tiers.push((t = { rarity: s.rarity, name: s.rarity_name, chance: w.value?.reforge.odds[s.rarity] ?? 0, suffixes: [] }))
    t.suffixes.push(s)
  }
  return tiers
})
const showTable = ref(false)
const key = (o: Option) => `${o.where}-${o.slot ?? o.item.id}-${o.plus}-${o.pet_level ?? 1}-${o.pet_xp ?? 0}-${o.suffix}`
const message = (a: Attempt) => ({
  great: `💥 A dramatic success! ${a.item.name} leaps to +${a.to}.`,
  success: `🔨 Success. ${a.item.name} is now +${a.to}.`,
  fail: `The hammer slips. ${a.item.name} stays +${a.to}.`,
  broke: `💔 It cracks! ${a.item.name} drops to +${a.to}.`,
})[a.outcome]
const gain = (o: Option, stat: 'atk' | 'def' | 'hp') => o.next[stat] - o.item[stat]

// The upgrade animation: which row it plays on (stable across the + changing) and how it went.
interface Fx { key: string; kind: Attempt['outcome']; text: string; n: number }
const fx = ref<Fx | null>(null)
let fxTimer: number | undefined
const fxKey = (o: Option) => (o.where === 'worn' ? `w-${o.slot}` : `b-${o.item.id}-${o.pet_level ?? 1}`)
const sparks = (kind: Attempt['outcome']) => ({ great: 18, success: 10, fail: 0, broke: 8 })[kind]
function play(o: Option, a: Attempt) {
  clearTimeout(fxTimer)
  const text = ({ great: `+${a.to}!!`, success: `+${a.to}`, fail: 'Fail', broke: `−1 → +${a.to}` })[a.outcome]
  fx.value = { key: fxKey(o), kind: a.outcome, text, n: (fx.value?.n ?? 0) + 1 }
  fxTimer = window.setTimeout(() => (fx.value = null), a.outcome === 'great' ? 2200 : 1600)
}

async function upgrade(o: Option) {
  const body = o.where === 'worn' ? { slot: o.slot } : { item_id: o.item.id, plus: o.plus, pet_level: o.pet_level ?? 1, pet_xp: o.pet_xp ?? 0, suffix: o.suffix || null }
  const r = await run(() => post<ActionResult & { upgrade: Attempt; workshop: Workshop }>('/workshop/upgrade', body))
  if (r) {
    // A toast, so the rows (and their Upgrade buttons) stay where they are between presses.
    const kind = ({ great: 'success', success: 'success', fail: 'warning', broke: 'danger' } as const)[r.upgrade.outcome]
    flash.show(kind, `${message(r.upgrade)} (${r.upgrade.gold} gold · ${n(r.upgrade.gold_spent)} spent on this item so far)`)
    play(o, r.upgrade)
    w.value = r.workshop
  }
}
async function reforge(o: Option) {
  const body = o.where === 'worn' ? { slot: o.slot } : { item_id: o.item.id, plus: o.plus, suffix: o.suffix || null }
  const r = await run(() => post<ActionResult & { reforge: Reforge; workshop: Workshop }>('/workshop/reforge', body))
  if (r) {
    const s = r.reforge.item.suffix
    const rare = (s?.rarity ?? 1) >= 4
    flash.show('success', `${rare ? '✨ ' : '⚒️ '}${r.reforge.item.name} is now ${r.reforge.item.display_name} (${s?.rarity_name} suffix: ${s?.lines.join(', ')}). Cost ${n(r.reforge.gold)} gold.`)
    clearTimeout(fxTimer)
    fx.value = { key: fxKey(o), kind: rare ? 'great' : 'success', text: s?.name ?? '', n: (fx.value?.n ?? 0) + 1 }
    fxTimer = window.setTimeout(() => (fx.value = null), rare ? 2200 : 1600)
    // Keep following the copy just rerolled.
    if (o.where === 'bags') picked.value = copyKey(r.reforge.item)
    w.value = r.workshop
  }
}
onMounted(async () => {
  w.value = await get<Workshop>('/workshop')
  if (picked.value && w.value.items.some(isPicked)) showBags.value = true
  if (mode.value === 'salvage') loadSalvage()
})
</script>

<template>
  <div class="card-head">
    <h1>Workshop</h1>
    <span v-if="mode === 'salvage'" class="pill"><Icon name="dust" /> {{ n(session.character?.dust) }} dust</span>
    <span v-else class="pill"><Icon name="gold" /> {{ n(gold) }} gold</span>
  </div>
  <div class="tabs">
    <a href="#" :class="{ active: mode === 'upgrade' }" @click.prevent="mode = 'upgrade'">Upgrade</a>
    <a href="#" :class="{ active: mode === 'reforge' }" @click.prevent="mode = 'reforge'">Reforge</a>
    <a href="#" :class="{ active: mode === 'salvage' }" @click.prevent="mode = 'salvage'"><Icon name="dust" /> Salvage</a>
  </div>

  <template v-if="mode === 'upgrade'">
  <div class="card">
    <p class="muted small">Upgrade gear up to +{{ w?.max_plus ?? 15 }}. Each try costs gold: a little for +1 to +5, a lot more from +6, and more the rarer the item, so Commons are far cheaper to upgrade than Legendaries. Every + adds about 6% to the item's attack, defence and health (at least 1) and strengthens its bonuses. Upgrades can fail, and sometimes succeed dramatically for +2. From +10, a failure knocks the item down a level. Upgraded weapons, shields and armour are bound to you; upgraded pets and trinkets can still be traded and auctioned.</p>
  </div>

  <div v-if="w" class="card">
    <h2>Worn gear</h2>
    <p v-if="!worn.length" class="muted small">You aren't wearing anything. Equip gear from your inventory first.</p>
    <div v-for="o in worn" :key="key(o)" :class="['workshop-row', fx && fx.key === fxKey(o) ? 'wr-fx-' + fx.kind : '']">
      <div v-if="fx && fx.key === fxKey(o)" :key="fx.n" :class="['wfx', 'wfx-' + fx.kind]" aria-hidden="true"><span class="wfx-ring"></span><span v-for="i in sparks(fx.kind)" :key="i" class="wfx-spark" :style="{ '--a': (i * 360) / sparks(fx.kind) + 'deg', '--d': 40 + (i % 3) * 22 + 'px' }"></span><b class="wfx-text">{{ fx.text }}</b></div>
      <div class="wr-item">
        <div class="muted small">{{ slotLabel(o.slot ?? '') }}</div>
        <ItemTag :item="o.item" />
        <div v-if="!o.maxed" class="small muted">
          Next +{{ o.next.plus }}:
          <template v-if="gain(o, 'atk')"><Icon name="atk" />+{{ gain(o, 'atk') }} </template>
          <template v-if="gain(o, 'def')"><Icon name="def" />+{{ gain(o, 'def') }} </template>
          <template v-if="gain(o, 'hp')"><Icon name="hp" />+{{ gain(o, 'hp') }} </template>
          <template v-if="o.next.effect_lines.length"> · {{ o.next.effect_lines.join(', ') }}</template>
        </div>
      </div>
      <div v-if="o.odds" class="wr-odds" :title="`${o.odds.great}% dramatic (+2), ${o.odds.success}% success, ${o.odds.fail}% fail${o.odds.fail_drops ? ' (drops a level)' : ''}`">
        <div class="odds-bar">
          <span class="o-great" :style="{ width: o.odds.great + '%' }"></span>
          <span class="o-win" :style="{ width: o.odds.success + '%' }">{{ o.odds.great + o.odds.success >= 20 ? o.odds.great + o.odds.success + '%' : '' }}</span>
          <span :class="o.odds.fail_drops ? 'o-loss' : 'o-draw'" :style="{ width: o.odds.fail + '%' }">{{ o.odds.fail >= 20 ? o.odds.fail + '%' : '' }}</span>
        </div>
        <div class="muted small">{{ o.odds.great }}% +2 · {{ o.odds.success }}% +1 · {{ o.odds.fail }}% {{ o.odds.fail_drops ? 'drops to +' + (o.plus - 1) : 'fail' }}</div>
      </div>
      <div class="wr-act">
        <span v-if="o.maxed" class="pill">Max +{{ w.max_plus }}</span>
        <button v-else class="btn btn-sm" :disabled="busy || gold < (o.cost ?? 0)" @click="upgrade(o)"><Icon name="gold" /> {{ o.cost }} · Upgrade</button>
      </div>
    </div>
  </div>

  <div v-if="w && bags.length" class="card">
    <div class="card-head"><h2>Gear in your bags</h2><button class="btn btn-ghost btn-sm" @click="showBags = !showBags">{{ showBags ? 'Hide' : `Show ${bags.length}` }}</button></div>
    <template v-if="showBags">
      <div v-for="o in bags" :key="key(o)" :class="['workshop-row', fx && fx.key === fxKey(o) ? 'wr-fx-' + fx.kind : '']">
        <div v-if="fx && fx.key === fxKey(o)" :key="fx.n" :class="['wfx', 'wfx-' + fx.kind]" aria-hidden="true"><span class="wfx-ring"></span><span v-for="i in sparks(fx.kind)" :key="i" class="wfx-spark" :style="{ '--a': (i * 360) / sparks(fx.kind) + 'deg', '--d': 40 + (i % 3) * 22 + 'px' }"></span><b class="wfx-text">{{ fx.text }}</b></div>
        <div class="wr-item"><ItemTag :item="o.item" /><span v-if="o.quantity > 1" class="muted small"> ×{{ o.quantity }}</span></div>
        <div v-if="o.odds" class="wr-odds muted small">{{ o.odds.great + o.odds.success }}% to reach +{{ o.next.plus }}{{ o.odds.fail_drops ? ', or drops a level' : '' }}</div>
        <div class="wr-act">
          <span v-if="o.maxed" class="pill">Max</span>
          <button v-else class="btn btn-ghost btn-sm" :disabled="busy || gold < (o.cost ?? 0)" @click="upgrade(o)"><Icon name="gold" /> {{ o.cost }} · Upgrade{{ o.quantity > 1 ? ' one' : '' }}</button>
        </div>
      </div>
    </template>
  </div>
  </template>

  <template v-else-if="mode === 'salvage'">
  <div class="card">
    <p class="muted small">Break unwanted weapons, shields, armour, pets and trinkets from your bags down into dust for the Forge. The rarer the item, the more dust it gives. Worn gear is never salvaged. Tick the items you want, or quick-select gear by rarity, then salvage them all at once. A number in an item's box salvages only that many.</p>
  </div>
  <p v-if="!salvageRows.length" class="card muted">Nothing in your bags can be salvaged.</p>
  <template v-else>
    <BatchBar :rows="salvageRows" :count="salvage.count.value" :total="salvage.total.value" :too-many="salvage.tooMany.value" icon="dust" unit="dust" verb="Salvage" :busy="busy" @pick="pickSalvage" @clear="salvage.clear()" @go="salvagePicked" />
    <div class="grid">
      <ItemCard v-for="row in salvageRows" :key="copyKey(row.item)" :item="row.item" :quantity="row.quantity" :class="{ picked: salvage.isPicked(row) }">
        <label class="batch-check" title="Salvage together with the other picked items: the whole stack, or the number in the box"><input type="checkbox" :checked="salvage.isPicked(row)" @change="salvage.toggle(row)" /> Pick</label>
        <input v-if="row.quantity > 1" v-model.number="salvageQty[copyKey(row.item)]" type="number" min="1" :max="row.quantity" :placeholder="String(row.quantity)" style="width: 70px" aria-label="Quantity" />
        <span class="muted small"><Icon name="dust" /> {{ n(row.item.salvage_dust ?? 0) }} each</span>
      </ItemCard>
    </div>
  </template>
  </template>

  <template v-else>
  <div class="card">
    <p class="muted small">Reforge a weapon, shield or armour to give it a random suffix, like <i>Iron Sword of the Bear</i>. Each suffix has its own rarity: rarer ones turn up less often and give bigger bonuses. Flat attack, defence and health bonuses grow with the item's level; others add effects such as critical hits or extra silver. Reforging again replaces the old suffix, whatever it was. It costs a fixed amount of gold set by the item's rarity. A suffix doesn't bind an item, and it stays with that copy when you wear, trade or auction it.</p>
    <button class="btn btn-ghost btn-sm" @click="showTable = !showTable">{{ showTable ? 'Hide' : 'Show' }} possible suffixes</button>
    <div v-if="showTable" class="reforge-table">
      <div v-for="t in suffixTiers" :key="t.rarity" class="rt-tier">
        <h3 :class="rarityClass(t.rarity)">{{ t.name }} <span class="muted small">· {{ t.chance }}%</span></h3>
        <div v-for="s in t.suffixes" :key="s.key" class="small">
          <span>{{ s.name }}</span>
          <span class="muted"> · {{ [...s.stats.map((x) => '+' + statName[x]), ...s.effect_lines].join(', ') }}</span>
        </div>
      </div>
    </div>
  </div>

  <div v-if="w" class="card">
    <h2>Worn gear</h2>
    <p v-if="!reforgeWorn.length" class="muted small">You aren't wearing a weapon, shield or armour. Equip some from your inventory first.</p>
    <div v-for="o in reforgeWorn" :key="key(o)" :class="['workshop-row', fx && fx.key === fxKey(o) ? 'wr-fx-' + fx.kind : '']">
      <div v-if="fx && fx.key === fxKey(o)" :key="fx.n" :class="['wfx', 'wfx-' + fx.kind]" aria-hidden="true"><span class="wfx-ring"></span><span v-for="i in sparks(fx.kind)" :key="i" class="wfx-spark" :style="{ '--a': (i * 360) / sparks(fx.kind) + 'deg', '--d': 40 + (i % 3) * 22 + 'px' }"></span><b class="wfx-text">{{ fx.text }}</b></div>
      <div class="wr-item">
        <div class="muted small">{{ slotLabel(o.slot ?? '') }}</div>
        <ItemTag :item="o.item" />
        <div v-if="o.item.suffix" class="small"><span :class="rarityClass(o.item.suffix.rarity)">{{ o.item.suffix.rarity_name }}</span><span class="muted"> · {{ o.item.suffix.lines.join(', ') }}</span></div>
        <div v-else class="small muted">No suffix yet</div>
      </div>
      <div class="wr-odds muted small">{{ o.item.suffix ? 'Reforging replaces this suffix.' : 'Rolls a random suffix.' }}</div>
      <div class="wr-act">
        <button class="btn btn-sm" :disabled="busy || !affordable(o)" :title="affordable(o) ? '' : 'Not enough gold'" @click="reforge(o)"><Icon name="gold" /> {{ n(o.reforge_cost!.gold) }} · Reforge</button>
      </div>
    </div>
  </div>

  <div v-if="w && reforgeBags.length" class="card">
    <div class="card-head"><h2>Gear in your bags</h2><button class="btn btn-ghost btn-sm" @click="showBags = !showBags">{{ showBags ? 'Hide' : `Show ${reforgeBags.length}` }}</button></div>
    <template v-if="showBags">
      <div v-for="o in reforgeBags" :key="key(o)" :class="['workshop-row', { 'wr-picked': isPicked(o) }, fx && fx.key === fxKey(o) ? 'wr-fx-' + fx.kind : '']">
        <div v-if="fx && fx.key === fxKey(o)" :key="fx.n" :class="['wfx', 'wfx-' + fx.kind]" aria-hidden="true"><span class="wfx-ring"></span><span v-for="i in sparks(fx.kind)" :key="i" class="wfx-spark" :style="{ '--a': (i * 360) / sparks(fx.kind) + 'deg', '--d': 40 + (i % 3) * 22 + 'px' }"></span><b class="wfx-text">{{ fx.text }}</b></div>
        <div class="wr-item"><ItemTag :item="o.item" /><span v-if="o.quantity > 1" class="muted small"> ×{{ o.quantity }}</span></div>
        <div class="wr-odds muted small"><template v-if="o.item.suffix">{{ o.item.suffix.lines.join(', ') }}</template><template v-else>No suffix yet</template></div>
        <div class="wr-act">
          <button class="btn btn-ghost btn-sm" :disabled="busy || !affordable(o)" @click="reforge(o)"><Icon name="gold" /> {{ n(o.reforge_cost!.gold) }} · Reforge{{ o.quantity > 1 ? ' one' : '' }}</button>
        </div>
      </div>
    </template>
  </div>
  </template>
</template>
