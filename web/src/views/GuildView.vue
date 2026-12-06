<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue'
import Icon from '../components/Icon.vue'
import ItemTag from '../components/ItemTag.vue'
import PlayerName from '../components/PlayerName.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { askConfirm } from '../confirm'
import { useFlash } from '../stores/flash'
import { onNotice } from '../notices'
import { n, timeAgo, timeUntil } from '../format'
import type { GuildMember, GuildRank, GuildView, InventoryRow } from '../api/types'

const flash = useFlash()
const { busy, run } = useAction()
const view = ref<GuildView | null>(null)
const bags = ref<InventoryRow[]>([])
const g = computed(() => view.value?.guild ?? null)
const found = reactive({ name: '', tag: '' })
const invitee = ref('')
const silver = ref<number | null>(null)
const take = reactive<Record<number, number>>({})
const put = reactive({ key: '', qty: 1 })
const settings = reactive({ tax_pct: 0, deposit_rank: 'member' as GuildRank, withdraw_rank: 'officer' as GuildRank, bank_rank: 'leader' as GuildRank })
const rankLabel: Record<GuildRank, string> = { member: 'Everyone', officer: 'Officers and leader', leader: 'Leader only' }

const depositable = computed(() => bags.value.filter((r) => r.tradeable > 0))
const rowKey = (r: InventoryRow) => `${r.item.id}:${r.plus}:${r.pet_level}:${r.pet_xp}:${r.suffix}`
const chosen = computed(() => depositable.value.find((r) => rowKey(r) === put.key) ?? null)
const activeWars = computed(() => g.value?.wars.filter((w) => w.active) ?? [])
const pastWars = computed(() => g.value?.wars.filter((w) => !w.active) ?? [])

async function load() {
  view.value = await get<GuildView>('/guild')
  if (g.value) {
    Object.assign(settings, { tax_pct: g.value.tax_pct, ...g.value.settings })
    if (g.value.can.deposit) bags.value = (await get<{ items: InventoryRow[] }>('/inventory')).items
  }
}
async function act(path: string, body?: object, done?: string) {
  const r = await run(() => post<GuildView>(path, body))
  if (r) {
    view.value = r
    if (done) flash.show('success', done)
    if (r.guild) Object.assign(settings, { tax_pct: r.guild.tax_pct, ...r.guild.settings })
  }
  return r
}

async function create() {
  if (await act('/guild', { name: found.name.trim(), tag: found.tag.trim() }, `You founded ${found.name.trim()}.`)) Object.assign(found, { name: '', tag: '' })
}
async function invite() {
  const who = invitee.value.trim()
  if (who && (await act('/guild/invite', { name: who }, `Invite sent to ${who}.`))) invitee.value = ''
}
async function leave() {
  const last = g.value?.members.length === 1
  if (!(await askConfirm({ title: `Leave ${g.value?.name}?`, body: last ? 'You are the last member: the guild disbands and you keep its bank and storage.' : 'You can only rejoin if someone invites you again.', action: 'Leave guild', danger: true }))) return
  act('/guild/leave', undefined, 'You left the guild.')
}
async function setRank(m: GuildMember, rank: GuildRank) {
  if (rank === 'leader' && !(await askConfirm({ title: `Make ${m.name} leader?`, body: `${m.name} will lead the guild and you will become an officer.`, action: 'Hand over', danger: true }))) return
  act('/guild/rank', { name: m.name, rank })
}
function saveSettings() {
  act('/guild/settings', { ...settings }, 'Guild settings saved.')
}
async function bank(dir: 'deposit' | 'withdraw') {
  if (!silver.value || silver.value < 1) return
  if (await act(`/guild/bank/${dir}`, { amount: silver.value }, dir === 'deposit' ? `Deposited ${n(silver.value)} silver.` : `Took ${n(silver.value)} silver.`)) {
    silver.value = null
    load()
  }
}
async function deposit() {
  const r = chosen.value
  if (!r) return
  if (await act('/guild/storage', { item_id: r.item.id, quantity: put.qty, plus: r.plus, pet_level: r.pet_level, pet_xp: r.pet_xp, suffix: r.suffix }, `Put ${r.item.name} ×${put.qty} in storage.`)) {
    put.qty = 1
    load()
  }
}
async function withdraw(id: number) {
  if (await act(`/guild/storage/${id}/withdraw`, { quantity: take[id] || 1 }, 'Taken from storage.')) load()
}
async function war(name: string) {
  if (!g.value) return
  if (!(await askConfirm({ title: `Declare war on ${name}?`, body: `For ${g.value.war.hours} hours your members and theirs can attack each other up to ${g.value.war.level_range} levels apart. The guild with more wins takes ${g.value.war.spoils_pct}% of the other's bank.`, action: 'Declare war', danger: true }))) return
  act('/guild/wars', { guild: name }, `War declared on ${name}.`)
}
async function surrender(id: number, enemy: string) {
  if (!(await askConfirm({ title: `Surrender to ${enemy}?`, body: `${enemy} wins the war now and takes ${g.value?.war.spoils_pct}% of your bank.`, action: 'Surrender', danger: true }))) return
  act(`/guild/wars/${id}/surrender`, undefined, 'You surrendered.')
}
const logLine = (l: { action: string; item: string | null; quantity: number; silver: number }) => ({
  deposit: `put ${l.item} ×${l.quantity} in storage`,
  withdraw: `took ${l.item} ×${l.quantity} from storage`,
  deposit_silver: `deposited ${n(l.silver)} silver`,
  withdraw_silver: `withdrew ${n(l.silver)} silver`,
  war_won: `won ${n(l.silver)} silver in war spoils`,
  war_lost: `lost ${n(l.silver)} silver in war spoils`,
}[l.action] ?? l.action)

