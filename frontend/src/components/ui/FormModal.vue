<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, useId } from 'vue';
import type { FormModalProps } from '../../types/components/ui/FormModal';

const props = defineProps<FormModalProps>();
const emit = defineEmits<{ close: [] }>();
const dialog = ref<HTMLDialogElement | null>(null);
const titleId = useId() + '-title';
let pressedBackdrop = false;

function close() {
  if (!props.busy) emit('close');
}

function isBackdrop(event: MouseEvent): boolean {
  if (!dialog.value || event.target !== dialog.value) return false;

  const { left, top, right, bottom } = dialog.value.getBoundingClientRect();

  return (
    event.clientX < left ||
    event.clientX >= right ||
    event.clientY < top ||
    event.clientY >= bottom
  );
}

function trackBackdropPress(event: PointerEvent) {
  pressedBackdrop = event.isPrimary && event.button === 0 && isBackdrop(event);
}

function resetBackdropPress() {
  pressedBackdrop = false;
}

function closeOnBackdropClick(event: MouseEvent) {
  const shouldClose = pressedBackdrop && isBackdrop(event);

  resetBackdropPress();

  if (shouldClose) close();
}

function escape(event: Event) {
  event.preventDefault();
  close();
}

onMounted(() => dialog.value?.showModal());
onBeforeUnmount(() => dialog.value?.close());
</script>

<template>
  <Teleport to="body">
    <dialog
      ref="dialog"
      class="ui-dialog"
      :class="{ 'ui-dialog-wide': wide, 'ui-dialog-compact': compact }"
      :aria-labelledby="titleId"
      :aria-busy="!!busy"
      @cancel="escape"
      @pointerdown.capture="trackBackdropPress"
      @pointercancel.capture="resetBackdropPress"
      @click="closeOnBackdropClick"
    >
      <div class="modal-content">
        <div class="modal-header">
          <h2
            :id="titleId"
            class="modal-title"
          >
            {{ title }}
          </h2>
          <button
            type="button"
            class="btn-close"
            aria-label="Закрыть"
            :disabled="busy"
            title="Закрыть"
            @click="close"
          >
          </button>
        </div>
        <slot>
        </slot>
      </div>
    </dialog>
  </Teleport>
</template>
