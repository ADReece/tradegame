<script setup lang="ts">
// Run a scenario many times under one or two sets of balance settings and compare, or sweep one setting.
import { computed, onMounted, ref, watch } from 'vue'
import AdminNav from '../components/AdminNav.vue'
import { ApiError, get, post } from '../api/client'
import { type BalanceData, entries, entryLabel } from '../balance'

type Scalar = number | string | null
interface Side { label: string; metrics: Record<string, Scalar>; tables: Record<string, Record<string, Scalar>> }
interface Result { scenario: string; runs: number; seed: number; sides: Side[] }

const scenarios = {
  hunt: { label: 'Hunting', runs: 5000, max: 20000, hint: 'Solo fights at a level: win rate, rewards and loot. A stand-in player wears weapon, shield and armour of the chosen rarity from the best tier for their level, or name a real character.' },
  crates: { label: 'Crates', runs: 50000, max: 200000, hint: 'Opening crates one after another at a level, with pity carried between openings.' },
  workshop: { label: 'Workshop upgrades', runs: 10000, max: 50000, hint: 'Gold and attempts to take one item from +from to +target.' },
  reforge: { label: 'Reforging', runs: 10000, max: 50000, hint: 'Reforges and gold until the suffix is at least a rarity.' },
  raids: { label: 'Raid and world-boss loot', runs: 50000, max: 200000, hint: 'How often an earned Epic becomes Legendary.' },
  training: { label: 'Training costs', runs: 1, max: 1, hint: 'Silver and gold to train every stat to its cap at a level (no randomness).' },
} as const
type Scenario = keyof typeof scenarios

const balance = ref<BalanceData | null>(null)
const scenario = ref<Scenario>('hunt')
const runs = ref<number>(scenarios.hunt.runs)
const seed = ref<number | ''>('')
const sideA = ref('live')
const sideB = ref('draft')
const params = ref<Record<string, number | string | boolean>>({ level: 20, gear_rarity: 2, plus: 0, train_pct: 100, character: '', tier: 1, rarity: 4, from: 0, target: 10, min_suffix: 4, weekly: false })
const sweepOn = ref(false)
const sweepPath = ref('raids.legendary_per_mille')
const sweepKey = ref('')
const sweepValues = ref('1, 5, 10, 20')
const result = ref<Result | null>(null)
const error = ref('')
const busy = ref(false)

onMounted(async () => {
  balance.value = await get<BalanceData>('/admin/balance')
  if (!balance.value.draft) sideB.value = ''
})
watch(scenario, (s) => { runs.value = scenarios[s].runs })

const rarities = computed(() => Object.entries(balance.value?.rarities ?? {}))
const sideOptions = computed(() => [
  { value: 'live', label: 'Live' },
  ...(balance.value?.draft ? [{ value: 'draft', label: 'Draft' }] : []),
  { value: 'default', label: 'File defaults' },
  ...(balance.value?.versions ?? []).map((v) => ({ value: String(v.id), label: `Version #${v.id}${v.note ? ' · ' + v.note : ''}` })),
])
const fields = computed(() => (balance.value?.groups ?? []).flatMap((g) => g.fields.map((f) => ({ ...f, group: g.label }))))
const sweepField = computed(() => fields.value.find((f) => f.path === sweepPath.value))
const sweepKeys = computed(() => {
  const v = balance.value?.live[sweepPath.value]
  return v === undefined || typeof v === 'number' ? [] : entries(v).map(([k]) => k)
})
watch(sweepPath, () => { sweepKey.value = sweepKeys.value[0] ?? '' })

const paramFields = computed(() => ({
  hunt: ['level', 'gear_rarity', 'plus', 'train_pct', 'character'],
  crates: ['level', 'tier'],
  workshop: ['rarity', 'from', 'target'],
  reforge: ['rarity', 'min_suffix'],
  raids: ['weekly'],
  training: ['level'],
}[scenario.value]))

async function simulate() {
  busy.value = true
  error.value = ''
  try {
    const p = Object.fromEntries(paramFields.value.map((k) => [k, params.value[k]]))
    const values = sweepValues.value.split(/[,\s]+/).filter(Boolean).map(Number)
    result.value = await post<Result>('/admin/simulate', {
      scenario: scenario.value, params: p, runs: runs.value, seed: seed.value === '' ? null : seed.value,
      sides: sweepOn.value || !sideB.value ? [sideA.value] : [sideA.value, sideB.value],
      sweep: sweepOn.value ? { path: sweepPath.value, key: sweepKeys.value.length ? sweepKey.value : null, values } : null,
    })
    seed.value = result.value.seed
  } catch (e) {
    if (e instanceof ApiError) error.value = Object.values(e.errors)[0]?.[0] ?? e.message
    else throw e
  } finally {
    busy.value = false
  }
}

