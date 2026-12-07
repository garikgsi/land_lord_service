<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTableSort } from '../use/tableSort';
import useCreateNavigation from '../use/createNavigation';
import Badge from './ui/Badge.vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import { IconPencilPlus } from '@tabler/icons-vue';
import { presentObjectUtilityRow } from '../use/objectUtilities';
import type { ObjectUtilityData, ObjectUtilityRow } from '../types/components/ObjectUtilities';
import type { Meter } from '../types/models/Meter';
import type { FormState } from '../types/components/FormState';
import DataTable from './ui/DataTable.vue';
import DataTableFilters from './ui/DataTableFilters.vue';
import MeterDetailsModal from './MeterDetailsModal.vue';
import MeterReadingCreateModal from './MeterReadingCreateModal.vue';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import SelectInput from './ui/SelectInput.vue';
import { unityProviderContractStatusLabels } from '../store/unityProviderContracts';
import type { SelectOption } from '../types/components/ui/SelectInput';
import { useAuthStore } from '../store/auth';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi from '../use/api';
import type { ObjectUnityProvidersProps } from '../types/forms/Meter';
import type { RegistryList } from '../types/api/Registry';
import type { TableColumn, TableCreateAction } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const props = defineProps<ObjectUnityProvidersProps>();
const auth = useAuthStore();
const settings = useServiceSettingsStore();
const { api, errorText } = useApi();
const items = ref<ObjectUtilityData[]>([]);
const total = ref(0);
const providerId = ref<number | null>(null);
const unityId = ref<number | null>(null);
const status = ref('all');
const withMeters = ref(false);
const statusOptions: SelectOption[] = [
  { value: 'all', label: 'Все статусы' },
  ...Object.entries(unityProviderContractStatusLabels).map(([value, label]) => ({ value, label })),
];
const page = ref(1);
const { sortQuery, changeSort } = useServerTableSort(() => void load(1));
const rows = computed(() => items.value.map((row) => presentObjectUtilityRow(row, settings.meterReadingsEnabled)));
const filtered = computed(
  () => !!(providerId.value || unityId.value || status.value !== 'all' || withMeters.value),
);
const selectedMeterId = ref<number | null>(null);
const readingMeter = ref<Meter | null>(null);
const readingModal = ref<Pick<FormState, 'saving'> | null>(null);
const createRoute = computed(() =>
  fromTable({
    path: '/unity-provider-contracts/new',
    query: { objectId: String(props.objectId) },
  }),
);
const loading = ref(false);
const error = ref('');
let controller: AbortController | undefined;
const columns: TableColumn<ObjectUtilityRow>[] = [
  { key: 'unity', label: 'Коммуникация', value: (row) => row.unity?.name ?? '—' },
  { key: 'unityProvider', label: 'Поставщик' },
  { key: 'contractNumLabel', label: 'Номер', value: (row) => row.contractNumLabel },
  { key: 'expiryLabel', label: 'Дата окончания', value: (row) => row.expiryLabel },
  { key: 'statusLabel', label: 'Статус' },
  { key: 'meters', label: 'Счетчик' },
];

function rowRoute(row: ObjectUtilityRow) {
  if (row.contract) return '/unity-provider-contracts/' + row.contract.id;

  return {
    path: '/unity-provider-contracts',
    query: { objectId: String(props.objectId), unityProviderId: String(row.unityProvider.id) },
  };
}

function resetFilters() {
  providerId.value = null;
  unityId.value = null;
  status.value = 'all';
  withMeters.value = false;
}

async function readingCreated() {
  readingMeter.value = null;
  await load();
}

