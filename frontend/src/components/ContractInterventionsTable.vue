<script setup lang="ts">
import { formatDate } from '../use/dateFormat';
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { IconPencil } from '@tabler/icons-vue';
import ActionMenu from './ui/ActionMenu.vue';
import EntityPreviewBadge from './ui/EntityPreviewBadge.vue';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import { entityColor } from '../store/colors';
import SelectInput from './ui/SelectInput.vue';
import ContractDetailsModal from './ContractDetailsModal.vue';
import ContractInterventionActions from './ContractInterventionActions.vue';
import { useAuthStore } from '../store/auth';
import type { SelectOption } from '../types/components/ui/SelectInput';
import DataTable from './ui/DataTable.vue';
import DataTableFilters from './ui/DataTableFilters.vue';
import useApi from '../use/api';
import type {
  ContractIntervention,
  ContractInterventionReason,
} from '../types/models/ContractIntervention';
import type { ContractInterventionRow } from '../types/components/ContractInterventionsTable';
import type { RegistryList } from '../types/api/Registry';
import type { TableAction, TableColumn } from '../types/components/ui/DataTable';

const emit = defineEmits<{ summaryFiltersChange: [query: string] }>();
const title = 'Договоры';
const { fromTable } = useCreateNavigation();
const router = useRouter();
const editItems = [{ value: 'edit', label: 'Изменить', icon: IconPencil }] as const;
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
const items = ref<ContractIntervention[]>([]);
const page = ref(1);
const preferenceName = 'dashboard-contracts';
const { sortQuery, listQuery } = useServerTablePreferences(preferenceName, () => applyFilters(), { paginated: true });
const total = ref(0);
const query = ref('');
const filtered = computed(() =>
  objectId.value !== null ||
  query.value.trim() !== '' ||
  action.value !== 'all' ||
  contractType.value !== 'all' ||
  !upcomingOnly.value,
);
const loading = ref(false);
const error = ref('');
const summaryParams = computed(() => new URLSearchParams({
  query: query.value,
  ...(objectId.value === null ? {} : { objectId: String(objectId.value) }),
  action: action.value,
  contractType: contractType.value,
}));

watch(summaryParams, (params) => emit('summaryFiltersChange', params.toString()), { immediate: true });

const filterParams = computed(() => {
  const params = new URLSearchParams(summaryParams.value);

  params.set('upcomingOnly', upcomingOnly.value ? '1' : '0');

  return params;
});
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
    dateLabel: formatDate(item.interventionDate),
    reasonLabel: reasonLabels[item.reason],
    partyLabel: item.renter?.name ?? item.unityProvider?.name ?? '—',
    editPath:
      (item.contractType === 'rental' ? '/contracts/' : '/unity-provider-contracts/') +
      item.contractId,
    dateClass: item.overdue ? 'text-danger fw-bold' : 'fw-bold',
  })),
);
const columns: TableColumn<ContractInterventionRow>[] = [
  { key: 'interventionDate', label: 'Дата вмешательства', value: (row) => row.dateLabel, sortValue: (row) => row.interventionDate },
  { key: 'reason', label: 'Причина' },
  { key: 'contractNum', label: 'Договор' },
  { key: 'object', label: 'Объект' },
  { key: 'space', label: 'Помещение' },
  { key: 'partyLabel', label: 'Арендатор / поставщик' },
];
let controller: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;

function preview(row: ContractInterventionRow) {
  selected.value = row;
}

function previewLabel(row: ContractInterventionRow) {
  return 'Посмотреть договор ' + row.contractNum + ' · ' + row.dateLabel;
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

    for (const [key, value] of Object.entries(listQuery.value)) params.set(key, value);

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
const tableActions = computed<TableAction[]>(() => [
  {
    id: 'excel',
    type: 'export',
    endpoint: exportEndpoint.value,
    filename: 'contracts.xlsx',
    mobileLabel: 'Excel',
    disabled: loading.value || visibleExportColumns.value?.length === 0,
  },
]);
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку договора и сроков продления"
    @action="load"
  />
  <DataTable
    :preference-name="preferenceName"
    mobile-list
    :mobile-title-class="(row) => row.dateClass"
    :show-filter-reset="filtered"
    @reset-filters="resetFilters"
    :rows="rows"
    :columns="columns"
    :actions="tableActions"
    :caption="title"
    :loading="loading"
    :error="!!error"
    :total="total"
    :page="page"
    :row-action="preview"
    :row-label="previewLabel"
    empty-text="Договоров для вмешательства нет."
    @page-change="changePage"
    @columns-change="updateExportColumns"
  >
    <template #filters>
      <DataTableFilters>
        <div>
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
        <div>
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
        <div>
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
        <div>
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
            title="Поиск"
            class="form-control"
            placeholder="Договор, объект, арендатор или поставщик"
            @input="search"
          />
        </div>
        <div>
          <label class="form-check form-switch">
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
      </DataTableFilters>
    </template>
    <template #mobileMeta="{ row }">
      <EntityPreviewBadge
        :to="'/objects/' + row.object.id"
        size="small"
        class="list-item-meta-badge flex-shrink-0"
        :entity-color="entityColor(row.object.color)"
        wrap
      >
        {{ row.object.name }}
      </EntityPreviewBadge>
    </template>
    <template #mobileDetails="{ row }">
      <div>
        {{ row.partyLabel }} · <span class="text-blue">
          {{ row.contractTypeLabel }}
        </span>
      </div>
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
        <EntityPreviewBadge
          :to="row.editPath"
          wrap
        >
          {{ row.contractNum }}
        </EntityPreviewBadge>
        <div class="text-secondary">
          {{ row.contractTypeLabel }}
        </div>
      </template>
      <EntityPreviewBadge
        v-else-if="column.key === 'object'"
        :to="'/objects/' + row.object.id"
        :entity-color="entityColor(row.object.color)"
        wrap
      >
        {{ row.object.name }}
      </EntityPreviewBadge>
      <template v-else-if="column.key === 'space'">
        {{ row.space?.name ?? '—' }}
      </template>
      <template v-else-if="column.key === 'partyLabel'">
        {{ row.partyLabel }}
      </template>
    </template>
    <template #rowActions="{ row }">
      <ContractInterventionActions
        v-if="row.isSigned && auth.canManageRentalRegistry"
        :key="row.id"
        :contract-id="row.contractId"
        @updated="load"
      />
      <ActionMenu
        v-else
        label="Действия"
        variant="ghost-secondary"
        :items="editItems"
        :disabled="!auth.canManageRentalRegistry"
        icon-only
        floating
        @select="router.push(fromTable(row.editPath))"
      />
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
