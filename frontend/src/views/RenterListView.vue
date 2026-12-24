<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import DataTable from '../components/ui/DataTable.vue';
import DataTableFilters from '../components/ui/DataTableFilters.vue';
import { useAuthStore } from '../store/auth';
import useApi from '../use/api';
import type { Renter } from '../types/models/Renter';
import type { RegistryList } from '../types/api/Registry';
import type { TableCreateAction, TableColumn } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const auth = useAuthStore();
const deleteEndpoint = computed(() => (auth.canManageRentalRegistry ? '/api/renters' : undefined));
const { api, errorText } = useApi();
const items = ref<Renter[]>([]);
const query = ref('');
const page = ref(1);
const preferenceName = 'renters';
const { listQuery, showDeleted } = useServerTablePreferences(preferenceName, () => changePage(1), { paginated: true, restorable: true });
const total = ref(0);
const loading = ref(false);
const error = ref('');
const columns: TableColumn<Renter>[] = [
  { key: 'name', label: 'Наименование' },
  { key: 'ownership', label: 'Форма собственности', value: (row) => row.ownership.name },
  { key: 'inn', label: 'ИНН' },
];
let controller: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;

function rowRoute(row: Renter) {
  return '/renters/' + row.id;
}

function deleted() {
  if (!showDeleted.value && items.value.length === 1 && page.value > 1) page.value--;

  void load();
}

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<Renter>>(
      '/api/renters?' + new URLSearchParams({ ...listQuery.value,
        ...(showDeleted.value ? { showDeleted: '1' } : {}),
        query: query.value,
        page: String(page.value),
      }),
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

function searchChanged() {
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

const createAction = computed<TableCreateAction | undefined>(() => auth.canManageRentalRegistry ? {
  label: 'Добавить арендатора',
  mobileText: 'Арендатор',
  to: fromTable('/renters/new'),
} : undefined);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        Арендаторы
      </h1>
      <p>
        Компании, предприниматели и физические лица, которые арендуют площадь.
      </p>
    </div>
  </div>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку списка арендаторов"
    @action="load"
  />
  <section class="card">
    <DataTable
      :preference-name="preferenceName"
      :create-action="createAction"
      mobile-list
      @restored="load()"
      show-row-menu
      :delete-endpoint="deleteEndpoint"
      @deleted="deleted"
      :rows="items"
      :columns="columns"
      caption="Арендаторы"
      :total="total"
      :page="page"
      :loading="loading"
      :error="!!error"
      :row-route="rowRoute"
      @page-change="changePage"
    >
      <template #filters>
        <DataTableFilters>
          <div>
            <label
              for="renters-search"
              class="form-label"
            >
              Поиск
            </label>
            <input
              id="renters-search"
              v-model="query"
              type="search"
              title="Поиск"
              class="form-control"
              aria-label="Поиск арендаторов"
              placeholder="Наименование или ИНН"
              maxlength="120"
              @input="searchChanged"
            />
          </div>
        </DataTableFilters>
      </template>
      <template #mobileDetails="{ row }">
        {{ row.ownership.name }}<template v-if="row.inn">
          · ИНН {{ row.inn }}
        </template>
      </template>
    </DataTable>
  </section>
</template>
