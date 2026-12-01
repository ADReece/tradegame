<script setup lang="ts">
import { useRoute, useRouter } from 'vue-router'
import { useSession } from '../stores/session'
import { useFlash } from '../stores/flash'
import ApiTokens from '../components/ApiTokens.vue'

const session = useSession()
const router = useRouter()
const route = useRoute()
if (route.query.linked) useFlash().show('success', 'Discord linked. You can now play from Discord.')

async function logout() {
  await session.logout()
  router.push('/login')
}
</script>

<template>
  <div class="card-head"><h1>Settings</h1></div>
  <div v-if="session.user" class="grid-2">
    <div class="card">
      <h2>Account</h2>
      <p>Name: <b>{{ session.user.name }}</b></p>
      <p v-if="session.user.email">Email: {{ session.user.email }}</p>
      <button class="btn btn-ghost" @click="logout">Log out</button>
    </div>
    <div class="card">
      <h2>Discord</h2>
      <template v-if="session.user.discord">
        <p>Linked to <b>{{ session.user.discord.username }}</b>. Use the tradeGame bot's slash commands in Discord to hunt, fight and trade as {{ session.user.name }}.</p>
      </template>
      <template v-else>
        <p class="muted">Link Discord to log in with it and to play with this character from our Discord server.</p>
        <a class="btn btn-discord" href="/auth/discord/redirect?intent=link">Link Discord</a>
      </template>
    </div>
    <ApiTokens />
  </div>
</template>
