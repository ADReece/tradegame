<script setup lang="ts">
import { computed, ref } from 'vue'
import Icon from './Icon.vue'
import { rarityClass, statLabel } from '../format'
import { useSession } from '../stores/session'
import { comparePinned, comparing, gearSlotsFor, sameCopy, statChanges, toggleCompare, type StatChange } from '../compare'
import type { Item } from '../api/types'

// floating: the tooltip is fixed to the window, for scrolling boxes like chat that would clip it.
const props = defineProps<{ item: Item; floating?: boolean }>()
const session = useSession()
const el = ref<HTMLElement>()
const open = ref(false)
const flip = ref(false)
const left = ref(false)
const tipStyle = ref<Record<string, string>>({})

const meets = computed(() => {
  const c = session.character
  if (!c || props.item.use_action !== 'Wear') return true
  const have = props.item.requirement === 'level' ? c.level : c.base[props.item.requirement]
  return have >= props.item.level_req
})

const STAT_NAMES = { atk: 'Atk', def: 'Def', hp: 'HP' } as const
const slots = computed(() => gearSlotsFor(props.item))
// What you wear in this item's slot(s); trinkets compare with both.
const worn = computed(() => {
  const gear = session.character?.gear
  if (!gear) return []
  return slots.value.map((s) => gear[s]).filter((i): i is Item => !!i)
})
const wearingThis = computed(() => worn.value.some((w) => sameCopy(w, props.item)))
const comparisons = computed(() => worn.value.map((w) => ({ worn: w, changes: statChanges(props.item, w) })))
const diffLabel = (ch: StatChange) => (ch.diff > 0 ? `▲ +${ch.diff}` : ch.diff < 0 ? `▼ ${ch.diff}` : '=') + ' ' + STAT_NAMES[ch.stat]
const upgradeBonus = (s: 'atk' | 'def' | 'hp') => (props.item.base ? props.item[s] - props.item.base[s] : 0)

function place() {
  const r = el.value?.getBoundingClientRect()
  if (!r) return
  flip.value = r.top < 220
  left.value = r.left + 260 > window.innerWidth
  if (props.floating) {
    // Above the name when there's room, otherwise below; kept inside the window.
    const x = Math.max(8, Math.min(r.left, window.innerWidth - 258)) + 'px'
    tipStyle.value = r.top > 240 ? { position: 'fixed', left: x, right: 'auto', top: 'auto', bottom: window.innerHeight - r.top + 6 + 'px' } : { position: 'fixed', left: x, right: 'auto', top: r.bottom + 6 + 'px', bottom: 'auto' }
  }
}
function toggle() {
  place()
  open.value = !open.value
}
</script>

<template>
  <span ref="el" :class="['item', rarityClass(item.rarity), { open }]" tabindex="0" @mouseenter="place" @focus="place" @click.stop="toggle" @blur="open = false">
    <span class="item-name">{{ item.name }}<span v-if="item.suffix" class="sfx">{{ ' ' + item.suffix.name }}</span><b v-if="item.plus" class="plus"> +{{ item.plus }}</b><small v-if="(item.pet_level ?? 1) > 1" class="pet-lv"> Lv {{ item.pet_level }}</small></span>
    <span :class="['tip', { flip: flip && !floating, left: left && !floating }]" :style="floating ? tipStyle : undefined" role="tooltip">
      <div :class="['tip-head', rarityClass(item.rarity)]">{{ item.name }}<span v-if="item.suffix" class="sfx">{{ ' ' + item.suffix.name }}</span><template v-if="item.plus"> +{{ item.plus }}</template></div>
      <div v-if="item.pet_level" class="tip-sub">Pet level {{ item.pet_level }}<template v-if="item.pet_xp_next"> · {{ item.pet_xp }}/{{ item.pet_xp_next }} pet xp</template></div>
      <div class="tip-sub">{{ item.rarity ? item.rarity_name + ' · ' : '' }}{{ item.slot_name }}</div>
      <div v-if="item.atk || item.def || item.hp" class="tip-stats">
        <template v-for="s in (['atk', 'def', 'hp'] as const)" :key="s">
          <div v-if="item[s]"><Icon :name="s" /> +{{ item[s] }} {{ STAT_NAMES[s] }}<small v-if="item.base && upgradeBonus(s)" class="tip-base"> ({{ item.base[s] }} base + {{ upgradeBonus(s) }} from +{{ item.plus }})</small></div>
        </template>
      </div>
      <div v-if="item.effect_lines.length" class="tip-fx"><div v-for="l in item.effect_lines" :key="l">{{ l }}</div></div>
      <div v-if="item.suffix" class="tip-sfx">
        <div class="sfx">{{ item.suffix.rarity_name }} suffix: {{ item.suffix.name }}</div>
        <div v-for="l in item.suffix.lines" :key="l" class="small">{{ l }}</div>
      </div>
      <div v-if="item.description" class="tip-desc">{{ item.description }}</div>
      <div v-if="item.use_action === 'Wear'" :class="['tip-req', meets ? 'ok' : 'bad']">Requires {{ item.level_req }} {{ statLabel[item.requirement] }}</div>
      <div v-if="slots.length && session.character" class="tip-compare">
        <button type="button" class="tip-compare-toggle" :aria-pressed="comparePinned" @mousedown.prevent @click.stop="toggleCompare">{{ comparePinned ? 'Hide comparison' : 'Compare with worn' }}</button>
        <span v-if="!comparePinned" class="tip-compare-hint"> or hold Shift</span>
        <template v-if="comparing">
          <div v-if="wearingThis" class="tip-compare-row muted">You're wearing this.</div>
          <div v-else-if="!worn.length" class="tip-compare-row muted">Nothing worn in this slot: all gain.</div>
          <div v-for="c in wearingThis ? [] : comparisons" :key="c.worn.id + ':' + c.worn.plus" class="tip-compare-row">
            <div class="tip-compare-vs">vs <span :class="rarityClass(c.worn.rarity)">{{ c.worn.display_name ?? c.worn.name }}<template v-if="c.worn.plus"> +{{ c.worn.plus }}</template></span></div>
            <span v-for="ch in c.changes" :key="ch.stat" :class="['tip-diff', ch.diff > 0 ? 'up' : ch.diff < 0 ? 'down' : 'same']">{{ diffLabel(ch) }}</span>
          </div>
        </template>
      </div>
    </span>
  </span>
</template>
