<script setup lang="ts">
// A creature's name with its stats on hover (or tap), like ItemTag for items.
import Icon from './Icon.vue'
import { rarityClass } from '../format'
import { useTip } from '../tip'
import type { Enemy } from '../api/types'

const props = defineProps<{ enemy: Enemy; text?: string; floating?: boolean }>()
const { el, open, flip, left, tipStyle, place } = useTip(() => props.floating)
function toggle() {
  place()
  open.value = !open.value
}
</script>

<template>
  <span ref="el" :class="['item', 'mention-enemy', rarityClass(enemy.rarity), { open }]" tabindex="0" @mouseenter="place" @focus="place" @click.stop="toggle" @blur="open = false">
    <span class="item-name"><Icon v-if="enemy.is_boss" name="boss" /> {{ text ?? enemy.name }}</span>
    <span :class="['tip', { flip: flip && !floating, left: left && !floating }]" :style="floating ? tipStyle : undefined" role="tooltip">
      <div :class="['tip-head', rarityClass(enemy.rarity)]">{{ enemy.name }}</div>
      <div class="tip-sub">Level {{ enemy.level }} · {{ enemy.rarity_name }}{{ enemy.is_boss ? ' boss' : '' }}<template v-if="enemy.zone"> · {{ enemy.zone }}</template></div>
      <div class="tip-stats">
        <Icon name="hp" /> {{ enemy.hp.toLocaleString('en-GB') }} HP<br />
        <Icon name="atk" /> {{ enemy.atk }} Atk · <Icon name="def" /> {{ enemy.def }} Def
      </div>
      <div class="tip-desc">Worth {{ enemy.xp.toLocaleString('en-GB') }} experience</div>
    </span>
  </span>
</template>
