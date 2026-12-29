<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import RentalContractsTable from './RentalContractsTable.vue';
import DataTableFilters from './ui/DataTableFilters.vue';
import DateRangeInput from './ui/DateRangeInput.vue';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import { contractSigningLabel } from '../store/contracts';
import { useAuthStore } from '../store/auth';
import useApi from '../use/api';
import type { Contract } from '../types/models/Contract';
import type { RegistryList } from '../types/api/Registry';
import type { RentalObjectContractsProps } from '../types/components/RentalObjectContracts';
import type { TableCreateAction } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const props = defineProps<RentalObjectContractsProps>();
const emit = defineEmits<{ updated: [] }>();
const auth = useAuthStore();
const { api, errorText } = useApi();
const items = ref<Contract[]>([]);
const query = ref('');
const status = ref('all');
const contractTypeId = ref<number | null>(null);
const periodFrom = ref('');
const periodTo = ref('');
const filtered = computed(() =>
  query.value.trim() !== '' || status.value !== 'all' || contractTypeId.value !== null ||
  periodFrom.value !== '' || periodTo.value !== '',
);
const emptyText = computed(() =>
  filtered.value ? 'По выбранным фильтрам договоры не найдены.' : 'Договоров пока нет.',
);
const page = ref(1);
const preferenceName = 'object-contracts';
const { listQuery } = useServerTablePreferences(preferenceName, () => void reload(1), { paginated: true });
const total = ref(0);
const loading = ref(false);
const error = ref('');
const createRoute = computed(() =>
  fromTable({
    path: '/contracts/new',
    query: { objectId: String(props.objectId) },
  }),
);
let controller: AbortController | undefined;
let searchTimer: ReturnType<typeof setTimeout> | undefined;

async function reload(value = page.value) {
  clearTimeout(searchTimer);
  controller?.abort();
  const current = new AbortController();

  controller = current;
  page.value = value;
  loading.value = true;
  error.value = '';

  try {
    const params = new URLSearchParams({
      ...listQuery.value,
      page: String(page.value),
      status: status.value,
    });

    if (query.value.trim()) params.set('query', query.value.trim());

    if (contractTypeId.value !== null) params.set('contractTypeId', String(contractTypeId.value));

    if (periodFrom.value) params.set('periodFrom', periodFrom.value);

    if (periodTo.value) params.set('periodTo', periodTo.value);

    const result = await api<RegistryList<Contract>>(
      '/api/objects/' + props.objectId + '/contracts?' + params,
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

function updated() {
  emit('updated');
  void reload();
}

function searchChanged() {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => void reload(1), 300);
}

function resetFilters() {
  query.value = '';
  status.value = 'all';
  contractTypeId.value = null;
  periodFrom.value = '';
  periodTo.value = '';
  void reload(1);
}

onMounted(() => reload());
onBeforeUnmount(() => {
  clearTimeout(searchTimer);
  controller?.abort();
});
defineExpose({ reload });

const createAction = computed<TableCreateAction | undefined>(() => auth.canManageRentalRegistry ? {
  label: 'Добавить договор на объекте',
  mobileText: 'Договор',
  to: createRoute.value,
  variant: 'secondary',
} : undefined);
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку договоров объекта"
    @action="reload()"
  />
  <RentalContractsTable
    :preference-name="preferenceName"
    mobile-list
    :create-action="createAction"
    :show-filter-reset="filtered"
    :empty-text="emptyText"
    :items="items"
    :total="total"
    :page="page"
    :loading="loading"
    :error="!!error"
    :show-object="false"
    show-payment-due-date
    show-actions
    caption="Арендаторы объекта"
    hide-heading
    @reset-filters="resetFilters"
    @page-change="reload"
    @updated="updated"
  >
    <template #filters>
      <DataTableFilters>
        <div>
          <label
            for="object-renters-search"
            class="form-label"
          >
            Поиск
          </label>
          <input
            id="object-renters-search"
            v-model="query"
            type="search"
            class="form-control"
            placeholder="ИНН или наименование арендатора"
            maxlength="120"
            @input="searchChanged"
          />
        </div>
        <div>
          <label
            for="object-contracts-status"
            class="form-label"
          >
            Статус договора
          </label>
          <select
            id="object-contracts-status"
            v-model="status"
            class="form-select"
            @change="reload(1)"
          >
            <option value="all">
              Все статусы
            </option>
            <option value="signing">
              {{ contractSigningLabel }}
            </option>
            <option value="active">
              Действует
            </option>
            <option value="upcoming">
              Ожидается
            </option>
            <option value="finished">
              Завершён
            </option>
            <option value="cancelled">
              Отменён
            </option>
          </select>
        </div>
        <div>
          <ReferenceSelect
            id="object-contracts-type"
            v-model="contractTypeId"
            label="Тип договора"
            endpoint="/api/contract-types"
            placeholder="Все типы"
            :required="false"
            :allow-create="false"
            :validate-on-blur="false"
            @update:model-value="reload(1)"
          />
        </div>
        <div>
          <DateRangeInput
            id="object-contracts-period"
            v-model:from="periodFrom"
            v-model:to="periodTo"
            label="Период действия"
            @change="reload(1)"
          />
        </div>
      </DataTableFilters>
    </template>
  </RentalContractsTable>
</template>
