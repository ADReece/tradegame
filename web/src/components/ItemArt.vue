<script setup lang="ts">
import Icon from './Icon.vue'
import { glyph, rarityClass } from '../format'
import type { Item } from '../api/types'

withDefaults(defineProps<{ item: Pick<Item, 'slot' | 'rarity'>; size?: string }>(), { size: '' })
</script>

<template>
  <span :class="['art', rarityClass(item.rarity), size]"><Icon :name="glyph(item)" class="glyph" /></span>
</template>
