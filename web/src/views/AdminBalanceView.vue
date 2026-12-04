<script setup lang="ts">
// Edit balance settings as a draft, then publish them live. Earlier versions can be restored.
import { computed, onMounted, ref } from 'vue'
import AdminNav from '../components/AdminNav.vue'
import { ApiError, api, get, post } from '../api/client'
import { askConfirm } from '../confirm'
import { timeAgo, rarityClass } from '../format'
import { type BalanceData, type BalanceField, type BalanceValue, entries, entryLabel, same } from '../balance'

interface StatRow { id: number; name: string; level: number; before: Record<string, number>; after: Record<string, number> }
interface Preview { items_changed: number; enemies_changed: number; items: StatRow[]; enemies: StatRow[] }

const data = ref<BalanceData | null>(null)
const form = ref<Record<string, BalanceValue>>({})
const errors = ref<Record<string, string[]>>({})
const note = ref('')
const busy = ref(false)
const message = ref('')
const filter = ref('')
const onlyChanged = ref(false)
const preview = ref<Preview | null>(null)

function reset(d: BalanceData) {
  data.value = d
  form.value = JSON.parse(JSON.stringify(d.draft ?? d.live))
  errors.value = {}
}
const load = async () => reset(await get<BalanceData>('/admin/balance'))
onMounted(load)

async function run(fn: () => Promise<BalanceData | void>, done = '') {
  busy.value = true
  message.value = ''
  try {
    const d = await fn()
    if (d) reset(d)
    message.value = done
  } catch (e) {
    if (e instanceof ApiError) {
      errors.value = e.errors
      message.value = e.message
    } else throw e
  } finally {
    busy.value = false
  }
}

const unsaved = computed(() => !!data.value && !same(form.value as BalanceValue, (data.value.draft ?? data.value.live) as BalanceValue))
const changedFromLive = computed(() => data.value ? Object.keys(form.value).filter((p) => !same(form.value[p], data.value!.live[p])) : [])
const isChanged = (p: string) => !!data.value && !same(form.value[p], data.value.live[p])
const isDefault = (p: string) => !!data.value && same(form.value[p], data.value.defaults[p])
const entryChanged = (p: string, k: string) => {
  const live = data.value?.live[p]
  return live !== undefined && typeof live !== 'number' && (live as Record<string, number>)[k] !== (form.value[p] as Record<string, number>)[k]
}
const liveEntry = (p: string, k: string) => (data.value?.live[p] as Record<string, number> | undefined)?.[k]

const visible = (f: BalanceField) => (!onlyChanged.value || isChanged(f.path)) && (!filter.value || (f.label + ' ' + f.hint + ' ' + f.path).toLowerCase().includes(filter.value.toLowerCase()))
const groups = computed(() => (data.value?.groups ?? []).map((g) => ({ ...g, fields: g.fields.filter(visible) })).filter((g) => g.fields.length))

const resetField = (p: string) => { form.value[p] = JSON.parse(JSON.stringify(data.value!.defaults[p])) }
const revertField = (p: string) => { form.value[p] = JSON.parse(JSON.stringify(data.value!.live[p])) }
const setEntry = (p: string, k: string, v: number) => { (form.value[p] as Record<string, number>)[k] = v }
const fieldError = (p: string) => errors.value[p]?.[0]

const saveDraft = () => run(() => api<BalanceData>('PUT', '/admin/balance/draft', { values: form.value }), 'Draft saved.')
const discard = async () => {
  if (await askConfirm({ title: 'Discard the draft?', body: 'Your unpublished changes will be lost.', action: 'Discard', danger: true }))
    await run(() => api<BalanceData>('DELETE', '/admin/balance/draft'), 'Draft discarded.')
}
async function publish() {
  const n = changedFromLive.value.length
  if (!(await askConfirm({ title: 'Publish these settings?', body: `${n} setting${n === 1 ? '' : 's'} will change for every player straight away.`, warning: 'Item and creature stats only change after “Recalculate items and creatures”.', action: 'Publish' }))) return
  await run(async () => {
    if (unsaved.value) await api('PUT', '/admin/balance/draft', { values: form.value })
    return post<BalanceData>('/admin/balance/publish', { note: note.value || null })
  }, 'Published.')
  note.value = ''
}
const restore = (id: number) => run(() => post<BalanceData>(`/admin/balance/versions/${id}/restore`), `Version #${id} loaded into the draft. Publish it to make it live.`)
const restoreDefaults = () => { form.value = JSON.parse(JSON.stringify(data.value!.defaults)) }

const loadPreview = () => run(async () => { preview.value = await get<Preview>('/admin/balance/content-preview') })
async function recalculate() {
  if (!(await askConfirm({ title: 'Recalculate items and creatures?', body: 'Every item and creature is reseeded with the live settings. Stats change on everyone’s gear, including gear already owned.', action: 'Recalculate', danger: true }))) return
  await run(async () => { preview.value = null; const r = await post<Preview>('/admin/balance/recalculate'); message.value = `${r.items_changed} items and ${r.enemies_changed} creatures updated.` })
}
</script>

