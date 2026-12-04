<script setup lang="ts">
import { computed, ref } from 'vue'
import Icon from './Icon.vue'
import EnemyCard from './EnemyCard.vue'
import StatBar from './StatBar.vue'
import BattleLog from './BattleLog.vue'
import PlayerName from './PlayerName.vue'
import EnergyPotions from './EnergyPotions.vue'
import HealthPotions from './HealthPotions.vue'
import { post } from '../api/client'
import { useAction } from '../action'
import { useSession } from '../stores/session'
import { showLoot } from '../loot'
import { n, timeUntil } from '../format'
import type { ActionResult, Item, LogEvent, Raid, RaidStrike } from '../api/types'

/**
 * The world boss, or a raid event: its run of bosses (which have fallen, which
 * is up), the current boss's health, a Strike button, what you've dealt and
 * earned, the leaderboard, and a live log of everyone's strikes. When you're
 * too tired or knocked out to strike, your potions are a click away.
 */
const props = defineProps<{ raid: Raid; energyCost: number; now: number }>()
const emit = defineEmits<{ struck: [] }>()
const session = useSession()
const { busy, run } = useAction()
// What your last strike won you (the blows themselves are in the live log).
const log = ref<LogEvent[]>([])
const items = ref<Item[]>([])
const BLOWS = new Set(['player_hit', 'enemy_hit', 'info', 'summary'])
// Too strong for this world boss (and not already in on it): it's left to lower levels.
const tooStrong = computed(() => props.raid.kind === 'world' && !props.raid.my_hits && props.raid.max_level !== null && (session.character?.level ?? 0) > props.raid.max_level)

const myName = computed(() => session.character?.name)
const ago = (iso: string | null) => {
  const s = iso ? Math.max(0, Math.round((props.now - new Date(iso).getTime()) / 1000)) : 0
  return s < 60 ? `${s}s` : s < 3600 ? `${Math.floor(s / 60)}m` : `${Math.floor(s / 3600)}h`
}
const line = (s: RaidStrike) => `${s.name ?? 'Someone'} hits ${s.boss ?? 'the boss'} for ${n(s.damage)}${s.crits ? ` (${s.crits} ${s.crits === 1 ? 'crit' : 'crits'})` : ''}${s.dodged ? ', dodging the blow back' : s.taken ? `, taking ${n(s.taken)}` : ''}.${s.felled ? ` ${s.boss ?? 'The boss'} falls!` : ''}`

async function strike() {
  const res = await run(() => post<ActionResult & { raid: Raid }>(`/raids/${props.raid.id}/strike`))
  if (res) {
    log.value = res.log.filter((e) => !BLOWS.has(e.type))
    items.value = res.log_items ?? []
    // The card goes when the boss falls, so the loot is celebrated over the page.
    showLoot(res.log, items.value, props.raid.boss.name)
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
    <div v-if="raid.status === 'active' && !tooStrong">
      <EnergyPotions :need="energyCost" label="Too tired to strike." :busy="busy" @drank="emit('struck')" />
      <HealthPotions label="You're unconscious and can't strike." :busy="busy" @drank="emit('struck')" />
    </div>
    <BattleLog :events="log" :items="items" />
    <div class="raid-feed-wrap">
      <h3>Live log</h3>
      <p v-if="!raid.feed?.length" class="muted small">No strikes yet.</p>
      <div v-else class="log raid-feed" aria-live="polite">
        <div v-for="s in raid.feed" :key="s.id" :class="['log-line', s.felled ? 'log-win' : 'log-player-hit', { 'my-strike': s.name === myName }]">
          <span class="muted small feed-ago">{{ ago(s.at) }}</span> {{ line(s) }}
        </div>
      </div>
    </div>
    <div class="grid-2" style="margin-top: 14px">
      <div><h3>Your contribution</h3><div v-if="raid.my_hits" style="font-size: 1.4rem; font-weight: 800">{{ n(raid.my_damage) }} <small class="muted" style="font-size: .6em">damage in {{ raid.my_hits }} {{ raid.my_hits === 1 ? 'strike' : 'strikes' }}</small></div><div v-if="raid.my_silver || raid.my_xp" class="small muted">Earned so far: <Icon name="silver" /> {{ n(raid.my_silver) }} · {{ n(raid.my_xp) }} xp</div><p v-else-if="!raid.my_hits" class="muted">You have not struck {{ raid.kind === 'world' ? 'this boss' : 'this raid' }} yet.</p></div>
      <div><h3>Leaderboard</h3><p v-if="!raid.leaderboard.length" class="muted">Nobody has struck yet.</p>
        <table v-else class="data"><tr v-for="(b, i) in raid.leaderboard" :key="i" :class="{ 'my-row': b.is_me }"><td class="muted">{{ i + 1 }}</td><td><PlayerName :name="b.name" /></td><td class="num">{{ n(b.damage) }}</td></tr></table></div>
    </div>
  </div>
</template>
