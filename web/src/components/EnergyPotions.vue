<script setup lang="ts">
// When you're too tired for something (a hunt, an attack), the energy potions
// you carry, strongest first, one click to drink. Hidden once you have the
// energy. Like the health potion row on the hunt screen.
import { computed, ref, watch } from 'vue'
import Icon from './Icon.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import type { ActionResult, InventoryRow } from '../api/types'

const props = withDefaults(defineProps<{ need: number; label?: string; busy?: boolean }>(), { label: 'Too tired.', busy: false })
const emit = defineEmits<{ drank: [] }>()
const session = useSession()
const flash = useFlash()
const { busy: drinking, run } = useAction()
const potions = ref<InventoryRow[]>([])
const loaded = ref(false)
const tired = computed(() => !!session.character && session.character.hp > 0 && session.character.energy < props.need)

async function load() {
  try {
    potions.value = (await get<{ items: InventoryRow[] }>('/inventory')).items.filter((r) => r.item.key?.startsWith('potion_energy'))
  } catch { /* the shortcut is a nicety */ }
  loaded.value = true
}
async function drink(row: InventoryRow) {
  const r = await run(() => post<ActionResult>(`/inventory/${row.item.id}/use`))
  if (r) {
    flash.show('success', `You drink ${/^[aeiou]/i.test(row.item.name) ? 'an' : 'a'} ${row.item.name}.`)
    load()
    emit('drank')
  }
}
// Only look in your bags once you need to; again each time you run low.
watch(tired, (t) => t && load(), { immediate: true })
</script>

<template>
  <div v-if="tired && loaded" class="row potion-row small">
    <span class="v-warn">{{ label }}</span>
    <button v-for="p in potions" :key="p.item.id" class="btn btn-ghost btn-sm potion-btn potion-energy" :disabled="busy || drinking" :title="`Drink ${p.item.name}`" @click="drink(p)">
      <Icon name="potion" /> {{ p.item.name }} <small class="muted">×{{ p.quantity }}</small>
    </button>
    <span v-if="!potions.length" class="muted">No energy potions. <RouterLink to="/shop">Buy some</RouterLink>.</span>
  </div>
</template>
