<script setup lang="ts">
import { computed } from 'vue'
import Icon from './Icon.vue'
import ItemTag from './ItemTag.vue'
import { glyph, rarityClass } from '../format'
import type { Item, LogEvent } from '../api/types'

/**
 * A celebration when something drops: the items burst in one by one, glowing
 * in their rarity's colour, the best one setting the tone. Give it the items
 * directly, or the log and the items it mentions.
 */
// counts: how many of each item id dropped, when given items directly.
const props = defineProps<{ items?: Item[]; counts?: Record<string, number>; log?: LogEvent[]; from?: string }>()

const LOOT = new Set(['loot', 'crate', 'jackpot'])
const drops = computed<{ item: Item; qty: number }[]>(() => {
  if (!props.log) return (props.items ?? []).map((item) => ({ item, qty: props.counts?.[item.id] ?? 1 })).sort((a, b) => b.item.rarity - a.item.rarity)
  const byId = new Map((props.items ?? []).map((i) => [i.id, i]))
  const seen = new Map<number, { item: Item; qty: number }>()
  for (const e of props.log) {
    const item = LOOT.has(e.type) && typeof e.data.item_id === 'number' ? byId.get(e.data.item_id) : undefined
    if (!item) continue
    const qty = typeof e.data.quantity === 'number' ? e.data.quantity : 1
    const had = seen.get(item.id)
    if (had) had.qty += qty
    else seen.set(item.id, { item, qty })
  }
  return [...seen.values()].sort((a, b) => b.item.rarity - a.item.rarity)
})
const best = computed(() => Math.max(0, ...drops.value.map((d) => d.item.rarity)))
</script>

<template>
  <div v-if="drops.length" :class="['loot-reveal', rarityClass(best), { 'loot-epic': best >= 4 }]" role="status">
    <div class="loot-burst" aria-hidden="true"><i v-for="k in 10" :key="k" :style="{ '--k': k }" /></div>
    <div class="loot-title"><Icon name="crate" /> {{ drops.length === 1 ? 'Loot!' : `${drops.length} drops!` }}<span v-if="from" class="muted small"> from {{ /^The | the /.test(from) ? from : `the ${from}` }}</span></div>
    <div class="loot-items">
      <div v-for="(d, i) in drops" :key="d.item.id" :class="['loot-drop', rarityClass(d.item.rarity)]" :style="{ animationDelay: 250 + i * 180 + 'ms' }">
        <span class="loot-glyph"><Icon :name="glyph(d.item)" /></span>
        <span class="loot-name"><ItemTag :item="d.item" floating /><small v-if="d.qty > 1" class="muted"> ×{{ d.qty }}</small></span>
        <small class="muted">{{ d.item.rarity ? d.item.rarity_name + ' · ' : '' }}{{ d.item.slot_name }}</small>
      </div>
    </div>
  </div>
</template>
