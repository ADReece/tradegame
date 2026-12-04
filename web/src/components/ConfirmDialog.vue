<script setup lang="ts">
import { nextTick, onUnmounted, ref, watch } from 'vue'
import { answerConfirm, confirmAsk } from '../confirm'

const ok = ref<HTMLButtonElement | null>(null)
watch(confirmAsk, async (ask) => { if (ask) { await nextTick(); ok.value?.focus() } })
function onKey(e: KeyboardEvent) { if (confirmAsk.value && e.key === 'Escape') answerConfirm(false) }
window.addEventListener('keydown', onKey)
onUnmounted(() => { window.removeEventListener('keydown', onKey); answerConfirm(false) })
</script>

<template>
  <div v-if="confirmAsk" class="modal-scrim" @click.self="answerConfirm(false)">
    <div class="card modal confirm-dialog" role="alertdialog" aria-modal="true" :aria-label="confirmAsk.title">
      <div class="card-head"><h2>{{ confirmAsk.title }}</h2><button class="chat-close" aria-label="Cancel" @click="answerConfirm(false)">×</button></div>
      <p>{{ confirmAsk.body }}</p>
      <p v-if="confirmAsk.warning" class="confirm-warning">{{ confirmAsk.warning }}</p>
      <div class="confirm-actions">
        <button class="btn btn-ghost" @click="answerConfirm(false)">Cancel</button>
        <button ref="ok" :class="['btn', { 'btn-danger': confirmAsk.danger }]" @click="answerConfirm(true)">{{ confirmAsk.action }}</button>
      </div>
    </div>
  </div>
</template>
