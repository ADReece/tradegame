<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import PlayerName from '../components/PlayerName.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { onNotice } from '../notices'
import { n } from '../format'
import type { PartyView } from '../api/types'

const flash = useFlash()
const router = useRouter()
const { busy, run } = useAction()
const view = ref<PartyView | null>(null)
const name = ref('')

async function load() {
  view.value = await get<PartyView>('/party')
}
async function act(path: string, body?: object, done?: string) {
  const r = await run(() => post<PartyView>(path, body))
  if (r) {
    view.value = r
    if (done) flash.show('success', done)
  }
  return r
}
async function invite() {
  const who = name.value.trim()
  if (!who) return
  if (await act('/party/invite', { name: who }, `Invite sent to ${who}.`)) name.value = ''
}
async function help(id: number) {
  const r = await run(() => post<object>(`/encounters/${id}/join`))
  if (r) router.push('/hunt')
}

let stop: (() => void) | undefined
let poll: number | undefined
onMounted(() => {
  load()
  stop = onNotice(() => load(), 'party')
  poll = window.setInterval(() => !document.hidden && load().catch(() => {}), 30_000)
})
onUnmounted(() => {
  stop?.()
  clearInterval(poll)
})
</script>

<template>
  <div class="card-head"><h1>Party</h1><span v-if="view?.party" class="pill">{{ view.party.members.length }} / {{ view.party.max_size }}</span></div>

  <div v-for="i in view?.invites ?? []" :key="i.id" class="card row">
    <div class="grow"><b>{{ i.from }}</b> invited you to {{ i.leader === i.from ? 'their' : i.leader + "'s" }} party <span class="muted small">({{ i.members }} {{ i.members === 1 ? 'member' : 'members' }})</span></div>
    <button class="btn btn-sm" :disabled="busy || !!view?.party" :title="view?.party ? 'Leave your party first' : ''" @click="act(`/party/invites/${i.id}/accept`, undefined, 'You joined the party.')">Accept</button>
    <button class="btn btn-ghost btn-sm" :disabled="busy" @click="act(`/party/invites/${i.id}/decline`)">Decline</button>
  </div>

  <div class="card">
    <p v-if="!view?.party" class="muted small">Hunt with friends. In a party, whenever anyone wins a hunt, members who are away get 60% of the experience and silver they earned, and members who are playing get 10%. While you play, your party also lends you 10% of their attack, defence and health in hunts and raids. You can join each other's fights from the Hunt page without calling for help. Invite someone to start a party.</p>
    <template v-else>
      <p class="muted small">Whenever one of you wins a hunt, members who are away get {{ view.party.share_offline_pct }}% of the experience and silver, and members who are playing get {{ view.party.share_online_pct }}%. Join each other's fights from here or the Hunt page.</p>
      <p v-if="view.party.boon.atk || view.party.boon.def || view.party.boon.hp" class="small party-boon">Party boon in hunts and raids: <Icon name="atk" /> +{{ n(view.party.boon.atk) }} · <Icon name="def" /> +{{ n(view.party.boon.def) }} · <Icon name="hp" /> +{{ n(view.party.boon.hp) }} <span class="muted">({{ view.party.boon_pct }}% of your party-mates' stats)</span></p>
    </template>

    <table v-if="view?.party" class="data party-table">
      <tr v-for="m in view.party.members" :key="m.name">
        <td><span :class="['dot', m.online ? 'dot-on' : 'dot-off']" :title="m.online ? 'Online' : 'Away'"></span> <PlayerName v-if="!m.is_you" :name="m.name" /><b v-else>{{ m.name }} (you)</b> <span v-if="m.is_leader" class="pill">leader</span></td>
        <td class="muted small">Lv {{ m.level }}</td>
        <td class="small"><Icon name="hp" /> {{ n(m.hp) }} / {{ n(m.max_hp) }}</td>
        <td class="small">
          <template v-if="m.fighting">
            Fighting <b>{{ m.fighting.enemy }}</b> <span class="muted">({{ m.fighting.hp_pct }}% left)</span>
            <button v-if="!m.is_you" class="btn btn-sm" :disabled="busy" @click="help(m.fighting.encounter_id)"><Icon name="sword" /> Help</button>
          </template>
        </td>
        <td class="num"><button v-if="view.party.is_leader && !m.is_you" class="btn btn-ghost btn-sm" :disabled="busy" @click="act('/party/kick', { name: m.name }, `${m.name} was removed.`)">Remove</button></td>
      </tr>
    </table>
    <p v-if="view?.party?.invited.length" class="muted small">Invited: {{ view.party.invited.join(', ') }}</p>

    <form v-if="!view?.party || view.party.members.length < view.party.max_size" class="row" style="margin-top: 10px" @submit.prevent="invite">
      <input v-model="name" class="input" placeholder="Player name" maxlength="40" aria-label="Player to invite" />
      <button class="btn" :disabled="busy || !name.trim()"><Icon name="user" /> Invite</button>
    </form>
    <div v-if="view?.party" class="row" style="margin-top: 10px">
      <button class="btn btn-ghost btn-sm" :disabled="busy" @click="act('/party/leave', undefined, 'You left the party.')">Leave party</button>
    </div>
  </div>
</template>
