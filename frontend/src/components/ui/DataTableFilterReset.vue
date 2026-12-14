<script setup lang="ts">
import { IconEraser } from '@tabler/icons-vue';

withDefaults(defineProps<{ label?: string }>(), {
  label: 'Сбросить фильтры',
});
</script>

<template>
  <button
    type="button"
    class="btn btn-icon btn-outline-secondary data-table-filter-reset-button"
    :title="label"
    :aria-label="label"
  >
    <IconEraser
      :size="20"
      aria-hidden="true"
    />
  </button>
</template>
