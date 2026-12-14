<script setup lang="ts">
import EntityPreviewBadge from './EntityPreviewBadge.vue';
import type { DetailsGridProps } from '../../types/components/ui/DetailsGrid';

defineProps<DetailsGridProps>();
</script>

<template>
  <dl class="datagrid mb-0">
    <div
      v-for="field in fields"
      :key="field.label"
      class="datagrid-item"
    >
      <dt class="datagrid-title">
        {{ field.label }}
      </dt>
      <dd class="datagrid-content text-break mb-0">
        <EntityPreviewBadge
          v-if="field.to"
          :to="field.to"
          :entity-color="field.entityColor"
          wrap
        >
          {{ field.value }}
        </EntityPreviewBadge>
        <template v-else>
          {{ field.value }}
        </template>
      </dd>
    </div>
  </dl>
</template>
