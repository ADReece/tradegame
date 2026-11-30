<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ApiError } from '../api/client'
import { useSession } from '../stores/session'

const session = useSession()
const router = useRouter()
const route = useRoute()
const name = ref('')
const password = ref('')
const busy = ref(false)
const error = ref(
  ({ discord_failed: 'Discord sign-in failed. Try again.', discord_taken: 'That Discord account is linked to another player.', discord_not_configured: 'Discord sign-in is not set up on this server yet.' } as Record<string, string>)[String(route.query.error ?? '')] ?? '',
)

async function submit() {
  busy.value = true
  error.value = ''
  try {
    await session.login(name.value, password.value)
    router.push(String(route.query.next ?? '/'))
  } catch (e) {
    error.value = e instanceof ApiError ? (e.field('name') ?? e.message) : 'Could not reach the server.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="card form-narrow">
    <h1>Log in</h1>
    <div v-if="error" class="flash flash-danger">{{ error }}</div>
    <form @submit.prevent="submit">
      <div class="field"><label for="name">Name or email</label><input id="name" v-model="name" type="text" required autocomplete="username" /></div>
      <div class="field"><label for="password">Password</label><input id="password" v-model="password" type="password" required autocomplete="current-password" /></div>
      <button class="btn btn-block" :disabled="busy">Log in</button>
    </form>
    <div class="or-divider"><span>or</span></div>
    <a class="btn btn-discord btn-block" href="/auth/discord/redirect">Log in with Discord</a>
    <p class="small muted" style="margin-top: 12px">No character yet? <RouterLink to="/register">Create one</RouterLink>, or log in with Discord to start straight away.</p>
  </div>
</template>
