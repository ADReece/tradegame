<script setup lang="ts">
import { computed, ref } from 'vue'
import Icon from './Icon.vue'
import { rarityClass, statLabel } from '../format'
import { useSession } from '../stores/session'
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
    <span class="item-name">{{ item.name }}<span v-if="item.suffix" :class="['sfx', rarityClass(item.suffix.rarity)]">{{ ' ' + item.suffix.name }}</span><b v-if="item.plus" class="plus"> +{{ item.plus }}</b><small v-if="(item.pet_level ?? 1) > 1" class="pet-lv"> Lv {{ item.pet_level }}</small></span>
    <span :class="['tip', { flip: flip && !floating, left: left && !floating }]" :style="floating ? tipStyle : undefined" role="tooltip">
      <div :class="['tip-head', rarityClass(item.rarity)]">{{ item.name }}<span v-if="item.suffix" :class="['sfx', rarityClass(item.suffix.rarity)]">{{ ' ' + item.suffix.name }}</span><template v-if="item.plus"> +{{ item.plus }}</template></div>
      <div v-if="item.pet_level" class="tip-sub">Pet level {{ item.pet_level }}<template v-if="item.pet_xp_next"> · {{ item.pet_xp }}/{{ item.pet_xp_next }} pet xp</template></div>
      <div class="tip-sub">{{ item.rarity ? item.rarity_name + ' · ' : '' }}{{ item.slot_name }}</div>
      <div v-if="item.atk || item.def || item.hp" class="tip-stats">
        <template v-if="item.atk"><Icon name="atk" /> +{{ item.atk }} Atk<br /></template>
        <template v-if="item.def"><Icon name="def" /> +{{ item.def }} Def<br /></template>
        <template v-if="item.hp"><Icon name="hp" /> +{{ item.hp }} HP</template>
      </div>
      <div v-if="item.effect_lines.length" class="tip-fx"><div v-for="l in item.effect_lines" :key="l">{{ l }}</div></div>
      <div v-if="item.suffix" :class="['tip-sfx', rarityClass(item.suffix.rarity)]">
        <div class="sfx">{{ item.suffix.rarity_name }} suffix: {{ item.suffix.name }}</div>
        <div v-for="l in item.suffix.lines" :key="l" class="small">{{ l }}</div>
      </div>
      <div v-if="item.description" class="tip-desc">{{ item.description }}</div>
      <div v-if="item.use_action === 'Wear'" :class="['tip-req', meets ? 'ok' : 'bad']">Requires {{ item.level_req }} {{ statLabel[item.requirement] }}</div>
    </span>
  </span>
</template>
