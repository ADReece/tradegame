<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { get } from '../api/client'
import { rarityClass, n } from '../format'
import type { Enemy } from '../api/types'

const zones = ref<{ zone: string; min_level: number; max_level: number; enemies: Enemy[] }[]>([])
onMounted(async () => (zones.value = (await get<{ zones: typeof zones.value }>('/bestiary')).zones))
</script>

<template>
  <div class="card-head"><h1>Bestiary</h1></div>
  <div v-for="z in zones" :key="z.zone" class="card table-wrap">
    <div class="card-head"><h2>{{ z.zone }}</h2><span class="pill">Levels {{ z.min_level }}–{{ z.max_level }}</span></div>
    <table class="data">
      <tr><th>Creature</th><th class="num">Level</th><th class="num">HP</th><th class="num">Atk</th><th class="num">Def</th><th class="num">XP</th></tr>
      <tr v-for="e in z.enemies" :key="e.id"><td><span :class="['item', rarityClass(e.rarity)]"><span class="item-name">{{ e.name }}</span></span> <span :class="['badge', rarityClass(e.rarity)]">{{ e.rarity_name }}</span></td>
        <td class="num">{{ e.level }}</td><td class="num">{{ n(e.hp) }}</td><td class="num">{{ e.atk }}</td><td class="num">{{ e.def }}</td><td class="num">{{ n(e.xp) }}</td></tr>
    </table>
  </div>
</template>
