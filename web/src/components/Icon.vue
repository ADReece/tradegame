<script setup lang="ts">
defineProps<{ name: string }>()
</script>

<template>
  <svg :class="['ico', `ico-${name}`]" aria-hidden="true"><use :href="`#i-${name}`" /></svg>
</template>
