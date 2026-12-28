<script setup lang="ts">
import { IconChevronRight, IconGauge } from '@tabler/icons-vue';
import { computed, onMounted, ref } from 'vue';
import FormModal from '../components/ui/FormModal.vue';
import ModalFormActions from '../components/ui/ModalFormActions.vue';
import NotificationChannelSchedules from '../components/ui/NotificationChannelSchedules.vue';
import { DATA_SAVED_MESSAGE } from '../messages';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi from '../use/api';
import { showNotice } from '../use/notice';

const settings = useServiceSettingsStore();
const { errorText } = useApi();
const meterReadingsLabel = 'Вести учёт передачи показаний счётчиков';
const draft = ref<boolean | null>(null);
const loading = ref(true);
const loadError = ref('');
const saveError = ref('');
const currentValue = computed(() => settings.meterReadingsEnabled ? 'Включено' : 'Выключено');
const canSave = computed(() => draft.value !== null && draft.value !== settings.meterReadingsEnabled);

async function load() {
  loading.value = true;
  loadError.value = '';

  try {
    await settings.refresh();
  } catch (cause) {
    loadError.value = errorText(cause);
  } finally {
    loading.value = false;
  }
}

function beginEdit() {
  saveError.value = '';
  draft.value = settings.meterReadingsEnabled;
}

function closeEditor() {
  draft.value = null;
}

async function save() {
  if (draft.value === null || !canSave.value || settings.saving) return;

  saveError.value = '';

  try {
    await settings.save(draft.value);
    closeEditor();
    showNotice(DATA_SAVED_MESSAGE);
  } catch (cause) {
    saveError.value = errorText(cause);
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

  <div class="d-grid gap-3">
    <section class="card">
      <div class="card-header">
        <h2 class="card-title fs-2 fw-semibold">
          Общие настройки
        </h2>
      </div>
      <div
        v-if="loading"
        class="card-body text-secondary"
        role="status"
      >
        Загружаем настройки…
      </div>
      <div
        v-else-if="loadError"
        class="card-body"
      >
        <div
          class="alert alert-danger"
          role="alert"
        >
          {{ loadError }}
        </div>
        <button
          type="button"
          class="btn btn-outline-secondary"
          @click="load"
        >
          Повторить загрузку
        </button>
      </div>
      <div
        v-else
        class="list-group list-group-flush"
      >
        <button
          type="button"
          class="list-group-item list-group-item-action"
          aria-haspopup="dialog"
          @click="beginEdit"
        >
          <span class="list-group-item-media text-secondary">
            <IconGauge
              :size="20"
              aria-hidden="true"
            />
          </span>
          <span class="list-group-item-content">
            <span class="list-group-item-title text-wrap fw-medium">
              {{ meterReadingsLabel }}
            </span>
            <span class="list-group-item-description small">
              {{ currentValue }}
            </span>
          </span>
          <IconChevronRight
            class="list-group-item-meta"
            :size="18"
            aria-hidden="true"
          />
        </button>
      </div>
    </section>

    <NotificationChannelSchedules />
  </div>

  <FormModal
    v-if="draft !== null"
    :title="meterReadingsLabel"
    :busy="settings.saving"
    compact
    @close="closeEditor"
  >
    <form @submit.prevent="save">
      <div class="modal-body">
        <div
          v-if="saveError"
          class="alert alert-danger"
          role="alert"
        >
          {{ saveError }}
        </div>
        <label class="form-check form-switch mb-0">
          <input
            v-model="draft"
            class="form-check-input"
            type="checkbox"
            role="switch"
            :disabled="settings.saving"
            autofocus
          />
          <span class="form-check-label">
            Вести учёт показаний
          </span>
        </label>
      </div>
      <ModalFormActions
        :saving="settings.saving"
        :can-save="canSave"
        @close="closeEditor"
      />
    </form>
  </FormModal>
</template>
