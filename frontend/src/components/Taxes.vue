<script setup lang="ts">
import { IconPencil } from '@tabler/icons-vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import TaxForm from './TaxForm.vue';
import DataTable from './ui/DataTable.vue';
import FormModal from './ui/FormModal.vue';
import { contractPaymentOrderLabels, contractPaymentPeriodLabels } from '../store/contracts';
import type { TableColumn, TableCreateAction, TableRowAction } from '../types/components/ui/DataTable';
import type { Tax, TaxList } from '../types/models/Tax';
import useApi from '../use/api';
import useCreateNavigation from '../use/createNavigation';
import { showNotice } from '../use/notice';

const { api, errorText } = useApi();
const { fromTable } = useCreateNavigation();
const endpoint = '/api/taxes';
const types = ref<Tax[]>([]);
const canCreate = ref(false);
const canEdit = ref(false);
const error = ref('');
const loading = ref(false);
const editing = ref<Tax>();
const form = ref<InstanceType<typeof TaxForm> | null>(null);
let controller: AbortController | undefined;

const columns: TableColumn<Tax>[] = [
  { key: 'name', label: 'Тип начисления' },
  { key: 'period', label: 'Периодичность', value: (row) => contractPaymentPeriodLabels[row.period] },
  { key: 'paymentOrder', label: 'Порядок', value: (row) => contractPaymentOrderLabels[row.paymentOrder] },
];
const createAction = computed<TableCreateAction | undefined>(() => canCreate.value ? {
  label: 'Добавить тип начисления',
  mobileText: 'Тип начисления',
  to: fromTable({ name: 'tax-create' }),
} : undefined);

const rowMenu = computed(() => canEdit.value ? rowActions : undefined);

function rowActions(row: Tax): TableRowAction[] {
  return [{ value: 'edit', label: 'Редактировать', icon: IconPencil, run: () => { editing.value = row; } }];
}

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  error.value = '';
  loading.value = true;

  try {
    const result = await api<TaxList>(endpoint, { signal: current.signal });

    if (current.signal.aborted) return;

    types.value = result.items;
    canCreate.value = result.canCreateTypes;
    canEdit.value = result.canEditTypes;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function saved() {
  editing.value = undefined;
  showNotice('Тип начисления сохранён.');
  void load();
}

onMounted(load);
onBeforeUnmount(() => controller?.abort());
</script>

<template>
  <div class="card-body">
    <div
      v-if="error"
      class="alert alert-danger d-flex flex-wrap align-items-center justify-content-between gap-2"
      role="alert"
    >
      <span>
        {{ error }}
      </span>
      <button class="btn btn-sm"
              type="button"
              @click="load">
        Повторить
      </button>
    </div>
    <DataTable
      preference-name="taxes"
      :rows="types"
      :columns="columns"
      :loading="loading"
      :error="!!error"
      :create-action="createAction"
      :row-menu="rowMenu"
      caption="Общие типы имущественных начислений"
      empty-text="Типы имущественных начислений пока не созданы."
      hide-heading
      mobile-list
      client-pagination
      :mobile-title="(row) => row.name"
    />
    <FormModal
      v-if="editing"
      title="Редактировать тип начисления"
      wide
      :busy="form?.saving"
      @close="editing = undefined"
    >
      <TaxForm
        ref="form"
        :endpoint="endpoint + '/' + editing.id"
        :record="editing"
        @cancel="editing = undefined"
        @saved="saved"
      />
    </FormModal>
  </div>
</template>
