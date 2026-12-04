<script setup lang="ts">
import LootReveal from './LootReveal.vue'
import { hideLoot, lootShow } from '../loot'
</script>

<template>
  <div v-if="lootShow" :key="lootShow.key" class="loot-overlay" title="Click to dismiss" @click="hideLoot">
    <LootReveal :log="lootShow.log" :items="lootShow.items" :from="lootShow.from" />
  </div>
</template>
