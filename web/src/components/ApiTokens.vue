<script setup lang="ts">
// Personal API tokens for scripts and other clients (Settings page).
import { onMounted, ref } from 'vue'
import { del, get, post } from '../api/client'
import { useFlash } from '../stores/flash'
import { askConfirm } from '../confirm'
import { timeAgo } from '../format'

interface Token { id: number; name: string; created_at: string | null; last_used_at: string | null }

const flash = useFlash()
const tokens = ref<Token[]>([])
const name = ref('')
const busy = ref(false)
const fresh = ref<string | null>(null)
const copied = ref(false)

async function load() {
  tokens.value = (await get<{ tokens: Token[] }>('/tokens')).tokens
}
async function create() {
  if (!name.value.trim() || busy.value) return
  busy.value = true
  try {
    const r = await post<{ token: string; tokens: Token[] }>('/tokens', { name: name.value.trim() })
    fresh.value = r.token
    copied.value = false
    tokens.value = r.tokens
    name.value = ''
  } catch (e) {
    flash.error(e)
  } finally {
    busy.value = false
  }
}
async function revoke(t: Token) {
  if (!(await askConfirm({ title: `Revoke “${t.name}”?`, body: 'Anything using it is signed out straight away.', action: 'Revoke', danger: true }))) return
  try {
    tokens.value = (await del<{ tokens: Token[] }>(`/tokens/${t.id}`)).tokens
    flash.show('success', `Revoked “${t.name}”.`)
  } catch (e) {
    flash.error(e)
  }
}
async function copy() {
  if (!fresh.value) return
  await navigator.clipboard.writeText(fresh.value).catch(() => {})
  copied.value = true
}
onMounted(() => load().catch(() => {}))
</script>

<template>
  <div class="card">
    <h2>API tokens</h2>
    <p class="muted small">For scripts and other apps that play as you through the API. A token works like your login, so keep it private. Revoke it here if it leaks or you stop using it. Browse the public <a href="/docs/api" target="_blank" rel="noopener">API documentation</a> (<a href="/docs/api.json" target="_blank" rel="noopener">OpenAPI JSON</a>).</p>

    <div v-if="fresh" class="token-fresh">
      <p class="small"><b>Copy your new token now.</b> It won't be shown again.</p>
      <div class="row">
        <code class="token-value">{{ fresh }}</code>
        <button class="btn btn-sm" type="button" @click="copy">{{ copied ? 'Copied' : 'Copy' }}</button>
        <button class="btn btn-ghost btn-sm" type="button" @click="fresh = null">Done</button>
      </div>
    </div>

    <table v-if="tokens.length" class="data">
      <tr v-for="t in tokens" :key="t.id">
        <td><b>{{ t.name }}</b></td>
        <td class="muted small">made {{ timeAgo(t.created_at) }}</td>
        <td class="muted small">{{ t.last_used_at ? 'used ' + timeAgo(t.last_used_at) : 'never used' }}</td>
        <td class="num"><button class="btn btn-ghost btn-sm" type="button" @click="revoke(t)">Revoke</button></td>
      </tr>
    </table>
    <p v-else class="muted small">No tokens yet.</p>

    <form class="row" style="margin-top: 10px" @submit.prevent="create">
      <input v-model="name" class="input" maxlength="40" placeholder="What it's for, e.g. level bot" aria-label="Token name" />
      <button class="btn" :disabled="busy || !name.trim()">Create token</button>
    </form>
  </div>
</template>
