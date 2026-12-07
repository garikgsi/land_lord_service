<script setup lang="ts">
import { IconEraser } from '@tabler/icons-vue';

withDefaults(defineProps<{ reset?: boolean; resetLabel?: string }>(), {
  resetLabel: 'Сбросить фильтры',
});
const emit = defineEmits<{ reset: [] }>();
</script>

<template>
  <div class="data-table-filters w-100">
    <div class="row g-2 align-items-end">
      <slot>
      </slot>
      <div
        v-if="reset || $slots.actions"
        class="col-12 col-lg-3 ms-auto"
      >
        <div class="data-table-filter-actions gap-2">
          <button
            v-if="reset"
            type="button"
            class="btn btn-outline-secondary data-table-filter-reset-button"
            :class="{ 'btn-icon': $slots.actions }"
            :title="resetLabel"
            :aria-label="resetLabel"
            @click="emit('reset')"
          >
            <IconEraser
              :size="20"
              aria-hidden="true"
            />
            <span
              v-if="!$slots.actions"
              class="d-lg-none"
            >
              {{ resetLabel }}
            </span>
          </button>
          <slot name="actions">
          </slot>
        </div>
      </div>
    </div>
  </div>
</template>
