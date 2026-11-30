<script setup lang="ts">
// A player's name you can click for Profile / Whisper / Trade / Attack.
import { usePlayers } from '../stores/players'

defineProps<{ name: string | null | undefined; isBot?: boolean }>()
const players = usePlayers()
</script>

<template>
  <button v-if="name" type="button" class="player-name" :aria-haspopup="'menu'" @click.stop="players.openMenu(name, $event, isBot)"><slot>{{ name }}</slot></button>
  <span v-else class="muted">someone</span>
</template>
