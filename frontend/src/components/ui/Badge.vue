<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import useBadge from '../../use/badge';
import type { BadgeProps } from '../../types/components/ui/Badge';

const props = withDefaults(defineProps<BadgeProps>(), {
  color: 'azure',
  size: 'normal',
});
const { baseColor } = useBadge();
const component = computed(() => (props.to ? RouterLink : props.action ? 'button' : 'span'));
const buttonType = computed(() => (props.action ? 'button' : undefined));
const badgeColor = computed(() => baseColor(props.entityColor ?? props.color));
const classes = computed(() => ({
  'project-badge--entity': !!props.entityColor,
  'project-badge--wrap': props.wrap,
  'project-badge--pill': props.pill,
  'project-badge--small': props.size === 'small',
}));
</script>

<template>
  <component
    :is="component"
    :to="to"
    :type="buttonType"
    class="badge project-badge"
    :class="classes"
    :style="{ '--project-badge-base': badgeColor }"
  >
    <slot>
    </slot>
  </component>
</template>
