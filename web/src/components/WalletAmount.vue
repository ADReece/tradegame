<script setup lang="ts">
import Icon from './Icon.vue'
import ChangePops from './ChangePops.vue'
import { useChange } from '../change'
import { n } from '../format'

// A currency in the top bar (silver, gold, dust) that flashes when it changes.
const props = defineProps<{ value: number; icon: string; title: string }>()
const { pops, flash, flashId } = useChange(() => props.value, (a, b) => b - a)
</script>

<template>
  <span class="wallet-amount" :title="title"><Icon :name="icon" /> {{ n(value) }}<ChangePops :pops="pops" :flash="flash" :flash-id="flashId" /></span>
</template>
