<script setup lang="ts">
// Quick-select by rarity and the one button that acts on everything picked.
import { computed } from 'vue'
import Icon from './Icon.vue'
import { n, rarityClass } from '../format'
import { BATCH_MAX } from '../batch'
import type { InventoryRow } from '../api/types'

const props = defineProps<{ rows: InventoryRow[]; count: number; total: number; icon: string; unit: string; verb: string; busy: boolean; tooMany?: boolean }>()
defineEmits<{ pick: [rarity: number | null]; clear: []; go: [] }>()
// Quick-select only picks gear: potions and crates are picked one by one.
const gear = computed(() => props.rows.filter((r) => r.item.use_action === 'Wear'))
const rarities = computed(() => [...new Map(gear.value.map((r) => [r.item.rarity, r.item.rarity_name])).entries()].sort((a, b) => a[0] - b[0]))
</script>

<template>
  <div class="card batch-bar">
    <div v-if="gear.length" class="batch-pick">
      <span class="muted small">Select gear:</span>
      <button v-for="[r, name] in rarities" :key="r" :class="['btn', 'btn-ghost', 'btn-sm', rarityClass(r)]" @click="$emit('pick', r)">{{ name }}</button>
      <button class="btn btn-ghost btn-sm" @click="$emit('pick', null)">All gear</button>
      <button v-if="count" class="btn btn-ghost btn-sm" @click="$emit('clear')">Clear</button>
    </div>
    <span v-else class="muted small">Tick items to {{ verb.toLowerCase() }} them together.</span>
    <span v-if="tooMany" class="small daily-warn">Pick at most {{ BATCH_MAX }} different items at once.</span>
    <button class="btn" :disabled="busy || !count || tooMany" @click="$emit('go')">{{ verb }} {{ count || '' }} {{ count === 1 ? 'item' : 'items' }} · <Icon :name="icon" /> {{ n(total) }} {{ unit }}</button>
  </div>
</template>
