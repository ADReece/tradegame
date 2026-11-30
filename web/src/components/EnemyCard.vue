<script setup lang="ts">
import Icon from './Icon.vue'
import Sigil from './Sigil.vue'
import { n, rarityClass } from '../format'
import type { Enemy } from '../api/types'

defineProps<{ enemy: Enemy }>()
</script>

<template>
  <div :class="['enemy-card', rarityClass(enemy.rarity)]">
    <Sigil :name="enemy.name" :rarity="enemy.rarity" size="lg" />
    <div class="enemy-body">
      <div class="enemy-name">{{ enemy.name }}</div>
      <div class="enemy-meta"><span :class="['badge', rarityClass(enemy.rarity)]">{{ enemy.rarity_name }}</span> Level {{ enemy.level }}<template v-if="enemy.zone"> · {{ enemy.zone }}</template></div>
      <div class="enemy-stats"><Icon name="hp" /> {{ n(enemy.hp) }} <span class="sep">·</span> <Icon name="atk" /> {{ enemy.atk }} <span class="sep">·</span> <Icon name="def" /> {{ enemy.def }}</div>
      <slot />
    </div>
  </div>
</template>
