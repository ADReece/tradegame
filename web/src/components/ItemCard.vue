<script setup lang="ts">
import Icon from './Icon.vue'
import ItemArt from './ItemArt.vue'
import ItemTag from './ItemTag.vue'
import { rarityClass } from '../format'
import type { Item } from '../api/types'

defineProps<{ item: Item; quantity?: number }>()
</script>

<template>
  <div :class="['card', 'item-card', rarityClass(item.rarity)]">
    <div class="item-card-top">
      <ItemArt :item="item" />
      <div class="item-card-title">
        <ItemTag :item="item" /><span v-if="quantity && quantity > 1" class="qty"> ×{{ quantity }}</span>
        <div class="muted small">{{ item.rarity ? item.rarity_name + ' ' : '' }}{{ item.slot_name }}<template v-if="item.use_action === 'Wear'"> · req {{ item.level_req }}</template></div>
      </div>
    </div>
    <div v-if="item.atk || item.def || item.hp || (item.use_action !== 'Open' && item.effect_lines.length)" class="item-card-stats">
      <span v-if="item.atk"><Icon name="atk" />+{{ item.atk }}</span>
      <span v-if="item.def"><Icon name="def" />+{{ item.def }}</span>
      <span v-if="item.hp"><Icon name="hp" />+{{ item.hp }}</span>
      <div v-if="item.effect_lines.length" class="fx"><div v-for="l in item.effect_lines" :key="l">{{ l }}</div></div>
    </div>
    <div v-if="item.suffix" :class="['item-card-sfx', 'small', rarityClass(item.suffix.rarity)]" :title="`${item.suffix.rarity_name} suffix (included above)`">
      <span class="sfx">{{ item.suffix.name }}</span> <span class="muted">· {{ item.suffix.lines.join(', ') }}</span>
    </div>
    <div v-if="$slots.default" class="item-card-actions"><slot /></div>
  </div>
</template>
