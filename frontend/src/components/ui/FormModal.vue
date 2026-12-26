<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId } from 'vue';
import type { FormModalProps } from '../../types/components/ui/FormModal';

const props = withDefaults(defineProps<FormModalProps>(), { subtitleClass: 'text-secondary' });
const emit = defineEmits<{ close: [] }>();
const dialog = ref<HTMLDialogElement | null>(null);
const id = useId();
const titleId = id + '-title';
const subtitleId = id + '-subtitle';
const describedBy = computed(() => props.subtitle ? subtitleId : undefined);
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
      :aria-describedby="describedBy"
      :aria-busy="!!busy"
      @cancel="escape"
      @pointerdown.capture="trackBackdropPress"
      @pointercancel.capture="resetBackdropPress"
      @click="closeOnBackdropClick"
    >
      <div class="modal-content">
        <div class="modal-header">
          <div>
            <h2
              :id="titleId"
              class="modal-title"
            >
              {{ title }}
            </h2>
            <div
              v-if="subtitle"
              :id="subtitleId"
              class="mt-1"
              :class="subtitleClass"
            >
              {{ subtitle }}
            </div>
          </div>
          <button
            type="button"
            class="btn-close"
            :class="{ 'align-self-start': subtitle }"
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
