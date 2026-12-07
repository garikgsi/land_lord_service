<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTableSort } from '../use/tableSort';
import useCreateNavigation from '../use/createNavigation';
import { computed, onMounted, ref } from 'vue';
import DataTable from '../components/ui/DataTable.vue';
import DataTableFilters from '../components/ui/DataTableFilters.vue';
import { useAuthStore } from '../store/auth';
import useApi from '../use/api';
import type { Unity, UnityProvider } from '../types/models/Unity';
import type { UtilityRegistryProps } from '../types/forms/Meter';
import type { RegistryList } from '../types/api/Registry';
import type { TableColumn, TableCreateAction } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const props = defineProps<UtilityRegistryProps>();
const auth = useAuthStore();
const deleteEndpoint = computed(() => (auth.canManageMeters ? '/api/' + props.kind : undefined));
const showDeleted = ref(false);
const { api, errorText } = useApi();
const items = ref<(Unity | UnityProvider)[]>([]);
const query = ref('');
const loading = ref(false);
const { sortQuery, changeSort } = useServerTableSort(() => void load());
const error = ref('');
const title = computed(() =>
  props.kind === 'unities' ? 'Коммуникации' : 'Поставщики коммунальных услуг',
);
const base = computed(() => '/catalogues/' + props.kind);
const columns = computed<TableColumn<Unity | UnityProvider>[]>(() =>
  props.kind === 'unities'
    ? [
        { key: 'name', label: 'Наименование' },
        { key: 'id', label: 'Учёт', value: detail },
      ]
    : [{ key: 'name', label: 'Наименование' }],
);

function detail(row: Unity | UnityProvider) {
  return 'useMeter' in row
    ? (row.useMeter ? 'Возможна установка счётчика' : 'Без счётчика') +
        (row.unit ? ' · ' + row.unit : '')
    : '';
}

function rowRoute(row: Unity | UnityProvider) {
  return base.value + '/' + row.id;
}

async function load() {
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<Unity | UnityProvider>>(
      '/api/' + props.kind + '?' + new URLSearchParams({
        ...sortQuery.value,
        ...(showDeleted.value ? { showDeleted: '1' } : {}),
        query: query.value,
      }),
    );

    items.value = result.items;
  } catch (e) {
    error.value = errorText(e);
  } finally {
    loading.value = false;
  }
}

onMounted(load);

const createAction = computed<TableCreateAction | undefined>(() => auth.canManageMeters ? {
  label: props.kind === 'unities' ? 'Добавить коммуникацию' : 'Добавить поставщика коммунальных услуг',
  to: fromTable(base.value + '/new'),
} : undefined);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        {{ title }}
      </h1>
      <p>
        Справочные данные для договоров и приборов учёта.
      </p>
    </div>
  </div>
  <ReportNotice
    v-if="error"
    :message="error"
  />
  <section class="card">
    <DataTable
      :create-action="createAction"
      server-sorting
      @sort-change="changeSort"
      v-model:show-deleted="showDeleted"
      @visibility-changed="load()"
      @restored="load()"
      :delete-endpoint="deleteEndpoint"
      @deleted="load"
      :rows="items"
      :columns="columns"
      :caption="title"
      :row-route="rowRoute"
      :loading="loading"
      :error="!!error"
    >
      <template #filters>
        <form
          class="w-100"
          @submit.prevent="load"
        >
          <DataTableFilters>
            <div class="col-12 col-lg-3">
              <label
                for="utility-list-search"
                class="form-label"
              >
                Поиск
              </label>
              <input
                id="utility-list-search"
                v-model="query"
                type="search"
                title="Поиск"
                class="form-control"
                placeholder="Наименование"
                aria-label="Поиск"
              />
            </div>
            <div class="col-auto">
              <button
                class="btn btn-outline-secondary"
                type="submit"
              >
                Найти
              </button>
            </div>
          </DataTableFilters>
        </form>
      </template>
    </DataTable>
  </section>
</template>
