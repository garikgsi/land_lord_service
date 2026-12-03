<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi from '../use/api';

const settings = useServiceSettingsStore();
const { errorText } = useApi();
const draft = ref<boolean | null>(null);
const loading = ref(true);
const error = ref('');
const notice = ref('');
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
  notice.value = '';

  try {
    await settings.save(enabled.value);
    draft.value = null;
    notice.value = 'Настройки сохранены для всех пользователей.';
  } catch (cause) {
    error.value = errorText(cause);
  }
}

onMounted(load);
</script>

<template>
  <div class="page-heading">
    <h1>
      Настройки
    </h1>
  </div>
  <form
    class="card"
    @submit.prevent="save"
  >
    <div class="card-body">
      <p
        v-if="error"
        class="alert alert-danger"
        role="alert"
      >
        {{ error }}
      </p>
      <p
        v-if="notice"
        class="alert alert-success"
        role="status"
      >
        {{ notice }}
      </p>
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
