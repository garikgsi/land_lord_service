<script setup lang="ts">
import DataTableFilterReset from './DataTableFilterReset.vue';

defineProps<{ reset?: boolean }>();
const emit = defineEmits<{ reset: [] }>();
</script>

<template>
  <div class="data-table-filters w-100">
    <div class="row row-cols-1 row-cols-md-2 row-cols-xl-4 g-2 align-items-end">
      <slot>
      </slot>
      <div
        v-if="reset || $slots.actions"
        class="ms-auto"
      >
        <div class="data-table-filter-actions gap-2">
          <DataTableFilterReset
            v-if="reset"
            @click="emit('reset')"
          />
          <slot name="actions">
          </slot>
        </div>
      </div>
    </div>
  </div>
</template>
