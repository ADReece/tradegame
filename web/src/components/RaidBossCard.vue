<script setup lang="ts">
import { ref } from 'vue'
import Icon from './Icon.vue'
import EnemyCard from './EnemyCard.vue'
import StatBar from './StatBar.vue'
import BattleLog from './BattleLog.vue'
import PlayerName from './PlayerName.vue'
import { post } from '../api/client'
import { useAction } from '../action'
import { useSession } from '../stores/session'
import { n, timeUntil } from '../format'
import type { ActionResult, LogEvent, Raid } from '../api/types'

/** One boss (the world boss or a raid event): health, a Strike button, your damage and the leaderboard. */
const props = defineProps<{ raid: Raid; energyCost: number; now: number }>()
const emit = defineEmits<{ struck: [] }>()
const session = useSession()
const { busy, run } = useAction()
const log = ref<LogEvent[]>([])

async function strike() {
  const res = await run(() => post<ActionResult & { raid: Raid }>(`/raids/${props.raid.id}/strike`))
  if (res) {
    log.value = res.log
    emit('struck')
  }
}
</script>

<template>
  <div :id="raid.kind === 'world' ? 'world-boss' : undefined" :class="['card', 'raid-card', 'raid-' + raid.kind, { 'raid-event': raid.kind !== 'world' }]">
    <div class="card-head"><h2><Icon name="boss" /> {{ raid.label }}</h2><span class="live-pill">{{ raid.kind === 'world' ? 'Roaming' : 'Live' }}</span></div>
    <EnemyCard :enemy="raid.boss"><div class="muted small">{{ raid.kind === 'world' ? 'Leaves' : 'Escapes' }} in {{ timeUntil(raid.ends_at, now) }} · {{ raid.participants }} {{ raid.participants === 1 ? 'raider' : 'raiders' }}</div></EnemyCard>
    <StatBar :cur="raid.hp" :max="raid.max_hp" kind="boss" label="Boss health" />
    <div class="row" style="margin-top: 14px">
      <button class="btn btn-danger btn-lg" :disabled="busy || raid.status !== 'active' || (session.character?.energy ?? 0) < energyCost || (session.character?.hp ?? 0) <= 0" @click="strike"><Icon name="boss" /> Strike <small>({{ energyCost }} energy)</small></button>
      <span class="muted small">Three blows at 150% damage. The boss hits back once. {{ raid.kind === 'world' ? 'Everyone who strikes it shares the rewards when it falls; top damage wins a Gilded Cache.' : 'Kill it before it escapes: everyone who took part shares the rewards.' }}</span>
    </div>
    <BattleLog :events="log" />
    <div class="grid-2" style="margin-top: 14px">
      <div><h3>Your contribution</h3><div v-if="raid.my_hits" style="font-size: 1.4rem; font-weight: 800">{{ n(raid.my_damage) }} <small class="muted" style="font-size: .6em">damage in {{ raid.my_hits }} {{ raid.my_hits === 1 ? 'strike' : 'strikes' }}</small></div><p v-else class="muted">You have not struck this boss yet.</p></div>
      <div><h3>Leaderboard</h3><p v-if="!raid.leaderboard.length" class="muted">Nobody has struck yet.</p>
        <table v-else class="data"><tr v-for="(b, i) in raid.leaderboard" :key="i" :class="{ 'my-row': b.is_me }"><td class="muted">{{ i + 1 }}</td><td><PlayerName :name="b.name" /></td><td class="num">{{ n(b.damage) }}</td></tr></table></div>
    </div>
  </div>
</template>
