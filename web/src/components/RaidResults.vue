<script setup lang="ts">
import { computed, ref } from 'vue'
import Icon from './Icon.vue'
import EnemyCard from './EnemyCard.vue'
import ItemTag from './ItemTag.vue'
import PlayerName from './PlayerName.vue'
import { n } from '../format'
import type { Raid } from '../api/types'

/**
 * How a world boss or raid you fought ended, once its card is gone: what you
 * dealt, your place, what you took home, and the leaderboard. Stays until you
 * dismiss it (remembered in this browser).
 */
const props = defineProps<{ raid: Raid }>()
const KEY = 'tg.raidResultsSeen'
const seen = (): number[] => { try { return JSON.parse(localStorage.getItem(KEY) ?? '[]') } catch { return [] } }
const dismissed = ref(seen())
const hidden = computed(() => dismissed.value.includes(props.raid.id))
function dismiss() {
  dismissed.value = [props.raid.id, ...seen()].slice(0, 20)
  localStorage.setItem(KEY, JSON.stringify(dismissed.value))
}

const slain = computed(() => props.raid.status === 'slain')
const world = computed(() => props.raid.kind === 'world')
const headline = computed(() => {
  const r = props.raid
  if (slain.value) return world.value ? `${r.boss.name} has been slain!` : 'Cleared! Every boss has fallen.'
  return world.value ? `${r.boss.name} escaped before it could be killed.` : `${r.boss.name} escaped. ${r.stage - 1} of ${r.stage_count} bosses went down.`
})
</script>

<template>
  <div v-if="!hidden && raid.id" :key="raid.id" :class="['card', 'raid-card', 'raid-results', { 'fight-win': slain }]" role="status">
    <div class="card-head"><h2><Icon name="boss" /> {{ raid.title ?? raid.label }}</h2><button type="button" class="btn btn-ghost btn-sm" @click="dismiss">Dismiss</button></div>
    <EnemyCard :enemy="raid.boss"><div class="small"><b :class="slain ? 'win' : 'loss'">{{ headline }}</b> · {{ raid.participants }} {{ raid.participants === 1 ? 'raider' : 'raiders' }}</div></EnemyCard>
    <p v-if="raid.my_hits" class="small">
      You placed <b>#{{ raid.my_rank }}</b> with {{ n(raid.my_damage) }} damage in {{ raid.my_hits }} {{ raid.my_hits === 1 ? 'strike' : 'strikes' }}<template v-if="raid.my_silver || raid.my_xp"> and earned <Icon name="silver" /> {{ n(raid.my_silver) }} silver and <Icon name="xp" /> {{ n(raid.my_xp) }} experience</template>.
      <template v-if="!slain && world"> No rewards this time.</template>
    </p>
    <div v-if="raid.my_loot?.length">
      <h3>Your loot</h3>
      <div class="raid-loot-list"><span v-for="l in raid.my_loot" :key="l.item.id"><ItemTag :item="l.item" /><small v-if="l.quantity > 1" class="muted"> ×{{ l.quantity }}</small></span></div>
    </div>
    <div v-if="raid.leaderboard.length" style="margin-top: 14px">
      <h3>Leaderboard</h3>
      <table class="data"><tr v-for="(b, i) in raid.leaderboard" :key="i" :class="{ 'my-row': b.is_me }"><td class="muted">{{ i + 1 }}</td><td><PlayerName :name="b.name" /></td><td class="num">{{ n(b.damage) }}</td></tr></table>
    </div>
  </div>
</template>
