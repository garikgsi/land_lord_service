<script setup lang="ts">
import { useServerTableSort } from '../use/tableSort';
import { computed, onMounted, ref } from 'vue';
import { IconPlus } from '@tabler/icons-vue';
import FormModal from './ui/FormModal.vue';
import ModalFormActions from './ui/ModalFormActions.vue';
import DataTable from './ui/DataTable.vue';
import TextInput from './ui/TextInput.vue';
import type { TableColumn } from '../types/components/ui/DataTable';
import type { ObjectEgrnFile } from '../types/models/ObjectEgrnFile';
import useApi from '../use/api';
import { dateError } from '../use/meterValidation';
import { meterReadingDate } from '../use/meterReading';

const props = defineProps<{ objectId: number }>();
const showDeleted = ref(false);
const { api, request, errorText } = useApi();
const endpoint = computed(() => '/api/objects/' + props.objectId + '/egrn');
const rows = ref<ObjectEgrnFile[]>([]);
const columns: TableColumn<ObjectEgrnFile>[] = [
  { key: 'date', label: 'Дата' },
  { key: 'name', label: 'Файл' },
];
const date = ref('');
const file = ref<File>();
const adding = ref(false);
const uploadError = ref('');
const error = ref('');
const loading = ref(false);
const { sortQuery, changeSort } = useServerTableSort(() => void load());
const saving = ref(false);
const fileError = computed(() =>
  file.value && file.value.size > 20 * 1024 * 1024 ? 'Размер файла не должен превышать 20 МБ.' : '',
);
const canAdd = computed(
  () => !saving.value && !dateError(date.value) && !!file.value && !fileError.value,
);

function openForm() {
  date.value = '';
  file.value = undefined;
  uploadError.value = '';
  adding.value = true;
}

function closeForm() {
  if (!saving.value) adding.value = false;
}

function selectFile(event: Event) {
  file.value = (event.target as HTMLInputElement).files?.[0];
}

async function load() {
  loading.value = true;
  error.value = '';

  try {
    rows.value = (await api<{ items: ObjectEgrnFile[] }>(endpoint.value + '?' + new URLSearchParams({ ...sortQuery.value, ...(showDeleted.value ? { showDeleted: '1' } : {}) }))).items;
  } catch (e) {
    error.value = errorText(e);
  } finally {
    loading.value = false;
  }
}

async function add() {
  if (!canAdd.value || !file.value) return;

  saving.value = true;
  uploadError.value = '';

  try {
    const body = new FormData();

    body.append('date', date.value);
    body.append('file', file.value);
    await api(endpoint.value, { method: 'POST', body });
    adding.value = false;

    await load();
  } catch (e) {
    uploadError.value = errorText(e);
  } finally {
    saving.value = false;
  }
}

async function download(row: ObjectEgrnFile) {
  try {
    const response = await request(endpoint.value + '/' + row.id);
    const url = URL.createObjectURL(await response.blob());
    const link = document.createElement('a');

    link.href = url;
    link.download = row.name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  } catch (e) {
    error.value = errorText(e);
  }
}

onMounted(load);
</script>

<template>
  <div class="card-body">
    <div
      v-if="error"
      class="alert alert-danger"
      role="alert"
    >
      {{ error }}
      <button
        class="btn ms-2"
        @click="load"
      >
        Повторить
      </button>
    </div>
    <DataTable
      server-sorting
      @sort-change="changeSort"
      v-model:show-deleted="showDeleted"
      @visibility-changed="load()"
      @restored="load()"
      :rows="rows"
      :columns="columns"
      caption="Документы ЕГРН"
      hide-heading
      :loading="loading"
      client-pagination
      :delete-endpoint="endpoint"
      :delete-allowed="(row) => row.canDelete"
      @deleted="load"
    >
      <template #actions>
        <button
          type="button"
          class="btn btn-primary list-add-button"
          aria-label="Добавить документ ЕГРН"
          title="Добавить документ ЕГРН"
          @click="openForm"
        >
          <IconPlus :size="18" />
          <span class="list-add-label">
            Добавить
          </span>
        </button>
      </template>
      <template #cell="{ row, column }">
        <a
          v-if="column.key === 'name'"
          :href="endpoint + '/' + row.id"
          @click.prevent="download(row)"
        >
          {{ row.name }}
        </a>
        <template v-else-if="column.key === 'date'">
          {{ meterReadingDate(row.date) }}
        </template>
      </template>
    </DataTable>
    <FormModal
      v-if="adding"
      title="Добавить документ ЕГРН"
      compact
      :busy="saving"
      @close="closeForm"
    >
      <form
        novalidate
        @submit.prevent="add"
        @input="uploadError = ''"
      >
        <div class="modal-body">
          <div
            v-if="uploadError"
            class="alert alert-danger"
            role="alert"
          >
            {{ uploadError }}
          </div>
          <div class="mb-3">
            <TextInput
              id="egrn-date"
              v-model="date"
              type="date"
              label="Дата"
              required
              :disabled="saving"
              :validation-error="dateError(date)"
            />
          </div>
          <div>
            <label
              for="egrn-file"
              class="form-label required"
            >
              Файл
            </label>
            <input
              id="egrn-file"
              class="form-control"
              type="file"
              required
              :disabled="saving"
              :class="{ 'is-invalid': fileError }"
              @change="selectFile"
            />
            <div
              v-if="fileError"
              class="invalid-feedback"
            >
              {{ fileError }}
            </div>
          </div>
        </div>
        <ModalFormActions
          :can-save="canAdd"
          :saving="saving"
          @close="closeForm"
        />
      </form>
    </FormModal>
  </div>
</template>
