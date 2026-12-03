<script setup lang="ts">
import { computed, ref } from 'vue'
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

/**
 * The world boss, or a raid event: its run of bosses (which have fallen, which
 * is up), the current boss's health, a Strike button, what you've dealt and
 * earned, and the leaderboard.
 */
const props = defineProps<{ raid: Raid; energyCost: number; now: number }>()
const emit = defineEmits<{ struck: [] }>()
const session = useSession()
const { busy, run } = useAction()
const log = ref<LogEvent[]>([])
// Too strong for this world boss (and not already in on it): it's left to lower levels.
const tooStrong = computed(() => props.raid.kind === 'world' && !props.raid.my_hits && props.raid.max_level !== null && (session.character?.level ?? 0) > props.raid.max_level)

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
    <div class="card-head"><h2><Icon name="boss" /> {{ raid.title ?? raid.label }}</h2><span class="live-pill">{{ raid.kind === 'world' ? 'Roaming' : 'Live' }}</span></div>
    <ol v-if="raid.stage_count > 1" class="raid-stages" :aria-label="`Boss ${raid.stage} of ${raid.stage_count}`">
      <li v-for="(s, i) in raid.stages" :key="i" :class="'stage-' + s.state" :title="`${s.name} · level ${s.level}`">
        <span class="stage-no">{{ s.state === 'down' ? '✓' : i + 1 }}</span><span class="stage-name">{{ s.name }}</span>
      </li>
    </ol>
    <EnemyCard :enemy="raid.boss"><div class="muted small"><template v-if="raid.stage_count > 1">Boss {{ raid.stage }} of {{ raid.stage_count }}{{ raid.stage === raid.stage_count ? ' (final boss)' : '' }} · </template>{{ raid.kind === 'world' ? 'Leaves' : 'Escapes' }} in {{ timeUntil(raid.ends_at, now) }} · {{ raid.participants }} {{ raid.participants === 1 ? 'raider' : 'raiders' }}</div></EnemyCard>
    <StatBar :cur="raid.hp" :max="raid.max_hp" kind="boss" label="Boss health" />
    <div class="row" style="margin-top: 14px">
      <button class="btn btn-danger btn-lg" :disabled="busy || raid.status !== 'active' || (session.character?.energy ?? 0) < energyCost || (session.character?.hp ?? 0) <= 0 || tooStrong" @click="strike"><Icon name="boss" /> Strike <small>({{ energyCost }} energy)</small></button>
      <span class="muted small">Three blows at 150% damage. The boss hits back once. <template v-if="tooStrong"><b class="v-warn">You're too strong for this one.</b> It's for heroes up to level {{ raid.max_level }}; a stronger boss will come.</template><template v-else>{{ raid.kind === 'world' ? `For heroes up to level ${raid.max_level}. Everyone who strikes it shares the rewards when it falls, including gear from around its level; the more damage, the better the gear.` : `Bring down all ${raid.stage_count} bosses before time runs out. Each one pays as it falls; clearing the raid hands out raid gear.` }}</template></span>
    </div>
    <BattleLog :events="log" />
    <div class="grid-2" style="margin-top: 14px">
      <div><h3>Your contribution</h3><div v-if="raid.my_hits" style="font-size: 1.4rem; font-weight: 800">{{ n(raid.my_damage) }} <small class="muted" style="font-size: .6em">damage in {{ raid.my_hits }} {{ raid.my_hits === 1 ? 'strike' : 'strikes' }}</small></div><div v-if="raid.my_silver || raid.my_xp" class="small muted">Earned so far: <Icon name="silver" /> {{ n(raid.my_silver) }} · {{ n(raid.my_xp) }} xp</div><p v-else-if="!raid.my_hits" class="muted">You have not struck {{ raid.kind === 'world' ? 'this boss' : 'this raid' }} yet.</p></div>
      <div><h3>Leaderboard</h3><p v-if="!raid.leaderboard.length" class="muted">Nobody has struck yet.</p>
        <table v-else class="data"><tr v-for="(b, i) in raid.leaderboard" :key="i" :class="{ 'my-row': b.is_me }"><td class="muted">{{ i + 1 }}</td><td><PlayerName :name="b.name" /></td><td class="num">{{ n(b.damage) }}</td></tr></table></div>
    </div>
  </div>
</template>
