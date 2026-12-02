<script setup lang="ts">
import type { Pop } from '../change'

// The flash overlay and floating "+12" / "-30" for a display using useChange().
defineProps<{ pops: Pop[]; flash: 'up' | 'down' | null; flashId: number }>()
</script>

<template>
  <span v-if="flash" :key="flashId" :class="['delta-flash', `delta-${flash}`]" aria-hidden="true"></span>
  <span class="delta-pops" aria-hidden="true">
    <span v-for="p in pops" :key="p.id" :class="['delta-pop', p.up ? 'delta-up' : 'delta-down']">{{ p.text }}</span>
  </span>
</template>
