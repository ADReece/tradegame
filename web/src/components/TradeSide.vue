<script setup lang="ts">
// One side of a trade offer: items with quantities, plus silver.
import Icon from './Icon.vue'
import ItemArt from './ItemArt.vue'
import ItemTag from './ItemTag.vue'
import { copyKey, n, rarityClass } from '../format'
import type { TradeLine } from '../api/types'

defineProps<{ items: TradeLine[]; silver: number }>()
</script>

<template>
  <div class="trade-side">
    <div v-for="l in items" :key="copyKey(l.item)" :class="['trade-chip', rarityClass(l.item.rarity)]"><ItemArt :item="l.item" size="xs" /><ItemTag :item="l.item" /><span v-if="l.quantity > 1" class="qty">×{{ l.quantity }}</span></div>
    <div v-if="silver" class="trade-chip silver"><span class="art xs"><Icon name="silver" class="glyph" /></span>{{ n(silver) }} silver</div>
    <div v-if="!items.length && !silver" class="muted">Nothing</div>
  </div>
</template>
