<script setup lang="ts">
import { ref } from 'vue'
import Icon from '../components/Icon.vue'
import EnemyCard from '../components/EnemyCard.vue'
import BattleLog from '../components/BattleLog.vue'
import { post } from '../api/client'
import { useAction } from '../action'
import { useSession } from '../stores/session'
import { n } from '../format'
import type { ActionResult, Enemy } from '../api/types'

interface HuntResult extends ActionResult { outcome: 'win' | 'loss' | 'draw'; enemy: Enemy; rounds: number; rewards: { silver: number; xp: number; items: Record<string, number> } }

const session = useSession()
const { busy, run } = useAction()
const last = ref<HuntResult | null>(null)

async function hunt() {
  const r = await run(() => post<HuntResult>('/hunt'))
  if (r) last.value = r
}
</script>

<template>
  <div class="card-head"><h1>Hunting</h1><span class="pill">Win 5 · lose 8 · escape 2 energy</span></div>
  <div class="card">
    <p class="muted small">You face a creature near your level. Rarer creatures hit harder and carry better loot. You keep fighting for up to 30 rounds.</p>
    <button class="btn btn-lg" :disabled="busy || !session.character || session.character.energy < 2 || session.character.hp <= 0" @click="hunt">
      <Icon name="sword" /> {{ busy ? 'Hunting…' : last ? 'Hunt again' : 'Start hunting' }}
    </button>
    <span v-if="session.character && session.character.hp <= 0" class="muted small" style="margin-left: 10px">You are unconscious. Drink a potion or wait.</span>
  </div>
  <div v-if="last" :class="['card', 'fight', 'fight-' + last.outcome]">
    <EnemyCard :enemy="last.enemy">
      <div class="small">
        <b :class="{ win: last.outcome === 'win', loss: last.outcome === 'loss' }">{{ { win: 'Victory', loss: 'Defeat', draw: 'It escaped' }[last.outcome] }}</b>
        in {{ last.rounds }} {{ last.rounds === 1 ? 'round' : 'rounds' }}
        <template v-if="last.outcome === 'win'"> · <Icon name="silver" /> {{ n(last.rewards.silver) }} · <Icon name="xp" /> {{ n(last.rewards.xp) }} xp</template>
      </div>
    </EnemyCard>
    <BattleLog :events="last.log" />
  </div>
</template>
