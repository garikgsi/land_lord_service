<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { showNotice } from '../use/notice';
import { computed, onMounted, ref } from 'vue';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi from '../use/api';
import { DATA_SAVED_MESSAGE } from '../messages';

const settings = useServiceSettingsStore();
const { errorText } = useApi();
const draft = ref<boolean | null>(null);
const loading = ref(true);
const error = ref('');
const enabled = computed({
  get: () => draft.value ?? settings.meterReadingsEnabled,
  set: (value) => { draft.value = value; },
});

async function load() {
  loading.value = true;
  error.value = '';

  try {
    await settings.refresh();
  } catch (cause) {
    error.value = errorText(cause);
  } finally {
    loading.value = false;
  }
}

async function save() {
  error.value = '';

  try {
    await settings.save(enabled.value);
    draft.value = null;
    showNotice(DATA_SAVED_MESSAGE);
  } catch (cause) {
    error.value = errorText(cause);
  }
}

onMounted(load);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        Настройки
      </h1>
      <p>
        Общие параметры сервиса и учёта показаний.
      </p>
    </div>
  </div>
  <form
    class="card"
    @submit.prevent="save"
  >
    <div class="card-body">
      <ReportNotice
        v-if="error"
        :message="error"
      />
      <label class="form-check form-switch mb-0">
        <input
          v-model="enabled"
          class="form-check-input"
          type="checkbox"
          role="switch"
          :disabled="loading || settings.saving"
        />
        <span class="form-check-label">
          Вести учет передачи показаний счетчиков
        </span>
      </label>
    </div>
    <div class="card-footer">
      <button
        type="submit"
        class="btn btn-primary"
        :disabled="loading || settings.saving || enabled === settings.meterReadingsEnabled"
      >
        Сохранить
      </button>
    </div>
  </form>
</template>
