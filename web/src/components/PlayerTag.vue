<script setup lang="ts">
// A player's name: hover for their level, click for Profile / Whisper / Trade / Attack.
import { usePlayers } from '../stores/players'
import { useTip } from '../tip'

const props = defineProps<{ player: { name: string; level: number | null; is_bot: boolean }; floating?: boolean }>()
const players = usePlayers()
const { el, flip, left, tipStyle, place } = useTip(() => props.floating)
</script>

<template>
  <span ref="el" class="item mention-player" @mouseenter="place">
    <button type="button" class="player-name" aria-haspopup="menu" @focus="place" @click.stop="players.openMenu(player.name, $event, player.is_bot)">{{ player.name }}</button>
    <span :class="['tip', { flip: flip && !floating, left: left && !floating }]" :style="floating ? tipStyle : undefined" role="tooltip">
      <div class="tip-head">{{ player.name }}<template v-if="player.is_bot"> 🤖</template></div>
      <div class="tip-sub">{{ player.level ? `Level ${player.level}` : 'Player' }}{{ player.is_bot ? ' · bot' : '' }}</div>
      <div class="tip-desc">Click for their profile, to whisper, trade or attack.</div>
    </span>
  </span>
</template>
