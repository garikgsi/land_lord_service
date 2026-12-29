<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import FormModal from './ui/FormModal.vue';
import ModalFormActions from './ui/ModalFormActions.vue';
import DataTable from './ui/DataTable.vue';
import TextInput from './ui/TextInput.vue';
import type { TableColumn, TableCreateAction } from '../types/components/ui/DataTable';
import type { ObjectEgrnFile } from '../types/models/ObjectEgrnFile';
import useApi from '../use/api';
import { dateError } from '../use/meterValidation';
import { formatDate } from '../use/dateFormat';

const props = defineProps<{ objectId: number }>();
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
const preferenceName = 'object-egrn-files';
const { sortQuery, showDeleted } = useServerTablePreferences(preferenceName, () => void load(), { restorable: true });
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

let controller: AbortController | undefined;

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const params = new URLSearchParams({ ...sortQuery.value, ...(showDeleted.value ? { showDeleted: '1' } : {}) });
    const result = await api<{ items: ObjectEgrnFile[] }>(endpoint.value + '?' + params, { signal: current.signal });

    if (!current.signal.aborted) rows.value = result.items;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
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

function fileUrl(id: number) {
  return endpoint.value + '/' + id;
}

async function download(row: ObjectEgrnFile) {
  error.value = '';

  try {
    const response = await request(fileUrl(row.id));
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
onBeforeUnmount(() => controller?.abort());

const createAction: TableCreateAction = {
  label: 'Добавить документ ЕГРН',
  mobileText: 'Документ',
  variant: 'secondary',
  run: openForm,
};
</script>

<template>
  <div class="card-body">
    <ReportNotice
      v-if="error"
      :message="error"
      action-label="Повторить"
      action-title="Повторить загрузку документов ЕГРН"
      @action="load"
    />
    <DataTable
      :preference-name="preferenceName"
      mobile-list
      :create-action="createAction"
      server-sorting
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
      <template #mobileTitle="{ row }">
        <a
          :href="fileUrl(row.id)"
          :download="row.name"
          @click.prevent.stop="download(row)"
        >
          {{ row.name }}
        </a>
      </template>
      <template #mobileDetails="{ row }">
        <span class="text-blue">
          {{ formatDate(row.date) }}
        </span>
      </template>
      <template #cell="{ row, column }">
        <template v-if="column.key === 'date'">
          {{ formatDate(row.date) }}
        </template>
        <a
          v-else
          :href="fileUrl(row.id)"
          :download="row.name"
          @click.prevent.stop="download(row)"
        >
          {{ row.name }}
        </a>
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
          <ReportNotice
            v-if="uploadError"
            :message="uploadError"
          />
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
