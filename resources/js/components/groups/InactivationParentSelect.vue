<script setup>
import { computed } from 'vue';
import SearchSelect from '@/components/forms/SearchSelect.vue';

const props = defineProps({ id: { default: null }, name: { default: null }, type: { default: 'cdwg' }, options: { type: Array, default: () => [] }, readonly: Boolean, disabled: Boolean });
const emit = defineEmits(['select']);
const label = computed(() => `Parent ${props.type === 'sccdwg' ? 'SC-CDWG' : 'CDWG'} (if applicable)`);
const choices = computed(() => props.options.filter(p => p.type === props.type));
const selected = computed(() => choices.value.find(p => p.id === Number(props.id)) || (props.name ? { id: props.id, name: props.name } : null));
const search = text => choices.value.filter(p => p.name.toLowerCase().includes((text || '').toLowerCase()));
</script>

<template>
  <div class="space-y-1">
    <p class="font-medium">{{ label }}</p>
    <p v-if="readonly">{{ name || 'Not assigned' }}</p>
    <template v-else>
      <SearchSelect :model-value="selected" :options="choices" :search-function="search" :disabled="disabled" :placeholder="`Select ${label}`" show-options-on-focus @update:model-value="emit('select', $event)" />
    </template>
  </div>
</template>
