<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId } from 'vue';
import type { ConfirmModalProps } from '../../types/components/ui/ConfirmModal';

const props = defineProps<ConfirmModalProps>();
const emit = defineEmits<{ confirm: []; cancel: [] }>();
const dialog = ref<HTMLDialogElement | null>(null);
const cancelButton = ref<HTMLButtonElement | null>(null);
const dialogId = useId();
const confirmClass = computed(() => 'btn-' + (props.variant ?? 'primary'));

function cancel() {
  if (!props.busy) emit('cancel');
}

function escape(event: Event) {
  event.preventDefault();
  cancel();
}

onMounted(() => {
  dialog.value?.showModal();
  cancelButton.value?.focus();
});

onBeforeUnmount(() => dialog.value?.close());
</script>

<template>
  <Teleport to="body">
    <dialog
      ref="dialog"
      class="ui-dialog delete-confirm-dialog"
      role="alertdialog"
      :aria-labelledby="dialogId + '-title'"
      :aria-describedby="dialogId + '-message'"
      :aria-busy="!!busy"
      @cancel="escape"
      @click.self="cancel"
    >
      <div class="modal-content">
        <div class="modal-status bg-primary">
        </div>
        <div class="modal-body py-4">
          <h2
            :id="dialogId + '-title'"
            class="h3"
          >
            {{ title }}
          </h2>
          <p
            :id="dialogId + '-message'"
            class="mb-0"
          >
            {{ message }}
          </p>
        </div>
        <div class="modal-footer">
          <button
            ref="cancelButton"
            type="button"
            class="btn btn-secondary"
            :disabled="busy"
            title="Отменить действие"
            @click="cancel"
          >
            Нет
          </button>
          <button
            type="button"
            class="btn"
            :class="confirmClass"
            :disabled="busy"
            title="Подтвердить действие"
            @click="emit('confirm')"
          >
            Да
          </button>
        </div>
      </div>
    </dialog>
  </Teleport>
</template>
