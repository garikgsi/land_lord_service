<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import Badge from './ui/Badge.vue';
import DataTable from './ui/DataTable.vue';
import DataTableFilters from './ui/DataTableFilters.vue';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import ReportNotice from './ui/ReportNotice.vue';
import useApi from '../use/api';
import { formatDate } from '../use/dateFormat';
import { useServerTablePreferences } from '../use/tablePreferences';
import type { RegistryList } from '../types/api/Registry';
import type { TableColumn } from '../types/components/ui/DataTable';
import type { MeterVerificationDeadline } from '../types/models/Meter';

const emit = defineEmits<{ summaryFiltersChange: [query: string] }>();
const { api, errorText } = useApi();
const preferenceName = 'dashboard-meter-verifications';
const { listQuery } = useServerTablePreferences(preferenceName, () => changePage(1), { paginated: true });
const items = ref<MeterVerificationDeadline[]>([]);
const page = ref(1);
const total = ref(0);
const objectId = ref<number | null>(null);
const overdueOnly = ref(false);
const objectFilter = computed(() => {
  const params: Record<string, string> = {};

  if (objectId.value !== null) params.objectId = String(objectId.value);

  return params;
});
const loading = ref(false);
const error = ref('');
const filtered = computed(() => objectId.value !== null || overdueOnly.value);
const emptyText = computed(() => overdueOnly.value ? 'Просроченных поверок нет.' : 'Установленных приборов нет.');
const columns: TableColumn<MeterVerificationDeadline>[] = [
  { key: 'name', label: 'Прибор' },
  { key: 'objectName', label: 'Место установки' },
  { key: 'verificationDate', label: 'Последняя поверка', sortable: false },
  { key: 'nextVerificationDate', label: 'Следующая поверка' },
];
let controller: AbortController | undefined;

function meterLocation(meter: MeterVerificationDeadline) {
  return meter.spaceName ? meter.objectName + ' · ' + meter.spaceName : meter.objectName;
}

function rowRoute(meter: MeterVerificationDeadline) {
  return { path: '/meters/' + meter.id, query: { tab: 'verifications' } };
}

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  const params = new URLSearchParams({
    ...listQuery.value,
    ...objectFilter.value,
    page: String(page.value),
  });

  if (overdueOnly.value) params.set('overdueOnly', '1');

  try {
    const result = await api<RegistryList<MeterVerificationDeadline>>('/api/meters/verification-deadlines?' + params, { signal: current.signal });

    if (current.signal.aborted) return;

    items.value = result.items;
    total.value = result.total;
  } catch (cause) {
    if (!current.signal.aborted) error.value = errorText(cause);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function changePage(value: number) {
  page.value = value;
  void load();
}

function changeObject() {
  emit('summaryFiltersChange', new URLSearchParams(objectFilter.value).toString());
  changePage(1);
}

function resetFilters() {
  objectId.value = null;
  overdueOnly.value = false;
  changeObject();
}

onMounted(load);
onBeforeUnmount(() => controller?.abort());
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку поверок счётчиков"
    @action="load"
  />
  <DataTable
    :preference-name="preferenceName"
    caption="Поверки счётчиков"
    hide-heading
    mobile-list
    server-sorting
    :rows="items"
    :columns="columns"
    :loading="loading"
    :error="!!error"
    :empty-text="emptyText"
    :total="total"
    :page="page"
    :row-route="rowRoute"
    :row-label="(meter) => 'Открыть поверки: ' + meter.name"
    :show-filter-reset="filtered"
    @page-change="changePage"
    @reset-filters="resetFilters"
  >
    <template #filters>
      <DataTableFilters>
        <div>
          <ReferenceSelect
            id="meter-verifications-object"
            v-model="objectId"
            label="Объект"
            endpoint="/api/objects"
            placeholder="Все объекты"
            :required="false"
            :allow-create="false"
            :validate-on-blur="false"
            @update:model-value="changeObject"
          />
        </div>
        <div>
          <label class="form-check mb-2">
            <input
              v-model="overdueOnly"
              type="checkbox"
              class="form-check-input"
              @change="changePage(1)"
            />
            <span class="form-check-label">
              Только просроченные
            </span>
          </label>
        </div>
      </DataTableFilters>
    </template>
    <template #mobileDetails="{ row }">
      <div>
        {{ meterLocation(row) }}
      </div>
      <div>
        Последняя поверка: {{ formatDate(row.verificationDate) }}
      </div>
      <div :class="{ 'text-danger': row.verificationExpired }">
        Следующая поверка: {{ formatDate(row.nextVerificationDate) }}
      </div>
    </template>
    <template #mobileMeta="{ row }">
      <Badge
        v-if="row.verificationExpired"
        color="red"
        size="small"
      >
        Просрочено
      </Badge>
    </template>
    <template #cell="{ row, column }">
      <div
        v-if="column.key === 'nextVerificationDate'"
        class="d-flex align-items-center flex-wrap gap-2"
      >
        <strong :class="{ 'text-danger': row.verificationExpired }">
          {{ formatDate(row.nextVerificationDate) }}
        </strong>
        <Badge
          v-if="row.verificationExpired"
          color="red"
          size="small"
        >
          Просрочено
        </Badge>
      </div>
      <template v-else-if="column.key === 'objectName'">
        {{ meterLocation(row) }}
      </template>
      <template v-else-if="column.key === 'verificationDate'">
        {{ formatDate(row.verificationDate) }}
      </template>
      <template v-else>
        {{ row.name }}
      </template>
    </template>
  </DataTable>
</template>
