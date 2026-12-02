<script setup lang="ts">
import { RouterLink } from 'vue-router'
import Icon from '../components/Icon.vue'
import { BOT_INVITE_URL } from '../discord'
</script>

<template>
  <div class="hero card">
    <h1>Hunt. Loot. Pillage.</h1>
    <p>tradeGame is a quick-session browser RPG. Spend your energy hunting creatures for silver, gear and experience, train with the Sensei, then take what you want from other players in the Blood Ranks. Play here or from Discord.</p>
    <div class="row"><RouterLink to="/register" class="btn btn-lg">Create a character</RouterLink> <RouterLink to="/login" class="btn btn-ghost btn-lg">Log in</RouterLink></div>
    <p class="small muted discord-invite">Run a Discord server? <a class="btn btn-discord btn-sm" :href="BOT_INVITE_URL" target="_blank" rel="noopener">Add the bot to your server</a> to get raid and world boss alerts, with buttons to strike from Discord.</p>
  </div>
  <div class="features">
    <div class="card feature"><h3><Icon name="sword" /> Hunting</h3><p class="muted small">Creatures from Rats to Void Leviathans across ten zones, scaled past level 100. Rarer creatures carry rarer loot.</p></div>
    <div class="card feature"><h3><Icon name="crate" /> Crates and trinkets</h3><p class="muted small">Crates drop in the wild. Open them for pets and trinkets with game-changing effects, published odds and a pity guarantee.</p></div>
    <div class="card feature"><h3><Icon name="skull" /> Blood Ranks</h3><p class="muted small">Attack other players within five levels. Win silver and rating, or lose both.</p></div>
    <div class="card feature"><h3><Icon name="boss" /> Raids</h3><p class="muted small">Daily raids at 12:00 and 20:00, a weekly raid on Saturday at 21:00, and a world boss that never sleeps.</p></div>
  </div>
</template>