const metricRows = computed(() => [...new Set(result.value?.sides.flatMap((s) => Object.keys(s.metrics)) ?? [])])
const tableTitles = computed(() => [...new Set(result.value?.sides.flatMap((s) => Object.keys(s.tables)) ?? [])])
const tableRows = (t: string) => [...new Set(result.value?.sides.flatMap((s) => Object.keys(s.tables[t] ?? {})) ?? [])]
const fmt = (v: Scalar | undefined) => (v === null || v === undefined ? '—' : typeof v === 'number' ? v.toLocaleString('en-GB', { maximumFractionDigits: 3 }) : v)
/** Change from the first column to the last, when both are numbers. */
function diff(get: (s: Side) => Scalar | undefined): { text: string; cls: string } | null {
  const s = result.value?.sides ?? []
  if (s.length !== 2) return null
  const a = get(s[0]!), b = get(s[1]!)
  if (typeof a !== 'number' || typeof b !== 'number') return null
  if (a === b) return { text: '=', cls: '' }
  const pct = a !== 0 ? ` (${b > a ? '+' : ''}${(((b - a) / Math.abs(a)) * 100).toFixed(1)}%)` : ''
  return { text: `${b > a ? '+' : ''}${fmt(Math.round((b - a) * 1000) / 1000)}${pct}`, cls: b > a ? 'up' : 'down' }
}
const labelFor = (k: string) => ({ level: 'Level', gear_rarity: 'Gear rarity', plus: 'Gear +', train_pct: 'Trained (%)', character: 'Or a real character', tier: 'Crate tier', rarity: 'Item rarity', from: 'From +', target: 'To +', min_suffix: 'Stop at suffix rarity', weekly: 'Weekly raid' } as Record<string, string>)[k] ?? k
const isRarity = (k: string) => ['gear_rarity', 'rarity', 'min_suffix'].includes(k)
</script>

<template>
  <AdminNav />
  <div class="card">
    <h2>Scenario</h2>
    <div class="sim-form">
      <label>What to simulate
        <select v-model="scenario"><option v-for="(s, k) in scenarios" :key="k" :value="k">{{ s.label }}</option></select>
      </label>
      <label v-for="k in paramFields" :key="k">{{ labelFor(k) }}
        <select v-if="isRarity(k)" v-model.number="params[k]"><option v-for="[r, name] in rarities" :key="r" :value="+r">{{ name }}</option></select>
        <input v-else-if="k === 'weekly'" v-model="params[k]" type="checkbox" />
        <input v-else-if="k === 'character'" v-model="params[k]" placeholder="Name (optional)" />
        <input v-else v-model.number="params[k]" type="number" min="0" />
      </label>
      <label>Runs (up to {{ scenarios[scenario].max.toLocaleString('en-GB') }})
        <input v-model.number="runs" type="number" min="1" :max="scenarios[scenario].max" />
      </label>
      <label>Seed (blank = random)
        <input v-model.number="seed" type="number" min="0" placeholder="Random" />
      </label>
    </div>
    <p class="small muted">{{ scenarios[scenario].hint }} The same seed gives the same rolls, so differences between columns come from the settings.</p>

    <h2>Compare</h2>
    <div class="sim-form">
      <label>{{ sweepOn ? 'Settings' : 'Column A' }}
        <select v-model="sideA"><option v-for="o in sideOptions" :key="o.value" :value="o.value">{{ o.label }}</option></select>
      </label>
      <label v-if="!sweepOn">Column B
        <select v-model="sideB"><option value="">None</option><option v-for="o in sideOptions" :key="o.value" :value="o.value">{{ o.label }}</option></select>
      </label>
      <label><span><input v-model="sweepOn" type="checkbox" /> Sweep one setting instead</span></label>
    </div>
    <div v-if="sweepOn" class="sim-form">
      <label>Setting
        <select v-model="sweepPath">
          <optgroup v-for="g in balance?.groups ?? []" :key="g.key" :label="g.label">
            <option v-for="f in g.fields" :key="f.path" :value="f.path">{{ f.label }}</option>
          </optgroup>
        </select>
      </label>
      <label v-if="sweepKeys.length">Entry
        <select v-model="sweepKey"><option v-for="k in sweepKeys" :key="k" :value="k">{{ entryLabel(sweepPath, k, balance!.rarities) }}</option></select>
      </label>
      <label>Values (comma separated, up to 12)
        <input v-model="sweepValues" placeholder="1, 5, 10" />
      </label>
    </div>
    <p v-if="sweepOn && sweepField" class="small muted">{{ sweepField.hint }}</p>
    <button class="btn" :disabled="busy" @click="simulate">{{ busy ? 'Simulating…' : 'Run simulation' }}</button>
    <p v-if="error" class="small bad" role="alert">{{ error }}</p>
  </div>

  <div v-if="result" class="card">
    <div class="card-head"><h2>Results</h2><span class="pill">{{ result.runs.toLocaleString('en-GB') }} runs · seed {{ result.seed }}</span></div>
    <div class="table-scroll">
      <table class="data">
        <thead><tr><th></th><th v-for="s in result.sides" :key="s.label" class="num">{{ s.label }}</th><th v-if="result.sides.length === 2" class="num">Change</th></tr></thead>
        <tbody>
          <tr v-for="m in metricRows" :key="m">
            <td>{{ m }}</td>
            <td v-for="s in result.sides" :key="s.label" class="num">{{ fmt(s.metrics[m]) }}</td>
            <td v-if="result.sides.length === 2" :class="['num', 'sim-diff', diff((s) => s.metrics[m])?.cls]">{{ diff((s) => s.metrics[m])?.text ?? '' }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <template v-for="t in tableTitles" :key="t">
      <h3>{{ t }}</h3>
      <div class="table-scroll">
        <table class="data">
          <thead><tr><th></th><th v-for="s in result.sides" :key="s.label" class="num">{{ s.label }}</th><th v-if="result.sides.length === 2" class="num">Change</th></tr></thead>
          <tbody>
            <tr v-for="r in tableRows(t)" :key="r">
              <td>{{ r }}</td>
              <td v-for="s in result.sides" :key="s.label" class="num">{{ fmt(s.tables[t]?.[r]) }}</td>
              <td v-if="result.sides.length === 2" :class="['num', 'sim-diff', diff((s) => s.tables[t]?.[r])?.cls]">{{ diff((s) => s.tables[t]?.[r])?.text ?? '' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </div>
</template>