let stop: (() => void) | undefined
let poll: number | undefined
onMounted(() => {
  load()
  stop = onNotice(() => load(), 'guild')
  poll = window.setInterval(() => !document.hidden && load().catch(() => {}), 30_000)
})
onUnmounted(() => {
  stop?.()
  clearInterval(poll)
})
</script>

<template>
  <div class="card-head">
    <h1>{{ g ? g.name : 'Guild' }} <span v-if="g" class="pill">[{{ g.tag }}]</span></h1>
    <span v-if="g" class="pill">{{ g.members.length }} / {{ g.max_members }}</span>
  </div>

  <div v-for="i in view?.invites ?? []" :key="i.id" class="card row">
    <div class="grow"><b>{{ i.from }}</b> invited you to <b>{{ i.guild }}</b> [{{ i.tag }}] <span class="muted small">({{ i.members }} {{ i.members === 1 ? 'member' : 'members' }})</span></div>
    <button class="btn btn-sm" :disabled="busy || !!g" :title="g ? 'Leave your guild first' : ''" @click="act(`/guild/invites/${i.id}/accept`, undefined, `You joined ${i.guild}.`)">Accept</button>
    <button class="btn btn-ghost btn-sm" :disabled="busy" @click="act(`/guild/invites/${i.id}/decline`)">Decline</button>
  </div>

  <template v-if="view && !g">
    <div class="card">
      <p class="muted small">A guild is a lasting band of players. Members have their own chat, can't attack each other, and share a bank and storage. The leader can set a tax on members' looted silver that goes to the bank, decide who may use storage and the bank, and declare war on other guilds.</p>
      <form class="row" style="margin-top: 10px" @submit.prevent="create">
        <input v-model="found.name" class="input" placeholder="Guild name" maxlength="24" aria-label="Guild name" />
        <input v-model="found.tag" class="input" placeholder="Tag" maxlength="4" style="width: 6em" aria-label="Guild tag" />
        <button class="btn" :disabled="busy || !found.name.trim() || !found.tag.trim()"><Icon name="shield" /> Found guild <span class="muted small">({{ n(view.create_cost) }} <Icon name="silver" />)</span></button>
      </form>
    </div>
  </template>

  <template v-if="g">
    <div class="card">
      <div class="stat-grid">
        <div class="stat"><div class="k"><Icon name="silver" /> Guild bank</div><div class="v">{{ n(g.bank_silver) }}</div></div>
        <div class="stat"><div class="k">Tax on looted silver</div><div class="v">{{ g.tax_pct }}%</div></div>
        <div class="stat"><div class="k">Leader</div><div class="v small">{{ g.leader }}</div></div>
        <div class="stat"><div class="k">Your rank</div><div class="v small">{{ g.your_rank }}</div></div>
      </div>
      <p class="muted small">{{ g.tax_pct ? `${g.tax_pct}% of the silver members loot from hunts, raids and PvP goes to the bank.` : 'No tax: members keep all the silver they loot.' }} Storage: {{ rankLabel[g.settings.deposit_rank].toLowerCase() }} can put items in; {{ rankLabel[g.settings.withdraw_rank].toLowerCase() }} can take them out. Bank: {{ rankLabel[g.settings.bank_rank].toLowerCase() }} can withdraw. Talk to your guild on the chat's Guild tab, or type <code>/g message</code>.</p>
      <form class="row" style="margin-top: 8px" @submit.prevent>
        <input v-model.number="silver" class="input" type="number" min="1" placeholder="Silver" aria-label="Silver amount" style="width: 9em" />
        <button class="btn btn-sm" :disabled="busy || !silver" @click="bank('deposit')">Deposit</button>
        <button v-if="g.can.bank" class="btn btn-sm btn-ghost" :disabled="busy || !silver" @click="bank('withdraw')">Withdraw</button>
      </form>
    </div>

    <div class="card">
      <h2>Members</h2>
      <table class="data party-table">
        <tr v-for="m in g.members" :key="m.name">
          <td><span :class="['dot', m.online ? 'dot-on' : 'dot-off']" :title="m.online ? 'Online' : 'Away'"></span> <PlayerName v-if="!m.is_you" :name="m.name" /><b v-else>{{ m.name }} (you)</b> <span v-if="m.rank !== 'member'" class="pill">{{ m.rank }}</span></td>
          <td class="muted small">Lv {{ m.level }}</td>
          <td class="small muted" title="Tax paid to the guild bank">{{ n(m.tax_paid) }} <Icon name="silver" /> tax</td>
          <td class="num">
            <template v-if="g.can.manage && !m.is_you">
              <button v-if="m.rank === 'member'" class="btn btn-ghost btn-sm" :disabled="busy" @click="setRank(m, 'officer')">Make officer</button>
              <button v-else class="btn btn-ghost btn-sm" :disabled="busy" @click="setRank(m, 'member')">Demote</button>
              <button class="btn btn-ghost btn-sm" :disabled="busy" @click="setRank(m, 'leader')">Make leader</button>
            </template>
            <button v-if="!m.is_you && g.can.invite && (g.can.manage || m.rank === 'member')" class="btn btn-ghost btn-sm" :disabled="busy" @click="act('/guild/kick', { name: m.name }, `${m.name} was removed.`)">Remove</button>
          </td>
        </tr>
      </table>
      <p v-if="g.invited.length" class="muted small">Invited: {{ g.invited.join(', ') }}</p>
      <form v-if="g.can.invite && g.members.length < g.max_members" class="row" style="margin-top: 10px" @submit.prevent="invite">
        <input v-model="invitee" class="input" placeholder="Player name" maxlength="40" aria-label="Player to invite" />
        <button class="btn" :disabled="busy || !invitee.trim()"><Icon name="user" /> Invite</button>
      </form>
    </div>

    <div v-if="g.can.manage" class="card">
      <h2>Leader settings</h2>
      <form class="guild-settings" @submit.prevent="saveSettings">
        <label>Guild tax <input v-model.number="settings.tax_pct" class="input" type="number" min="0" :max="g.max_tax_pct" style="width: 5em" />% <span class="muted small">(up to {{ g.max_tax_pct }}%)</span></label>
        <label>Put items in storage <select v-model="settings.deposit_rank"><option v-for="(l, r) in rankLabel" :key="r" :value="r">{{ l }}</option></select></label>
        <label>Take items from storage <select v-model="settings.withdraw_rank"><option v-for="(l, r) in rankLabel" :key="r" :value="r">{{ l }}</option></select></label>
        <label>Withdraw from the bank <select v-model="settings.bank_rank"><option v-for="(l, r) in rankLabel" :key="r" :value="r">{{ l }}</option></select></label>
        <div><button class="btn btn-sm" :disabled="busy">Save settings</button></div>
      </form>
    </div>

    <div class="card">
      <div class="card-head"><h2><Icon name="bag" /> Storage</h2><span class="pill">{{ g.storage.length }} / {{ g.storage_slots }}</span></div>
      <p v-if="!g.storage.length" class="muted small">Storage is empty.</p>
      <div v-for="s in g.storage" :key="s.id" class="pick-row row">
        <ItemTag :item="s.item" /> <span class="muted small">×{{ s.quantity }}</span>
        <template v-if="g.can.withdraw">
          <input v-model.number="take[s.id]" class="input" type="number" min="1" :max="s.quantity" placeholder="1" style="width: 5em" :aria-label="`How many ${s.item.name} to take`" />
          <button class="btn btn-ghost btn-sm" :disabled="busy" @click="withdraw(s.id)">Take</button>
        </template>
      </div>
      <form v-if="g.can.deposit" class="row" style="margin-top: 10px" @submit.prevent="deposit">
        <select v-model="put.key" aria-label="Item to deposit">
          <option value="" disabled>Choose an item from your bags…</option>
          <option v-for="r in depositable" :key="rowKey(r)" :value="rowKey(r)">{{ r.item.name }}{{ r.plus ? ` +${r.plus}` : '' }} (×{{ r.tradeable }})</option>
        </select>
        <input v-model.number="put.qty" class="input" type="number" min="1" :max="chosen?.tradeable ?? 1" style="width: 5em" aria-label="How many" />
        <button class="btn btn-sm" :disabled="busy || !chosen || put.qty < 1">Deposit</button>
      </form>
      <p v-if="g.can.deposit" class="muted small">Only tradeable items can go in storage; bound starter and upgraded gear stays with you.</p>
    </div>

    <div class="card">
      <h2><Icon name="sword" /> Wars</h2>
      <p class="muted small">During a war ({{ g.war.hours }} hours), members of both guilds can attack each other up to {{ g.war.level_range }} levels apart. Every Blood Ranks win between them scores; most wins takes {{ g.war.spoils_pct }}% of the losing guild's bank.</p>
      <table v-if="activeWars.length" class="data party-table">
        <tr v-for="w in activeWars" :key="w.id">
          <td><b>{{ w.enemy }}</b> [{{ w.enemy_tag }}] <span class="muted small">{{ w.declared_by_us ? 'we declared' : 'they declared' }}</span></td>
          <td><b>{{ w.our_wins }}</b> – {{ w.their_wins }}</td>
          <td class="muted small">ends in {{ timeUntil(w.ends_at) }}</td>
          <td class="num"><button v-if="g.can.manage" class="btn btn-ghost btn-sm" :disabled="busy" @click="surrender(w.id, w.enemy)">Surrender</button></td>
        </tr>
      </table>
      <p v-for="w in pastWars" :key="w.id" class="small muted">
        {{ w.result === 'won' ? 'Won' : w.result === 'lost' ? 'Lost' : 'Drew' }} against {{ w.enemy }} [{{ w.enemy_tag }}], {{ w.our_wins }}–{{ w.their_wins }}{{ w.surrendered ? (w.result === 'won' ? ' (they surrendered)' : ' (we surrendered)') : '' }}{{ w.spoils ? `, ${n(w.spoils)} silver spoils` : '' }}.
      </p>
    </div>

    <div v-if="g.log.length" class="card">
      <h2>Ledger</h2>
      <p v-for="l in g.log" :key="l.id" class="small"><b>{{ l.who ?? 'The guild' }}</b> {{ logLine(l) }} <span class="muted">{{ timeAgo(l.at) }}</span></p>
    </div>

    <div class="row"><button class="btn btn-ghost btn-sm" :disabled="busy" @click="leave">Leave guild</button></div>
  </template>

  <div v-if="view?.guilds.length" class="card">
    <h2>Guilds of the realm</h2>
    <table class="data party-table">
      <tr v-for="o in view.guilds" :key="o.tag">
        <td><b>{{ o.name }}</b> [{{ o.tag }}] <span v-if="o.is_yours" class="pill">yours</span><span v-else-if="o.at_war" class="pill v-bad">at war</span></td>
        <td class="muted small">{{ o.members }} {{ o.members === 1 ? 'member' : 'members' }}</td>
        <td class="muted small">led by {{ o.leader }}</td>
        <td class="num"><button v-if="g?.can.manage && !o.is_yours && !o.at_war" class="btn btn-danger btn-sm" :disabled="busy" @click="war(o.name)">Declare war</button></td>
      </tr>
    </table>
  </div>
</template>
