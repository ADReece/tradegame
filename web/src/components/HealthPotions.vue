<script setup lang="ts">
// When you're knocked out and can't act (a raid or world boss strike), the
// health potions you carry, strongest first, one click to drink. Hidden once
// you're back on your feet. Like EnergyPotions, for health.
import { computed, ref, watch } from 'vue'
import Icon from './Icon.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import type { ActionResult, InventoryRow } from '../api/types'

const props = withDefaults(defineProps<{ label?: string; busy?: boolean }>(), { label: "You're unconscious.", busy: false })
const emit = defineEmits<{ drank: [] }>()
const session = useSession()
const flash = useFlash()
const { busy: drinking, run } = useAction()
const potions = ref<InventoryRow[]>([])
const loaded = ref(false)
const down = computed(() => !!session.character && session.character.hp <= 0)

async function load() {
  try {
    potions.value = (await get<{ items: InventoryRow[] }>('/inventory')).items.filter((r) => r.item.key?.startsWith('potion_hp'))
  } catch { /* the shortcut is a nicety */ }
  loaded.value = true
}
async function drink(row: InventoryRow) {
  const r = await run(() => post<ActionResult>(`/inventory/${row.item.id}/use`))
  if (r) {
    flash.show('success', `You drink a ${row.item.name}.`)
    load()
    emit('drank')
  }
}
watch(down, (d) => d && load(), { immediate: true })
</script>

<template>
  <div v-if="down && loaded" class="row potion-row small">
    <span class="v-warn">{{ props.label }}</span>
    <button v-for="p in potions" :key="p.item.id" class="btn btn-ghost btn-sm potion-btn" :disabled="busy || drinking" :title="`Drink ${p.item.name}`" @click="drink(p)">
      <Icon name="potion" /> {{ p.item.name }} <small class="muted">×{{ p.quantity }}</small>
    </button>
    <span v-if="!potions.length" class="muted">No health potions. <RouterLink to="/merchant">Buy some</RouterLink>.</span>
  </div>
</template>
