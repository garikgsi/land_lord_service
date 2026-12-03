<script setup lang="ts">
import { useServerTableSort } from '../use/tableSort';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import Badge from './ui/Badge.vue';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import { entityColor } from '../store/colors';
import SelectInput from './ui/SelectInput.vue';
import ContractDetailsModal from './ContractDetailsModal.vue';
import ContractInterventionActions from './ContractInterventionActions.vue';
import { useAuthStore } from '../store/auth';
import type { SelectOption } from '../types/components/ui/SelectInput';
import DataTable from './ui/DataTable.vue';
import ExcelExportButton from './ui/ExcelExportButton.vue';
import useApi from '../use/api';
import type {
  ContractIntervention,
  ContractInterventionReason,
} from '../types/models/ContractIntervention';
import type { ContractInterventionRow } from '../types/components/ContractInterventionsTable';
import type { RegistryList } from '../types/api/Registry';
import type { TableColumn } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const { api, errorText } = useApi();
const auth = useAuthStore();
const selected = ref<ContractIntervention>();
const objectId = ref<number | null>(null);
const action = ref('all');
const contractType = ref('all');
const upcomingOnly = ref(true);
const actionOptions: SelectOption[] = [
  { value: 'all', label: 'Все действия' },
  { value: 'indexation', label: 'Индексация' },
  { value: 'expiry', label: 'Продление договора' },
];
const typeOptions: SelectOption[] = [
  { value: 'all', label: 'Все типы' },
  { value: 'rental', label: 'Аренда' },
  { value: 'utility', label: 'Коммуналка' },
];
const filtered = computed(
  () => !!(objectId.value || query.value || action.value !== 'all' || contractType.value !== 'all' || !upcomingOnly.value),
);
const items = ref<ContractIntervention[]>([]);
const page = ref(1);
const { sortQuery, changeSort } = useServerTableSort(() => applyFilters());
const total = ref(0);
const query = ref('');
const loading = ref(false);
const error = ref('');
const filterParams = computed(() => new URLSearchParams({
  ...sortQuery.value,
  query: query.value,
  ...(objectId.value === null ? {} : { objectId: String(objectId.value) }),
  action: action.value,
  contractType: contractType.value,
  upcomingOnly: upcomingOnly.value ? '1' : '0',
}));
const exportableColumns = new Set(['interventionDate', 'reason', 'contractNum', 'object', 'space', 'partyLabel']);
const visibleExportColumns = ref<string[] | null>(null);
const exportEndpoint = computed(() => {
  const params = new URLSearchParams(filterParams.value);

  if (sortQuery.value.sort) params.set('sort', sortQuery.value.sort);

  if (visibleExportColumns.value) params.set('columns', visibleExportColumns.value.join(','));

  return '/api/contracts/interventions/export?' + params;
});

function updateExportColumns(keys: string[]) {
  visibleExportColumns.value = keys.filter((key) => exportableColumns.has(key));
}

const reasonLabels: Record<ContractInterventionReason, string> = {
  expiry: 'Продление договора',
  indexation: 'Индексация',
};
const rows = computed<ContractInterventionRow[]>(() =>
  items.value.map((item) => ({
    ...item,
    dateLabel: item.interventionDate.split('-').reverse().join('.'),
    reasonLabel: reasonLabels[item.reason],
    partyLabel: item.renter?.name ?? item.unityProvider?.name ?? '—',
    contractTypeLabel: item.contractType === 'rental' ? 'Аренда' : 'Коммуналка',
    editPath:
      (item.contractType === 'rental' ? '/contracts/' : '/unity-provider-contracts/') +
      item.contractId,
    dateClass: item.overdue ? 'text-danger fw-bold' : 'fw-bold',
  })),
);
const columns = computed<TableColumn<ContractInterventionRow>[]>(() => [
  { key: 'interventionDate', label: 'Дата вмешательства' },
  { key: 'reason', label: 'Причина' },
  { key: 'contractNum', label: 'Договор' },
  { key: 'object', label: 'Объект' },
  { key: 'space', label: 'Помещение' },
  { key: 'partyLabel', label: 'Арендатор / поставщик' },
  ...(auth.canManageRentalRegistry ? [{ key: 'actions' as const, label: 'Действия' }] : []),
]);
let controller: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;

function preview(row: ContractInterventionRow) {
  selected.value = row;
}

function applyFilters() {
  clearTimeout(timer);
  page.value = 1;
  void load();
}

