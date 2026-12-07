<script setup lang="ts">
import type { DashboardCardHeadingProps } from '../types/components/DashboardCardHeading';

withDefaults(defineProps<DashboardCardHeadingProps>(), { iconColor: 'secondary' });
</script>

<template>
  <h3 class="dashboard-card-heading d-flex align-items-center gap-1">
    <component
      :is="icon"
      class="flex-shrink-0"
      :class="'text-' + iconColor"
      :size="17"
      aria-hidden="true"
    />
    {{ title }}
  </h3>
</template>

<style scoped>
.dashboard-card-heading {
  margin-bottom: .25rem;
  font-size: var(--dashboard-card-heading-font-size, calc(.875rem + 1pt));
  line-height: 1.25;
  font-weight: 600;
}
</style>
