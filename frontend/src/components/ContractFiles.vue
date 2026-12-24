<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { IconDownload } from '@tabler/icons-vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import DataTable from './ui/DataTable.vue';
import { useAuthStore } from '../store/auth';
import useApi from '../use/api';
import type { ContractFile, ContractFileList } from '../types/models/ContractFile';
import type { ContractFilesProps, ContractFileRow } from '../types/components/ContractFiles';
import type { TableColumn, TableCreateAction, TableRowAction } from '../types/components/ui/DataTable';

const props = defineProps<ContractFilesProps>();
const auth = useAuthStore();
const canManage = computed(() => auth.canManageRentalRegistry && !props.readonly);
const deleteEndpoint = computed(() => (canManage.value ? '/api/contract-files' : undefined));
const { api, request, errorText } = useApi();
const files = ref<ContractFile[]>([]);
const loading = ref(false);
const preferenceName = 'contract-files';
const { sortQuery, showDeleted } = useServerTablePreferences(preferenceName, () => void load(), { restorable: true });
const saving = ref(false);
const error = ref('');
const input = ref<HTMLInputElement | null>(null);
const rows = computed<ContractFileRow[]>(() =>
  files.value.map((file) => ({ ...file, sizeLabel: (file.sizeBytes / 1024).toFixed(1) + ' КБ' })),
);
const columns: TableColumn<ContractFileRow>[] = [
  { key: 'name', label: 'Файл' },
  { key: 'sizeLabel', label: 'Размер', sortValue: (row) => row.sizeBytes },
];
let controller: AbortController | undefined;

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;

  try {
    const result = await api<ContractFileList>('/api/contracts/' + props.contractId + '/files?' + new URLSearchParams({ ...sortQuery.value, ...(showDeleted.value ? { showDeleted: '1' } : {}) }), {
      signal: current.signal,
    });

    if (!current.signal.aborted) files.value = result.items;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function chooseFiles() {
  if (!canManage.value) return;

  input.value?.click();
}

async function upload(event: Event) {
  if (!canManage.value) return;

  const element = event.target as HTMLInputElement;
  const selected = Array.from(element.files ?? []);

  element.value = '';

  if (!selected.length) return;

  if (selected.some((file) => file.size > 20 * 1024 * 1024)) {
    error.value = 'Размер каждого файла не должен превышать 20 МБ.';

    return;
  }

  saving.value = true;
  error.value = '';

  try {
    for (const file of selected) {
      const body = new FormData();

      body.append('file', file);
      await api('/api/contracts/' + props.contractId + '/files', { method: 'POST', body });
    }
  } catch (e) {
    error.value = errorText(e);
  } finally {
    await load();
    saving.value = false;
  }
}

async function download(file: ContractFile) {
  error.value = '';

  try {
    const response = await request('/api/contract-files/' + file.id);
    const url = URL.createObjectURL(await response.blob());
    const link = document.createElement('a');

    link.href = url;
    link.download = file.name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  } catch (e) {
    error.value = errorText(e);
  }
}

function fileMenu(row: ContractFileRow): TableRowAction[] {
  return [{ value: 'download', label: 'Скачать', icon: IconDownload, run: () => download(row) }];
}

onMounted(load);
onBeforeUnmount(() => controller?.abort());
defineExpose({ saving });

const createAction = computed<TableCreateAction | undefined>(() => canManage.value ? {
  label: 'Добавить файлы договора',
  mobileText: 'Файл',
  text: 'Добавить файлы',
  variant: 'secondary',
  run: chooseFiles,
  disabled: saving.value,
} : undefined);
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку файлов договора"
    @action="load"
  />
  <input
    v-if="canManage"
    ref="input"
    type="file"
    multiple
    class="d-none"
    aria-label="Выберите файлы договора"
    :disabled="saving"
    @change="upload"
  />
  <DataTable
    :preference-name="preferenceName"
    :create-action="createAction"
    server-sorting
    @restored="load()"
    :delete-endpoint="deleteEndpoint"
    @deleted="load"
    :rows="rows"
    :columns="columns"
    :row-menu="fileMenu"
    caption="Файлы договора"
    :loading="loading"
    :error="!!error"
    empty-text="Файлы пока не прикреплены."
  >
    <template #cell="{ row, column }">
      <template v-if="column.key === 'name'">
        {{ row.name }}
      </template>
      <template v-else>
        {{ row.sizeLabel }}
      </template>
    </template>
  </DataTable>
</template>
