<script setup lang="ts">
// A game message with the items, creatures and players it names shown as
// hoverable links. Falls back to the older single item / player fields.
import { computed } from 'vue'
import EnemyTag from './EnemyTag.vue'
import ItemTag from './ItemTag.vue'
import PlayerTag from './PlayerTag.vue'
import { splitLinks } from '../mentions'
import type { ChatLink, ChatMessage } from '../api/types'

const props = defineProps<{ message: ChatMessage; floating?: boolean }>()

const links = computed<ChatLink[]>(() => {
  const m = props.message
  if (m.links?.length) return m.links
  const old: ChatLink[] = []
  if (m.item) old.push({ type: 'item', text: m.item.name, item: m.item })
  if (m.about) old.push({ type: 'player', text: m.about, player: { name: m.about, level: null, is_bot: false } })
  return old
})
const parts = computed(() => splitLinks(props.message.text, links.value))
</script>

<template>
  <span class="chat-text"><template v-for="(p, i) in parts" :key="i"><ItemTag v-if="p.link?.type === 'item'" :item="p.link.item" :floating="floating" /><EnemyTag v-else-if="p.link?.type === 'enemy'" :enemy="p.link.enemy" :text="p.text" :floating="floating" /><PlayerTag v-else-if="p.link?.type === 'player'" :player="p.link.player" :floating="floating" /><template v-else>{{ p.text }}</template></template></span>
</template>
