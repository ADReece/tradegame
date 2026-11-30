<script setup lang="ts">
import { computed } from 'vue'
import { rarityClass } from '../format'

const props = withDefaults(defineProps<{ name: string; rarity?: number; size?: string }>(), { rarity: 1, size: '' })

// Deterministic gradient from the name (same idea as the PHP version's crc32).
const hues = computed(() => {
  let h = 0
  for (const ch of props.name.toLowerCase()) h = (Math.imul(h, 31) + ch.charCodeAt(0)) >>> 0
  return { '--h1': h % 360, '--h2': (h >>> 8) % 360 }
})
</script>

<template>
  <span :class="['sigil', rarityClass(rarity), size]" :style="hues">{{ name.trim().charAt(0).toUpperCase() }}</span>
</template>
