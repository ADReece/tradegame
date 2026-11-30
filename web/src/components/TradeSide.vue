<script setup lang="ts">
// One side of a trade offer: items with quantities, plus silver.
import Icon from './Icon.vue'
import ItemTag from './ItemTag.vue'
import { n } from '../format'
import type { TradeLine } from '../api/types'

defineProps<{ items: TradeLine[]; silver: number }>()
</script>

<template>
  <div class="trade-side">
    <div v-for="l in items" :key="l.item.id"><ItemTag :item="l.item" /><span v-if="l.quantity > 1" class="qty"> ×{{ l.quantity }}</span></div>
    <div v-if="silver"><Icon name="silver" /> {{ n(silver) }} silver</div>
    <div v-if="!items.length && !silver" class="muted">Nothing</div>
  </div>
</template>
