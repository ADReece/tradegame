<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import ItemTag from '../components/ItemTag.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useSession } from '../stores/session'
import { useFlash } from '../stores/flash'
import { copyKey, n, rarityClass, slotLabel } from '../format'
import type { ActionResult, Item } from '../api/types'

interface Odds { great: number; success: number; fail: number; fail_drops: boolean }
interface Option { where: 'worn' | 'bags'; slot: string | null; quantity: number; item: Item; plus: number; suffix: string; reforge_cost: { silver: number; dust: number } | null; pet_level: number | null; pet_xp: number | null; maxed: boolean; cost: number | null; odds: Odds | null; next: { plus: number; atk: number; def: number; hp: number; effect_lines: string[] } }
interface SuffixDef { key: string; name: string; rarity: number; rarity_name: string; chance: number; stats: ('atk' | 'def' | 'hp')[]; effect_lines: string[] }
interface Workshop { gold: number; silver: number; dust: number; max_plus: number; items: Option[]; reforge: { odds: Record<string, number>; suffixes: SuffixDef[] } }
interface Reforge { from: string | null; to: string; silver: number; dust: number; item: Item }
interface Attempt { outcome: 'great' | 'success' | 'fail' | 'broke'; from: number; to: number; gold: number; item: Item }

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const route = useRoute()
const router = useRouter()
const w = ref<Workshop | null>(null)
const showBags = ref(false)

// Upgrade (+1..+15 for gold) or Reforge (a random suffix for silver and dust), kept in the URL.
type Mode = 'upgrade' | 'reforge'
const mode = ref<Mode>(route.query.mode === 'reforge' ? 'reforge' : 'upgrade')
// Arriving from an item's Reforge button: that copy is highlighted.
const picked = ref(typeof route.query.item === 'string' ? route.query.item : '')
watch(mode, (m) => router.replace({ query: m === 'reforge' ? { mode: m, ...(picked.value ? { item: picked.value } : {}) } : {} }))
const isPicked = (o: Option) => !!picked.value && o.where === 'bags' && copyKey(o.item) === picked.value

const worn = computed(() => w.value?.items.filter((o) => o.where === 'worn') ?? [])
const bags = computed(() => w.value?.items.filter((o) => o.where === 'bags') ?? [])
const gold = computed(() => session.character?.gold ?? w.value?.gold ?? 0)
const silver = computed(() => session.character?.silver ?? w.value?.silver ?? 0)
const dust = computed(() => session.character?.dust ?? w.value?.dust ?? 0)
const reforgeWorn = computed(() => worn.value.filter((o) => o.reforge_cost))
const reforgeBags = computed(() => bags.value.filter((o) => o.reforge_cost))
const affordable = (o: Option) => !!o.reforge_cost && silver.value >= o.reforge_cost.silver && dust.value >= o.reforge_cost.dust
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
    flash.show(kind, `${message(r.upgrade)} (${r.upgrade.gold} gold)`)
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
    flash.show('success', `${rare ? '✨ ' : '⚒️ '}${r.reforge.item.name} is now ${r.reforge.item.display_name} (${s?.rarity_name} suffix: ${s?.lines.join(', ')}). Cost ${n(r.reforge.silver)} silver, ${n(r.reforge.dust)} dust.`)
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
})
</script>

<template>
  <div class="card-head">
    <h1>Workshop</h1>
    <span v-if="mode === 'upgrade'" class="pill"><Icon name="gold" /> {{ n(gold) }} gold</span>
    <span v-else class="pill"><Icon name="silver" /> {{ n(silver) }} silver · {{ n(dust) }} dust</span>
  </div>
  <div class="tabs">
    <a href="#" :class="{ active: mode === 'upgrade' }" @click.prevent="mode = 'upgrade'">Upgrade</a>
    <a href="#" :class="{ active: mode === 'reforge' }" @click.prevent="mode = 'reforge'">Reforge</a>
  </div>

  <template v-if="mode === 'upgrade'">
  <div class="card">
    <p class="muted small">Upgrade gear up to +{{ w?.max_plus ?? 15 }}. Each try costs gold equal to the level you're aiming for: +1 costs 1 gold, +10 costs 10. Every + adds about 6% to the item's attack, defence and health (at least 1) and strengthens its bonuses. Upgrades can fail, and sometimes succeed dramatically for +2. From +10, a failure knocks the item down a level. Upgraded weapons, shields and armour are bound to you; upgraded pets and trinkets can still be traded and auctioned.</p>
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

  <template v-else>
  <div class="card">
    <p class="muted small">Reforge a weapon, shield or armour to give it a random suffix, like <i>Iron Sword of the Bear</i>. Each suffix has its own rarity: rarer ones turn up less often and give bigger bonuses. Flat attack, defence and health bonuses grow with the item's level; others add effects such as critical hits or extra silver. Reforging again replaces the old suffix, whatever it was. It costs silver and dust (from salvaging), more for higher-level and rarer gear. A suffix doesn't bind an item, and it stays with that copy when you wear, trade or auction it.</p>
    <button class="btn btn-ghost btn-sm" @click="showTable = !showTable">{{ showTable ? 'Hide' : 'Show' }} possible suffixes</button>
    <div v-if="showTable" class="reforge-table">
      <div v-for="t in suffixTiers" :key="t.rarity" class="rt-tier">
        <h3 :class="rarityClass(t.rarity)">{{ t.name }} <span class="muted small">· {{ t.chance }}%</span></h3>
        <div v-for="s in t.suffixes" :key="s.key" class="small">
          <span :class="['sfx', rarityClass(s.rarity)]">{{ s.name }}</span>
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
        <div v-if="o.item.suffix" class="small"><span :class="['sfx', rarityClass(o.item.suffix.rarity)]">{{ o.item.suffix.rarity_name }}</span><span class="muted"> · {{ o.item.suffix.lines.join(', ') }}</span></div>
        <div v-else class="small muted">No suffix yet</div>
      </div>
      <div class="wr-odds muted small">{{ o.item.suffix ? 'Reforging replaces this suffix.' : 'Rolls a random suffix.' }}</div>
      <div class="wr-act">
        <button class="btn btn-sm" :disabled="busy || !affordable(o)" :title="affordable(o) ? '' : 'Not enough silver or dust'" @click="reforge(o)"><Icon name="silver" /> {{ n(o.reforge_cost!.silver) }} · {{ n(o.reforge_cost!.dust) }} dust · Reforge</button>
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
          <button class="btn btn-ghost btn-sm" :disabled="busy || !affordable(o)" @click="reforge(o)"><Icon name="silver" /> {{ n(o.reforge_cost!.silver) }} · {{ n(o.reforge_cost!.dust) }} dust · Reforge{{ o.quantity > 1 ? ' one' : '' }}</button>
        </div>
      </div>
    </template>
  </div>
  </template>
</template>
