<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
  parts: readonly { label: string; color: string; value: string; share: number }[];
}>();
const visibleParts = computed(() => props.parts.filter(({ share }) => share > 0));
</script>

<template>
  <div>
    <div class="progress progress-separated mb-2">
      <div
        v-for="part in visibleParts"
        :key="part.label"
        class="progress-bar"
        :class="'bg-' + part.color"
        :style="{ width: part.share + '%' }"
        role="progressbar"
        :aria-label="part.label + ' ' + part.value"
        :aria-valuenow="Math.round(part.share)"
        aria-valuemin="0"
        aria-valuemax="100"
      >
      </div>
    </div>
    <div
      v-for="part in parts"
      :key="part.label"
      class="dashboard-progress-row"
    >
      <span class="dashboard-progress-label">
        <span
          class="legend-dot"
          :class="'bg-' + part.color"
          aria-hidden="true"
        >
        </span>
        {{ part.label }}
      </span>
      <strong>
        {{ part.value }}
      </strong>
    </div>
  </div>
</template>

<style scoped>
.dashboard-progress-row {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: .25rem .5rem;
  margin-top: .375rem;
  font-size: .75rem;
  overflow-wrap: anywhere;
}

.dashboard-progress-label {
  display: inline-flex;
  align-items: baseline;
  gap: .375rem;
}
</style>
