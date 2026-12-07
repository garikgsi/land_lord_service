<script setup lang="ts">
import { onScopeDispose, ref, watch } from 'vue';
import { showNotice } from '../../use/notice';
import type { ReportNoticeProps } from '../../types/use/Notice';

const props = withDefaults(defineProps<ReportNoticeProps>(), { tone: 'danger' });
const emit = defineEmits<{ action: [] }>();
const available = ref(true);

// Forward local feedback to the application layer when the message changes.
watch(
  () => props.message,
  (message) => {
    showNotice(
      message,
      props.tone,
      props.actionLabel
        ? {
            label: props.actionLabel,
            title: props.actionTitle ?? props.actionLabel,
            available,
            run: () => emit('action'),
          }
        : undefined,
    );
  },
  { immediate: true },
);

onScopeDispose(() => {
  available.value = false;
});
</script>

<template>
</template>
