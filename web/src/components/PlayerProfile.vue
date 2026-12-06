<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import Icon from './Icon.vue'
import Sigil from './Sigil.vue'
import ItemTag from './ItemTag.vue'
import EnergyPotions from './EnergyPotions.vue'
import { get } from '../api/client'
import { useFlash } from '../stores/flash'
import { n, timeAgo, timeUntil, GEAR_SLOTS, slotLabel } from '../format'
import type { GearSlot, Item } from '../api/types'

interface Profile {
  id: number; name: string; level: number; rating: number; rank: number; is_bot: boolean; is_me: boolean
  hp: number; max_hp: number; atk: number; def: number; base: { atk: number; def: number; max_hp: number }
  gear: Record<GearSlot, Item | null>; effect_lines: string[]
  pvp: { wins: number; losses: number; draws: number }
  joined_at: string | null; last_seen_at: string | null; shield_until: string | null
  guild: { name: string; tag: string; rank: string; at_war_with_you: boolean } | null
  can_attack: boolean; reason: string | null; energy_cost?: number
}

const props = defineProps<{ name: string }>()
const emit = defineEmits<{ close: []; whisper: [string]; trade: [string]; attack: [string] }>()
const flash = useFlash()
const p = ref<Profile | null>(null)
const slots: readonly GearSlot[] = GEAR_SLOTS
const online = computed(() => !!p.value?.last_seen_at && Date.now() - new Date(p.value.last_seen_at).getTime() < 10 * 60e3)
const fights = computed(() => (p.value ? p.value.pvp.wins + p.value.pvp.losses + p.value.pvp.draws : 0))

const reload = async () => (p.value = (await get<{ player: Profile }>(`/players/${encodeURIComponent(props.name)}`)).player)
onMounted(async () => {
  try {
    await reload()
  } catch (e) {
    flash.error(e)
    emit('close')
  }
})
</script>

<template>
  <div class="modal-scrim" @click.self="emit('close')">
    <div class="card modal player-profile" role="dialog" :aria-label="`${name}'s profile`">
      <div class="card-head">
        <h2><Sigil :name="name" /> {{ name }} <span v-if="p?.is_bot" class="pill">bot</span></h2>
        <button class="chat-close" aria-label="Close" @click="emit('close')">×</button>
      </div>
      <p v-if="!p" class="muted">Loading…</p>
      <template v-else>
        <div class="row small muted profile-meta">
          <span :class="online ? 'v-good' : ''">{{ online ? '● Online' : p.last_seen_at ? `Seen ${timeAgo(p.last_seen_at)}` : 'Never seen' }}</span>
          <span v-if="p.guild" :class="{ 'v-bad': p.guild.at_war_with_you }" :title="p.guild.at_war_with_you ? 'Your guilds are at war' : ''"><Icon name="shield" /> [{{ p.guild.tag }}] {{ p.guild.name }}<template v-if="p.guild.rank !== 'member'"> · {{ p.guild.rank }}</template><template v-if="p.guild.at_war_with_you"> · at war</template></span>
          <span v-if="p.joined_at">Joined {{ timeAgo(p.joined_at) }}</span>
          <span v-if="p.shield_until"><Icon name="shield" /> Shielded for {{ timeUntil(p.shield_until) }}</span>
        </div>
        <div class="stat-grid profile-stats">
          <div class="stat"><div class="k">Level</div><div class="v">{{ p.level }}</div></div>
          <div class="stat"><div class="k">Blood rank</div><div class="v">#{{ p.rank }} <small class="muted">· {{ p.rating }}</small></div></div>
          <div class="stat"><div class="k"><Icon name="hp" /> Health</div><div class="v">{{ n(p.hp) }}<small class="muted"> / {{ n(p.max_hp) }}</small></div></div>
          <div class="stat"><div class="k"><Icon name="atk" /> Attack</div><div class="v">{{ n(p.atk) }}</div></div>
          <div class="stat"><div class="k"><Icon name="def" /> Defence</div><div class="v">{{ n(p.def) }}</div></div>
          <div class="stat"><div class="k"><Icon name="skull" /> PvP</div><div class="v small">{{ fights ? `${p.pvp.wins}W ${p.pvp.losses}L${p.pvp.draws ? ` ${p.pvp.draws}D` : ''}` : 'No fights' }}</div></div>
        </div>
        <h3>Equipment</h3>
        <div class="profile-gear">
          <div v-for="s in slots" :key="s" class="gear-row"><span class="muted small">{{ slotLabel(s) }}</span><ItemTag v-if="p.gear[s]" :item="p.gear[s]!" /><span v-else class="muted small">—</span></div>
        </div>
        <p v-if="p.effect_lines.length" class="small effects">{{ p.effect_lines.join(' · ') }}</p>
        <div v-if="!p.is_me" class="row profile-actions">
          <button v-if="!p.is_bot" class="btn btn-ghost" @click="emit('whisper', p.name)"><Icon name="chat" /> Whisper</button>
          <button v-if="!p.is_bot" class="btn btn-ghost" @click="emit('trade', p.name)"><Icon name="bag" /> Trade</button>
          <button class="btn btn-danger" :disabled="!p.can_attack" :title="p.reason ?? ''" @click="emit('attack', p.name)"><Icon name="skull" /> Attack</button>
        </div>
        <p v-if="!p.is_me && !p.can_attack && p.reason" class="muted small">{{ p.reason }}</p>
        <EnergyPotions v-if="!p.is_me && !p.can_attack && p.energy_cost" :need="p.energy_cost" label="Too tired to attack." @drank="reload" />
      </template>
    </div>
  </div>
</template>