function resetFilters() {
  objectId.value = null;
  query.value = '';
  action.value = 'all';
  contractType.value = 'all';
  upcomingOnly.value = true;
  applyFilters();
}

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const params = new URLSearchParams(filterParams.value);

    params.set('page', String(page.value));
    const result = await api<RegistryList<ContractIntervention>>(
      '/api/contracts/interventions?' + params,
      { signal: current.signal },
    );

    if (current.signal.aborted) return;

    items.value = result.items;
    total.value = result.total;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function search() {
  clearTimeout(timer);
  page.value = 1;
  timer = setTimeout(load, 300);
}

function changePage(value: number) {
  page.value = value;
  void load();
}

onMounted(load);
onBeforeUnmount(() => {
  controller?.abort();
  clearTimeout(timer);
});
</script>

<template>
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
    :rows="rows"
    :columns="columns"
    caption="Договоры"
    :loading="loading"
    :error="!!error"
    :total="total"
    :page="page"
    :row-action="preview"
    empty-text="Договоров для вмешательства нет."
    @page-change="changePage"
    @sort-change="changeSort"
    @columns-change="updateExportColumns"
  >
    <template #header>
      <div class="w-100">
        <h2 class="card-title mb-3">
          Договоры
        </h2>
        <div class="row g-2 align-items-end">
          <div class="col-12 col-md-6 col-xl">
            <label
              for="intervention-action"
              class="form-label"
            >
              Действие
            </label>
            <SelectInput
              id="intervention-action"
              v-model="action"
              label="Действие"
              :options="actionOptions"
              @update:model-value="applyFilters"
            />
          </div>
          <div class="col-12 col-md-6 col-xl">
            <label
              for="intervention-type"
              class="form-label"
            >
              Тип договора
            </label>
            <SelectInput
              id="intervention-type"
              v-model="contractType"
              label="Тип договора"
              :options="typeOptions"
              @update:model-value="applyFilters"
            />
          </div>
          <div class="col-12 col-md-6 col-xl">
            <ReferenceSelect
              id="intervention-object"
              v-model="objectId"
              label="Объект"
              endpoint="/api/objects"
              placeholder="Все объекты"
              :required="false"
              :allow-create="false"
              :validate-on-blur="false"
              @update:model-value="applyFilters"
            />
          </div>
          <div class="col-12 col-md-6 col-xl">
            <label
              for="intervention-search"
              class="form-label"
            >
              Поиск
            </label>
            <input
              id="intervention-search"
              v-model="query"
              type="search"
              class="form-control"
              placeholder="Договор, объект, арендатор или поставщик"
              @input="search"
            />
          </div>
          <div class="col-12 col-xl-auto">
            <label class="form-check form-switch mb-2">
              <input
                v-model="upcomingOnly"
                class="form-check-input"
                type="checkbox"
                role="switch"
                @change="applyFilters"
              />
              <span class="form-check-label">
                Только ближайшие
              </span>
            </label>
          </div>
          <div
            v-if="filtered"
            class="col-12"
          >
            <button
              type="button"
              class="btn"
              @click="resetFilters"
            >
              Сбросить фильтры
            </button>
          </div>
        </div>
      </div>
    </template>
    <template #actions>
      <ExcelExportButton
        :endpoint="exportEndpoint"
        filename="contracts.xlsx"
        :disabled="loading || visibleExportColumns?.length === 0"
      />
    </template>
    <template #cell="{ row, column }">
      <template v-if="column.key === 'interventionDate'">
        <span :class="row.dateClass">
          {{ row.dateLabel }}
        </span>
        <div
          v-if="row.overdue"
          class="text-danger"
        >
          Просрочено
        </div>
      </template>
      <template v-else-if="column.key === 'reason'">
        {{ row.reasonLabel }}
      </template>
      <template v-else-if="column.key === 'contractNum'">
        {{ row.contractNum }}
        <div class="text-secondary">
          {{ row.contractTypeLabel }}
        </div>
      </template>
      <Badge
        v-else-if="column.key === 'object'"
        :entity-color="entityColor(row.object.color)"
        wrap
      >
        {{ row.object.name }}
      </Badge>
      <template v-else-if="column.key === 'space'">
        {{ row.space?.name ?? '—' }}
      </template>
      <template v-else-if="column.key === 'partyLabel'">
        {{ row.partyLabel }}
      </template>
      <ContractInterventionActions
        v-else-if="column.key === 'actions' && row.isSigned"
        :key="row.id"
        :contract-id="row.contractId"
        @updated="load"
      />
      <RouterLink
        v-else-if="column.key === 'actions'"
        :to="fromTable(row.editPath)"
        class="btn"
      >
        Изменить
      </RouterLink>
    </template>
  </DataTable>
  <ContractDetailsModal
    v-if="selected"
    :key="selected.id"
    :kind="selected.contractType"
    :contract-id="selected.contractId"
    @close="selected = undefined"
  />
</template>
