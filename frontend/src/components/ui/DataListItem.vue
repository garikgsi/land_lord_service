<script setup lang="ts">
import { RouterLink } from 'vue-router';
import type { RouteLocationRaw } from 'vue-router';

defineProps<{
  title: string;
  titleClass?: string;
  to?: RouteLocationRaw;
  action?: () => void;
  actionLabel?: string;
  deleted?: boolean;
}>();

function openOnSpace(event: KeyboardEvent) {
  if (!(event.currentTarget instanceof HTMLAnchorElement)) return;

  event.preventDefault();
  event.currentTarget.click();
}
</script>

<template>
  <li
    class="list-group-item align-items-start"
    :class="{ 'list-group-item-action': to || action, 'data-table-deleted': deleted }"
  >
    <div class="list-group-item-content">
      <div class="d-flex align-items-baseline justify-content-between gap-2">
        <div
          class="list-group-item-title fw-semibold text-wrap text-break"
          :class="titleClass"
        >
          <slot name="title">
            <RouterLink
              v-if="to"
              :to="to"
              class="stretched-link text-reset text-decoration-none"
              @keydown.space.self="openOnSpace"
            >
              {{ title }}
            </RouterLink>
            <button
              v-else-if="action"
              type="button"
              class="stretched-link bg-transparent border-0 p-0 text-reset text-start fw-semibold"
              :aria-label="actionLabel"
              @click="action"
            >
              {{ title }}
            </button>
            <template v-else>
              {{ title }}
            </template>
          </slot>
        </div>
        <slot name="meta">
        </slot>
      </div>
      <div
        v-if="deleted"
        class="small fw-semibold text-danger-emphasis"
      >
        Удалено
      </div>
      <slot>
      </slot>
    </div>
    <div
      v-if="$slots.actions"
      class="list-group-item-actions align-self-center position-relative z-2"
    >
      <slot name="actions">
      </slot>
    </div>
  </li>
</template>
