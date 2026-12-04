<script setup lang="ts">
// Sections of the admin area.
import { RouterLink, useRoute } from 'vue-router'

const route = useRoute()
const links = [
  ['/admin', 'Tools'],
  ['/admin/bosses', 'Bosses'],
  ['/admin/crates', 'Crate odds'],
  ['/admin/economy', 'Economy'],
  ['/admin/levelling', 'Levelling'],
  ['/admin/bots', 'Bots'],
  ['/admin/balance', 'Balance'],
  ['/admin/simulator', 'Simulator'],
] as const
</script>

<template>
  <div class="card-head"><h1>Admin</h1></div>
  <nav class="tabs" aria-label="Admin sections">
    <RouterLink v-for="[to, label] in links" :key="to" :to="to" :class="{ active: route.path === to }">{{ label }}</RouterLink>
  </nav>
</template>
