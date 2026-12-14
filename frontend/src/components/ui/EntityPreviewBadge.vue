<script setup lang="ts">
import { computed, defineAsyncComponent, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import type { RouteLocationRaw } from 'vue-router';
import Badge from './Badge.vue';
import { entityPreviewTarget } from '../../use/entityPreview';
import type { BadgeProps } from '../../types/components/ui/Badge';

defineOptions({ inheritAttrs: false });
const EntityPreviewModal = defineAsyncComponent(() => import('../EntityPreviewModal.vue'));
const props = defineProps<Omit<BadgeProps, 'action' | 'to'> & { to: RouteLocationRaw }>();
const router = useRouter();
const destination = computed(() => router.resolve(props.to));
const target = computed(() => entityPreviewTarget(destination.value.path));
const fallbackLink = computed(() => target.value ? undefined : props.to);
const popup = computed(() => target.value ? 'dialog' : undefined);
const opened = ref(false);

function open(event: MouseEvent) {
  if (!target.value) return;

  event.stopPropagation();
  opened.value = true;
}

watch(() => router.currentRoute.value.fullPath, () => { opened.value = false; });
</script>

<template>
  <Badge
    v-bind="$attrs"
    class="entity-preview-badge"
    :aria-haspopup="popup"
    :action="!!target"
    :to="fallbackLink"
    :color="color"
    :entity-color="entityColor"
    :wrap="wrap"
    :pill="pill"
    :size="size"
    @click="open"
  >
    <slot />
  </Badge>
  <EntityPreviewModal
    v-if="opened && target"
    :key="destination.fullPath"
    :target="target"
    :to="to"
    @close="opened = false"
  />
</template>
