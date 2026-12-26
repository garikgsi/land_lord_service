<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import DataTable from '../components/ui/DataTable.vue';
import DataTableFilters from '../components/ui/DataTableFilters.vue';
import { useAuthStore } from '../store/auth';
import useApi from '../use/api';
import type { Contractor } from '../types/models/Contractor';
import type { Unity } from '../types/models/Unity';
import type { UtilityRegistryProps } from '../types/forms/Meter';
import type { RegistryList } from '../types/api/Registry';
import type { TableColumn, TableCreateAction } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const props = defineProps<UtilityRegistryProps>();
const auth = useAuthStore();
const deleteEndpoint = computed(() => (auth.canManageMeters ? '/api/' + props.kind : undefined));
const { api, errorText } = useApi();
const items = ref<(Unity | Contractor)[]>([]);
const query = ref('');
const loading = ref(false);
const preferenceName = computed(() => props.kind);
const { sortQuery, showDeleted } = useServerTablePreferences(preferenceName, () => void load(), { restorable: true });
const error = ref('');
const searchOnInput = computed(() => props.kind === 'unity-providers');
let controller: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;
const title = computed(() =>
  props.kind === 'unities' ? 'Коммуникации' : 'Поставщики',
);
const subtitle = computed(() => props.kind === 'unity-providers'
  ? 'Получатели коммунальных и имущественных платежей'
  : 'Справочные данные для договоров и приборов учёта.');
const base = computed(() => '/catalogues/' + props.kind);
const columns = computed<TableColumn<Unity | Contractor>[]>(() =>
  props.kind === 'unities'
    ? [
        { key: 'name', label: 'Наименование' },
        { key: 'id', label: 'Учёт', value: detail },
      ]
    : [{ key: 'name', label: 'Наименование' }],
);

function detail(row: Unity | Contractor) {
  return 'useMeter' in row
    ? (row.useMeter ? 'Возможна установка счётчика' : 'Без счётчика') +
        (row.unit ? ' · ' + row.unit : '')
    : '';
}

function rowRoute(row: Unity | Contractor) {
  return base.value + '/' + row.id;
}

async function load() {
  clearTimeout(timer);
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<Unity | Contractor>>(
      '/api/' + props.kind + '?' + new URLSearchParams({
        ...sortQuery.value,
        ...(showDeleted.value ? { showDeleted: '1' } : {}),
        query: query.value,
      }),
      { signal: current.signal },
    );

    if (!current.signal.aborted) items.value = result.items;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function search() {
  if (!searchOnInput.value) return;

  controller?.abort();
  clearTimeout(timer);
  timer = setTimeout(load, 300);
}

onMounted(load);
onBeforeUnmount(() => {
  controller?.abort();
  clearTimeout(timer);
});

const createAction = computed<TableCreateAction | undefined>(() => auth.canManageMeters ? {
  label: props.kind === 'unities' ? 'Добавить коммуникацию' : 'Добавить поставщика',
  mobileText: props.kind === 'unities' ? 'Коммуникация' : 'Поставщик',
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
        {{ subtitle }}
      </p>
    </div>
  </div>
  <ReportNotice
    v-if="error"
    :message="error"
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
            <div>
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
                @input="search"
              />
            </div>
            <div
              v-if="!searchOnInput"
              class="col-auto w-auto"
            >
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
      <template
        v-if="kind === 'unities'"
        #mobileDetails="{ row }"
      >
        {{ detail(row) }}
      </template>
    </DataTable>
  </section>
</template>
