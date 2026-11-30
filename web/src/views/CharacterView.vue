<script setup lang="ts">
import { computed } from 'vue'
import Icon from '../components/Icon.vue'
import ItemCard from '../components/ItemCard.vue'
import { post } from '../api/client'
import { useAction } from '../action'
import { useSession } from '../stores/session'
import { n, timeUntil } from '../format'
import type { ActionResult, GearSlot } from '../api/types'

const session = useSession()
const { busy, run } = useAction()
const c = computed(() => session.character)
const slots: GearSlot[] = ['weapon', 'shield', 'armour', 'pet', 'trinket']

const unequip = (slot: GearSlot) => run(() => post<ActionResult>('/gear/unequip', { slot }))
</script>

<template>
  <template v-if="c">
    <div class="card-head"><h1>{{ c.name }}</h1><span class="pill">Level {{ c.level }} · rating {{ c.rating }}</span></div>
    <div class="grid-2">
      <div class="card">
        <h2>Stats</h2>
        <div class="stat-grid">
          <div class="stat"><div class="k"><Icon name="atk" /> Attack</div><div class="v">{{ c.atk }} <small class="muted">base {{ c.base.atk }}</small></div></div>
          <div class="stat"><div class="k"><Icon name="def" /> Defence</div><div class="v">{{ c.def }} <small class="muted">base {{ c.base.def }}</small></div></div>
          <div class="stat"><div class="k"><Icon name="hp" /> Health</div><div class="v">{{ n(c.hp) }} / {{ n(c.max_hp) }}</div></div>
          <div class="stat"><div class="k"><Icon name="energy" /> Energy</div><div class="v">{{ c.energy }} / {{ c.max_energy }}</div></div>
          <div class="stat"><div class="k"><Icon name="xp" /> Experience</div><div class="v">{{ n(c.exp) }} <small class="muted">/ {{ n(c.exp_to_next) }}</small></div></div>
          <div class="stat"><div class="k"><Icon name="crate" /> Crate pity</div><div class="v">{{ c.crate_pity }} <small class="muted">/ {{ c.pity_max }}</small></div></div>
        </div>
        <p class="muted small" style="margin-top: 10px">Regenerating {{ n(c.regen.hp_per_minute) }} HP and {{ c.regen.energy_per_minute }} energy a minute.
          <template v-if="c.shield_until && timeUntil(c.shield_until) !== 'now'"> Shielded from attacks for {{ timeUntil(c.shield_until) }}.</template></p>
      </div>
      <div class="card">
        <h2>Bonuses from gear</h2>
        <ul v-if="c.effect_lines.length" class="small"><li v-for="l in c.effect_lines" :key="l">{{ l }}</li></ul>
        <p v-else class="muted small">None yet. Pets and trinkets carry effects like extra silver, crits and lifesteal.</p>
      </div>
    </div>
    <h2>Equipped</h2>
    <div class="slots">
      <template v-for="s in slots" :key="s">
        <ItemCard v-if="c.gear[s]" :item="c.gear[s]!">
          <button class="btn btn-ghost btn-sm" :disabled="busy" @click="unequip(s)">Unequip</button>
        </ItemCard>
        <div v-else class="card item-card slot-empty"><div class="muted small">{{ s[0].toUpperCase() + s.slice(1) }}</div><div class="muted">Empty</div></div>
      </template>
    </div>
  </template>
</template>
