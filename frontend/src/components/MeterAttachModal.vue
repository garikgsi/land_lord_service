<script setup lang="ts">
import { computed, ref } from 'vue';
import MeterSelect from './MeterSelect.vue';
import FormModal from './ui/FormModal.vue';
import ReportNotice from './ui/ReportNotice.vue';
import { DATA_SAVED_MESSAGE } from '../messages';
import useApi, { ApiError } from '../use/api';
import { showNotice } from '../use/notice';
import type { MeterAttachModalProps } from '../types/components/MeterAttachModal';

const props = defineProps<MeterAttachModalProps>();
const emit = defineEmits<{ close: []; busy: [busy: boolean] }>();
const { errorText } = useApi();
const meterId = ref<number | null>(null);
const saving = ref(false);
const error = ref('');
const meterError = ref('');
const disabled = computed(() => saving.value || props.disabled);
const canSubmit = computed(() => !disabled.value && !!meterId.value);

function clearErrors() {
  error.value = '';
  meterError.value = '';
}

async function submit() {
  if (!meterId.value || disabled.value) return;

  saving.value = true;
  emit('busy', true);
  clearErrors();

  try {
    await props.install(meterId.value);
    showNotice(DATA_SAVED_MESSAGE);
    emit('close');
  } catch (e) {
    error.value = errorText(e);

    if (e instanceof ApiError) meterError.value = e.errors.meterId ?? '';
  } finally {
    saving.value = false;
    emit('busy', false);
  }
}
</script>

<template>
  <FormModal
    title="Добавить счетчик"
    :busy="saving"
    compact
    @close="emit('close')"
  >
    <form
      novalidate
      @submit.prevent="submit"
    >
      <div class="modal-body">
        <MeterSelect
          :id="id"
          v-model="meterId"
          use-stored-deadline
          label="Счетчик"
          placeholder="Выберите свободный счетчик"
          :utility-id="utilityId"
          :disabled="disabled"
          :error="meterError"
          @update:model-value="clearErrors"
        />
        <ReportNotice
          v-if="error"
          :message="error"
        />
      </div>
      <div class="modal-footer">
        <button
          type="button"
          class="btn"
          :disabled="saving"
          @click="emit('close')"
        >
          Отмена
        </button>
        <button
          type="submit"
          class="btn btn-primary"
          :disabled="!canSubmit"
        >
          Добавить
        </button>
      </div>
    </form>
  </FormModal>
</template>
