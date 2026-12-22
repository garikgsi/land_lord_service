<script setup lang="ts">
import { computed, ref, watchPostEffect } from 'vue';
import type { Tooltip as TablerTooltip } from '@tabler/core';
import type { TooltipProps } from '../../types/components/ui/Tooltip';

const props = defineProps<TooltipProps>();
const trigger = ref<HTMLElement | null>(null);
const tabIndex = computed(() => (props.text ? 0 : undefined));
let tooltip: TablerTooltip | undefined;

watchPostEffect(async (onCleanup) => {
  const element = trigger.value;
  const title = props.text;

  if (!element || !title) return;

  let disposed = false;

  onCleanup(() => {
    disposed = true;
    tooltip?.dispose();
    tooltip = undefined;
  });

  try {
    const { Tooltip } = await import('@tabler/core');

    if (!disposed) tooltip = new Tooltip(element, { title });
  } catch {
    if (!disposed) element.title = title;
  }
});
</script>

<template>
  <span
    ref="trigger"
    class="d-inline-block"
    :tabindex="tabIndex"
    :title="text"
    @keydown.esc="tooltip?.hide()"
  >
    <slot />
  </span>
</template>
