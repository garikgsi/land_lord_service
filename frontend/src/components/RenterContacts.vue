<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import DataTable from './ui/DataTable.vue';
import DataTableFilters from './ui/DataTableFilters.vue';
import useApi from '../use/api';
import { useAuthStore } from '../store/auth';
import type { RenterContact } from '../types/models/RenterContact';
import type { RenterContactsProps, RenterContactRow } from '../types/components/RenterContacts';
import type { RegistryList } from '../types/api/Registry';
import type { TableColumn, TableCreateAction } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const props = defineProps<RenterContactsProps>();
const { api, errorText } = useApi();
const auth = useAuthStore();
const items = ref<RenterContact[]>([]);
const page = ref(1);
const preferenceName = 'renter-contacts';
const { listQuery } = useServerTablePreferences(preferenceName, () => void reload(1), { paginated: true });
const total = ref(0);
const query = ref('');
const loading = ref(false);
const error = ref('');
const basePath = computed(() => '/renters/' + props.renterId + '/contacts');
const rows = computed<RenterContactRow[]>(() =>
  items.value.map((item) => ({
    ...item,
    fullName: [item.name, item.lastName, item.patronymic].filter(Boolean).join(' '),
  })),
);
const columns: TableColumn<RenterContactRow>[] = [
  { key: 'fullName', label: 'Контакт' },
  { key: 'phone', label: 'Телефон' },
  { key: 'email', label: 'Email' },
];
let controller: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;

function rowRoute(row: RenterContactRow) {
  return basePath.value + '/' + row.id;
}

async function reload(nextPage = page.value) {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<RenterContact>>(
      '/api/renters/' +
        props.renterId +
        '/contacts?' +
        new URLSearchParams({ ...listQuery.value, page: String(nextPage), query: query.value }),
      { signal: current.signal },
    );

    if (current.signal.aborted) return;

    items.value = result.items;
    total.value = result.total;
    page.value = result.page;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function search() {
  clearTimeout(timer);
  timer = setTimeout(() => reload(1), 300);
}

onMounted(() => reload());
onBeforeUnmount(() => {
  controller?.abort();
  clearTimeout(timer);
});
defineExpose({ reload: () => reload() });

const createAction = computed<TableCreateAction | undefined>(() => auth.user ? {
  label: 'Добавить контакт арендатора',
  mobileText: 'Контакт',
  to: fromTable(basePath.value + '/new'),
  variant: 'secondary',
} : undefined);
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку контактов арендатора"
    @action="reload()"
  />
  <DataTable
    :preference-name="preferenceName"
    :create-action="createAction"
    mobile-list
    :rows="rows"
    :columns="columns"
    caption="Контакты"
    :row-route="rowRoute"
    :loading="loading"
    :error="!!error"
    :total="total"
    :page="page"
    empty-text="Контактов пока нет."
    @page-change="reload"
  >
    <template #filters>
      <DataTableFilters>
        <div>
          <label
            for="contact-search"
            class="form-label"
          >
            Поиск
          </label>
          <input
            id="contact-search"
            v-model="query"
            type="search"
            title="Поиск"
            aria-label="Поиск контактов"
            class="form-control"
            placeholder="Имя, фамилия, телефон или email"
            @input="search"
          />
        </div>
      </DataTableFilters>
    </template>
    <template #mobileDetails="{ row }">
      <div v-if="row.phone">
        {{ row.phone }}
      </div>
      <div v-if="row.email">
        {{ row.email }}
      </div>
    </template>
  </DataTable>
</template>
