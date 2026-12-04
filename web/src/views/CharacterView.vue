<script setup lang="ts">
import { computed, ref } from 'vue'
import Icon from '../components/Icon.vue'
import ItemTag from '../components/ItemTag.vue'
import InventoryPanel from '../components/InventoryPanel.vue'
import { post } from '../api/client'
import { useAction } from '../action'
import { useSession } from '../stores/session'
import { n, timeUntil, GEAR_SLOTS, slotLabel } from '../format'
import type { ActionResult, GearSlot } from '../api/types'

const session = useSession()
const { busy, run } = useAction()
const c = computed(() => session.character)
const slots: readonly GearSlot[] = GEAR_SLOTS

const bags = ref<InstanceType<typeof InventoryPanel> | null>(null)
async function unequip(slot: GearSlot) {
  if (await run(() => post<ActionResult>('/gear/unequip', { slot }))) bags.value?.load()
}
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
          <div v-if="c.pity_active" class="stat"><div class="k"><Icon name="crate" /> Crate pity</div><div class="v">{{ c.crate_pity }} <small class="muted">/ {{ c.pity_max }}</small></div></div>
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
    <!-- Laid out like a player's profile, with a way to take each piece off. -->
    <div class="card">
      <h2>Equipment</h2>
      <div class="profile-gear with-actions">
        <div v-for="s in slots" :key="s" class="gear-row">
          <span class="muted small">{{ slotLabel(s) }}</span>
          <ItemTag v-if="c.gear[s]" :item="c.gear[s]!" /><span v-else class="muted small">—</span>
          <button v-if="c.gear[s]" class="btn btn-ghost btn-sm" :disabled="busy" @click="unequip(s)">Unequip</button><span v-else></span>
        </div>
      </div>
    </div>
    <InventoryPanel ref="bags" />
  </template>
</template>
