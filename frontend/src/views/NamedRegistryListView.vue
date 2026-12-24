<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import DataTable from '../components/ui/DataTable.vue';
import DataTableFilters from '../components/ui/DataTableFilters.vue';
import useApi from '../use/api';
import { useAuthStore } from '../store/auth';
import type { NamedRecord } from '../types/models/NamedRecord';
import type { RegistryList } from '../types/api/Registry';
import type { TableCreateAction, TableColumn } from '../types/components/ui/DataTable';
import type { NamedRegistryProps } from '../types/components/NamedRegistry';

const { fromTable } = useCreateNavigation();
const props = defineProps<NamedRegistryProps>();
const { api, errorText } = useApi();
const auth = useAuthStore();
const deleteEndpoint = computed(() =>
  auth.canManageRentalRegistry ? '/api/' + props.kind : undefined,
);
const title = computed(() =>
  props.kind === 'ownerships' ? 'Формы собственности' : 'Типы договоров',
);
const basePath = computed(() => '/catalogues/' + props.kind);
const items = ref<NamedRecord[]>([]);
const query = ref('');
const loading = ref(false);
const preferenceName = computed(() => props.kind);
const { sortQuery, showDeleted } = useServerTablePreferences(preferenceName, () => void load(), { restorable: true });
const error = ref('');
const columns: TableColumn<NamedRecord>[] = [{ key: 'name', label: 'Наименование' }];
let controller: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;

function rowRoute(row: NamedRecord) {
  return basePath.value + '/' + row.id;
}

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<NamedRecord>>(
      '/api/' + props.kind + '?' + new URLSearchParams({
        ...sortQuery.value,
        ...(showDeleted.value ? { showDeleted: '1' } : {}),
        query: query.value,
      }),
      { signal: current.signal },
    );

    if (!current.signal.aborted) {
      items.value = result.items;
    }
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function search() {
  clearTimeout(timer);
  timer = setTimeout(load, 300);
}

onMounted(load);
onBeforeUnmount(() => {
  controller?.abort();
  clearTimeout(timer);
});

const createAction = computed<TableCreateAction | undefined>(() => auth.canManageRentalRegistry ? {
  label: props.kind === 'ownerships' ? 'Добавить форму собственности' : 'Добавить тип договора',
  mobileText: props.kind === 'ownerships' ? 'Форма собственности' : 'Тип договора',
  to: fromTable(basePath.value + '/new'),
} : undefined);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        {{ title }}
      </h1>
      <p>
        Значения для выбора в формах арендаторов и договоров.
      </p>
    </div>
  </div>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку записей справочника"
    @action="load"
  />
  <section class="card">
    <DataTable
      :preference-name="preferenceName"
      :create-action="createAction"
      mobile-list
      server-sorting
      @restored="load()"
      show-row-menu
      :delete-endpoint="deleteEndpoint"
      @deleted="load"
      :rows="items"
      :columns="columns"
      :caption="title"
      :loading="loading"
      :error="!!error"
      :row-route="rowRoute"
    >
      <template #filters>
        <DataTableFilters>
          <div>
            <label
              for="catalogue-search"
              class="form-label"
            >
              Поиск
            </label>
            <input
              id="catalogue-search"
              v-model="query"
              type="search"
              title="Поиск"
              class="form-control"
              placeholder="Наименование"
              @input="search"
            />
          </div>
        </DataTableFilters>
      </template>
    </DataTable>
  </section>
</template>
