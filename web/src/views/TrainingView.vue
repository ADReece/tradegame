<script setup lang="ts">
import { onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useSession } from '../stores/session'
import { n } from '../format'
import type { ActionResult } from '../api/types'

interface Option { stat: string; label: string; step: number; current: number; cap: number; maxed: boolean; cost: number }
const session = useSession()
const { busy, run } = useAction()
const options = ref<Option[]>([])
const icons: Record<string, string> = { atk: 'atk', def: 'def', max_hp: 'hp', max_energy: 'energy' }

onMounted(async () => (options.value = (await get<{ options: Option[] }>('/training')).options))
async function train(stat: string) {
  const r = await run(() => post<ActionResult & { options: Option[] }>('/training', { stat }))
  if (r) options.value = r.options
}
</script>

<template>
  <div class="card-head"><h1>Training</h1><span class="pill"><Icon name="silver" /> {{ n(session.character?.silver) }}</span></div>
  <p class="muted">The Sensei trains your base stats for silver. Each stat is capped by your level.</p>
  <div class="grid">
    <div v-for="o in options" :key="o.stat" class="card train-card">
      <h3><Icon :name="icons[o.stat]" /> {{ o.label }}</h3>
      <div class="v" style="font-size: 1.6rem; font-weight: 800">{{ n(o.current) }} <small class="muted" style="font-size: .55em">cap {{ n(o.cap) }}</small></div>
      <button class="btn btn-block" :disabled="busy || o.maxed || (session.character?.silver ?? 0) < o.cost" @click="train(o.stat)">
        <template v-if="o.maxed">Level up to train further</template>
        <template v-else>+{{ o.step }} for <Icon name="silver" /> {{ n(o.cost) }}</template>
      </button>
    </div>
  </div>
</template>
