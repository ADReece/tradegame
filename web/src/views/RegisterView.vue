<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ApiError } from '../api/client'
import { useSession } from '../stores/session'

const session = useSession()
const router = useRouter()
const form = reactive({ name: '', email: '', password: '' })
const errors = ref<Record<string, string[]>>({})
const busy = ref(false)

async function submit() {
  busy.value = true
  errors.value = {}
  try {
    await session.register(form.name, form.email, form.password)
    router.push('/')
  } catch (e) {
    errors.value = e instanceof ApiError ? { ...e.errors, ...(Object.keys(e.errors).length ? {} : { name: [e.message] }) } : { name: ['Could not reach the server.'] }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="card form-narrow">
    <h1>Create a character</h1>
    <form @submit.prevent="submit">
      <div class="field">
        <label for="name">Name (3–16 letters, numbers or _)</label>
        <input id="name" v-model="form.name" type="text" required minlength="3" maxlength="16" pattern="[A-Za-z0-9_]{3,16}" autocomplete="username" />
        <div v-if="errors.name" class="field-error">{{ errors.name[0] }}</div>
      </div>
      <div class="field">
        <label for="email">Email</label><input id="email" v-model="form.email" type="email" required autocomplete="email" />
        <div v-if="errors.email" class="field-error">{{ errors.email[0] }}</div>
      </div>
      <div class="field">
        <label for="password">Password (8+ characters)</label><input id="password" v-model="form.password" type="password" required minlength="8" autocomplete="new-password" />
        <div v-if="errors.password" class="field-error">{{ errors.password[0] }}</div>
      </div>
      <button class="btn btn-block" :disabled="busy">Create character</button>
    </form>
    <div class="or-divider"><span>or</span></div>
    <a class="btn btn-discord btn-block" href="/auth/discord/redirect">Start with Discord</a>
  </div>
</template>
