<script setup lang="ts">
import { IconChevronDown } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import { useUserPreferencesStore } from '../store/userPreferences';
import type { DashboardWidgetProps } from '../types/components/DashboardWidget';

const props = defineProps<DashboardWidgetProps>();
const preferences = useUserPreferencesStore();
const key = computed(() => `dashboard.${props.name}` as const);
const buttonId = computed(() => `dashboard-${props.name}-toggle`);
const panelId = computed(() => `dashboard-${props.name}-panel`);
const expanded = computed(() => preferences.ready && preferences.values[key.value] !== false);
const visited = ref(false);

watch(expanded, (open) => {
  if (open) visited.value = true;
}, { immediate: true });

function toggle() {
  preferences.set(key.value, !expanded.value);
}
</script>

<template>
  <section class="card accordion dashboard-widget">
    <div class="accordion-item border-0">
      <h2 class="accordion-header">
        <button
          :id="buttonId"
          type="button"
          class="accordion-button"
          :class="{ collapsed: !expanded }"
          :disabled="!preferences.ready"
          :aria-expanded="expanded"
          :aria-controls="panelId"
          @click="toggle"
        >
          <span class="d-flex flex-column gap-1">
            <span class="h2 text-blue mb-0">
              {{ title }}
            </span>
            <span
              v-if="description"
              class="text-secondary small"
            >
              {{ description }}
            </span>
          </span>
          <IconChevronDown
            class="accordion-button-toggle flex-shrink-0"
            aria-hidden="true"
          />
        </button>
      </h2>
      <div
        v-show="expanded"
        :id="panelId"
        class="accordion-collapse dashboard-widget-panel"
        role="region"
        :aria-labelledby="buttonId"
      >
        <slot v-if="preferences.ready && visited" />
      </div>
      <slot
        v-if="preferences.ready && !expanded"
        name="summary"
      />
    </div>
  </section>
</template>
