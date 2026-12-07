<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTableSort } from '../use/tableSort';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import ContractTable from '../components/ContractTable.vue';
import DataTableFilters from '../components/ui/DataTableFilters.vue';
import DateRangeInput from '../components/ui/DateRangeInput.vue';
import ReferenceSelect from '../components/ui/ReferenceSelect.vue';
import { useAuthStore } from '../store/auth';
import useApi from '../use/api';
import type { Contract } from '../types/models/Contract';
import type { NamedRecord } from '../types/models/NamedRecord';
import type { RegistryList } from '../types/api/Registry';
import type { TableCreateAction } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const route = useRoute();
const auth = useAuthStore();
const showDeleted = ref(false);
const { api, errorText } = useApi();
const items = ref<Contract[]>([]);
const query = ref('');
const objectId = ref<number | null>(Number(route.query.objectId) || null);
const initialObject = ref<NamedRecord>();
const expiryFrom = ref('');
const expiryTo = ref('');
const status = ref('all');
const filtered = computed(() =>
  query.value.trim() !== '' ||
  objectId.value !== null ||
  status.value !== 'all' ||
  expiryFrom.value !== '' ||
  expiryTo.value !== '',
);
const page = ref(1);
const { sortQuery, changeSort } = useServerTableSort(() => changePage(1));
const total = ref(0);
const loading = ref(false);
const error = ref('');
const filterError = computed(() =>
  expiryFrom.value && expiryTo.value && expiryFrom.value > expiryTo.value
    ? 'Начало периода не может быть позже окончания.'
    : '',
);
const createRoute = computed(() =>
  fromTable({
    path: '/contracts/new',
    query: objectId.value ? { objectId: String(objectId.value) } : {},
  }),
);
let controller: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;

async function load() {
  controller?.abort();

  if (filterError.value) {
    loading.value = false;

    return;
  }

  const current = new AbortController();
  const params = new URLSearchParams({ ...sortQuery.value,
    ...(showDeleted.value ? { showDeleted: '1' } : {}),
    query: query.value,
    page: String(page.value),
    status: status.value,
  });

  if (objectId.value) params.set('objectId', String(objectId.value));

  if (expiryFrom.value) params.set('expiryFrom', expiryFrom.value);

  if (expiryTo.value) params.set('expiryTo', expiryTo.value);

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<Contract>>('/api/contracts?' + params, {
      signal: current.signal,
    });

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

function filterChanged() {
  clearTimeout(timer);
  page.value = 1;
  void load();
}

function changePage(value: number) {
  page.value = value;
  void load();
}

function resetFilters() {
  query.value = '';
  status.value = 'all';
  objectId.value = null;
  expiryFrom.value = '';
  expiryTo.value = '';
  filterChanged();
}

onMounted(async () => {
  if (objectId.value) {
    try {
      initialObject.value = await api<NamedRecord>('/api/objects/' + objectId.value);
    } catch (e) {
      error.value = errorText(e);
    }
  }

  await load();
});
onBeforeUnmount(() => {
  controller?.abort();
  clearTimeout(timer);
});

const createAction = computed<TableCreateAction | undefined>(() => auth.canManageRentalRegistry ? {
  label: 'Добавить договор',
  to: createRoute.value,
} : undefined);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        Договоры
      </h1>
      <p>
        Реестр по объектам, статусам и периоду действия.
      </p>
    </div>
  </div>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку списка договоров"
    @action="load"
  />
  <section class="card">
    <ContractTable
      :create-action="createAction"
      v-model:show-deleted="showDeleted"
      @visibility-changed="changePage(1)"
      @restored="load()"
      @deleted="load"
      :items="items"
      :total="total"
      :page="page"
      :loading="loading"
      :error="!!error"
      @page-change="changePage"
      @sort-change="changeSort"
    >
      <template #filters>
        <DataTableFilters
          :reset="filtered"
          @reset="resetFilters"
        >
          <div class="col-12 col-lg-3">
            <label
              for="contracts-search"
              class="form-label"
            >
              Поиск
            </label>
            <input
              id="contracts-search"
              v-model="query"
              type="search"
              title="Поиск"
              class="form-control"
              aria-label="Поиск договоров"
              placeholder="Номер, арендатор или помещение"
              maxlength="120"
              @input="searchChanged"
            />
          </div>
          <div class="col-12 col-lg-3">
            <ReferenceSelect
              id="contracts-object-filter"
              v-model="objectId"
              label="Объект"
              endpoint="/api/objects"
              :required="false"
              :allow-create="false"
              :validate-on-blur="false"
              :initial="initialObject"
              @update:model-value="filterChanged"
            />
          </div>
          <div class="col-12 col-lg-3">
            <label
              for="contracts-status"
              class="form-label"
            >
              Статус
            </label>
            <select
              id="contracts-status"
              v-model="status"
              class="form-select"
              @change="filterChanged"
            >
              <option value="all">
                Все статусы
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
          <div class="col-12 col-lg-3">
            <DateRangeInput
              id="contracts-period"
              v-model:from="expiryFrom"
              v-model:to="expiryTo"
              label="Период действия"
              @change="filterChanged"
            />
          </div>
          <div
            v-if="filterError"
            class="col-12 text-danger"
            role="alert"
          >
            {{ filterError }}
          </div>
        </DataTableFilters>
      </template>
    </ContractTable>
  </section>
</template>