<template>
  <AdminNav />
  <div class="card balance-head">
    <p class="small muted">
      Changes are saved as a <b>draft</b>; nothing changes in the game until you <b>publish</b>. Try a draft in the
      <RouterLink to="/admin/simulator">Simulator</RouterLink> against Live first. Highlighted settings differ from Live.
    </p>
    <div class="admin-filters">
      <label>Find <input v-model="filter" type="search" placeholder="e.g. legendary, crate, workshop" /></label>
      <label><input v-model="onlyChanged" type="checkbox" /> Only changed</label>
    </div>
    <div class="balance-actions">
      <span class="pill">{{ data?.draft ? 'Draft saved ' + timeAgo(data.draft_updated_at) : 'No draft' }}</span>
      <span class="pill">{{ changedFromLive.length }} differ from Live</span>
      <button class="btn btn-sm btn-ghost" :disabled="busy || !unsaved" @click="saveDraft">Save draft</button>
      <input v-model="note" class="balance-note" maxlength="255" placeholder="Note for this version (optional)" />
      <button class="btn btn-sm" :disabled="busy || (!changedFromLive.length)" @click="publish">Publish</button>
      <button class="btn btn-sm btn-ghost" :disabled="busy || !data?.draft" @click="discard">Discard draft</button>
      <button class="btn btn-sm btn-ghost" :disabled="busy" @click="restoreDefaults">All to file defaults</button>
    </div>
    <p v-if="message" :class="['small', Object.keys(errors).length ? 'bad' : 'muted']" role="status">{{ message }}</p>
  </div>

  <div v-for="g in groups" :key="g.key" class="card">
    <h2>{{ g.label }}</h2>
    <div v-for="f in g.fields" :key="f.path" :class="['balance-field', { changed: isChanged(f.path) }]">
      <div class="balance-label">
        <b>{{ f.label }}</b>
        <span class="small muted">{{ f.hint }}</span>
        <span class="small muted"><code>{{ f.path }}</code></span>
        <span v-if="fieldError(f.path)" class="small bad">{{ fieldError(f.path) }}</span>
      </div>
      <div class="balance-inputs">
        <label v-if="f.type === 'number'" class="balance-entry">
          <input v-model.number="form[f.path]" type="number" step="any" :min="f.min" :max="f.max" :aria-label="f.label" />
          <span v-if="isChanged(f.path)" class="small muted">live {{ data!.live[f.path] }}</span>
        </label>
        <template v-else>
          <label v-for="[k, v] in entries(form[f.path]!)" :key="k" :class="['balance-entry', { changed: entryChanged(f.path, k) }]">
            <span :class="['small', /^\d$/.test(k) && entryLabel(f.path, k, data!.rarities) === data!.rarities[k] ? ['item', rarityClass(+k)] : 'muted']">{{ entryLabel(f.path, k, data!.rarities) }}</span>
            <input :value="v" type="number" step="any" :min="f.min" :max="f.max" :aria-label="f.label + ' ' + entryLabel(f.path, k, data!.rarities)" @input="setEntry(f.path, k, +($event.target as HTMLInputElement).value)" />
            <span v-if="entryChanged(f.path, k)" class="small muted">live {{ liveEntry(f.path, k) }}</span>
          </label>
        </template>
        <div class="balance-field-actions">
          <button v-if="isChanged(f.path)" class="linkish small" @click="revertField(f.path)">Back to live</button>
          <button v-if="!isDefault(f.path)" class="linkish small" @click="resetField(f.path)">File default</button>
        </div>
      </div>
    </div>
  </div>
  <p v-if="data && !groups.length" class="card muted">No settings match.</p>

  <div class="card">
    <h2>Items and creatures</h2>
    <p class="small muted">Item stats and creature stats are worked out when content is seeded. After publishing changes to item stats or the creature curve, preview and then recalculate them.</p>
    <div class="balance-actions">
      <button class="btn btn-sm btn-ghost" :disabled="busy" @click="loadPreview">Preview changes</button>
      <button class="btn btn-sm btn-danger" :disabled="busy" @click="recalculate">Recalculate items and creatures</button>
    </div>
    <template v-if="preview">
      <p class="small">{{ preview.items_changed }} items and {{ preview.enemies_changed }} creatures would change (first 200 of each shown).</p>
      <div v-for="kind in (['items', 'enemies'] as const)" :key="kind" class="table-scroll">
        <table v-if="preview[kind].length" class="data">
          <thead><tr><th>{{ kind === 'items' ? 'Item' : 'Creature' }}</th><th class="num">Lv</th><th class="num">Attack</th><th class="num">Defence</th><th class="num">HP</th></tr></thead>
          <tbody>
            <tr v-for="r in preview[kind]" :key="r.id">
              <td :class="['item', rarityClass(r.after.rarity!)]">{{ r.name }}<span v-if="r.before.rarity !== r.after.rarity" class="small muted"> (rarity {{ r.before.rarity }} → {{ r.after.rarity }})</span></td>
              <td class="num">{{ r.level }}</td>
              <td v-for="s in ['atk', 'def', 'hp']" :key="s" class="num">{{ r.before[s] }} → <b>{{ r.after[s] }}</b></td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </div>

  <div class="card">
    <h2>Published versions</h2>
    <p v-if="!data?.versions.length" class="small muted">Nothing published yet: the game runs on the file defaults.</p>
    <table v-else class="data">
      <thead><tr><th>#</th><th>When</th><th>By</th><th>Note</th><th class="num">Settings changed</th><th></th></tr></thead>
      <tbody>
        <tr v-for="v in data.versions" :key="v.id">
          <td>{{ v.id }} <span v-if="v.live" class="pill">Live</span></td>
          <td class="muted">{{ timeAgo(v.published_at) }}</td>
          <td>{{ v.by ?? '—' }}</td>
          <td class="admin-wrap">{{ v.note ?? '' }}</td>
          <td class="num">{{ v.changes }}</td>
          <td><button class="btn btn-sm btn-ghost" :disabled="busy" @click="restore(v.id)">Load into draft</button></td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