async function load(nextPage = page.value) {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const params = new URLSearchParams({
      ...sortQuery.value,
      page: String(nextPage),
      ...(providerId.value ? { unityProviderId: String(providerId.value) } : {}),
      ...(unityId.value ? { unityId: String(unityId.value) } : {}),
      status: status.value,
      withMeters: withMeters.value ? '1' : '0',
    });
    const result = await api<RegistryList<ObjectUtilityData>>(
      '/api/objects/' + props.objectId + '/unity-providers/table?' + params,
      { signal: current.signal },
    );

    if (current.signal.aborted) return;

    const lastPage = Math.max(1, Math.ceil(result.total / result.pageSize));

    if (nextPage > lastPage) {
      await load(lastPage);

      return;
    }

    items.value = result.items;
    total.value = result.total;
    page.value = result.page;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

watch([providerId, unityId, status, withMeters, () => props.objectId], () => void load(1));
onBeforeUnmount(() => controller?.abort());
onBeforeRouteLeave(() => !auth.user || !readingModal.value?.saving);
onMounted(() => void load());

const createAction = computed<TableCreateAction | undefined>(() => auth.canManageRentalRegistry ? {
  label: 'Добавить договор поставщика',
  to: createRoute.value,
  variant: 'secondary',
} : undefined);
</script>

<template>
  <div class="object-utilities">
    <ReportNotice
      v-if="error"
      :message="error"
    />
    <DataTable
      :create-action="createAction"
      :rows="rows"
      :columns="columns"
      caption="Поставщики и счетчики"
      :row-route="rowRoute"
      :loading="loading"
      :error="!!error"
      :total="total"
      :page="page"
      @page-change="load"
      @sort-change="changeSort"
    >
      <template #filters>
        <DataTableFilters
          :reset="filtered"
          @reset="resetFilters"
        >
          <div class="col-12 col-lg-3">
            <ReferenceSelect
              id="object-provider-filter"
              v-model="providerId"
              label="Поставщик"
              endpoint="/api/unity-providers"
              placeholder="Все поставщики"
              :allow-create="false"
              :required="false"
              :validate-on-blur="false"
            />
          </div>
          <div class="col-12 col-lg-3">
            <ReferenceSelect
              id="object-unity-filter"
              v-model="unityId"
              label="Коммуникация"
              endpoint="/api/unities"
              placeholder="Все коммуникации"
              :allow-create="false"
              :required="false"
              :validate-on-blur="false"
            />
          </div>
          <div class="col-12 col-lg-3">
            <label
              for="object-contract-status-filter"
              class="form-label"
            >
              Статус
            </label>
            <SelectInput
              id="object-contract-status-filter"
              v-model="status"
              label="Статус договора"
              :options="statusOptions"
            />
          </div>
          <div class="col-12 col-lg-3">
            <label class="form-check form-switch">
              <input
                v-model="withMeters"
                type="checkbox"
                role="switch"
                class="form-check-input"
              />
              <span class="form-check-label">
                Со счетчиком
              </span>
            </label>
          </div>
        </DataTableFilters>
      </template>
      <template #cell="{ row, column }">
        <div
          v-if="column.key === 'meters'"
          class="d-flex flex-wrap gap-2"
        >
          <div
            v-for="meter in row.meters"
            :key="meter.id"
            class="d-inline-flex align-items-center gap-1 mw-100"
          >
            <Badge
              action
              @click.stop="selectedMeterId = meter.id"
              :color="meter.badgeColor"
              wrap
            >
              {{ meter.name }}
            </Badge>
            <button
              v-if="auth.canEditMeterReadings"
              type="button"
              class="btn btn-outline-secondary btn-sm flex-shrink-0"
              title="Внести показания"
              aria-label="Внести показания"
              @click.stop="readingMeter = meter"
            >
              <IconPencilPlus
                :size="16"
                class="d-md-none"
                aria-hidden="true"
              />
              <span class="d-none d-md-inline">
                Показания
              </span>
            </button>
          </div>
          <span
            v-if="!row.meters.length"
            class="text-secondary"
          >
            Нет счетчиков
          </span>
        </div>
        <template v-else-if="column.key === 'statusLabel'">
          <Badge
            v-if="row.contract"
            :color="row.statusColor"
          >
            {{ row.statusLabel }}
          </Badge>
          <span v-else>
            —
          </span>
        </template>
        <div
          v-else-if="column.key === 'unityProvider'"
          class="d-flex align-items-center gap-2"
        >
          <span>
            {{ row.unityProvider.name }}
          </span>
        </div>
        <template v-else>
          {{ column.value?.(row) }}
        </template>
      </template>
    </DataTable>
  </div>
  <MeterReadingCreateModal
    v-if="auth.canEditMeterReadings && readingMeter"
    ref="readingModal"
    :meter="readingMeter"
    @close="readingMeter = null"
    @saved="readingCreated"
  />
  <MeterDetailsModal
    v-if="selectedMeterId !== null"
    :meter-id="selectedMeterId"
    @close="selectedMeterId = null"
  />
</template>
